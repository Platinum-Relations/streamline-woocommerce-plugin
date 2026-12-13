<?php
/**
 * Payment and security checks: what this plugin can see about how the website takes
 * payments, what it means, and who is responsible for it.
 *
 * They report findings, never a PCI compliance verdict: the plugin cannot know whether the
 * merchant has done the work their PCI level requires. Where a payment method shows card
 * fields on the merchant's own page, they say so and recommend Card (Streamline), because
 * with it Streamline's Pay API and Datacap carry the card-data side of PCI compliance.
 *
 * Shown in Tools -> Site Health, on the plugin's Overview, and (only for something to
 * fix now) as one dismissible notice on WooCommerce screens. Also reported to Streamline
 * (PUT /website-report), which shows them with this website's key in the back office:
 * soon after they change, and once a day.
 */

if ( ! defined( 'ABSPATH' ) && PHP_SAPI !== 'cli' ) {
	exit;
}

final class Streamline_Payment_Checks {

	const DISMISSED      = 'streamline_dismissed_checks';
	const DISMISS_ACTION = 'streamline_dismiss_check';

	/** The last report sent to Streamline: {sig, at, status}. */
	const REPORTED = 'streamline_website_report';

	/** The daily cron event that keeps Streamline's copy fresh. */
	const REPORT_EVENT = 'streamline_website_report';

	/** A one-off event shortly after a payment method's settings change. */
	const REPORT_SOON = 'streamline_website_report_soon';

	/** A report unchanged for this long is sent again, so Streamline can tell it is current. */
	const REPORT_EVERY = 86400;

	/**
	 * How the payment methods this plugin knows take a card. `page`: card fields on the
	 * merchant's own page; `frame`: in the provider's secure form or page; `none`: no card
	 * online. Anything else is "check with your provider".
	 */
	const KNOWN = array(
		'anet'                     => array( 'page', 'Authorize.Net', 'Accept.js card fields on your checkout page' ),
		'anet_echeck'              => array( 'none', 'Authorize.Net', 'bank account (eCheck), no card' ),
		'streamline_card'          => array( 'frame', 'Streamline', 'Datacap\'s secure frame, charged through Streamline' ),
		'stripe'                   => array( 'frame', 'Stripe', 'Stripe\'s secure form' ),
		'woocommerce_payments'     => array( 'frame', 'WooPayments', 'WooPayments\' secure form' ),
		'ppcp-gateway'             => array( 'frame', 'PayPal', 'PayPal\'s own window' ),
		'ppcp-credit-card-gateway' => array( 'frame', 'PayPal', 'PayPal\'s secure card fields' ),
		'square_credit_card'       => array( 'frame', 'Square', 'Square\'s secure form' ),
		'cod'                      => array( 'none', '', 'paid at pickup or delivery, no card online' ),
		'bacs'                     => array( 'none', '', 'bank transfer, no card online' ),
		'cheque'                   => array( 'none', '', 'check, no card online' ),
	);

	/** Setting names payment methods use for their debug log, and for a test or sandbox mode. */
	const DEBUG_KEYS = array( 'logging', 'debug', 'debug_mode', 'debug_log', 'enable_logging', 'log' );
	const TEST_KEYS  = array( 'testmode', 'test_mode', 'sandbox', 'sandbox_mode', 'is_sandbox' );
	const MODE_KEYS  = array( 'environment', 'mode' );

	/**
	 * How one payment method takes a card.
	 *
	 * @return array{kind:string, provider:string, how:string}
	 */
	public static function entry( string $gateway_id ): array {
		$known = self::KNOWN[ $gateway_id ] ?? null;
		if ( $known === null ) {
			foreach ( array( 'stripe_' => 'stripe', 'woocommerce_payments_' => 'woocommerce_payments' ) as $prefix => $family ) {
				if ( strpos( $gateway_id, $prefix ) === 0 ) {
					$known = self::KNOWN[ $family ];
				}
			}
		}
		if ( $known === null ) {
			return array( 'kind' => 'unknown', 'provider' => '', 'how' => 'check with your provider how it takes card details' );
		}
		return array( 'kind' => $known[0], 'provider' => $known[1], 'how' => $known[2] );
	}

	/** @param array<string, mixed> $settings the payment method's own settings */
	public static function debug_on( array $settings ): bool {
		foreach ( self::DEBUG_KEYS as $key ) {
			if ( isset( $settings[ $key ] ) && self::truthy( $settings[ $key ] ) ) {
				return true;
			}
		}
		return false;
	}

	/** Taking real payments: no test or sandbox mode is set. @param array<string, mixed> $settings */
	public static function live( array $settings ): bool {
		foreach ( self::TEST_KEYS as $key ) {
			if ( isset( $settings[ $key ] ) && ( self::truthy( $settings[ $key ] ) || strtolower( (string) $settings[ $key ] ) === 'test' ) ) {
				return false;
			}
		}
		foreach ( self::MODE_KEYS as $key ) {
			if ( isset( $settings[ $key ] ) && in_array( strtolower( (string) $settings[ $key ] ), array( 'test', 'sandbox', 'staging', 'development' ), true ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * The findings, the one to fix now first.
	 *
	 * @param array<int, array{id:string, title:string, settings:array}> $gateways the payment methods switched on
	 * @param array{plugins:int, themes:int, core:bool} $updates
	 * @return array<int, array{id:string, status:string, label:string, paragraphs:array<int, string>, gateways:array<int, string>, action:array{label:string, path:string}|null}>
	 */
	public static function findings( array $gateways, array $updates ): array {
		$on_page = array();
		$named   = array();
		$debug   = array();
		$card_on = false;
		foreach ( $gateways as $gateway ) {
			$entry = self::entry( $gateway['id'] );
			$name  = self::name( $gateway, $entry );
			if ( $entry['kind'] === 'page' ) {
				$on_page[ $gateway['id'] ] = $name . ' (' . $entry['how'] . ')';
			}
			$named[] = $name . ': ' . $entry['how'] . '.';
			if ( $gateway['id'] === Streamline_Order_Payload::CARD_GATEWAY ) {
				$card_on = true;
			}
			if ( self::debug_on( (array) $gateway['settings'] ) && self::live( (array) $gateway['settings'] ) ) {
				$debug[ $gateway['id'] ] = $name;
			}
		}

		$out = array();
		if ( $debug ) {
			$names = self::join( array_values( $debug ) );
			$out[] = array(
				'id'         => 'payment_debug',
				'status'     => 'critical',
				'label'      => 'Payment debug logging is on in a live store',
				'paragraphs' => array(
					$names . ': debug logging (Debug Mode) is on while the store takes real payments. The log keeps payment requests and answers on this server. Turn it off unless you are investigating a problem.',
				),
				'gateways'   => array_keys( $debug ),
				'action'     => array( 'label' => 'Open ' . reset( $debug ) . ' settings', 'path' => 'admin.php?page=wc-settings&tab=checkout&section=' . rawurlencode( (string) key( $debug ) ) ),
			);
		}

		if ( $on_page ) {
			$names      = self::join( array_values( $on_page ) );
			$paragraphs = array(
				$names . ' ' . ( count( $on_page ) === 1 ? 'shows its' : 'show their' ) . ' card fields on your website\'s page. This puts your website in PCI scope under SAQ A-EP: keep WordPress and every plugin up to date, run quarterly external scans, and keep track of the scripts on your checkout page. PCI compliance is the merchant\'s responsibility.',
			);
			$paragraphs[] = $card_on
				? 'Card (Streamline) is on: cards paid with it are typed into Datacap\'s secure frame, and Streamline and Datacap carry the card-data side of PCI compliance for them. While another payment method shows card fields on this page, your website stays in SAQ A-EP scope.'
				: 'Recommended: Card (Streamline). Card numbers are typed into Datacap\'s secure frame and charged through Streamline\'s Pay API, so Streamline and Datacap carry the card-data side of PCI compliance. Your website never sees a card number. Once no payment method shows card fields on your page, your website generally qualifies for the short SAQ A questionnaire.';
			$out[]        = array(
				'id'         => 'card_on_page',
				'status'     => 'recommended',
				'label'      => 'Card details are typed on your own checkout page',
				'paragraphs' => $paragraphs,
				'gateways'   => array_keys( $on_page ),
				'action'     => $card_on
					? array( 'label' => 'Open payment methods', 'path' => 'admin.php?page=wc-settings&tab=checkout' )
					: array( 'label' => 'Card (Streamline) settings', 'path' => 'admin.php?page=wc-settings&tab=checkout&section=' . Streamline_Order_Payload::CARD_GATEWAY ),
			);

			$waiting = self::updates_waiting( $updates );
			if ( $waiting !== '' ) {
				$out[] = array(
					'id'         => 'updates_waiting',
					'status'     => 'recommended',
					'label'      => $waiting,
					'paragraphs' => array( 'While your checkout page is in PCI scope, out-of-date plugins are a risk to card data.' ),
					'gateways'   => array(),
					'action'     => array( 'label' => 'Open Updates', 'path' => 'update-core.php' ),
				);
			}
		} else {
			$out[] = array(
				'id'         => 'card_on_page',
				'status'     => 'good',
				'label'      => $gateways ? 'No payment method shows card fields on your own checkout page' : 'No payment method is switched on',
				'paragraphs' => $named,
				'gateways'   => array(),
				'action'     => null,
			);
		}

		if ( ! $debug ) {
			$out[] = array(
				'id'         => 'payment_debug',
				'status'     => 'good',
				'label'      => 'Payment debug logging is off',
				'paragraphs' => array( 'No payment method that takes real payments is writing a debug log.' ),
				'gateways'   => array(),
				'action'     => null,
			);
		}
		return $out;
	}

	/** "8 plugins and WordPress have updates waiting", or '' when nothing is waiting. @param array{plugins:int, themes:int, core:bool} $updates */
	public static function updates_waiting( array $updates ): string {
		$parts = array();
		if ( $updates['plugins'] > 0 ) {
			$parts[] = $updates['plugins'] . ' ' . ( $updates['plugins'] === 1 ? 'plugin' : 'plugins' );
		}
		if ( $updates['themes'] > 0 ) {
			$parts[] = $updates['themes'] . ' ' . ( $updates['themes'] === 1 ? 'theme' : 'themes' );
		}
		if ( $updates['core'] ) {
			$parts[] = 'WordPress';
		}
		if ( ! $parts ) {
			return '';
		}
		$one = count( $parts ) === 1 && ( $updates['core'] || $updates['plugins'] + $updates['themes'] === 1 );
		return self::join( $parts ) . ( $one ? ' has an update waiting' : ' have updates waiting' );
	}

	/** Identifies a finding as it stands, so a dismissed notice comes back when what it is about changes. */
	public static function signature( array $finding ): string {
		return $finding['id'] . ':' . substr( md5( implode( ',', $finding['gateways'] ) ), 0, 10 );
	}

	// ---------------------------------------------------------------- WordPress

	public static function register(): void {
		add_filter( 'site_status_tests', array( self::class, 'site_health' ) );
		add_action( 'admin_notices', array( self::class, 'notice' ) );
		add_action( 'admin_post_' . self::DISMISS_ACTION, array( self::class, 'dismiss' ) );
		add_action( self::REPORT_EVENT, array( self::class, 'report' ) );
		add_action( self::REPORT_SOON, array( self::class, 'report' ) );
		add_action( 'updated_option', array( self::class, 'settings_changed' ) );
		add_action( 'added_option', array( self::class, 'settings_changed' ) );
		add_action( 'admin_init', array( self::class, 'schedule' ) );
	}

	/**
	 * A payment method's settings changed (its form saved, or switched on or off in the
	 * Payments list): report a minute later. Not in this request, because WooCommerce's
	 * payment method objects here may still hold the settings from before the save.
	 *
	 * @param mixed $option
	 */
	public static function settings_changed( $option ): void {
		if ( is_string( $option ) && self::is_payment_settings( $option ) && ! wp_next_scheduled( self::REPORT_SOON ) ) {
			wp_schedule_single_event( time() + 60, self::REPORT_SOON );
		}
	}

	/** WooCommerce keeps each payment method's settings in `woocommerce_{id}_settings`. */
	public static function is_payment_settings( string $option ): bool {
		return (bool) preg_match( '/^woocommerce_[a-z0-9_\-]+_settings$/i', $option );
	}

	public static function schedule(): void {
		if ( ! wp_next_scheduled( self::REPORT_EVENT ) ) {
			wp_schedule_event( time() + 3600, 'daily', self::REPORT_EVENT );
		}
	}

	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::REPORT_EVENT );
		wp_clear_scheduled_hook( self::REPORT_SOON );
	}

	/**
	 * What Streamline keeps with this website's key: each payment method switched on and
	 * how it takes card details, and every check with its paragraphs as one detail. Only
	 * names, titles and findings: never a setting's value.
	 *
	 * @param array<int, array{id:string, title:string, settings:array}> $gateways
	 * @param array<int, array{id:string, status:string, label:string, paragraphs:array<int, string>}> $findings
	 */
	public static function report_body( array $gateways, array $findings, string $platform_version, string $plugin_version, string $website_url ): array {
		$methods = array();
		foreach ( array_slice( $gateways, 0, 30 ) as $gateway ) {
			$methods[] = array(
				'id'           => self::clip( (string) $gateway['id'], 80 ),
				'title'        => self::clip( (string) $gateway['title'], 120 ),
				'card_details' => self::entry( (string) $gateway['id'] )['kind'],
			);
		}
		$checks = array();
		foreach ( array_slice( $findings, 0, 20 ) as $finding ) {
			$checks[] = array(
				'id'     => self::clip( (string) $finding['id'], 60 ),
				'status' => (string) $finding['status'],
				'label'  => self::clip( (string) $finding['label'], 200 ),
				'detail' => self::clip( implode( ' ', (array) $finding['paragraphs'] ), 2000 ),
			);
		}
		return array(
			'platform'         => 'woocommerce',
			'platform_version' => self::clip( $platform_version, 40 ),
			'plugin_version'   => self::clip( $plugin_version, 40 ),
			'website_url'      => self::clip( $website_url, 255 ),
			'payment_methods'  => $methods,
			'checks'           => $checks,
		);
	}

	/**
	 * Whether to send: the report changed since the last one Streamline took, or that one is
	 * a day old.
	 *
	 * @param mixed $last the stored {sig, at}
	 */
	public static function report_due( array $body, $last, int $now ): bool {
		if ( ! is_array( $last ) || ( $last['sig'] ?? '' ) !== self::report_signature( $body ) ) {
			return true;
		}
		// A little early, so the daily event never just misses it.
		return $now - (int) ( $last['at'] ?? 0 ) >= self::REPORT_EVERY - 600;
	}

	public static function report_signature( array $body ): string {
		return md5( (string) json_encode( $body ) );
	}

	/**
	 * Send the report when it is due. Runs from the daily event, a minute after a payment
	 * method's settings change (turning a debug log off shows in Streamline soon after),
	 * and when the plugin's Overview asks Streamline for its status.
	 */
	public static function report(): void {
		if ( Streamline_Order_Push::secret() === '' ) {
			return;
		}
		$body = self::report_body(
			self::enabled_gateways(),
			self::current(),
			defined( 'WC_VERSION' ) ? (string) WC_VERSION : '',
			class_exists( 'Streamline_Admin' ) ? Streamline_Admin::version() : '',
			home_url( '/' )
		);
		if ( ! self::report_due( $body, get_option( self::REPORTED ), time() ) ) {
			return;
		}
		$response = Streamline_Order_Push::call( 'PUT', '/website-report', $body );
		// 404: a Streamline without website reports yet. Remembered like a success, so it is
		// asked again only when the report changes or tomorrow.
		if ( in_array( (int) $response['status'], array( 200, 404 ), true ) ) {
			update_option(
				self::REPORTED,
				array( 'sig' => self::report_signature( $body ), 'at' => time(), 'status' => (int) $response['status'] ),
				false
			);
		}
	}

	private static function clip( string $text, int $length ): string {
		$text = trim( $text );
		return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, $length ) : substr( $text, 0, $length );
	}

	/** @return array<int, array{id:string, status:string, label:string, paragraphs:array<int, string>, gateways:array<int, string>, action:array|null}> */
	public static function current(): array {
		return self::findings( self::enabled_gateways(), self::update_counts() );
	}

	/** @return array<int, array{id:string, title:string, settings:array}> */
	public static function enabled_gateways(): array {
		if ( ! function_exists( 'WC' ) || ! WC()->payment_gateways() ) {
			return array();
		}
		$out = array();
		foreach ( WC()->payment_gateways()->payment_gateways() as $gateway ) {
			if ( ! $gateway instanceof WC_Payment_Gateway || $gateway->enabled !== 'yes' ) {
				continue;
			}
			$out[] = array(
				'id'       => (string) $gateway->id,
				'title'    => wp_strip_all_tags( (string) ( $gateway->get_method_title() !== '' ? $gateway->get_method_title() : $gateway->get_title() ) ),
				'settings' => is_array( $gateway->settings ) ? $gateway->settings : array(),
			);
		}
		return $out;
	}

	/** What WordPress last found waiting, from its own update checks. @return array{plugins:int, themes:int, core:bool} */
	public static function update_counts(): array {
		$plugins = get_site_transient( 'update_plugins' );
		$themes  = get_site_transient( 'update_themes' );
		$core    = get_site_transient( 'update_core' );
		$newer   = false;
		foreach ( ( is_object( $core ) && isset( $core->updates ) ? (array) $core->updates : array() ) as $offer ) {
			if ( is_object( $offer ) && ( $offer->response ?? '' ) === 'upgrade' ) {
				$newer = true;
			}
		}
		return array(
			'plugins' => is_object( $plugins ) && ! empty( $plugins->response ) ? count( (array) $plugins->response ) : 0,
			'themes'  => is_object( $themes ) && ! empty( $themes->response ) ? count( (array) $themes->response ) : 0,
			'core'    => $newer,
		);
	}

	/**
	 * Tools -> Site Health. Updates appear here only while card fields are on the page:
	 * WordPress reports updates itself, and the point made here is what they mean for card data.
	 *
	 * @param array<string, mixed> $tests
	 * @return array<string, mixed>
	 */
	public static function site_health( $tests ): array {
		$tests = is_array( $tests ) ? $tests : array();
		foreach ( self::current() as $finding ) {
			$tests['direct'][ 'streamline_' . $finding['id'] ] = array(
				'label' => $finding['label'],
				'test'  => static function () use ( $finding ): array {
					return self::health_result( $finding );
				},
			);
		}
		return $tests;
	}

	/** @param array{id:string, status:string, label:string, paragraphs:array<int, string>, action:array|null} $finding */
	public static function health_result( array $finding ): array {
		$description = '';
		foreach ( $finding['paragraphs'] as $paragraph ) {
			$description .= '<p>' . esc_html( $paragraph ) . '</p>';
		}
		$actions = $finding['action'] ? '<p><a href="' . esc_url( admin_url( $finding['action']['path'] ) ) . '">' . esc_html( $finding['action']['label'] ) . '</a></p>' : '';
		return array(
			'label'       => $finding['label'],
			'status'      => $finding['status'],
			'badge'       => array( 'label' => 'Payments (Streamline)', 'color' => $finding['status'] === 'critical' ? 'red' : 'blue' ),
			'description' => $description,
			'actions'     => $actions,
			'test'        => 'streamline_' . $finding['id'],
		);
	}

	/** One notice on WooCommerce screens, and only for something to fix now. */
	public static function notice(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) || ! function_exists( 'get_current_screen' ) || ! function_exists( 'wc_get_screen_ids' ) ) {
			return;
		}
		$screen = get_current_screen();
		$ids    = array_merge( wc_get_screen_ids(), array( 'woocommerce_page_' . Streamline_Admin::PAGE ) );
		if ( ! $screen || ! in_array( $screen->id, $ids, true ) ) {
			return;
		}
		$dismissed = (array) get_user_meta( get_current_user_id(), self::DISMISSED, true );
		foreach ( self::current() as $finding ) {
			if ( $finding['status'] !== 'critical' || in_array( self::signature( $finding ), $dismissed, true ) ) {
				continue;
			}
			$dismiss = wp_nonce_url( admin_url( 'admin-post.php?action=' . self::DISMISS_ACTION . '&check=' . rawurlencode( self::signature( $finding ) ) ), self::DISMISS_ACTION );
			echo '<div class="notice notice-error"><p><strong>' . esc_html( $finding['label'] ) . '.</strong> ' . esc_html( implode( ' ', $finding['paragraphs'] ) ) . '</p><p>';
			if ( $finding['action'] ) {
				echo '<a class="button button-primary" href="' . esc_url( admin_url( $finding['action']['path'] ) ) . '">' . esc_html( $finding['action']['label'] ) . '</a> ';
			}
			echo '<a class="button" href="' . esc_url( $dismiss ) . '">Dismiss</a></p></div>';
			return;
		}
	}

	public static function dismiss(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( 'Not allowed.', 403 );
		}
		check_admin_referer( self::DISMISS_ACTION );
		$check     = isset( $_GET['check'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['check'] ) ) : '';
		$dismissed = array_values( array_filter( (array) get_user_meta( get_current_user_id(), self::DISMISSED, true ), 'is_string' ) );
		if ( $check !== '' && ! in_array( $check, $dismissed, true ) ) {
			$dismissed[] = $check;
			update_user_meta( get_current_user_id(), self::DISMISSED, array_slice( $dismissed, -20 ) );
		}
		wp_safe_redirect( wp_get_referer() ?: admin_url( 'admin.php?page=wc-settings&tab=checkout' ) );
		exit;
	}

	/** @param array{id:string, title:string} $gateway @param array{provider:string} $entry */
	private static function name( array $gateway, array $entry ): string {
		$title = trim( (string) $gateway['title'] );
		if ( $entry['provider'] !== '' && stripos( $title, $entry['provider'] ) === false ) {
			return $entry['provider'] . ( $title !== '' ? ' (' . $title . ')' : '' );
		}
		return $title !== '' ? $title : $gateway['id'];
	}

	/** @param array<int, string> $parts */
	private static function join( array $parts ): string {
		if ( count( $parts ) < 2 ) {
			return (string) reset( $parts );
		}
		$last = array_pop( $parts );
		return implode( ', ', $parts ) . ' and ' . $last;
	}

	/** @param mixed $value */
	private static function truthy( $value ): bool {
		if ( is_bool( $value ) ) {
			return $value;
		}
		return in_array( strtolower( trim( (string) $value ) ), array( 'yes', 'on', '1', 'true', 'log', 'both', 'checkout' ), true );
	}
}
