<?php
/**
 * Plugin Name: Streamline POS for WooCommerce
 * Plugin URI: https://github.com/Platinum-Relations/streamline-woocommerce-plugin
 * Description: Sends each paid WooCommerce order to the store's Streamline POS registers as a paid pickup order, with the customer's note and choices. It appears in the registers' Online Orders list.
 * Version: 0.7.0
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 * Author: Streamline POS
 * Update URI: https://github.com/Platinum-Relations/streamline-woocommerce-plugin
 *
 * Updates: new versions come from this plugin's GitHub releases and appear on the Plugins
 * screen like any other update. Settings -> "Install updates automatically" (on unless
 * switched off) tells WordPress to install them unattended, with its usual rollback if a
 * site breaks.
 *
 * Screen: WooCommerce -> Streamline. Overview (connection, setup, and payments & security
 * checks, also in Site Health), Items (each website product matched to a register item,
 * its choices to the item's add-on groups), Settings and Help. A wp-config.php constant wins over the screen, for a host that prefers secrets
 * in files:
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
 * item's Streamline price against the website price.
 *
 * Choices: what the customer picked (Advanced Product Fields, or any add-on plugin that
 * writes order item meta) goes on every line as add-ons, by group and choice name, the
 * Website copy as much as the register item; Streamline matches them to the item's option
 * groups by name. The order's special instructions list them too, after the customer's
 * note. Streamline keeps 1,000 characters there, or what its GET /account publishes
 * (10,000 after its update); on an order bigger than that, the choices that do not fit
 * are counted under their item and the last line names the website order that has them
 * all: nothing is left out without saying so.
 *
 * If a product has no Streamline item yet and the fallback items are configured, the
 * whole order goes in as N x $1.00 + M x $0.01 instead, with every item in the notes.
 *
 * Card (Streamline), a payment method of its own (includes/class-streamline-card*.php):
 * the card is typed into Datacap's frame, and Streamline charges the token while it places
 * the order, so the ticket arrives paid and this push leaves it alone.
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

	/**
	 * The special instructions every Streamline takes. One that publishes a larger limit
	 * (GET /account, limits.special_instructions) gets that many instead.
	 */
	const INSTRUCTIONS_LIMIT = 1000;
	/**
	 * The customer's own note is shown whole up to this length, or a fifth of a larger
	 * limit, however many choices the order has; a longer one ends by naming the website
	 * order that has the rest.
	 */
	const CUSTOMER_NOTE_LIMIT = 500;
	const NOTICE_TITLE_LIMIT  = 120;
	const NOTICE_TEXT_LIMIT   = 500;
	const MAX_DOLLARS         = 999;
	/**
	 * Streamline's limits on one line's add-ons, unless GET /account publishes others; the
	 * instructions list anything beyond them.
	 */
	const MAX_MODIFIER_GROUPS = 30;
	const MAX_GROUP_CHOICES   = 50;
	const GROUP_NAME_LIMIT    = 100;
	const CHOICE_NAME_LIMIT   = 255;
	const TYPED_ANSWER_LIMIT  = 1000;
	const PAYMENT_LABEL_LIMIT = 60;
	/** The WooCommerce payment method that charges the card through Streamline. */
	const CARD_GATEWAY = 'streamline_card';
	const WALLET_APPLE_PAY = 'apple_pay';
	/** Where Apple looks for a domain's verification file. */
	const APPLE_PAY_DOMAIN_PATH = '/.well-known/apple-developer-merchantid-domain-association';
	/** Datacap's verification file for live merchants: one file for every Datacap merchant. */
	const APPLE_PAY_DOMAIN_FILE = 'https://wallet.dcap.com/.well-known/apple-developer-merchantid-domain-association';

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
	 * Every line carries the customer's choices as add-ons, the Website copy as much as
	 * the register item: Streamline keeps the ones the item has groups for and reports the
	 * rest, so sending them never stops an order and a copy given groups later gets them.
	 *
	 * @param array<int, array{quantity:int, sku:string, product_id?:int, variation_id?:int, choices?:array}> $lines
	 * @param array<int, int> $map website product or variation id => Streamline variant id
	 * @param array<string, int> $limits published_limits()
	 * @return array<int, array{quantity:int, sku?:string, variant_id?:int, modifiers?:array}>
	 */
	public static function items_for_lines( array $lines, array $map = array(), array $limits = array() ): array {
		$items = array();
		foreach ( $lines as $line ) {
			$quantity   = max( 1, (int) $line['quantity'] );
			$website_id = (int) ( ( $line['variation_id'] ?? 0 ) > 0 ? $line['variation_id'] : ( $line['product_id'] ?? 0 ) );
			$item       = isset( $map[ $website_id ] )
				? array( 'variant_id' => (int) $map[ $website_id ], 'quantity' => $quantity )
				: array( 'sku' => $line['sku'], 'quantity' => $quantity );
			$modifiers  = self::modifiers( (array) ( $line['choices'] ?? array() ), $limits );
			if ( $modifiers ) {
				$item['modifiers'] = $modifiers;
			}
			$items[] = $item;
		}
		return $items;
	}

	/**
	 * Keeps a mapped line only where Streamline prices it to the cent of what the website
	 * charged for it. A register item priced before tax can round a cent differently when
	 * bought two or three at a time; such a line goes in as its Website copy instead, whose
	 * price already includes tax and so multiplies exactly. Discounts are left out of the
	 * comparison (list_cents is the line before any coupon), so a coupon never costs a
	 * mapping. The copy keeps the line's add-ons.
	 *
	 * @param array<int, array{quantity:int, sku:string, list_cents?:int}> $lines
	 * @param array<int, array{quantity:int, sku?:string, variant_id?:int, modifiers?:array}> $items same order as $lines
	 * @param array<int, int|null> $quoted Streamline's total for each mapped line alone, by line index
	 * @return array<int, array{quantity:int, sku?:string, variant_id?:int, modifiers?:array}>
	 */
	public static function exact_items( array $lines, array $items, array $quoted ): array {
		foreach ( $items as $index => $item ) {
			if ( ! isset( $item['variant_id'] ) || ! isset( $lines[ $index ]['list_cents'] ) ) {
				continue;
			}
			$streamline = $quoted[ $index ] ?? null;
			if ( $streamline === null || (int) $streamline !== (int) $lines[ $index ]['list_cents'] ) {
				$copy = array( 'sku' => $lines[ $index ]['sku'], 'quantity' => $item['quantity'] );
				if ( isset( $item['modifiers'] ) ) {
					$copy['modifiers'] = $item['modifiers'];
				}
				$items[ $index ] = $copy;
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
	 * The customer's choices on one line as order-line add-ons: each group by name with
	 * the choices picked in it, or the typed answer. Streamline matches them to the
	 * register item's option groups by name and leaves out any it cannot match, so a
	 * choice never stops an order.
	 *
	 * @param array<int, array{group?:string, choices?:array<int, string>, text?:string}> $choices
	 * @param array<string, int> $limits published_limits()
	 * @return array<int, array{group:string, choices?:array<int, string>, text?:string}>
	 */
	public static function modifiers( array $choices, array $limits = array() ): array {
		$max_groups  = (int) ( $limits['modifier_groups_per_line'] ?? self::MAX_MODIFIER_GROUPS );
		$max_choices = (int) ( $limits['choices_per_group'] ?? self::MAX_GROUP_CHOICES );
		$out         = array();
		foreach ( $choices as $choice ) {
			if ( count( $out ) >= $max_groups ) {
				break;
			}
			$group = trim( (string) ( $choice['group'] ?? '' ) );
			if ( $group === '' ) {
				continue;
			}
			if ( array_key_exists( 'text', $choice ) ) {
				$text = trim( (string) $choice['text'] );
				if ( $text !== '' ) {
					$out[] = array( 'group' => self::cut( $group, self::GROUP_NAME_LIMIT, '' ), 'text' => self::cut( $text, self::TYPED_ANSWER_LIMIT ) );
				}
				continue;
			}
			$picked = array();
			foreach ( (array) ( $choice['choices'] ?? array() ) as $name ) {
				$name = trim( (string) $name );
				if ( $name !== '' && ! in_array( $name, $picked, true ) ) {
					$picked[] = self::cut( $name, self::CHOICE_NAME_LIMIT, '' );
				}
			}
			if ( $picked ) {
				$out[] = array( 'group' => self::cut( $group, self::GROUP_NAME_LIMIT, '' ), 'choices' => array_slice( $picked, 0, $max_choices ) );
			}
		}
		return $out;
	}

	/**
	 * Choices recorded by Advanced Product Fields (its hidden _wapf_meta on an order line).
	 * A choice field's raw value is the slugs picked, turned back into their labels with
	 * the product's field definitions, so a label with a comma in it survives. A field the
	 * product no longer defines falls back to the text the order stored.
	 *
	 * @param array<string, mixed> $wapf_meta field id => {id, label, value, raw}
	 * @param array<string, array{label:string, kind:string, choices:array<int, array{slug:string, label:string}>}> $fields field id => definition
	 * @return array<int, array{group:string, choices?:array<int, string>, text?:string}>
	 */
	public static function choices_from_wapf( array $wapf_meta, array $fields ): array {
		$out = array();
		foreach ( $wapf_meta as $key => $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}
			$id    = (string) ( $entry['id'] ?? $key );
			$group = trim( html_entity_decode( (string) ( $entry['label'] ?? '' ), ENT_QUOTES, 'UTF-8' ) );
			$raw   = $entry['raw'] ?? '';
			$def   = $fields[ $id ] ?? null;
			if ( $group === '' ) {
				continue;
			}
			if ( is_array( $def ) && $def['kind'] === 'text' ) {
				$out[] = array( 'group' => $group, 'text' => is_array( $raw ) ? implode( ', ', $raw ) : (string) $raw );
				continue;
			}
			if ( is_array( $def ) && $def['choices'] ) {
				$labels = array();
				foreach ( $def['choices'] as $choice ) {
					$labels[ (string) $choice['slug'] ] = (string) $choice['label'];
				}
				$picked = array();
				foreach ( is_array( $raw ) ? $raw : explode( ',', (string) $raw ) as $slug ) {
					$slug = trim( (string) $slug );
					if ( isset( $labels[ $slug ] ) ) {
						$picked[] = $labels[ $slug ];
					}
				}
				if ( $picked ) {
					$out[] = array( 'group' => $group, 'choices' => $picked );
				}
				continue;
			}
			$value = trim( html_entity_decode( (string) ( $entry['value'] ?? '' ), ENT_QUOTES, 'UTF-8' ) );
			if ( $value === '' ) {
				continue;
			}
			$out[] = is_array( $raw )
				? array( 'group' => $group, 'choices' => self::split_choices( $value ) )
				: array( 'group' => $group, 'text' => $value );
		}
		return $out;
	}

	/**
	 * "Italian, Ranch (+$0.50)" as ["Italian", "Ranch"]: the way add-on plugins write a
	 * multiple choice into order item meta, less any price hint.
	 *
	 * @return array<int, string>
	 */
	public static function split_choices( string $value ): array {
		$out = array();
		foreach ( explode( ', ', $value ) as $part ) {
			$part = trim( (string) preg_replace( '/\s*\([+-]?[^()]*\d[^()]*\)$/u', '', $part ) );
			if ( $part !== '' ) {
				$out[] = $part;
			}
		}
		return $out;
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
	 * What the kitchen and the register read, in the order it matters: the website order
	 * number, the customer's own note (an allergy must never be the part that is cut), a
	 * total that differs, then every item with the customer's choices.
	 *
	 * Streamline keeps $limit characters: 1,000 before its update, 10,000 after, either of
	 * which a big enough order can fill. When the choices do not all fit, each item still
	 * gets its heading, the choices that fit
	 * are shown in full, and what is left is counted under the item it belongs to and in a
	 * last line naming the website order, so staff know to look and nothing goes missing
	 * without a word.
	 *
	 * @param array{number:string, transaction_id:string, lines:array<int, array{quantity:int, name:string, options:array<string,string>, choices?:array}>, customer_note:string} $order
	 */
	public static function instructions( array $order, ?int $streamline_total_cents = null, int $limit = self::INSTRUCTIONS_LIMIT ): string {
		$limit  = max( self::INSTRUCTIONS_LIMIT, $limit );
		$number = (string) $order['number'];
		$head   = 'WEBSITE ORDER #' . $number;
		$placed = self::placed_at( (string) ( $order['placed_at'] ?? '' ) );
		if ( $placed !== null && ( $order['store_timezone'] ?? '' ) !== '' ) {
			$placed = $placed->setTimezone( new DateTimeZone( $order['store_timezone'] ) );
		}
		if ( $placed !== null ) {
			$head .= ' - placed ' . $placed->format( 'M j, g:i A' );
		}
		// A card charged through Streamline is on the ticket itself, paid or not; the notes
		// claim "paid online" only for money the website took.
		if ( ( $order['gateway_id'] ?? '' ) !== self::CARD_GATEWAY ) {
			$head .= ' - paid online';
			if ( $order['transaction_id'] !== '' ) {
				$head .= ' (' . trim( ( $order['gateway'] ?? '' ) . ' ' . $order['transaction_id'] ) . ')';
			}
		}
		$note = trim( (string) $order['customer_note'] );
		if ( $note !== '' ) {
			$head .= "\nNote: " . self::cut( $note, max( self::CUSTOMER_NOTE_LIMIT, intdiv( $limit, 5 ) ), '... (the rest is on website order #' . $number . ')' );
		}
		if ( $streamline_total_cents !== null && $streamline_total_cents !== $order['total_cents'] ) {
			$head .= "\nWebsite charged $" . number_format( $order['total_cents'] / 100, 2 ) . ', Streamline total $' . number_format( $streamline_total_cents / 100, 2 ) . '.';
		}

		$items         = array();
		$total_choices = 0;
		$full          = $head;
		foreach ( $order['lines'] as $line ) {
			$item = array(
				'title' => "\n" . $line['quantity'] . 'x ' . $line['name'],
				'rows'  => self::choice_rows( $line ),
				'count' => 0,
			);
			$full .= $item['title'];
			foreach ( $item['rows'] as $row ) {
				$full          .= self::choice_row( $row['label'], $row['values'] );
				$item['count'] += count( $row['values'] );
			}
			$total_choices += $item['count'];
			$items[]        = $item;
		}
		if ( mb_strlen( $full ) <= $limit ) {
			return $full;
		}

		// Room for the last line at its longest, so it always fits.
		$room = $limit - mb_strlen( $head ) - mb_strlen( self::left_over( count( $items ), $total_choices, $number ) );
		$kept = 0;
		foreach ( $items as $item ) {
			$kept += mb_strlen( $item['title'] ) + ( $item['count'] > 0 ? mb_strlen( self::left_under( $item['count'] ) ) : 0 );
		}

		if ( $kept > $room ) {
			// Too many items for even their headings: list the ones that fit and count the rest.
			$text = $head;
			$shown = 0;
			foreach ( $items as $item ) {
				if ( mb_strlen( $item['title'] ) > $room ) {
					break;
				}
				$text .= $item['title'];
				$room -= mb_strlen( $item['title'] );
				$shown++;
			}
			return self::cut( $text . self::left_over( count( $items ) - $shown, $total_choices, $number ), $limit, '' );
		}

		// Every heading and every "+N more" line is reserved; choices fill what is left.
		$room  -= $kept;
		$bodies = array();
		$sizes  = array();
		foreach ( $items as $index => $item ) {
			$whole = '';
			foreach ( $item['rows'] as $row ) {
				$whole .= self::choice_row( $row['label'], $row['values'] );
			}
			$bodies[ $index ] = $whole;
			$sizes[ $index ]  = array( mb_strlen( $whole ), $index );
		}
		// Items whose choices fit whole go in first, smallest first, so a bowl of soup is
		// never cut short for a salad with every topping. The text keeps the order's order.
		uasort( $sizes, static function ( array $a, array $b ): int {
			return $a <=> $b;
		} );
		$done = array();
		foreach ( $sizes as $index => $size ) {
			if ( $size[0] > $room ) {
				break;
			}
			$done[ $index ] = true;
			$room          -= $size[0];
			if ( $items[ $index ]['count'] > 0 ) {
				$room += mb_strlen( self::left_under( $items[ $index ]['count'] ) );
			}
		}

		// The rest, in order: each shows its groups while they fit, then as many choices of
		// the next group as fit, then counts what is left.
		$missing = 0;
		foreach ( $items as $index => $item ) {
			if ( isset( $done[ $index ] ) ) {
				continue;
			}
			$body    = '';
			$left    = 0;
			$stopped = false;
			foreach ( $item['rows'] as $row ) {
				if ( $stopped ) {
					$left += count( $row['values'] );
					continue;
				}
				$whole = self::choice_row( $row['label'], $row['values'] );
				if ( mb_strlen( $whole ) <= $room ) {
					$body .= $whole;
					$room -= mb_strlen( $whole );
					continue;
				}
				$fit = array();
				foreach ( $row['values'] as $value ) {
					if ( mb_strlen( self::choice_row( $row['label'], array_merge( $fit, array( $value ) ) ) ) > $room ) {
						break;
					}
					$fit[] = $value;
				}
				if ( $fit ) {
					$part  = self::choice_row( $row['label'], $fit );
					$body .= $part;
					$room -= mb_strlen( $part );
				}
				$left   += count( $row['values'] ) - count( $fit );
				$stopped = true;
			}
			// Give back what this item's reserved "+N more" line did not use.
			$room += mb_strlen( self::left_under( $item['count'] ) );
			if ( $left > 0 ) {
				$body .= self::left_under( $left );
				$room -= mb_strlen( self::left_under( $left ) );
			}
			$bodies[ $index ] = $body;
			$missing         += $left;
		}

		$text = $head;
		foreach ( $items as $index => $item ) {
			$text .= $item['title'] . $bodies[ $index ];
		}
		if ( $missing > 0 ) {
			$text .= self::left_over( 0, $missing, $number );
		}
		return self::cut( $text, $limit, '' );
	}

	/**
	 * One line's choices, a row per group, in the order the website shows them. A group the
	 * line's structured choices know (Advanced Product Fields, or an add-on plugin's meta)
	 * is listed choice by choice without price hints; any other detail on the line (a
	 * variation's attributes, for one) is split where the website separates choices with a
	 * comma. A structured group with no visible detail is listed too, so it is counted.
	 *
	 * @param array{options?:array<string,string>, choices?:array} $line
	 * @return array<int, array{label:string, values:array<int, string>}>
	 */
	public static function choice_rows( array $line ): array {
		$known = array();
		foreach ( (array) ( $line['choices'] ?? array() ) as $choice ) {
			$group = trim( (string) ( $choice['group'] ?? '' ) );
			if ( $group === '' ) {
				continue;
			}
			$values = array_key_exists( 'text', $choice ) ? array( (string) $choice['text'] ) : (array) ( $choice['choices'] ?? array() );
			$values = array_values( array_filter( array_map( 'trim', array_map( 'strval', $values ) ), 'strlen' ) );
			$key    = self::group_key( $group );
			if ( isset( $known[ $key ] ) ) {
				$known[ $key ]['values'] = array_merge( $known[ $key ]['values'], $values );
			} else {
				$known[ $key ] = array( 'label' => $group, 'values' => $values );
			}
		}
		$rows = array();
		foreach ( (array) ( $line['options'] ?? array() ) as $label => $value ) {
			$label = trim( (string) $label );
			$key   = self::group_key( $label );
			if ( isset( $known[ $key ] ) ) {
				$values = $known[ $key ]['values'];
				unset( $known[ $key ] );
			} else {
				$values = array_values( array_filter( array_map( 'trim', explode( ', ', (string) $value ) ), 'strlen' ) );
			}
			if ( $label !== '' && $values ) {
				$rows[] = array( 'label' => $label, 'values' => $values );
			}
		}
		foreach ( $known as $group ) {
			if ( $group['values'] ) {
				$rows[] = $group;
			}
		}
		return $rows;
	}

	/** A group's name compared the way Streamline compares it: any case, entities decoded. */
	private static function group_key( string $name ): string {
		return mb_strtolower( trim( html_entity_decode( $name, ENT_QUOTES, 'UTF-8' ) ) );
	}

	/** @param array<int, string> $values */
	private static function choice_row( string $label, array $values ): string {
		return "\n   " . $label . ': ' . implode( ', ', $values );
	}

	/** The line under an item whose choices did not all fit. */
	private static function left_under( int $choices ): string {
		return "\n   +" . $choices . ' more choice' . ( $choices === 1 ? '' : 's' );
	}

	/** The last line when anything did not fit: how much, and where to read it. */
	private static function left_over( int $items, int $choices, string $number ): string {
		$parts = array();
		if ( $items > 0 ) {
			$parts[] = $items . ' more item' . ( $items === 1 ? '' : 's' );
		}
		if ( $choices > 0 ) {
			$parts[] = $choices . ' more choice' . ( $choices === 1 ? '' : 's' );
		}
		return $parts ? "\n... " . implode( ' and ', $parts ) . ' on website order #' . $number : '';
	}

	/**
	 * The body of POST /orders. $total_cents is the total Streamline quoted for the
	 * generic items, so the push always agrees with Streamline's own pricing and tax.
	 *
	 * @param array{number:string, total_cents:int, customer_name:string, customer_email:string, customer_phone:string, transaction_id:string, auth_code:string, card_brand:string, last4:string, lines:array, customer_note:string} $order
	 * @param array<int, array{variant_id:int, quantity:int}> $items
	 * @param array<string, mixed>|null $card card_payment(), for Card (Streamline): Streamline charges it
	 * @return array<string, mixed>
	 */
	public static function order_body( array $order, array $items, int $total_cents, int $instructions_limit = self::INSTRUCTIONS_LIMIT, ?array $card = null ): array {
		$payment = $card ?? array(
			'type'          => 'external',
			'amount_cents'  => $total_cents,
			'label'         => self::payment_label( $order['gateway_id'] ?? '', $order['gateway_title'] ?? '' ),
			'authorization' => self::cut( $order['auth_code'] !== '' ? $order['auth_code'] : $order['transaction_id'], 64 ),
			'reference'     => self::cut( $order['transaction_id'], 100 ),
		);
		if ( $card === null && $order['card_brand'] !== '' ) {
			$payment['card_brand'] = self::cut( $order['card_brand'], 20 );
		}
		if ( $card === null && preg_match( '/^\d{4}$/', $order['last4'] ) ) {
			$payment['last4'] = $order['last4'];
		}

		return array(
			'items'                => $items,
			'customer_name'        => self::cut( $order['customer_name'] !== '' ? $order['customer_name'] : 'Website customer', 255 ),
			'customer_email'       => $order['customer_email'],
			'customer_phone'       => self::cut( $order['customer_phone'], 40 ),
			'order_type'           => 'pickup',
			'special_instructions' => self::instructions( $order, $total_cents, $instructions_limit ),
			'expected_total_cents' => $total_cents,
			'external_reference'   => self::cut( 'WEB-' . $order['number'], 100 ),
			'notify_customer'      => false,
			'payments'             => array( $payment ),
		) + self::placed_field( (string) ( $order['placed_at'] ?? '' ) );
	}

	/**
	 * The card payment for Card (Streamline): the single-use token from Datacap's frame, for
	 * what the order costs. The billing postal code goes with it for the issuer's address
	 * check when it has a shape Streamline takes.
	 *
	 * A token from Datacap's Apple Pay client is the same kind of token, sent with
	 * `wallet: apple_pay` so Streamline records the payment as Apple Pay.
	 *
	 * @return array{type:string, amount_cents:int, token:string, billing_zip?:string, wallet?:string}
	 */
	public static function card_payment( int $amount_cents, string $token, string $postcode = '', string $wallet = '' ): array {
		$payment = array( 'type' => 'card', 'amount_cents' => $amount_cents, 'token' => $token );
		$zip     = self::billing_zip( $postcode );
		if ( $zip !== null ) {
			$payment['billing_zip'] = $zip;
		}
		if ( $wallet === self::WALLET_APPLE_PAY ) {
			$payment['wallet'] = self::WALLET_APPLE_PAY;
		}
		return $payment;
	}

	/** A billing postal code as Streamline takes it (3 to 10 letters, digits, spaces or dashes), or null. */
	public static function billing_zip( string $postcode ): ?string {
		$zip = strtoupper( trim( $postcode ) );
		return preg_match( '/^[A-Z0-9][A-Z0-9 -]{1,8}[A-Z0-9]$/', $zip ) === 1 ? $zip : null;
	}

	/**
	 * What Streamline's answer to a card payment means at checkout:
	 *   paid         the ticket is paid; the card that paid it, when Streamline names it
	 *   not_charged  the ticket stands open and unpaid; the customer can try another card
	 *   refused      nothing was placed or charged (store closed, prices changed, not set up)
	 *   unknown      no answer: the same request must be sent again before anything new
	 * `message` is for the customer, `detail` for the order note.
	 *
	 * @param array{status:int, body:array} $result
	 * @return array{state:string, ticket:string, message:string, detail:string, card_brand:string, last4:string}
	 */
	public static function card_outcome( array $result ): array {
		$status = (int) $result['status'];
		$body   = is_array( $result['body'] ) ? $result['body'] : array();
		$error  = (string) ( $body['error'] ?? '' );
		$reason = (string) ( $body['reason'] ?? '' );
		$order  = is_array( $body['data'] ?? null ) ? $body['data'] : ( is_array( $body['order'] ?? null ) ? $body['order'] : array() );
		$out    = array(
			'state'      => 'refused',
			'ticket'     => (string) ( $order['ticket_number'] ?? '' ),
			'message'    => '',
			'detail'     => trim( $status . ' ' . $error . ( $reason !== '' ? ' (' . $reason . ')' : '' ) . ' ' . ( $body['message'] ?? '' ) ),
			'card_brand' => '',
			'last4'      => '',
		);

		if ( $out['ticket'] !== '' && ( $order['payment_status'] ?? '' ) === 'paid' ) {
			foreach ( array_reverse( (array) ( $order['payments'] ?? array() ) ) as $payment ) {
				if ( is_array( $payment ) && ( $payment['type'] ?? '' ) === 'card' && ! empty( $payment['approved'] ) && empty( $payment['voided'] ) ) {
					$out['card_brand'] = (string) ( $payment['card_brand'] ?? '' );
					$out['last4']      = preg_match( '/^\d{4}$/', (string) ( $payment['last4'] ?? '' ) ) ? (string) $payment['last4'] : '';
					break;
				}
			}
			return array( 'state' => 'paid' ) + $out;
		}
		if ( $error === 'card_not_charged' && $out['ticket'] !== '' ) {
			$out['state']   = 'not_charged';
			$out['message'] = $reason === 'declined'
				? 'Your card was declined. Please try another card.'
				: (string) ( $body['message'] ?? '' );
			if ( $out['message'] === '' ) {
				$out['message'] = 'Your card was not charged. Please try again.';
			}
			return $out;
		}
		if ( $status === 0 || $status === 429 || $status >= 500 || in_array( $error, array( 'idempotency_in_progress', 'payment_in_progress' ), true ) ) {
			$out['state']   = 'unknown';
			$out['message'] = 'We could not confirm your payment. Please wait a moment and place the order again; your card will not be charged twice.';
			return $out;
		}
		if ( $out['ticket'] !== '' && ( $status === 200 || $status === 201 ) ) {
			// Placed but not paid, without saying why: the ticket waits for another card.
			$out['state']   = 'not_charged';
			$out['message'] = 'Your card was not charged. Please try again.';
			return $out;
		}
		switch ( $error ) {
			case 'store_closed':
				// Streamline's own words, from the store's hours ("Online ordering opens at 11:00 AM").
				$out['message'] = (string) ( $body['message'] ?? '' );
				if ( $out['message'] === '' ) {
					$out['message'] = 'The store is not taking online orders right now.';
				}
				break;
			case 'online_ordering_off':
				$out['message'] = 'The store is not taking online orders right now.';
				break;
			case 'total_mismatch':
			case 'amount_mismatch':
			case 'order_changed':
				$out['message'] = 'Prices changed since this page loaded. Please review your order and place it again.';
				break;
			default:
				$out['message'] = 'Card payment is not available for this order right now. Please choose another payment method, or contact the store.';
		}
		return $out;
	}

	/**
	 * Whether Card (Streamline) can be offered, from a GET /account answer: the key must be
	 * allowed to charge cards (`payments.card`) and the store must take cards in Datacap's
	 * frame, which is when Streamline sends `payments.card_form`. `problem` says what to
	 * change, for the merchant. The frame's script must be Datacap's own, over https.
	 *
	 * @param array{status:int, body:array} $account
	 * `apple_pay` is what the Apple Pay button needs, when the store has an Apple Pay merchant
	 * ID; `domain_file_url` is the Datacap file this website serves for Apple's domain check.
	 *
	 * @return array{ready:bool, problem:string, form:array{environment:string, token_key:string, token_script_url:string}|null, apple_pay:array{merchant_id:string, merchant_name:string, script_url:string}|null, domain_file_url:string}
	 */
	public static function card_readiness( bool $has_secret, array $account ): array {
		$domain_file = (int) ( $account['status'] ?? 0 ) === 200 ? self::apple_pay_domain_file_url( $account['body'] ?? array() ) : self::APPLE_PAY_DOMAIN_FILE;
		$not         = static function ( string $reason, string $problem, ?bool $account_ready = null, array $missing = array() ) use ( $domain_file ): array {
			return array( 'ready' => false, 'reason' => $reason, 'problem' => $problem, 'account_ready' => $account_ready, 'missing' => $missing, 'form' => null, 'apple_pay' => null, 'domain_file_url' => $domain_file );
		};
		if ( ! $has_secret ) {
			return $not( 'no_key', 'Connect Streamline first (WooCommerce, Streamline, Settings).' );
		}
		if ( (int) $account['status'] !== 200 ) {
			return $not( 'unreachable', 'Streamline could not be reached (' . (int) $account['status'] . '). Checked again in a minute.' );
		}
		$data     = is_array( $account['body']['data'] ?? null ) ? $account['body']['data'] : array();
		$payments = is_array( $data['payments'] ?? null ) ? $data['payments'] : array();
		$missing  = isset( $payments['card_missing'] ) && is_array( $payments['card_missing'] ) ? array_values( array_map( 'strval', $payments['card_missing'] ) ) : null;
		if ( $missing === null && empty( $payments['card_available'] ) ) {
			// A Streamline from before card_missing: Pay API credentials are all it says.
			$missing = array( 'api_key' );
		}
		if ( $missing ) {
			return $not( 'account_not_set_up', self::card_setup_problem( $missing ), false, $missing );
		}
		if ( ! in_array( 'payments.card', (array) ( $data['key']['permissions'] ?? array() ), true ) ) {
			return $not( 'key_not_allowed', 'Your Streamline account can take cards online, but this website\'s key may not charge them. In Streamline (Online Center, Website & API), tick "Charge cards" on its key.', true );
		}
		$form   = $payments['card_form'] ?? null;
		$script = is_array( $form ) ? (string) ( $form['token_script_url'] ?? '' ) : '';
		if ( ! is_array( $form ) || (string) ( $form['token_key'] ?? '' ) === '' ) {
			return $not( 'account_not_set_up', 'The store is not taking cards online yet. In Streamline (Online Center, Payments), turn on online card payment with Datacap.', false );
		}
		if ( ! self::is_datacap_https( $script ) ) {
			return $not( 'script_not_datacap', 'Streamline named a card form script that is not Datacap\'s, so it is not loaded.', true );
		}
		return array(
			'ready'         => true,
			'reason'        => 'ready',
			'problem'       => '',
			'account_ready' => true,
			'missing'       => array(),
			'form'          => array(
				'environment'      => (string) ( $form['environment'] ?? '' ),
				'token_key'        => (string) $form['token_key'],
				'token_script_url' => $script,
			),
			'apple_pay'       => self::apple_pay_from( $payments['apple_pay'] ?? null ),
			'domain_file_url' => $domain_file,
		);
	}

	/**
	 * What the Apple Pay button needs, from GET /account's `payments.apple_pay`, or null:
	 * Streamline sends it while the store's e-commerce account has an Apple Pay merchant
	 * ID. Datacap's wallet client must come from Datacap, over https.
	 *
	 * @param mixed $apple_pay
	 * @return array{merchant_id:string, merchant_name:string, script_url:string}|null
	 */
	public static function apple_pay_from( $apple_pay ): ?array {
		if ( ! is_array( $apple_pay ) ) {
			return null;
		}
		$merchant_id = trim( (string) ( $apple_pay['merchant_id'] ?? '' ) );
		$script      = (string) ( $apple_pay['script_url'] ?? '' );
		if ( $merchant_id === '' || ! self::is_datacap_https( $script ) ) {
			return null;
		}
		return array(
			'merchant_id'   => $merchant_id,
			'merchant_name' => trim( (string) ( $apple_pay['merchant_name'] ?? '' ) ),
			'script_url'    => $script,
		);
	}

	/**
	 * Datacap's domain-verification file for this website, as GET /account names it (its
	 * test file for a certification account), else the live one. Only a file at Datacap's
	 * own wallet hosts is taken. The file is needed before the Apple Pay merchant ID
	 * exists, since Datacap issues that ID once the domain is verified.
	 *
	 * @param mixed $body
	 */
	public static function apple_pay_domain_file_url( $body ): string {
		$named = is_array( $body ) ? (string) ( $body['data']['payments']['apple_pay']['domain_file_url'] ?? '' ) : '';
		$parts = parse_url( $named );
		$host  = strtolower( (string) ( $parts['host'] ?? '' ) );
		if ( ( $parts['scheme'] ?? '' ) === 'https' && in_array( $host, array( 'wallet.dcap.com', 'wallet-cert.dcap.com' ), true )
			&& ( $parts['path'] ?? '' ) === self::APPLE_PAY_DOMAIN_PATH && ! isset( $parts['query'] ) && ! isset( $parts['port'] ) ) {
			return 'https://' . $host . self::APPLE_PAY_DOMAIN_PATH;
		}
		return self::APPLE_PAY_DOMAIN_FILE;
	}

	/** Whether a request is for the domain-verification file: the path alone, at the site's root, any query ignored. */
	public static function is_apple_pay_domain_request( string $request_uri ): bool {
		$path = (string) parse_url( $request_uri, PHP_URL_PATH );
		return rtrim( $path, '/' ) === self::APPLE_PAY_DOMAIN_PATH;
	}

	/**
	 * Whether a body fetched from Datacap looks like the verification file, and not an
	 * error page: plain text of a sensible size.
	 */
	public static function is_apple_pay_domain_file( string $body ): bool {
		$length = strlen( $body );
		return $length >= 64 && $length <= 65536 && stripos( $body, '<html' ) === false && stripos( $body, '<!doctype' ) === false;
	}

	/** A script on Datacap's own hosts, over https. */
	private static function is_datacap_https( string $url ): bool {
		$host = strtolower( (string) parse_url( $url, PHP_URL_HOST ) );
		return strpos( $url, 'https://' ) === 0 && ( $host === 'dcap.com' || substr( $host, -9 ) === '.dcap.com' );
	}

	/**
	 * Why the Streamline account can't take cards online, from what it names as missing, and
	 * where to fix it.
	 *
	 * @param array<int, string> $missing online_payment_off, gateway_unsupported, ecommerce_merchant, api_key, token_key
	 */
	public static function card_setup_problem( array $missing ): string {
		$credentials = array();
		foreach ( array( 'ecommerce_merchant' => 'e-commerce merchant ID', 'api_key' => 'Pay API key', 'token_key' => 'token key' ) as $code => $name ) {
			if ( in_array( $code, $missing, true ) ) {
				$credentials[] = $name;
			}
		}
		$off = in_array( 'online_payment_off', $missing, true );
		if ( in_array( 'gateway_unsupported', $missing, true ) ) {
			return 'Card (Streamline) is not an option: your Streamline account\'s card processor is not Datacap.';
		}
		if ( $credentials ) {
			$last = array_pop( $credentials );
			$list = $credentials ? implode( ', ', $credentials ) . ' and ' . $last : $last;
			return 'Card (Streamline) is not an option yet: your Streamline account has no Datacap online credentials configured (' . $list . '). Add them' . ( $off ? ' and switch on online card payment' : '' ) . ' in Streamline (Online Center, Payments).';
		}
		return 'Card (Streamline) is not an option yet: online card payment is switched off for your Streamline account. Switch it on in Streamline (Online Center, Payments).';
	}

	/** The Streamline script for the API it talks to: dev.stlpos.com uses the dev build, everything else the release. */
	public static function sdk_url_for( string $api_host ): string {
		$host = strtolower( $api_host );
		$dev  = $host === 'dev.stlpos.com' || substr( $host, -15 ) === '.dev.stlpos.com';
		return 'https://' . ( $dev ? 'js.dev.stlpos.com' : 'js.stlpos.com' ) . '/v1/store.js';
	}

	/**
	 * When the customer placed the order, read from WooCommerce's own time (ISO 8601 with
	 * the site's offset), or null when there is none. Streamline shows it on the registers,
	 * because an order held until the store opens arrives hours after it was placed.
	 */
	public static function placed_at( string $iso ): ?DateTimeImmutable {
		if ( preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(Z|[+-]\d{2}:\d{2})$/', $iso ) !== 1 ) {
			return null;
		}
		$time = DateTimeImmutable::createFromFormat( DATE_ATOM, str_replace( 'Z', '+00:00', $iso ) );
		return $time instanceof DateTimeImmutable ? $time : null;
	}

	/**
	 * The order request's placed_at, or nothing: a Streamline before its update ignores
	 * the field, and an order with no time of its own is placed when it arrives.
	 *
	 * @return array<string, string>
	 */
	public static function placed_field( string $iso ): array {
		$time = self::placed_at( $iso );
		return $time === null ? array() : array( 'placed_at' => $time->format( DATE_ATOM ) );
	}

	/**
	 * The order limits in a GET /account answer, each one this plugin's own where the
	 * answer has none (a Streamline before its update, or one that could not be asked).
	 * Special instructions never go below the 1,000 every Streamline takes.
	 *
	 * @param array<string, mixed> $account
	 * @return array{special_instructions:int, modifier_groups_per_line:int, choices_per_group:int}
	 */
	public static function published_limits( array $account ): array {
		$published = is_array( $account['data']['limits'] ?? null ) ? $account['data']['limits'] : array();
		$pick      = static function ( string $key, int $fallback ) use ( $published ): int {
			return isset( $published[ $key ] ) && is_int( $published[ $key ] ) && $published[ $key ] > 0 ? $published[ $key ] : $fallback;
		};
		return array(
			'special_instructions'     => max( self::INSTRUCTIONS_LIMIT, $pick( 'special_instructions', self::INSTRUCTIONS_LIMIT ) ),
			'modifier_groups_per_line' => $pick( 'modifier_groups_per_line', self::MAX_MODIFIER_GROUPS ),
			'choices_per_group'        => $pick( 'choices_per_group', self::MAX_GROUP_CHOICES ),
		);
	}

	/**
	 * The store's time zone as Streamline publishes it in GET /account ("America/Denver"),
	 * or '' when it publishes none PHP knows. The notes say when an order was placed in
	 * the store's time: the website's own zone can differ (WordPress is often left on UTC).
	 *
	 * @param array<string, mixed> $account
	 */
	public static function store_timezone( array $account ): string {
		$zone = $account['data']['site']['timezone'] ?? '';
		return is_string( $zone ) && in_array( $zone, DateTimeZone::listIdentifiers(), true ) ? $zone : '';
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

	/** A saved setting, or its default when the screen has never saved it. */
	public static function setting( string $key, $default ) {
		$saved = get_option( self::OPTION, array() );
		return is_array( $saved ) && array_key_exists( $key, $saved ) ? $saved[ $key ] : $default;
	}

	/** Settings -> Send paid orders to the registers. On unless switched off. */
	public static function enabled(): bool {
		return (bool) self::setting( 'enabled', true );
	}

	/** Settings -> Install updates automatically. On unless switched off. */
	public static function auto_update(): bool {
		return (bool) self::setting( 'auto_update', true );
	}

	public static function queue( $order_id ): void {
		if ( ! self::enabled() ) {
			return;
		}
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

		Streamline_Card_Charge::cancel_unpaid_ticket( $order );

		$prepared = self::prepare( $order );
		$plain    = $prepared['plain'];
		if ( isset( $prepared['final'] ) ) {
			self::give_up( $order, $plain, $prepared['final'] );
			return;
		}
		if ( isset( $prepared['failure'] ) ) {
			self::failed( $order, $plain, $prepared['failure'], $attempt );
			return;
		}
		$items  = $prepared['items'];
		$total  = $prepared['total'];
		$limits = $prepared['limits'];

		$body   = Streamline_Order_Payload::order_body( $plain, $items, $total, $limits['special_instructions'] );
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
	 * The order as Streamline will take it: every line matched to a register item or its
	 * Website copy, with the customer's choices, and Streamline's total for it. `failure`
	 * is a quote Streamline refused (the caller decides whether to retry); `final` is a
	 * reason the order can never go in as it is.
	 *
	 * @return array{plain:array, items?:array, total?:int, limits?:array, failure?:array{status:int, body:array}, final?:string}
	 */
	public static function prepare( WC_Order $order ): array {
		$plain                   = self::describe( $order );
		$account                 = self::account();
		$limits                  = Streamline_Order_Payload::published_limits( $account );
		$plain['store_timezone'] = Streamline_Order_Payload::store_timezone( $account );
		$items                   = Streamline_Order_Payload::items_for_lines( $plain['lines'], self::item_map(), $limits );
		$items                   = Streamline_Order_Payload::exact_items( $plain['lines'], $items, self::quote_each_mapped( $items ) );
		$quote                   = self::call( 'POST', '/quote', array( 'order_type' => 'pickup', 'items' => $items ) );

		$unmatched = in_array( (string) ( $quote['body']['error'] ?? '' ), array( 'item_unavailable', 'item_not_found', 'sku_not_found', 'sku_ambiguous' ), true );
		if ( $unmatched && defined( 'STREAMLINE_DOLLAR_VARIANT_ID' ) && defined( 'STREAMLINE_CENT_VARIANT_ID' ) ) {
			try {
				$items = Streamline_Order_Payload::items_for_amount( $plain['total_cents'], (int) STREAMLINE_DOLLAR_VARIANT_ID, (int) STREAMLINE_CENT_VARIANT_ID );
			} catch ( InvalidArgumentException $e ) {
				return array( 'plain' => $plain, 'final' => $e->getMessage() );
			}
			$quote = self::call( 'POST', '/quote', array( 'order_type' => 'pickup', 'items' => $items ) );
		}
		if ( $quote['status'] !== 200 ) {
			return array( 'plain' => $plain, 'failure' => $quote );
		}
		return array(
			'plain'  => $plain,
			'items'  => $items,
			'total'  => (int) ( $quote['body']['data']['total_cents'] ?? 0 ),
			'limits' => $limits,
		);
	}

	/**
	 * What this Streamline publishes in GET /account (its order limits and the store's
	 * time zone), or nothing when it cannot be asked. Asked on every order, so a
	 * Streamline update counts at once.
	 *
	 * @return array<string, mixed>
	 */
	public static function account(): array {
		$account = self::call( 'GET', '/account', array() );
		return $account['status'] === 200 && is_array( $account['body'] ) ? $account['body'] : array();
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
				$options[ trim( wp_strip_all_tags( html_entity_decode( (string) $meta->display_key ) ) ) ] = trim( wp_strip_all_tags( html_entity_decode( (string) $meta->display_value ) ) );
			}
			$lines[] = array(
				'quantity' => (int) $item->get_quantity(),
				'name'     => $item->get_name(),
				'sku'          => Streamline_Order_Payload::sku_for( (int) $item->get_product_id(), (int) $item->get_variation_id() ),
				'product_id'   => (int) $item->get_product_id(),
				'variation_id' => (int) $item->get_variation_id(),
				'list_cents'   => (int) round( ( (float) $item->get_subtotal() + (float) $item->get_subtotal_tax() ) * 100 ),
				'options'  => $options,
				'choices'  => self::choices_of( $item ),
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
			'placed_at'      => $order->get_date_created() ? $order->get_date_created()->format( DATE_ATOM ) : '',
		);
	}

	/**
	 * The customer's choices on one order line, for its add-ons: Advanced Product Fields'
	 * own record when it is there, otherwise the line's visible meta (any add-on plugin),
	 * less the variation's attributes, which name the variant rather than an add-on.
	 *
	 * @return array<int, array{group:string, choices?:array<int, string>, text?:string}>
	 */
	private static function choices_of( $item ): array {
		if ( ! $item instanceof WC_Order_Item_Product ) {
			return array();
		}
		$wapf = $item->get_meta( '_wapf_meta' );
		if ( is_array( $wapf ) && $wapf ) {
			$product = $item->get_product();
			$parent  = $product && $product->get_parent_id() ? wc_get_product( $product->get_parent_id() ) : $product;
			return Streamline_Order_Payload::choices_from_wapf( $wapf, $parent ? Streamline_Menu::wapf_fields( $parent ) : array() );
		}
		$attributes = array();
		$variation  = $item->get_variation_id() ? wc_get_product( $item->get_variation_id() ) : null;
		if ( $variation instanceof WC_Product_Variation ) {
			$attributes = array_keys( $variation->get_variation_attributes( false ) );
		}
		$out = array();
		foreach ( $item->get_formatted_meta_data( '_', true ) as $meta ) {
			if ( in_array( (string) $meta->key, $attributes, true ) ) {
				continue;
			}
			$group = trim( wp_strip_all_tags( html_entity_decode( (string) $meta->display_key ) ) );
			$value = trim( wp_strip_all_tags( html_entity_decode( (string) $meta->display_value ) ) );
			if ( $group !== '' && $value !== '' ) {
				$out[] = array( 'group' => $group, 'choices' => Streamline_Order_Payload::split_choices( $value ) );
			}
		}
		return $out;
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
		$args = array(
			'method'  => $method,
			'headers' => $headers,
			'timeout' => 15,
		);
		if ( $method !== 'GET' ) {
			$args['body'] = wp_json_encode( $body );
		}
		$response = wp_remote_request( self::api_base() . $path, $args );
		if ( is_wp_error( $response ) ) {
			return array( 'status' => 0, 'body' => array( 'message' => $response->get_error_message() ) );
		}
		$decoded = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		return array( 'status' => (int) wp_remote_retrieve_response_code( $response ), 'body' => is_array( $decoded ) ? $decoded : array() );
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
		// Before WordPress asks plugins for updates on this screen (its own hook runs at 10).
		add_action( 'load-update-core.php', array( self::class, 'forget_on_force_check' ), 1, 0 );
		add_filter( 'auto_update_plugin', array( self::class, 'auto_update' ), 20, 2 );
	}

	/**
	 * Dashboard -> Updates -> Check again looks for a new release right away instead of
	 * waiting out the cached answer, so a release published minutes ago shows at once.
	 */
	public static function forget_on_force_check(): void {
		if ( self::wants_fresh_check( $_GET ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only flag, WordPress's own link
			self::forget();
		}
	}

	/** @param array<string, mixed> $query */
	public static function wants_fresh_check( array $query ): bool {
		return ! empty( $query['force-check'] );
	}

	/**
	 * WordPress installs this plugin's updates unattended while Settings -> Install updates
	 * automatically is on. Other plugins are left to their own setting.
	 *
	 * @param bool|null $update
	 * @param object    $item
	 * @return bool|null
	 */
	public static function auto_update( $update, $item ) {
		if ( ! is_object( $item ) || ( $item->plugin ?? '' ) !== plugin_basename( __FILE__ ) ) {
			return $update;
		}
		return Streamline_Order_Push::auto_update();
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

require_once __DIR__ . '/includes/class-streamline-menu.php';
require_once __DIR__ . '/includes/class-streamline-card.php';
require_once __DIR__ . '/includes/class-streamline-checks.php';
if ( function_exists( 'add_action' ) ) {
	require_once __DIR__ . '/includes/class-streamline-admin.php';
	require_once __DIR__ . '/includes/class-streamline-apple-pay.php';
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
	// Datacap's Apple Pay domain file at /.well-known/, for Apple's domain check.
	Streamline_Apple_Pay_Domain::register();
	// WooCommerce's payment method base class exists only once WooCommerce has loaded.
	add_action(
		'plugins_loaded',
		static function (): void {
			if ( class_exists( 'WC_Payment_Gateway' ) ) {
				require_once __DIR__ . '/includes/class-streamline-card-gateway.php';
				Streamline_Card_Gateway::register();
			}
		},
		20
	);
	// Always: the screen's REST routes are served outside wp-admin; its menu and
	// assets hooks only ever fire inside it.
	Streamline_Admin::register();
	Streamline_Payment_Checks::register();
	register_deactivation_hook( __FILE__, array( 'Streamline_Payment_Checks', 'unschedule' ) );
}
