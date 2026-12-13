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
		echo '<table class="form-table">';
		$this->generate_settings_html();
		echo '</table>';
	}

	/** Offered only while Streamline says this website may charge cards. */
	public function is_available(): bool {
		return parent::is_available() && Streamline_Card_Charge::readiness()['ready'];
	}

	public function payment_fields(): void {
		if ( $this->description !== '' ) {
			echo wp_kses_post( wpautop( wptexturize( $this->description ) ) );
		}
		echo '<div class="streamline-card">'
			. '<div id="streamline-card-frame" class="streamline-card-frame"></div>'
			. '<p class="streamline-card-error" role="alert" hidden></p>'
			. '<input type="hidden" name="streamline_card_token" value="" />'
			. '</div>';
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
		$order = wc_get_order( $order_id );
		$token = self::posted_token();
		if ( ! $order instanceof WC_Order || $token === '' ) {
			wc_add_notice( 'Enter your card details.', 'error' );
			return array( 'result' => 'failure' );
		}

		$outcome = Streamline_Card_Charge::charge( $order, $token );

		if ( $outcome['state'] === 'paid' ) {
			$order->update_meta_data( Streamline_Order_Push::META_TICKET, $outcome['ticket'] );
			$order->update_meta_data( Streamline_Order_Push::META_BRAND, $outcome['card_brand'] );
			$order->update_meta_data( Streamline_Order_Push::META_LAST4, $outcome['last4'] );
			$order->delete_meta_data( Streamline_Card_Charge::META_TICKET );
			$order->delete_meta_data( Streamline_Card_Charge::META_FINGERPRINT );
			$order->save_meta_data();
			$card = trim( $outcome['card_brand'] . ( $outcome['last4'] !== '' ? ' ending ' . $outcome['last4'] : '' ) );
			$order->add_order_note( 'Streamline: paid by card' . ( $card !== '' ? ' (' . $card . ')' : '' ) . ', in the register as ticket ' . $outcome['ticket'] . '. Refunds are done at a register or in the Streamline back office.' );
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
		wp_add_inline_script(
			'streamline-card',
			'window.streamlineCard = ' . wp_json_encode(
				array(
					'gateway'   => self::ID,
					'tokenKey'  => $state['form']['token_key'],
					'scriptUrl' => $state['form']['token_script_url'],
				)
			) . ';',
			'before'
		);
		wp_register_style( 'streamline-card', false, array(), $version );
		wp_enqueue_style( 'streamline-card' );
		wp_add_inline_style( 'streamline-card', '.streamline-card-frame{min-height:9.5rem}.streamline-card-error{color:#b32d2e;margin:.5em 0 0}' );
	}

	/** The token Datacap's frame gave the browser; WooCommerce has checked the form's nonce before any payment method runs. */
	private static function posted_token(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$token = isset( $_POST['streamline_card_token'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['streamline_card_token'] ) ) : '';
		return strlen( $token ) <= 512 ? $token : '';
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
