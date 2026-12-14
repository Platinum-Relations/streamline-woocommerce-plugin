<?php
/**
 * Card (Streamline): the card is typed into Datacap's frame on the checkout page, the page
 * gets a single-use token, and Streamline charges it through the store's own Datacap
 * account while it places the ticket. Card numbers never reach WordPress or Streamline.
 *
 * One WooCommerce order has at most one Streamline ticket. A card that is not charged
 * leaves the ticket open and unpaid; the next card (at checkout again, or from the
 * order's "Pay for order" link) pays that same ticket. Streamline cancels a ticket left
 * unpaid as abandoned, and this plugin places a new one if the customer comes back later.
 *
 * Every request carries its own Idempotency-Key. A request that gets no answer is kept on
 * the order and sent again, unchanged, before anything new is tried: Streamline then gives
 * back what it already did, so a customer is never charged twice.
 */

if ( ! defined( 'ABSPATH' ) && PHP_SAPI !== 'cli' ) {
	exit;
}

final class Streamline_Card_Charge {

	/** The ticket placed for this order and not paid yet. */
	const META_TICKET = '_streamline_card_ticket';
	/** What the order looked like when that ticket was placed, so a changed cart gets a new one. */
	const META_FINGERPRINT = '_streamline_card_fingerprint';
	/** A request that got no answer: {path, body, key}, sent again before anything new. */
	const META_PENDING = '_streamline_card_pending';
	/** How many card requests this order has made, for each one's Idempotency-Key. */
	const META_TRIES = '_streamline_card_tries';
	const FORM_CACHE = 'streamline_card_form';
	const FORM_TTL   = 600;
	/** Not ready, or Streamline could not be asked: checked again sooner. */
	const RETRY_TTL = 60;

	/**
	 * Whether this store can take Card (Streamline), and what Datacap's frame needs. Read
	 * from GET /account and kept for ten minutes, so a checkout page never waits on it.
	 *
	 * @return array{ready:bool, reason:string, problem:string, account_ready:bool|null, missing:array<int, string>, form:array{environment:string, token_key:string, token_script_url:string}|null, apple_pay:array|null, domain_file_url:string}
	 */
	public static function readiness( bool $fresh = false ): array {
		$cached = $fresh ? false : get_transient( self::FORM_CACHE );
		// A state kept by an earlier version has no Apple Pay fields: asked again.
		if ( is_array( $cached ) && isset( $cached['ready'] ) && array_key_exists( 'domain_file_url', $cached ) ) {
			return $cached;
		}
		$has_secret = Streamline_Order_Push::secret() !== '';
		return self::remember_readiness( $has_secret ? Streamline_Order_Push::call( 'GET', '/account', array() ) : array( 'status' => 0, 'body' => array() ) );
	}

	/**
	 * Readiness from a GET /account answer already in hand (the plugin's screen asks on
	 * every visit), kept like readiness() keeps its own.
	 *
	 * @param array{status:int, body:array} $account
	 * @return array{ready:bool, reason:string, problem:string, account_ready:bool|null, missing:array<int, string>, form:array|null}
	 */
	public static function remember_readiness( array $account ): array {
		$state = Streamline_Order_Payload::card_readiness( Streamline_Order_Push::secret() !== '', $account );
		set_transient( self::FORM_CACHE, $state, $state['ready'] ? self::FORM_TTL : self::RETRY_TTL );
		return $state;
	}

	public static function forget_readiness(): void {
		delete_transient( self::FORM_CACHE );
	}

	/**
	 * The Streamline script that draws Datacap's frame: the release build for a production
	 * Streamline, the dev build for dev. STREAMLINE_SDK_URL in wp-config.php wins.
	 */
	public static function sdk_url(): string {
		if ( defined( 'STREAMLINE_SDK_URL' ) && STREAMLINE_SDK_URL !== '' ) {
			return (string) STREAMLINE_SDK_URL;
		}
		$host = (string) wp_parse_url( Streamline_Order_Push::api_base(), PHP_URL_HOST );
		return Streamline_Order_Payload::sdk_url_for( $host );
	}

	/**
	 * Pays the order with a token from Datacap's frame, or from its Apple Pay client
	 * ($wallet 'apple_pay'), which Streamline charges the same way.
	 *
	 * @return array{state:string, ticket:string, message:string, detail:string, card_brand:string, last4:string}
	 */
	public static function charge( WC_Order $order, string $token, string $wallet = '' ): array {
		// A request that got no answer goes first, unchanged.
		$lost = $order->get_meta( self::META_PENDING );
		if ( is_array( $lost ) && isset( $lost['path'], $lost['body'], $lost['key'] ) ) {
			$outcome = self::send( $order, (string) $lost['path'], (array) $lost['body'], (string) $lost['key'] );
			if ( $outcome['state'] === 'paid' || $outcome['state'] === 'unknown' ) {
				return $outcome;
			}
		}

		$ticket = (string) $order->get_meta( self::META_TICKET );
		if ( $ticket !== '' ) {
			$found = Streamline_Order_Push::call( 'GET', '/orders/' . rawurlencode( $ticket ), array() );
			$data  = is_array( $found['body']['data'] ?? null ) ? $found['body']['data'] : array();
			if ( $found['status'] === 200 && ( $data['payment_status'] ?? '' ) === 'paid' ) {
				// An earlier charge went through after all.
				return Streamline_Order_Payload::card_outcome( $found );
			}
			if ( $found['status'] === 200 && empty( $data['cancelled'] ) && $order->get_meta( self::META_FINGERPRINT ) === self::fingerprint( $order ) ) {
				$payment = Streamline_Order_Payload::card_payment( (int) ( $data['amount_due_cents'] ?? 0 ), $token, (string) $order->get_billing_postcode(), $wallet );
				return self::send( $order, '/orders/' . rawurlencode( $ticket ) . '/payments', $payment, self::next_key( $order, 'pay' ) );
			}
			if ( $found['status'] === 200 && empty( $data['cancelled'] ) ) {
				// The cart changed since the ticket was placed: it goes, and a new one takes its place.
				$cancelled = self::cancel( $ticket, 'The website order changed before it was paid' );
				if ( $cancelled['status'] !== 200 ) {
					return Streamline_Order_Payload::card_outcome( array( 'status' => 503, 'body' => $cancelled['body'] ) );
				}
			} elseif ( $found['status'] !== 200 && $found['status'] !== 404 ) {
				return Streamline_Order_Payload::card_outcome( $found );
			}
			self::forget_ticket( $order );
		}

		$prepared = Streamline_Order_Push::prepare( $order );
		if ( isset( $prepared['final'] ) ) {
			return Streamline_Order_Payload::card_outcome( array( 'status' => 422, 'body' => array( 'error' => 'not_placeable', 'message' => $prepared['final'] ) ) );
		}
		if ( isset( $prepared['failure'] ) ) {
			return Streamline_Order_Payload::card_outcome( $prepared['failure'] );
		}
		$website = (int) $prepared['plain']['total_cents'];
		if ( $prepared['total'] !== $website ) {
			// Streamline charges its own total; the customer was shown the website's.
			return Streamline_Order_Payload::card_outcome(
				array(
					'status' => 409,
					'body'   => array(
						'error'   => 'website_total_differs',
						'message' => 'The website total $' . number_format( $website / 100, 2 ) . ' is not Streamline\'s $' . number_format( $prepared['total'] / 100, 2 ) . ' (coupons, fees and shipping are not sent to Streamline). Nothing was charged.',
					),
				)
			);
		}
		$card = Streamline_Order_Payload::card_payment( $prepared['total'], $token, (string) $order->get_billing_postcode(), $wallet );
		$body = Streamline_Order_Payload::order_body( $prepared['plain'], $prepared['items'], $prepared['total'], $prepared['limits']['special_instructions'], $card );
		return self::send( $order, '/orders', $body, self::next_key( $order, 'card' ) );
	}

	/**
	 * The order is paid another way (or by hand) while an unpaid card ticket is still open:
	 * cancel it, so the register is left with the one ticket the push places.
	 */
	public static function cancel_unpaid_ticket( WC_Order $order ): void {
		$ticket = (string) $order->get_meta( self::META_TICKET );
		if ( $ticket === '' ) {
			return;
		}
		$result = self::cancel( $ticket, 'The website order was paid another way' );
		if ( $result['status'] === 200 || $result['status'] === 404 ) {
			$order->add_order_note( 'Streamline: cancelled ticket ' . $ticket . ', placed for a card that was not charged.' );
		} elseif ( in_array( (string) ( $result['body']['error'] ?? '' ), array( 'order_paid', 'payment_received' ), true ) ) {
			$order->add_order_note( 'Streamline: ticket ' . $ticket . ' was paid by card, and this order was also paid another way. Refund one of the two payments.' );
		} else {
			$order->add_order_note( 'Streamline: ticket ' . $ticket . ' (a card that was not charged) could not be cancelled; Streamline cancels it as abandoned. ' . trim( $result['status'] . ' ' . ( $result['body']['message'] ?? '' ) ) );
		}
		self::forget_ticket( $order );
	}

	/**
	 * @param array<string, mixed> $body
	 * @return array{state:string, ticket:string, message:string, detail:string, card_brand:string, last4:string}
	 */
	private static function send( WC_Order $order, string $path, array $body, string $key ): array {
		$order->update_meta_data( self::META_PENDING, array( 'path' => $path, 'body' => $body, 'key' => $key ) );
		$order->save_meta_data();

		$outcome = Streamline_Order_Payload::card_outcome( Streamline_Order_Push::call( 'POST', $path, $body, $key ) );
		if ( $outcome['state'] !== 'unknown' ) {
			// Answered: the token in it is spent or refused, and is not kept.
			$order->delete_meta_data( self::META_PENDING );
		}
		if ( $outcome['state'] === 'not_charged' && $outcome['ticket'] !== '' ) {
			$order->update_meta_data( self::META_TICKET, $outcome['ticket'] );
			if ( $path === '/orders' ) {
				$order->update_meta_data( self::META_FINGERPRINT, self::fingerprint( $order ) );
			}
		}
		$order->save_meta_data();
		return $outcome;
	}

	/** @return array{status:int, body:array} */
	private static function cancel( string $ticket, string $reason ): array {
		return Streamline_Order_Push::call( 'POST', '/orders/' . rawurlencode( $ticket ) . '/cancel', array( 'reason' => $reason ) );
	}

	private static function forget_ticket( WC_Order $order ): void {
		$order->delete_meta_data( self::META_TICKET );
		$order->delete_meta_data( self::META_FINGERPRINT );
		$order->save_meta_data();
	}

	/** WooCommerce gives a changed cart a new hash on the same pending order. */
	private static function fingerprint( WC_Order $order ): string {
		return md5( $order->get_cart_hash() . '|' . $order->get_total() );
	}

	private static function next_key( WC_Order $order, string $kind ): string {
		$tries = (int) $order->get_meta( self::META_TRIES ) + 1;
		$order->update_meta_data( self::META_TRIES, $tries );
		$order->save_meta_data();
		return Streamline_Order_Payload::idempotency_key( (string) wp_parse_url( home_url(), PHP_URL_HOST ), (string) $order->get_id() ) . '-' . $kind . '-' . $tries;
	}
}
