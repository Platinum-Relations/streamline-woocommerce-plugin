<?php
/**
 * Plugin Name: Streamline POS for WooCommerce
 * Plugin URI: https://github.com/Platinum-Relations/streamline-woocommerce-plugin
 * Description: Sends each paid WooCommerce order to the store's Streamline POS registers as a paid pickup order, with every option the customer picked. It appears in the registers' Online Orders list.
 * Version: 0.4.2
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 * Author: Streamline POS
 * Update URI: https://github.com/Platinum-Relations/streamline-woocommerce-plugin
 *
 * Updates: new versions come from this plugin's GitHub releases and appear on the Plugins
 * screen like any other update; "Enable auto-updates" there installs them unattended.
 *
 * Settings: WooCommerce -> Streamline (the API address and the store's secret key, with a
 * button that prices one product without saving anything). A wp-config.php constant wins
 * over the screen, for a host that prefers secrets in files:
 *
 *   define( 'STREAMLINE_API_BASE', 'https://stlpos.com/api/commerce/v1' );
 *   define( 'STREAMLINE_SECRET_KEY', 'sk_...' );
 *   // Optional fallback for a product with no matching Streamline item:
 *   define( 'STREAMLINE_DOLLAR_VARIANT_ID', 0 ); // Streamline item "Website order", $1.00
 *   define( 'STREAMLINE_CENT_VARIANT_ID', 0 );   // Streamline item "Website order ¢", $0.01
 *
 * Matching items: a website product (or variation) the store has mapped on the settings
 * screen arrives as the register's own item (the same item staff ring at the counter), so
 * sales by item and category count website and counter sales together. Any website item
 * not mapped arrives as its copy in the store's "Website" category, whose SKU is
 * WEB-<WooCommerce id>, with the website's price and the store's taxes included in it, so
 * an order is never refused for a missing mapping. The settings screen checks every mapped
 * item's Streamline price against the website price. A pushed line carries no options or note, so the customer's choices travel in
 * the order's special instructions, which the register shows on the check.
 *
 * If a product has no Streamline item yet and the fallback items are configured, the
 * whole order goes in as N x $1.00 + M x $0.01 instead, with every item in the notes.
 *
 * When it runs: the Authorize.net gateway calls $order->payment_complete() on approval,
 * and its fraud-review poller calls update_status('processing') when a held charge is
 * released. Both fire woocommerce_order_payment_status_changed. The push waits for the
 * end of the request, because the gateway reports the card brand and last 4 only after
 * payment_complete() has returned, and the shopper's browser is answered first so a slow
 * network never holds up their confirmation page. Staff can also send an order by hand
 * from the order screen (Order actions -> Send to the Streamline register).
 */

if ( ! defined( 'ABSPATH' ) && PHP_SAPI !== 'cli' ) {
	exit;
}

/**
 * Builds the Streamline requests from a plain description of an order. Kept free of
 * WordPress calls so the dev replay script can run the same code against exported orders.
 */
final class Streamline_Order_Payload {

	const INSTRUCTIONS_LIMIT = 1000;
	const NOTICE_TITLE_LIMIT = 120;
	const NOTICE_TEXT_LIMIT  = 500;
	const MAX_DOLLARS        = 999;
	const PAYMENT_LABEL_LIMIT = 60;

	/**
	 * The payment's name in Streamline, which receipts and reports show: "Website, " and the
	 * gateway. Authorize.net's gateways call themselves "Credit Card" at checkout, so they
	 * are named outright.
	 */
	public static function payment_label( string $gateway_id, string $gateway_title ): string {
		$gateway = self::gateway_name( $gateway_id, $gateway_title );
		return self::cut( $gateway === '' ? 'Website' : 'Website, ' . $gateway, self::PAYMENT_LABEL_LIMIT );
	}

	/** The gateway's name for people: "Authorize.Net" for any Authorize.net gateway, else its checkout title. */
	public static function gateway_name( string $gateway_id, string $gateway_title ): string {
		if ( preg_match( '/^(anet|authnet|authorize)/i', $gateway_id ) ) {
			return 'Authorize.Net';
		}
		return trim( $gateway_title );
	}

	/** The Streamline SKU for a website product or variation. */
	public static function sku_for( int $product_id, int $variation_id ): string {
		return 'WEB-' . ( $variation_id > 0 ? $variation_id : $product_id );
	}

	/**
	 * One Streamline line per website line: the register's own item when the store mapped
	 * the website item to it, otherwise the website copy named by SKU.
	 *
	 * @param array<int, array{quantity:int, sku:string, product_id?:int, variation_id?:int}> $lines
	 * @param array<int, int> $map website product or variation id => Streamline variant id
	 * @return array<int, array{quantity:int, sku?:string, variant_id?:int}>
	 */
	public static function items_for_lines( array $lines, array $map = array() ): array {
		$items = array();
		foreach ( $lines as $line ) {
			$quantity   = max( 1, (int) $line['quantity'] );
			$website_id = (int) ( ( $line['variation_id'] ?? 0 ) > 0 ? $line['variation_id'] : ( $line['product_id'] ?? 0 ) );
			$items[]    = isset( $map[ $website_id ] )
				? array( 'variant_id' => (int) $map[ $website_id ], 'quantity' => $quantity )
				: array( 'sku' => $line['sku'], 'quantity' => $quantity );
		}
		return $items;
	}

	/**
	 * Keeps a mapped line only where Streamline prices it to the cent of what the website
	 * charged for it. A register item priced before tax can round a cent differently when
	 * bought two or three at a time; such a line goes in as its Website copy instead, whose
	 * price already includes tax and so multiplies exactly. Discounts are left out of the
	 * comparison (list_cents is the line before any coupon), so a coupon never costs a
	 * mapping.
	 *
	 * @param array<int, array{quantity:int, sku:string, list_cents?:int}> $lines
	 * @param array<int, array{quantity:int, sku?:string, variant_id?:int}> $items same order as $lines
	 * @param array<int, int|null> $quoted Streamline's total for each mapped line alone, by line index
	 * @return array<int, array{quantity:int, sku?:string, variant_id?:int}>
	 */
	public static function exact_items( array $lines, array $items, array $quoted ): array {
		foreach ( $items as $index => $item ) {
			if ( ! isset( $item['variant_id'] ) || ! isset( $lines[ $index ]['list_cents'] ) ) {
				continue;
			}
			$streamline = $quoted[ $index ] ?? null;
			if ( $streamline === null || (int) $streamline !== (int) $lines[ $index ]['list_cents'] ) {
				$items[ $index ] = array( 'sku' => $lines[ $index ]['sku'], 'quantity' => $item['quantity'] );
			}
		}
		return $items;
	}

	/**
	 * Reads the mapping typed on the settings screen: one "website id = Streamline item id"
	 * per line, anything after # is a comment.
	 *
	 * @return array{map: array<int, int>, bad: array<int, string>}
	 */
	public static function parse_map( string $text ): array {
		$map = array();
		$bad = array();
		foreach ( preg_split( '/\r\n|\r|\n/', $text ) as $raw ) {
			$line = trim( (string) preg_replace( '/#.*$/', '', $raw ) );
			if ( $line === '' ) {
				continue;
			}
			if ( preg_match( '/^(\d+)\s*=\s*(\d+)$/', $line, $m ) ) {
				$map[ (int) $m[1] ] = (int) $m[2];
			} else {
				$bad[] = trim( $raw );
			}
		}
		return array( 'map' => $map, 'bad' => $bad );
	}

	/**
	 * Lines that add up to exactly $cents using the $1.00 and $0.01 items.
	 *
	 * @return array<int, array{variant_id:int, quantity:int}>
	 */
	public static function items_for_amount( int $cents, int $dollar_variant_id, int $cent_variant_id ): array {
		if ( $cents < 1 ) {
			throw new InvalidArgumentException( 'An order must come to at least one cent.' );
		}
		$dollars = intdiv( $cents, 100 );
		$pennies = $cents % 100;
		if ( $dollars > self::MAX_DOLLARS ) {
			throw new InvalidArgumentException( 'Orders over $999.99 must be rung in at the register.' );
		}
		$items = array();
		if ( $dollars > 0 ) {
			$items[] = array( 'variant_id' => $dollar_variant_id, 'quantity' => $dollars );
		}
		if ( $pennies > 0 ) {
			$items[] = array( 'variant_id' => $cent_variant_id, 'quantity' => $pennies );
		}
		return $items;
	}

	/**
	 * What the kitchen and the register read: the website order number and every item
	 * with the customer's choices.
	 *
	 * @param array{number:string, transaction_id:string, lines:array<int, array{quantity:int, name:string, options:array<string,string>}>, customer_note:string} $order
	 */
	public static function instructions( array $order, ?int $streamline_total_cents = null ): string {
		$text = 'WEBSITE ORDER #' . $order['number'] . ' - paid online';
		if ( $order['transaction_id'] !== '' ) {
			$text .= ' (' . trim( ( $order['gateway'] ?? '' ) . ' ' . $order['transaction_id'] ) . ')';
		}
		foreach ( $order['lines'] as $line ) {
			$text .= "\n" . $line['quantity'] . 'x ' . $line['name'];
			foreach ( $line['options'] as $label => $value ) {
				$text .= "\n   " . $label . ': ' . $value;
			}
		}
		if ( $order['customer_note'] !== '' ) {
			$text .= "\nNote: " . $order['customer_note'];
		}
		if ( $streamline_total_cents !== null && $streamline_total_cents !== $order['total_cents'] ) {
			$text .= "\nWebsite charged $" . number_format( $order['total_cents'] / 100, 2 ) . ', Streamline total $' . number_format( $streamline_total_cents / 100, 2 ) . '.';
		}
		return self::cut( $text, self::INSTRUCTIONS_LIMIT, "\n... more on website order #" . $order['number'] );
	}

	/**
	 * The body of POST /orders. $total_cents is the total Streamline quoted for the
	 * generic items, so the push always agrees with Streamline's own pricing and tax.
	 *
	 * @param array{number:string, total_cents:int, customer_name:string, customer_email:string, customer_phone:string, transaction_id:string, auth_code:string, card_brand:string, last4:string, lines:array, customer_note:string} $order
	 * @param array<int, array{variant_id:int, quantity:int}> $items
	 * @return array<string, mixed>
	 */
	public static function order_body( array $order, array $items, int $total_cents ): array {
		$payment = array(
			'type'          => 'external',
			'amount_cents'  => $total_cents,
			'label'         => self::payment_label( $order['gateway_id'] ?? '', $order['gateway_title'] ?? '' ),
			'authorization' => self::cut( $order['auth_code'] !== '' ? $order['auth_code'] : $order['transaction_id'], 64 ),
			'reference'     => self::cut( $order['transaction_id'], 100 ),
		);
		if ( $order['card_brand'] !== '' ) {
			$payment['card_brand'] = self::cut( $order['card_brand'], 20 );
		}
		if ( preg_match( '/^\d{4}$/', $order['last4'] ) ) {
			$payment['last4'] = $order['last4'];
		}

		return array(
			'items'                => $items,
			'customer_name'        => self::cut( $order['customer_name'] !== '' ? $order['customer_name'] : 'Website customer', 255 ),
			'customer_email'       => $order['customer_email'],
			'customer_phone'       => self::cut( $order['customer_phone'], 40 ),
			'order_type'           => 'pickup',
			'special_instructions' => self::instructions( $order, $total_cents ),
			'expected_total_cents' => $total_cents,
			'external_reference'   => self::cut( 'WEB-' . $order['number'], 100 ),
			'notify_customer'      => false,
			'payments'             => array( $payment ),
		);
	}

	/** One key per website order, identical on every retry, so Streamline never takes it twice. */
	public static function idempotency_key( string $site, string $order_id ): string {
		return 'woo-' . substr( preg_replace( '/[^a-z0-9.-]/', '', strtolower( $site ) ), 0, 60 ) . '-' . $order_id;
	}

	private static function cut( string $text, int $limit, string $tail = '...' ): string {
		if ( mb_strlen( $text ) <= $limit ) {
			return $text;
		}
		return mb_substr( $text, 0, $limit - mb_strlen( $tail ) ) . $tail;
	}
}

/**
 * The WordPress side: when to push, the HTTP calls, and what is written back on the order.
 */
final class Streamline_Order_Push {

	const META_TICKET   = '_streamline_ticket';
	const META_ATTEMPTS = '_streamline_push_attempts';
	const META_BRAND    = '_streamline_card_brand';
	const META_LAST4    = '_streamline_card_last4';
	const RETRY_HOOK    = 'streamline_order_push_retry';
	const MAX_ATTEMPTS  = 12;
	/** An order placed after hours waits for the store to open: every 30 minutes for up to 20 hours. */
	const CLOSED_RETRY_SECONDS = 1800;
	const MAX_CLOSED_ATTEMPTS  = 40;
	const OPTION               = 'streamline_order_push';
	const DEFAULT_API_BASE     = 'https://stlpos.com/api/commerce/v1';

	/** @var array<int, true> Orders to push when this request ends. */
	private static array $pending = array();

	public static function register(): void {
		add_action( 'wc_gateway_anet_process_response', array( self::class, 'remember_card' ), 10, 2 );
		add_action( 'woocommerce_order_payment_status_changed', array( self::class, 'queue' ), 10, 1 );
		add_action( self::RETRY_HOOK, array( self::class, 'push' ), 10, 1 );
		// Late, after WooCommerce has saved the session and written its own output.
		add_action( 'shutdown', array( self::class, 'flush' ), 1000 );
		add_filter( 'woocommerce_order_actions', array( self::class, 'order_action' ) );
		add_action( 'woocommerce_order_action_streamline_push', array( self::class, 'push_by_hand' ) );
	}

	/** The secret key: wp-config.php first, then the settings screen. */
	public static function secret(): string {
		if ( defined( 'STREAMLINE_SECRET_KEY' ) && STREAMLINE_SECRET_KEY !== '' ) {
			return (string) STREAMLINE_SECRET_KEY;
		}
		$saved = get_option( self::OPTION, array() );
		return is_array( $saved ) ? (string) ( $saved['secret'] ?? '' ) : '';
	}

	public static function api_base(): string {
		if ( defined( 'STREAMLINE_API_BASE' ) && STREAMLINE_API_BASE !== '' ) {
			return rtrim( (string) STREAMLINE_API_BASE, '/' );
		}
		$saved = get_option( self::OPTION, array() );
		$base  = is_array( $saved ) ? (string) ( $saved['api_base'] ?? '' ) : '';
		return rtrim( $base !== '' ? $base : self::DEFAULT_API_BASE, '/' );
	}

	/** @return array<int, int> website product or variation id => Streamline variant id */
	public static function item_map(): array {
		$saved = get_option( self::OPTION, array() );
		$map   = is_array( $saved ) && is_array( $saved['map'] ?? null ) ? $saved['map'] : array();
		return array_map( 'intval', $map );
	}

	/** First and last characters only, the way Streamline itself shows a key. */
	public static function masked( string $secret ): string {
		return strlen( $secret ) > 12 ? substr( $secret, 0, 7 ) . '...' . substr( $secret, -4 ) : ( $secret === '' ? '' : '...' );
	}

	/** @param array<string, string> $actions */
	public static function order_action( $actions ): array {
		$actions = is_array( $actions ) ? $actions : array();
		$actions['streamline_push'] = 'Send to the Streamline register';
		return $actions;
	}

	public static function push_by_hand( $order ): void {
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		if ( $order->get_meta( self::META_TICKET ) !== '' ) {
			$order->add_order_note( 'Streamline: already in the register as ticket ' . $order->get_meta( self::META_TICKET ) . '.' );
			return;
		}
		if ( ! $order->is_paid() ) {
			$order->add_order_note( 'Streamline: not sent, the order is not paid.' );
			return;
		}
		self::push( $order->get_id() );
	}

	/** Card brand and last 4 exist only in the gateway's response, so keep them on the order. */
	public static function remember_card( $response, $order ): void {
		if ( ! $order instanceof WC_Order || ! is_array( $response ) || empty( $response['success'] ) ) {
			return;
		}
		$brand = isset( $response['accountType'] ) ? sanitize_text_field( (string) $response['accountType'] ) : '';
		$last4 = isset( $response['accountNumber'] ) ? substr( preg_replace( '/\D/', '', (string) $response['accountNumber'] ), -4 ) : '';
		$order->update_meta_data( self::META_BRAND, $brand );
		$order->update_meta_data( self::META_LAST4, $last4 );
		$order->save_meta_data();
	}

	public static function queue( $order_id ): void {
		self::$pending[ (int) $order_id ] = true;
	}

	public static function flush(): void {
		if ( self::$pending === array() ) {
			return;
		}
		// Answer the shopper's browser now; the calls below run after the page is delivered.
		ignore_user_abort( true );
		if ( function_exists( 'litespeed_finish_request' ) ) {
			litespeed_finish_request();
		} elseif ( function_exists( 'fastcgi_finish_request' ) ) {
			fastcgi_finish_request();
		}
		foreach ( array_keys( self::$pending ) as $order_id ) {
			self::push( $order_id );
		}
		self::$pending = array();
	}

	public static function push( $order_id ): void {
		$order = wc_get_order( (int) $order_id );
		if ( ! $order instanceof WC_Order || ! $order->is_paid() || $order->get_meta( self::META_TICKET ) !== '' ) {
			return;
		}
		if ( self::secret() === '' ) {
			$order->add_order_note( 'Streamline: not sent, no secret key is set (WooCommerce -> Streamline).' );
			return;
		}

		$attempt = (int) $order->get_meta( self::META_ATTEMPTS ) + 1;
		$order->update_meta_data( self::META_ATTEMPTS, $attempt );
		$order->save_meta_data();

		$plain = self::describe( $order );
		$items = Streamline_Order_Payload::items_for_lines( $plain['lines'], self::item_map() );
		$items = Streamline_Order_Payload::exact_items( $plain['lines'], $items, self::quote_each_mapped( $items ) );
		$quote = self::call( 'POST', '/quote', array( 'order_type' => 'pickup', 'items' => $items ) );

		$unmatched = in_array( (string) ( $quote['body']['error'] ?? '' ), array( 'item_unavailable', 'item_not_found', 'sku_not_found', 'sku_ambiguous' ), true );
		if ( $unmatched && defined( 'STREAMLINE_DOLLAR_VARIANT_ID' ) && defined( 'STREAMLINE_CENT_VARIANT_ID' ) ) {
			try {
				$items = Streamline_Order_Payload::items_for_amount( $plain['total_cents'], (int) STREAMLINE_DOLLAR_VARIANT_ID, (int) STREAMLINE_CENT_VARIANT_ID );
			} catch ( InvalidArgumentException $e ) {
				self::give_up( $order, $plain, $e->getMessage() );
				return;
			}
			$quote = self::call( 'POST', '/quote', array( 'order_type' => 'pickup', 'items' => $items ) );
		}
		if ( $quote['status'] !== 200 ) {
			self::failed( $order, $plain, $quote, $attempt );
			return;
		}
		$total = (int) ( $quote['body']['data']['total_cents'] ?? 0 );

		$body   = Streamline_Order_Payload::order_body( $plain, $items, $total );
		$key    = Streamline_Order_Payload::idempotency_key( wp_parse_url( home_url(), PHP_URL_HOST ), (string) $order->get_id() );
		$result = self::call( 'POST', '/orders', $body, $key );
		if ( $result['status'] !== 201 && $result['status'] !== 200 ) {
			self::failed( $order, $plain, $result, $attempt );
			return;
		}

		$ticket = (string) ( $result['body']['data']['ticket_number'] ?? '' );
		$order->update_meta_data( self::META_TICKET, $ticket );
		$order->save_meta_data();
		$order->add_order_note( 'Streamline: in the register as ticket ' . $ticket . ' ($' . number_format( $total / 100, 2 ) . ').' );

	}

	/**
	 * Streamline's total for each mapped line on its own (the server rounds tax per line,
	 * so the lines of an order add up to the order). Null where the quote failed.
	 *
	 * @param array<int, array{quantity:int, sku?:string, variant_id?:int}> $items
	 * @return array<int, int|null>
	 */
	private static function quote_each_mapped( array $items ): array {
		$quoted = array();
		foreach ( $items as $index => $item ) {
			if ( ! isset( $item['variant_id'] ) ) {
				continue;
			}
			$result           = self::call( 'POST', '/quote', array( 'order_type' => 'pickup', 'items' => array( $item ) ) );
			$quoted[ $index ] = $result['status'] === 200 ? (int) ( $result['body']['data']['total_cents'] ?? 0 ) : null;
		}
		return $quoted;
	}

	/** @return array{number:string, total_cents:int, customer_name:string, customer_email:string, customer_phone:string, transaction_id:string, auth_code:string, card_brand:string, last4:string, lines:array, customer_note:string} */
	private static function describe( WC_Order $order ): array {
		$lines = array();
		foreach ( $order->get_items() as $item ) {
			$options = array();
			foreach ( $item->get_formatted_meta_data( '_', true ) as $meta ) {
				$options[ wp_strip_all_tags( $meta->display_key ) ] = trim( wp_strip_all_tags( html_entity_decode( $meta->display_value ) ) );
			}
			$lines[] = array(
				'quantity' => (int) $item->get_quantity(),
				'name'     => $item->get_name(),
				'sku'          => Streamline_Order_Payload::sku_for( (int) $item->get_product_id(), (int) $item->get_variation_id() ),
				'product_id'   => (int) $item->get_product_id(),
				'variation_id' => (int) $item->get_variation_id(),
				'list_cents'   => (int) round( ( (float) $item->get_subtotal() + (float) $item->get_subtotal_tax() ) * 100 ),
				'options'  => $options,
			);
		}
		return array(
			'number'         => (string) $order->get_order_number(),
			'total_cents'    => (int) round( (float) $order->get_total() * 100 ),
			'customer_name'  => trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ),
			'customer_email' => (string) $order->get_billing_email(),
			'customer_phone' => (string) $order->get_billing_phone(),
			'transaction_id' => (string) $order->get_transaction_id(),
			'gateway_id'     => (string) $order->get_payment_method(),
			'gateway_title'  => (string) $order->get_payment_method_title(),
			'gateway'        => Streamline_Order_Payload::gateway_name( (string) $order->get_payment_method(), (string) $order->get_payment_method_title() ),
			'auth_code'      => (string) $order->get_meta( '_anet_credit_card_auth_code' ),
			'card_brand'     => (string) $order->get_meta( self::META_BRAND ),
			'last4'          => (string) $order->get_meta( self::META_LAST4 ),
			'lines'          => $lines,
			'customer_note'  => (string) $order->get_customer_note(),
		);
	}

	/**
	 * Network trouble, a busy server or a request still in progress is retried soon. An
	 * order placed while the store is closed (the website takes orders around the clock,
	 * the store takes them only in its online hours) waits and goes in when it opens.
	 * Anything else is final.
	 */
	private static function failed( WC_Order $order, array $plain, array $result, int $attempt ): void {
		$code = (string) ( $result['body']['error'] ?? '' );
		if ( $code === 'store_closed' && $attempt < self::MAX_CLOSED_ATTEMPTS && function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action( time() + self::CLOSED_RETRY_SECONDS, self::RETRY_HOOK, array( $order->get_id() ), 'streamline' );
			if ( $attempt === 1 ) {
				$order->add_order_note( 'Streamline: the store is closed now; this order goes to the register when it opens.' );
			}
			return;
		}
		$retryable = $result['status'] === 0 || $result['status'] === 429 || $result['status'] >= 500 || $code === 'idempotency_in_progress';
		if ( $retryable && $attempt < self::MAX_ATTEMPTS && function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action( time() + min( 60 * $attempt, 600 ), self::RETRY_HOOK, array( $order->get_id() ), 'streamline' );
			$order->add_order_note( 'Streamline: try ' . $attempt . ' failed (' . $result['status'] . ' ' . $code . '), trying again shortly.' );
			return;
		}
		self::give_up( $order, $plain, trim( $result['status'] . ' ' . $code . ' ' . ( $result['body']['message'] ?? '' ) ) );
	}

	private static function give_up( WC_Order $order, array $plain, string $reason ): void {
		// No register alert: web orders never interrupt the register. The order note, the
		// settings screen's order list and WooCommerce's own new-order email cover it.
		$order->add_order_note( 'Streamline: NOT sent, ring this order in at the register. ' . $reason );
	}

	/** @return array{status:int, body:array} */
	public static function call( string $method, string $path, array $body, ?string $idempotency_key = null ): array {
		$headers = array(
			'Authorization' => 'Bearer ' . self::secret(),
			'Accept'        => 'application/json',
			'Content-Type'  => 'application/json',
		);
		if ( $idempotency_key !== null ) {
			$headers['Idempotency-Key'] = $idempotency_key;
		}
		$response = wp_remote_request( self::api_base() . $path, array(
			'method'  => $method,
			'headers' => $headers,
			'body'    => wp_json_encode( $body ),
			'timeout' => 15,
		) );
		if ( is_wp_error( $response ) ) {
			return array( 'status' => 0, 'body' => array( 'message' => $response->get_error_message() ) );
		}
		$decoded = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		return array( 'status' => (int) wp_remote_retrieve_response_code( $response ), 'body' => is_array( $decoded ) ? $decoded : array() );
	}
}

/**
 * WooCommerce -> Streamline: where the store's secret key is entered, and a check that
 * prices one product through Streamline without saving anything.
 */
final class Streamline_Order_Push_Admin {

	const PAGE   = 'streamline-woocommerce';
	const NOTICE = 'streamline_order_push_notice';

	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ), 60 );
		add_action( 'admin_post_streamline_order_push_save', array( self::class, 'save' ) );
		add_action( 'admin_post_streamline_order_push_test', array( self::class, 'test' ) );
		add_action( 'admin_post_streamline_order_push_check', array( self::class, 'check' ) );
	}

	public static function menu(): void {
		add_submenu_page( 'woocommerce', 'Streamline', 'Streamline', 'manage_woocommerce', self::PAGE, array( self::class, 'page' ) );
	}

	public static function page(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$secret     = Streamline_Order_Push::secret();
		$from_file  = defined( 'STREAMLINE_SECRET_KEY' ) && STREAMLINE_SECRET_KEY !== '';
		$base       = Streamline_Order_Push::api_base();
		$base_fixed = defined( 'STREAMLINE_API_BASE' ) && STREAMLINE_API_BASE !== '';
		$notice     = get_transient( self::NOTICE . '_' . get_current_user_id() );
		delete_transient( self::NOTICE . '_' . get_current_user_id() );
		echo '<div class="wrap"><h1>Streamline</h1>';
		echo '<p>Each paid order is sent to the Streamline register as a paid pickup order, with the website order number and every option in its notes.</p>';
		if ( is_array( $notice ) ) {
			printf( '<div class="notice notice-%s"><p>%s</p></div>', esc_attr( $notice['type'] ), esc_html( $notice['text'] ) );
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'streamline_order_push_save' );
		echo '<input type="hidden" name="action" value="streamline_order_push_save">';
		echo '<table class="form-table" role="presentation">';
		echo '<tr><th scope="row"><label for="sl-base">API address</label></th><td>';
		printf( '<input id="sl-base" name="api_base" type="url" class="regular-text code" value="%s" %s>', esc_attr( $base ), $base_fixed ? 'disabled' : '' );
		echo $base_fixed ? '<p class="description">Set in wp-config.php.</p>' : '<p class="description">Shown above the key in Streamline: Online Center &rarr; Website &amp; API &rarr; Server API.</p>';
		echo '</td></tr>';
		echo '<tr><th scope="row"><label for="sl-secret">Secret key</label></th><td>';
		if ( $from_file ) {
			printf( '<code>%s</code><p class="description">Set in wp-config.php.</p>', esc_html( Streamline_Order_Push::masked( $secret ) ) );
		} else {
			printf( '<input id="sl-secret" name="secret" type="password" class="regular-text code" autocomplete="off" placeholder="%s" value="">', esc_attr( $secret !== '' ? Streamline_Order_Push::masked( $secret ) . ' (saved; leave empty to keep)' : 'sk_...' ) );
			echo '<p class="description">Paste the key once. It is never shown again here, only its first and last characters.</p>';
		}
		echo '</td></tr>';
		$saved_opt = get_option( Streamline_Order_Push::OPTION, array() );
		$map_text  = is_array( $saved_opt ) ? (string) ( $saved_opt['map_text'] ?? '' ) : '';
		echo '<tr><th scope="row"><label for="sl-map">Website items &rarr; register items</label></th><td>';
		printf( '<textarea id="sl-map" name="map_text" rows="14" class="large-text code" placeholder="1234 = 56789   # Website item -> register item">%s</textarea>', esc_textarea( $map_text ) );
		echo '<p class="description">One per line: the website product (or variation) id, <code>=</code>, and the Streamline item id. A website item not listed goes in as its copy in the Website category.</p>';
		echo '</td></tr></table>';
		submit_button( 'Save' );
		echo '</form>';

		echo '<h2>Check the connection</h2><p>Prices one product through Streamline, the way an order would be. Nothing is saved and nothing reaches the registers.</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'streamline_order_push_test' );
		echo '<input type="hidden" name="action" value="streamline_order_push_test">';
		submit_button( 'Price one product', 'secondary', 'submit', false, $secret === '' ? array( 'disabled' => 'disabled' ) : array() );
		echo '</form>';

		echo '<h2>Check the mapped items</h2><p>Prices each mapped item through Streamline, one and two at a time, and compares it with the website price. Nothing is saved.</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'streamline_order_push_check' );
		echo '<input type="hidden" name="action" value="streamline_order_push_check">';
		submit_button( 'Check mapped items', 'secondary', 'submit', false, ( $secret === '' || ! Streamline_Order_Push::item_map() ) ? array( 'disabled' => 'disabled' ) : array() );
		echo '</form>';
		$checked = get_transient( self::NOTICE . '_check_' . get_current_user_id() );
		delete_transient( self::NOTICE . '_check_' . get_current_user_id() );
		if ( is_array( $checked ) ) {
			echo '<table class="widefat striped" style="max-width:900px;margin-top:8px"><thead><tr><th>Website item</th><th>Website</th><th>Register item</th><th>Streamline</th><th></th></tr></thead><tbody>';
			foreach ( $checked as $row ) {
				printf( '<tr><td>%s <small>#%d</small></td><td>%s</td><td>%s <small>#%d</small></td><td>%s</td><td>%s</td></tr>', esc_html( $row['website_name'] ), (int) $row['website_id'], esc_html( $row['website_price'] ), esc_html( $row['streamline_name'] ), (int) $row['variant_id'], esc_html( $row['streamline_price'] ), esc_html( $row['verdict'] ) );
			}
			echo '</tbody></table>';
		}

		$recent = wc_get_orders( array( 'limit' => 10, 'orderby' => 'date', 'order' => 'DESC', 'status' => array( 'processing', 'completed', 'on-hold' ) ) );
		if ( $recent ) {
			echo '<h2>Recent paid orders</h2><table class="widefat striped" style="max-width:720px"><thead><tr><th>Order</th><th>Total</th><th>Streamline</th></tr></thead><tbody>';
			foreach ( $recent as $order ) {
				$ticket = (string) $order->get_meta( Streamline_Order_Push::META_TICKET );
				$tries  = (int) $order->get_meta( Streamline_Order_Push::META_ATTEMPTS );
				printf(
					'<tr><td><a href="%s">#%s</a></td><td>%s</td><td>%s</td></tr>',
					esc_url( $order->get_edit_order_url() ),
					esc_html( (string) $order->get_order_number() ),
					wp_kses_post( wc_price( $order->get_total() ) ),
					esc_html( $ticket !== '' ? 'Ticket ' . $ticket : ( $tries > 0 ? 'Not in yet (' . $tries . ' tries, see order notes)' : 'Not sent' ) )
				);
			}
			echo '</tbody></table>';
		}
		echo '</div>';
	}

	public static function save(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( 'Not allowed.' );
		}
		check_admin_referer( 'streamline_order_push_save' );
		$saved  = get_option( Streamline_Order_Push::OPTION, array() );
		$saved  = is_array( $saved ) ? $saved : array();
		$base   = isset( $_POST['api_base'] ) ? esc_url_raw( trim( wp_unslash( (string) $_POST['api_base'] ) ) ) : '';
		$secret = isset( $_POST['secret'] ) ? trim( wp_unslash( (string) $_POST['secret'] ) ) : '';
		if ( $base !== '' ) {
			if ( strpos( $base, 'https://' ) !== 0 ) {
				self::flash( 'error', 'The API address must start with https://.' );
				self::back();
			}
			$saved['api_base'] = $base;
		}
		if ( $secret !== '' ) {
			if ( ! preg_match( '/^sk_[A-Za-z0-9_\-]{16,}$/', $secret ) ) {
				self::flash( 'error', 'That does not look like a Streamline secret key (it starts with sk_). Nothing was changed.' );
				self::back();
			}
			$saved['secret'] = $secret;
		}
		$parsed            = Streamline_Order_Payload::parse_map( isset( $_POST['map_text'] ) ? wp_unslash( (string) $_POST['map_text'] ) : '' );
		$saved['map_text'] = isset( $_POST['map_text'] ) ? sanitize_textarea_field( wp_unslash( (string) $_POST['map_text'] ) ) : '';
		$saved['map']      = $parsed['map'];
		update_option( Streamline_Order_Push::OPTION, $saved, false );
		if ( $parsed['bad'] ) {
			self::flash( 'warning', 'Saved, but these mapping lines were not understood and are ignored: ' . implode( ' | ', $parsed['bad'] ) );
			self::back();
		}
		self::flash( 'success', 'Saved. ' . count( $parsed['map'] ) . ' website items map to register items.' );
		self::back();
	}

	public static function test(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( 'Not allowed.' );
		}
		check_admin_referer( 'streamline_order_push_test' );
		$products = wc_get_products( array( 'status' => 'publish', 'type' => array( 'simple' ), 'limit' => 1, 'orderby' => 'date', 'order' => 'DESC' ) );
		if ( ! $products ) {
			self::flash( 'error', 'No published product to price.' );
			self::back();
		}
		$product = $products[0];
		$sku     = Streamline_Order_Payload::sku_for( (int) $product->get_id(), 0 );
		$result  = Streamline_Order_Push::call( 'POST', '/quote', array( 'order_type' => 'pickup', 'items' => array( array( 'sku' => $sku, 'quantity' => 1 ) ) ) );
		$website = (int) round( (float) $product->get_price() * 100 );
		if ( $result['status'] === 200 ) {
			$total = (int) ( $result['body']['data']['total_cents'] ?? 0 );
			$text  = sprintf( 'Connected. %s (%s): website $%s, Streamline $%s.', $product->get_name(), $sku, number_format( $website / 100, 2 ), number_format( $total / 100, 2 ) );
			self::flash( $total === $website ? 'success' : 'warning', $total === $website ? $text . ' They match.' : $text . ' They differ: fix the price on one side.' );
		} else {
			$code = (string) ( $result['body']['error'] ?? '' );
			$why  = (string) ( $result['body']['message'] ?? '' );
			self::flash( 'error', trim( 'Streamline answered ' . $result['status'] . ' ' . $code . '. ' . $why ) );
		}
		self::back();
	}

	public static function check(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( 'Not allowed.' );
		}
		check_admin_referer( 'streamline_order_push_check' );
		$rows = array();
		foreach ( Streamline_Order_Push::item_map() as $website_id => $variant_id ) {
			$product = wc_get_product( $website_id );
			$website = $product ? (int) round( (float) $product->get_price() * 100 ) : null;
			$result  = Streamline_Order_Push::call( 'POST', '/quote', array( 'order_type' => 'pickup', 'items' => array( array( 'variant_id' => $variant_id, 'quantity' => 1 ) ) ) );
			$data    = $result['body']['data'] ?? array();
			$total   = $result['status'] === 200 ? (int) ( $data['total_cents'] ?? 0 ) : null;
			$line    = is_array( $data['lines'][0] ?? null ) ? $data['lines'][0] : array();
			if ( $total === null ) {
				$verdict = 'Error: ' . trim( $result['status'] . ' ' . ( $result['body']['error'] ?? '' ) );
			} elseif ( $website === null ) {
				$verdict = 'No such website item';
			} elseif ( $total === $website ) {
				$double  = Streamline_Order_Push::call( 'POST', '/quote', array( 'order_type' => 'pickup', 'items' => array( array( 'variant_id' => $variant_id, 'quantity' => 2 ) ) ) );
				$twice   = $double['status'] === 200 ? (int) ( $double['body']['data']['total_cents'] ?? 0 ) : null;
				$verdict = $twice === null || $twice === 2 * $website
					? 'Match'
					: 'Match (when bought 2 or more, goes in as its Website copy so the total is exact)';
			} else {
				$verdict = sprintf( 'Differs by $%s', number_format( abs( $total - $website ) / 100, 2 ) );
			}
			$rows[] = array(
				'website_id'       => (int) $website_id,
				'website_name'     => $product ? $product->get_name() : '',
				'website_price'    => $website === null ? '' : '$' . number_format( $website / 100, 2 ),
				'variant_id'       => (int) $variant_id,
				'streamline_name'  => (string) ( $line['name'] ?? $line['product_name'] ?? '' ),
				'streamline_price' => $total === null ? '' : '$' . number_format( $total / 100, 2 ),
				'verdict'          => $verdict,
			);
		}
		set_transient( self::NOTICE . '_check_' . get_current_user_id(), $rows, 120 );
		self::back();
	}

	private static function flash( string $type, string $text ): void {
		set_transient( self::NOTICE . '_' . get_current_user_id(), array( 'type' => $type, 'text' => $text ), 60 );
	}

	private static function back(): void {
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE ) );
		exit;
	}
}

/**
 * Updates from this plugin's GitHub releases. The Update URI header sends WordPress's
 * update check for this plugin to the update_plugins_github.com filter (WordPress 5.8+).
 * Each release publishes update.json next to the zip; it is read from the
 * releases/latest/download address, which is served from GitHub's file CDN rather than
 * its rate-limited API, so shared hosts behind one address are not turned away.
 */
final class Streamline_Woo_Updater {

	const REPO      = 'Platinum-Relations/streamline-woocommerce-plugin';
	const SLUG      = 'streamline-woocommerce';
	const CACHE     = 'streamline_woocommerce_release';
	const CACHE_TTL = 21600;

	public static function register(): void {
		add_filter( 'update_plugins_github.com', array( self::class, 'check' ), 10, 3 );
		add_filter( 'plugins_api', array( self::class, 'details' ), 10, 3 );
		add_action( 'upgrader_process_complete', array( self::class, 'forget' ), 10, 0 );
	}

	/** Where the latest release's update.json is published. */
	public static function manifest_url(): string {
		return 'https://github.com/' . self::REPO . '/releases/latest/download/update.json';
	}

	/**
	 * A release manifest checked for the fields WordPress needs, or null when it is not usable.
	 * The package must be this repository's own release download.
	 *
	 * @param mixed $manifest
	 * @return array{version:string, package:string, url:string, requires:string, requires_php:string}|null
	 */
	public static function parse_manifest( $manifest ): ?array {
		if ( ! is_array( $manifest ) ) {
			return null;
		}
		$version = (string) ( $manifest['version'] ?? '' );
		$package = (string) ( $manifest['package'] ?? '' );
		if ( ! preg_match( '/^\d+\.\d+\.\d+$/', $version ) ) {
			return null;
		}
		if ( strpos( $package, 'https://github.com/' . self::REPO . '/releases/download/' ) !== 0 ) {
			return null;
		}
		return array(
			'version'      => $version,
			'package'      => $package,
			'url'          => (string) ( $manifest['url'] ?? 'https://github.com/' . self::REPO . '/releases' ),
			'requires'     => (string) ( $manifest['requires'] ?? '' ),
			'requires_php' => (string) ( $manifest['requires_php'] ?? '' ),
		);
	}

	/** @return array{version:string, package:string, url:string, requires:string, requires_php:string}|null */
	public static function latest(): ?array {
		$cached = get_site_transient( self::CACHE );
		if ( is_array( $cached ) ) {
			return $cached['release'] ?? null;
		}
		$response = wp_remote_get( self::manifest_url(), array( 'timeout' => 10 ) );
		$release  = null;
		if ( ! is_wp_error( $response ) && (int) wp_remote_retrieve_response_code( $response ) === 200 ) {
			$release = self::parse_manifest( json_decode( (string) wp_remote_retrieve_body( $response ), true ) );
		}
		// A failed lookup is remembered for an hour so a GitHub outage is not retried on every page.
		set_site_transient( self::CACHE, array( 'release' => $release ), $release === null ? 3600 : self::CACHE_TTL );
		return $release;
	}

	/**
	 * @param array|false $update
	 * @param array<string, string> $plugin_data
	 * @return array|false
	 */
	public static function check( $update, $plugin_data, $plugin_file ) {
		if ( $plugin_file !== plugin_basename( __FILE__ ) ) {
			return $update;
		}
		$release = self::latest();
		if ( $release === null ) {
			return $update;
		}
		return array(
			'slug'         => self::SLUG,
			'version'      => $release['version'],
			'url'          => $release['url'],
			'package'      => $release['package'],
			'requires'     => $release['requires'],
			'requires_php' => $release['requires_php'],
		);
	}

	/** The "View details" box on the Plugins screen, which would otherwise ask wordpress.org. */
	public static function details( $result, $action, $args ) {
		if ( $action !== 'plugin_information' || ! is_object( $args ) || ( $args->slug ?? '' ) !== self::SLUG ) {
			return $result;
		}
		$release = self::latest();
		if ( $release === null ) {
			return $result;
		}
		return (object) array(
			'name'          => 'Streamline POS for WooCommerce',
			'slug'          => self::SLUG,
			'version'       => $release['version'],
			'author'        => 'Streamline POS',
			'homepage'      => 'https://github.com/' . self::REPO,
			'download_link' => $release['package'],
			'requires'      => $release['requires'],
			'requires_php'  => $release['requires_php'],
			'sections'      => array(
				'description' => '<p>Sends each paid WooCommerce order to the store\'s Streamline POS registers as a paid pickup order.</p>',
				'changelog'   => '<p><a href="' . esc_url( $release['url'] ) . '" target="_blank" rel="noopener">What changed in ' . esc_html( $release['version'] ) . '</a></p>',
			),
		);
	}

	public static function forget(): void {
		delete_site_transient( self::CACHE );
	}
}

if ( function_exists( 'add_action' ) ) {
	// Works with WooCommerce's order tables (HPOS): every order read and write goes through WC_Order.
	add_action(
		'before_woocommerce_init',
		static function (): void {
			if ( class_exists( '\\Automattic\\WooCommerce\\Utilities\\FeaturesUtil' ) ) {
				\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
			}
		}
	);
	Streamline_Order_Push::register();
	Streamline_Woo_Updater::register();
	if ( is_admin() ) {
		Streamline_Order_Push_Admin::register();
	}
}
