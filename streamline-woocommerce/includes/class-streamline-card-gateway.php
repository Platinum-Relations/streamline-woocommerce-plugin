<?php
/**
 * WooCommerce -> Settings -> Payments -> Card (Streamline). The merchant switches it on
 * next to any other payment method; this plugin never switches one off.
 *
 * Checkout shows Datacap's card frame. On Place order the browser asks the frame for a
 * single-use token, and that token is the only card value posted to WordPress.
 * process_payment() sends it with the order to Streamline (Streamline_Card_Charge), which
 * places the ticket and charges the card in one step.
 *
 * Apple Pay (optional, "Offer Apple Pay"): in Safari on Apple devices the checkout opens
 * with an express Apple Pay button, above the customer's details. The Apple Pay sheet
 * gives the name, email, phone and address the order needs, so a customer who pays with it
 * types nothing. Datacap's wallet client gives the same kind of single-use token, posted in the
 * same field with streamline_card_wallet=apple_pay, and Streamline charges it the same way.
 * Offered on the checkout page only: the pay-for-order page reloads with its result, so the
 * Apple Pay sheet could not be told how it went.
 *
 * Refunds are done at a register or in the Streamline back office, where the payment
 * lives, so this method offers no Refund button.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Streamline_Card_Gateway extends WC_Payment_Gateway {

	const ID = Streamline_Order_Payload::CARD_GATEWAY;

	public static function register(): void {
		add_filter(
			'woocommerce_payment_gateways',
			static function ( $gateways ) {
				$gateways   = is_array( $gateways ) ? $gateways : array();
				$gateways[] = self::class;
				return $gateways;
			}
		);
		add_action( 'wp_enqueue_scripts', array( self::class, 'enqueue' ) );
		add_action( 'woocommerce_checkout_before_customer_details', array( self::class, 'express_checkout' ) );
	}

	public function __construct() {
		$this->id                 = self::ID;
		$this->method_title       = 'Card (Streamline)';
		$this->method_description = 'Customers type their card into Datacap\'s secure frame, and Streamline charges it through the store\'s own Datacap account while it places the order at the registers. Card numbers never reach this website. Refunds are done at a register or in the Streamline back office.';
		$this->has_fields         = true;
		$this->supports           = array( 'products' );

		$this->init_form_fields();
		$this->init_settings();
		$this->title       = (string) $this->get_option( 'title' );
		$this->description = (string) $this->get_option( 'description' );
		$this->enabled     = (string) $this->get_option( 'enabled' );

		add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
		add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( Streamline_Card_Charge::class, 'forget_readiness' ) );
	}

	public function init_form_fields(): void {
		$this->form_fields = array(
			'enabled'     => array(
				'title'   => 'Enable/Disable',
				'type'    => 'checkbox',
				'label'   => 'Take cards through Streamline',
				'default' => 'no',
			),
			'title'       => array(
				'title'       => 'Title',
				'type'        => 'text',
				'description' => 'What customers see at checkout.',
				'default'     => 'Credit card',
				'desc_tip'    => true,
			),
			'description' => array(
				'title'       => 'Description',
				'type'        => 'textarea',
				'description' => 'Shown above the card form.',
				'default'     => 'Your card details go straight to our payment processor\'s secure form.',
				'desc_tip'    => true,
			),
			'apple_pay'   => array(
				'title'       => 'Apple Pay',
				'type'        => 'checkbox',
				'label'       => 'Offer Apple Pay (Safari on iPhone, iPad and Mac)',
				'default'     => 'no',
				'description' => 'Tick once Datacap has verified this website\'s domain for Apple Pay (see above).',
			),
		);
	}

	/** The settings screen, with whether Streamline is ready to charge cards for this website and, if not, what to change. */
	public function admin_options(): void {
		$state = Streamline_Card_Charge::readiness( true );
		echo '<h2>' . esc_html( $this->get_method_title() ) . '</h2>';
		echo wp_kses_post( wpautop( $this->get_method_description() ) );
		if ( $state['ready'] ) {
			$where = ( $state['form']['environment'] ?? '' ) === 'cert' ? ' Datacap test (certification) account: no real money moves.' : '';
			echo '<div class="notice notice-success inline"><p>' . esc_html( 'Ready: Streamline takes cards for this website.' . $where ) . '</p></div>';
		} else {
			echo '<div class="notice notice-warning inline"><p>' . esc_html( $state['problem'] ) . '</p></div>';
			// Shown, greyed out, until Streamline says this website can take cards with it.
			if ( $this->enabled !== 'yes' ) {
				$this->form_fields['enabled']['disabled']    = true;
				$this->form_fields['enabled']['description'] = 'Available once Streamline is ready (see above).';
			}
		}
		$this->apple_pay_status( $state );
		echo '<table class="form-table">';
		$this->generate_settings_html();
		echo '</table>';
	}

	/**
	 * Apple Pay's setup on the settings screen: the domain file this plugin serves for
	 * Apple's domain check, and whether Streamline has the Apple Pay merchant ID.
	 *
	 * @param array<string, mixed> $state
	 */
	private function apple_pay_status( array $state ): void {
		if ( ! class_exists( 'Streamline_Apple_Pay_Domain' ) ) {
			return;
		}
		$file = Streamline_Apple_Pay_Domain::public_url();
		echo '<h3>Apple Pay</h3>';
		if ( ! Streamline_Apple_Pay_Domain::served_at_root() ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html( 'WordPress runs in a folder of this domain, so this plugin can\'t answer Apple\'s domain check. Upload Datacap\'s file to ' . $file . ' instead.' ) . '</p></div>';
		} else {
			echo '<p>' . esc_html( 'This plugin serves Datacap\'s domain file at ' ) . '<a href="' . esc_url( $file ) . '" target="_blank" rel="noopener">' . esc_html( $file ) . '</a>. '
				. esc_html( 'In Datacap\'s PSCS, enter this website\'s domain in the e-commerce deployment\'s "Apple Pay Partner Merchant Domain" field and press Continue to verify it.' ) . '</p>';
		}
		if ( ! empty( $state['apple_pay'] ) ) {
			echo '<div class="notice notice-success inline"><p>' . esc_html( 'Streamline has this store\'s Apple Pay merchant ID.' ) . '</p></div>';
			return;
		}
		if ( ! empty( $state['ready'] ) ) {
			echo '<div class="notice notice-info inline"><p>' . esc_html( 'Streamline has no Apple Pay merchant ID for this store yet. Datacap gives it once the domain is verified; add it to the eCommerce account in Streamline (Online Center, Merchant accounts).' ) . '</p></div>';
		}
		if ( $this->get_option( 'apple_pay' ) !== 'yes' ) {
			$this->form_fields['apple_pay']['disabled']    = true;
			$this->form_fields['apple_pay']['description'] = 'Available once Streamline has the Apple Pay merchant ID (see above).';
		}
	}

	/** Offered only while Streamline says this website may charge cards. */
	public function is_available(): bool {
		return parent::is_available() && Streamline_Card_Charge::readiness()['ready'];
	}

	public function payment_fields(): void {
		if ( $this->description !== '' ) {
			echo wp_kses_post( wpautop( wptexturize( $this->description ) ) );
		}
		$apple_pay = self::apple_pay_offered() ? self::apple_pay_amount() : '';
		echo '<div class="streamline-card">'
			// The express Apple Pay button at the top of the checkout reads the total from here:
			// WooCommerce redraws this box, with the new total, whenever the order changes.
			. ( $apple_pay !== '' ? '<span class="streamline-apple-pay-amount" data-amount="' . esc_attr( $apple_pay ) . '" hidden></span>' : '' )
			. '<div id="streamline-card-frame" class="streamline-card-frame"></div>'
			. '<p class="streamline-card-error" role="alert" hidden></p>'
			. '<input type="hidden" name="streamline_card_token" value="" />'
			. '<input type="hidden" name="streamline_card_wallet" value="" />'
			. '</div>';
	}

	/**
	 * Express checkout, at the top of the checkout form: the Apple Pay button, ahead of the
	 * customer's details. Hidden until the script finds this browser can pay with Apple Pay,
	 * so other browsers see the checkout as before. Datacap's wallet client draws its button
	 * into the one element with the id apple-pay-button, so the button lives only here.
	 */
	public static function express_checkout(): void {
		if ( ! self::apple_pay_offered() || ! function_exists( 'WC' ) || ! WC()->payment_gateways() ) {
			return;
		}
		if ( ! isset( WC()->payment_gateways()->get_available_payment_gateways()[ self::ID ] ) ) {
			return;
		}
		echo self::express_html(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup, no input.
	}

	/** The express box's markup: fixed text, nothing from the request. */
	public static function express_html(): string {
		return '<div class="streamline-express" hidden>'
			. '<p class="streamline-express-title">Express checkout</p>'
			. '<div id="apple-pay-button"></div>'
			. '<p class="streamline-express-note">Apple Pay fills in your details for you.</p>'
			. '<p class="streamline-express-or"><span>or enter your details and pay by card</span></p>'
			. '</div>';
	}

	/** Apple Pay is offered on the checkout page when it is ticked and Streamline has the merchant ID. */
	private static function apple_pay_offered(): bool {
		$settings = get_option( 'woocommerce_' . self::ID . '_settings', array() );
		if ( ! is_array( $settings ) || ( $settings['apple_pay'] ?? 'no' ) !== 'yes' ) {
			return false;
		}
		if ( function_exists( 'is_checkout_pay_page' ) && is_checkout_pay_page() ) {
			return false;
		}
		$state = Streamline_Card_Charge::readiness();
		return ! empty( $state['ready'] ) && ! empty( $state['apple_pay'] );
	}

	/** The amount the Apple Pay sheet shows: the cart's total, which is what the order charges. */
	private static function apple_pay_amount(): string {
		if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
			return '';
		}
		$total = (float) WC()->cart->get_total( 'edit' );
		return $total > 0 ? number_format( $total, 2, '.', '' ) : '';
	}

	/**
	 * Card details are asked for last: with other fields still to fix, the customer sees
	 * those first, and the card typed in the frame is kept.
	 */
	public function validate_fields(): bool {
		if ( self::posted_token() !== '' || wc_notice_count( 'error' ) > 0 ) {
			return true;
		}
		wc_add_notice( 'Enter your card details.', 'error' );
		return false;
	}

	/**
	 * @param int $order_id
	 * @return array{result:string, redirect?:string}
	 */
	public function process_payment( $order_id ): array {
		$order  = wc_get_order( $order_id );
		$token  = self::posted_token();
		$wallet = self::posted_wallet();
		if ( ! $order instanceof WC_Order || $token === '' ) {
			wc_add_notice( 'Enter your card details.', 'error' );
			return array( 'result' => 'failure' );
		}

		$outcome = Streamline_Card_Charge::charge( $order, $token, $wallet );

		if ( $outcome['state'] === 'paid' ) {
			$order->update_meta_data( Streamline_Order_Push::META_TICKET, $outcome['ticket'] );
			$order->update_meta_data( Streamline_Order_Push::META_BRAND, $outcome['card_brand'] );
			$order->update_meta_data( Streamline_Order_Push::META_LAST4, $outcome['last4'] );
			$order->delete_meta_data( Streamline_Card_Charge::META_TICKET );
			$order->delete_meta_data( Streamline_Card_Charge::META_FINGERPRINT );
			$order->save_meta_data();
			$card = trim( $outcome['card_brand'] . ( $outcome['last4'] !== '' ? ' ending ' . $outcome['last4'] : '' ) );
			$by    = $wallet === Streamline_Order_Payload::WALLET_APPLE_PAY ? 'Apple Pay' : 'card';
			$order->add_order_note( 'Streamline: paid by ' . $by . ( $card !== '' ? ' (' . $card . ')' : '' ) . ', in the register as ticket ' . $outcome['ticket'] . '. Refunds are done at a register or in the Streamline back office.' );
			// The ticket is already in the register, so the paid-order push leaves it alone.
			$order->payment_complete( $outcome['ticket'] );
			if ( function_exists( 'WC' ) && WC()->cart ) {
				WC()->cart->empty_cart();
			}
			return array(
				'result'   => 'success',
				'redirect' => $this->get_return_url( $order ),
			);
		}

		$order->add_order_note( self::note_for( $outcome ) );
		wc_add_notice( esc_html( $outcome['message'] ), 'error' );
		return array( 'result' => 'failure' );
	}

	/** On the checkout and pay-for-order pages, while this method is offered: the Streamline script, and the frame's settings. */
	public static function enqueue(): void {
		if ( ! function_exists( 'is_checkout' ) || ! is_checkout() || ( function_exists( 'is_order_received_page' ) && is_order_received_page() ) ) {
			return;
		}
		$gateways = WC()->payment_gateways() ? WC()->payment_gateways()->get_available_payment_gateways() : array();
		if ( ! isset( $gateways[ self::ID ] ) ) {
			return;
		}
		$state = Streamline_Card_Charge::readiness();
		if ( ! $state['ready'] ) {
			return;
		}
		$main    = dirname( __DIR__ ) . '/streamline-woocommerce.php';
		$version = (string) ( get_file_data( $main, array( 'Version' => 'Version' ) )['Version'] ?? '' );
		// The Streamline script is versioned by its own address (/v1/), not by this plugin.
		wp_enqueue_script( 'streamline-sdk', Streamline_Card_Charge::sdk_url(), array(), null, true ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion
		wp_enqueue_script( 'streamline-card', plugins_url( 'assets/card.js', $main ), array( 'jquery', 'streamline-sdk' ), $version, true );
		$apple_pay = self::apple_pay_offered() ? $state['apple_pay'] : null;
		wp_add_inline_script(
			'streamline-card',
			'window.streamlineCard = ' . wp_json_encode(
				array(
					'gateway'   => self::ID,
					'tokenKey'  => $state['form']['token_key'],
					'scriptUrl' => $state['form']['token_script_url'],
					'applePay'  => $apple_pay === null ? null : array(
						'merchantId'   => $apple_pay['merchant_id'],
						'merchantName' => $apple_pay['merchant_name'] !== '' ? $apple_pay['merchant_name'] : get_bloginfo( 'name' ),
						'scriptUrl'    => $apple_pay['script_url'],
					),
				)
			) . ';',
			'before'
		);
		wp_register_style( 'streamline-card', false, array(), $version );
		wp_enqueue_style( 'streamline-card' );
		wp_add_inline_style( 'streamline-card', '.streamline-card-frame{min-height:160px}.streamline-card-error{color:#b32d2e;margin:.5em 0 0}'
			. '.streamline-express{margin:0 0 1.5em;text-align:center}.streamline-express-title{margin:0 0 .6em;font-weight:600}'
			. '.streamline-express #apple-pay-button{margin:0 auto;max-width:420px}.streamline-express-note{margin:.6em 0 0;font-size:.9em;opacity:.75}'
			. '.streamline-express-or{display:flex;align-items:center;gap:.75em;margin:1.25em 0 0;font-size:.9em;opacity:.75}'
			. '.streamline-express-or:before,.streamline-express-or:after{content:"";flex:1;border-top:1px solid currentColor;opacity:.35}' );
	}

	/** The token Datacap's frame gave the browser; WooCommerce has checked the form's nonce before any payment method runs. */
	private static function posted_token(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$token = isset( $_POST['streamline_card_token'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['streamline_card_token'] ) ) : '';
		return strlen( $token ) <= 512 ? $token : '';
	}

	/** 'apple_pay' when the token came from Datacap's Apple Pay client, else ''. */
	private static function posted_wallet(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$wallet = isset( $_POST['streamline_card_wallet'] ) ? sanitize_key( wp_unslash( (string) $_POST['streamline_card_wallet'] ) ) : '';
		return $wallet === Streamline_Order_Payload::WALLET_APPLE_PAY ? $wallet : '';
	}

	/** @param array{state:string, ticket:string, message:string, detail:string} $outcome */
	private static function note_for( array $outcome ): string {
		switch ( $outcome['state'] ) {
			case 'not_charged':
				return 'Streamline: card not charged (' . $outcome['detail'] . '). Ticket ' . $outcome['ticket'] . ' stays open and unpaid for another card; Streamline cancels it if it is abandoned.';
			case 'unknown':
				return 'Streamline: no clear answer for the card payment (' . $outcome['detail'] . '). The same request is sent again before any other card, so the customer is never charged twice.';
			default:
				return 'Streamline: card not charged, nothing was placed (' . $outcome['detail'] . ').';
		}
	}
}
