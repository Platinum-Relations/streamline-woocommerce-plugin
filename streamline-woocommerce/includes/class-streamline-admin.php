<?php
/**
 * WooCommerce -> Streamline: the plugin's screen (Overview, Items, Settings, Help) and the
 * small REST API it calls. The browser never sees the secret key: every call to Streamline
 * goes through these endpoints, which run as the signed-in shop manager.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Streamline_Admin {

	const PAGE          = 'streamline-woocommerce';
	const NS            = 'streamline/v1';
	const REGISTER_KEY  = 'streamline_register_items';
	const REGISTER_TTL  = 600;
	const CATALOG_PAGES = 5;
	const QUOTE_LIMIT   = 60;

	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ), 60 );
		add_action( 'admin_enqueue_scripts', array( self::class, 'assets' ) );
		add_action( 'rest_api_init', array( self::class, 'routes' ) );
		add_filter( 'plugin_action_links_' . self::basename(), array( self::class, 'action_links' ) );
	}

	public static function basename(): string {
		return plugin_basename( dirname( __DIR__ ) . '/streamline-woocommerce.php' );
	}

	public static function version(): string {
		$data = get_file_data( dirname( __DIR__ ) . '/streamline-woocommerce.php', array( 'Version' => 'Version' ) );
		return (string) ( $data['Version'] ?? '' );
	}

	/** @param array<string, string> $links */
	public static function action_links( $links ): array {
		$links = is_array( $links ) ? $links : array();
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'admin.php?page=' . self::PAGE ) ) . '">Open</a>' );
		return $links;
	}

	public static function menu(): void {
		add_submenu_page( 'woocommerce', 'Streamline', 'Streamline', 'manage_woocommerce', self::PAGE, array( self::class, 'page' ) );
	}

	public static function page(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		echo '<div id="streamline-app" class="stl-root"><noscript>This screen needs JavaScript.</noscript></div>';
	}

	public static function assets( $hook ): void {
		if ( (string) $hook !== 'woocommerce_page_' . self::PAGE ) {
			return;
		}
		$base    = plugins_url( 'assets/', dirname( __DIR__ ) . '/streamline-woocommerce.php' );
		$version = self::version();
		wp_enqueue_style( 'streamline-admin', $base . 'admin.css', array(), $version );
		wp_enqueue_script( 'streamline-admin', $base . 'admin.js', array(), $version, true );
		wp_add_inline_script( 'streamline-admin', 'window.STREAMLINE_BOOT = ' . wp_json_encode( self::boot() ) . ';', 'before' );
	}

	/** What the screen needs on first paint. Streamline's side is fetched afterwards, so a slow network never blanks the page. */
	private static function boot(): array {
		$secret       = Streamline_Order_Push::secret();
		$connected_at = (int) Streamline_Order_Push::setting( 'connected_at', 0 );
		if ( $secret !== '' && $connected_at === 0 ) {
			// A site connected before this setting existed: every order it has tried to send
			// carries attempts, so only orders paid before the connection read as "before".
			$saved                 = get_option( Streamline_Order_Push::OPTION, array() );
			$saved                 = is_array( $saved ) ? $saved : array();
			$saved['connected_at'] = time();
			update_option( Streamline_Order_Push::OPTION, $saved, false );
			$connected_at = (int) $saved['connected_at'];
		}
		$orders       = array();
		foreach ( wc_get_orders( array( 'limit' => 8, 'orderby' => 'date', 'order' => 'DESC', 'status' => array( 'processing', 'completed', 'on-hold' ) ) ) as $order ) {
			$paid_at  = $order->get_date_paid() ?: $order->get_date_created();
			$orders[] = array(
				'number'      => (string) $order->get_order_number(),
				'total_cents' => (int) round( (float) $order->get_total() * 100 ),
				'paid_at'     => $paid_at ? $paid_at->getTimestamp() : 0,
				'ticket'      => (string) $order->get_meta( Streamline_Order_Push::META_TICKET ),
				'attempts'    => (int) $order->get_meta( Streamline_Order_Push::META_ATTEMPTS ),
				'url'         => $order->get_edit_order_url(),
			);
		}
		return array(
			'rest'         => esc_url_raw( rest_url( self::NS . '/' ) ),
			'nonce'        => wp_create_nonce( 'wp_rest' ),
			'version'      => self::version(),
			'site'         => array( 'name' => html_entity_decode( get_bloginfo( 'name' ), ENT_QUOTES, 'UTF-8' ), 'host' => (string) wp_parse_url( home_url(), PHP_URL_HOST ) ),
			'settings'     => self::settings_view(),
			'products'     => Streamline_Menu::products(),
			'matches'      => (object) Streamline_Order_Push::item_map(),
			'orders'       => $orders,
			'connected_at' => $connected_at,
			'has_key'      => $secret !== '',
			'payments'     => self::payments_view(),
		);
	}

	/**
	 * The Payments & security panel: each payment method switched on and how it takes a
	 * card, the findings, and Card (Streamline). All of it read from this website; whether
	 * Streamline can take cards arrives with the status call.
	 */
	private static function payments_view(): array {
		$methods = array();
		foreach ( Streamline_Payment_Checks::enabled_gateways() as $gateway ) {
			$entry     = Streamline_Payment_Checks::entry( $gateway['id'] );
			$methods[] = array( 'id' => $gateway['id'], 'title' => $gateway['title'], 'kind' => $entry['kind'], 'how' => $entry['how'] );
		}
		$findings = array();
		foreach ( Streamline_Payment_Checks::current() as $finding ) {
			$finding['url'] = $finding['action'] ? admin_url( $finding['action']['path'] ) : '';
			$findings[]     = $finding;
		}
		return array(
			'methods'       => $methods,
			'findings'      => $findings,
			'card_on'       => in_array( Streamline_Order_Payload::CARD_GATEWAY, array_column( $methods, 'id' ), true ),
			'card_settings' => admin_url( 'admin.php?page=wc-settings&tab=checkout&section=' . Streamline_Order_Payload::CARD_GATEWAY ),
		);
	}

	private static function settings_view(): array {
		$secret = Streamline_Order_Push::secret();
		return array(
			'enabled'        => Streamline_Order_Push::enabled(),
			'auto_update'    => Streamline_Order_Push::auto_update(),
			'api_base'       => Streamline_Order_Push::api_base(),
			'api_base_fixed' => defined( 'STREAMLINE_API_BASE' ) && STREAMLINE_API_BASE !== '',
			'key_masked'     => Streamline_Order_Push::masked( $secret ),
			'key_fixed'      => defined( 'STREAMLINE_SECRET_KEY' ) && STREAMLINE_SECRET_KEY !== '',
		);
	}

	public static function routes(): void {
		$can  = static function (): bool {
			return current_user_can( 'manage_woocommerce' );
		};
		$both = array( 'GET', 'POST' );
		register_rest_route( self::NS, '/status', array( 'methods' => 'GET', 'callback' => array( self::class, 'status' ), 'permission_callback' => $can ) );
		register_rest_route( self::NS, '/register', array( 'methods' => $both, 'callback' => array( self::class, 'register_items' ), 'permission_callback' => $can ) );
		register_rest_route( self::NS, '/match', array( 'methods' => 'POST', 'callback' => array( self::class, 'match' ), 'permission_callback' => $can ) );
		register_rest_route( self::NS, '/price', array( 'methods' => 'POST', 'callback' => array( self::class, 'price' ), 'permission_callback' => $can ) );
		register_rest_route( self::NS, '/lookup', array( 'methods' => 'POST', 'callback' => array( self::class, 'lookup' ), 'permission_callback' => $can ) );
		register_rest_route( self::NS, '/option-groups', array( 'methods' => 'POST', 'callback' => array( self::class, 'option_groups' ), 'permission_callback' => $can ) );
		register_rest_route( self::NS, '/settings', array( 'methods' => 'POST', 'callback' => array( self::class, 'save_settings' ), 'permission_callback' => $can ) );
	}

	/** Who the key belongs to, and whether online ordering is taking orders. */
	public static function status(): array {
		if ( Streamline_Order_Push::secret() === '' ) {
			return array( 'connected' => false, 'reason' => 'no_key' );
		}
		$account = Streamline_Order_Push::call( 'GET', '/account', array() );
		if ( $account['status'] === 200 && is_array( $account['body']['data'] ?? null ) ) {
			$card = Streamline_Card_Charge::remember_readiness( $account );
			unset( $card['form'] );
			Streamline_Payment_Checks::report();
			return array( 'connected' => true, 'account' => $account['body']['data'], 'card' => $card );
		}
		if ( $account['status'] === 401 ) {
			return array( 'connected' => false, 'reason' => 'key_refused' );
		}
		if ( $account['status'] === 0 ) {
			return array( 'connected' => false, 'reason' => 'unreachable', 'message' => (string) ( $account['body']['message'] ?? '' ) );
		}
		// A Streamline without /account yet: prove the key with a price instead.
		$map  = Streamline_Order_Push::item_map();
		$item = $map ? array( 'variant_id' => (int) reset( $map ), 'quantity' => 1 ) : null;
		if ( $item === null ) {
			$any  = wc_get_products( array( 'status' => 'publish', 'type' => array( 'simple' ), 'limit' => 1 ) );
			$item = $any ? array( 'sku' => Streamline_Order_Payload::sku_for( (int) $any[0]->get_id(), 0 ), 'quantity' => 1 ) : null;
		}
		$quote = $item ? Streamline_Order_Push::call( 'POST', '/quote', array( 'order_type' => 'pickup', 'items' => array( $item ) ) ) : array( 'status' => 0 );
		if ( (int) $quote['status'] === 200 ) {
			return array( 'connected' => true, 'account' => null );
		}
		$code = (string) ( $quote['body']['error'] ?? '' );
		return array( 'connected' => (int) $quote['status'] > 0 && (int) $quote['status'] !== 401, 'account' => null, 'reason' => $code );
	}

	/**
	 * The register items the website can be matched to, keyed by variant id: from the
	 * Streamline catalog when the key may read it, otherwise priced one by one for the
	 * items already matched.
	 */
	public static function register_items( WP_REST_Request $request ): array {
		$fresh  = (bool) $request->get_param( 'fresh' );
		$cached = $fresh ? false : get_transient( self::REGISTER_KEY );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$result = self::from_catalog();
		if ( $result === null ) {
			$result = self::from_quotes();
		}
		set_transient( self::REGISTER_KEY, $result, self::REGISTER_TTL );
		return $result;
	}

	/** @return array<string, mixed>|null null when the key cannot read the catalog */
	private static function from_catalog(): ?array {
		$variants = array();
		$products = array();
		for ( $page = 1; $page <= self::CATALOG_PAGES; $page++ ) {
			$response = Streamline_Order_Push::call( 'GET', '/catalog?per_page=200&page=' . $page, array() );
			if ( $response['status'] !== 200 ) {
				if ( $page === 1 ) {
					self::$catalog_status = (int) $response['status'];
					return null;
				}
				break;
			}
			$body = $response['body'];
			foreach ( (array) ( $body['products'] ?? $body['data']['products'] ?? array() ) as $product ) {
				$entry      = self::catalog_product( (array) $product );
				$products[] = $entry;
				foreach ( $entry['variants'] as $variant ) {
					$variants[ (string) $variant['variant_id'] ] = array(
						'product_id' => $entry['id'],
						'product'    => $entry['name'],
						'variant'    => $variant['label'],
						'price_cents' => $variant['price_cents'],
						'category'   => $entry['category'],
						'image'      => $entry['image'],
					);
				}
			}
			$more = (bool) ( $body['pagination']['has_more'] ?? $body['data']['pagination']['has_more'] ?? false );
			if ( ! $more ) {
				break;
			}
		}
		return array( 'source' => 'catalog', 'variants' => (object) $variants, 'products' => $products );
	}

	/** @var int The status of the last catalog read, so the screen can say why search is off. */
	private static int $catalog_status = 0;

	/** One catalog product, trimmed to what the screen draws. */
	private static function catalog_product( array $product ): array {
		$variants = array();
		$skus     = array();
		$all      = array_merge( array( $product['default_variant'] ?? null ), (array) ( $product['other_variants'] ?? array() ) );
		$single   = count( array_filter( $all ) ) === 1;
		foreach ( $all as $variant ) {
			if ( ! is_array( $variant ) ) {
				continue;
			}
			if ( (string) ( $variant['sku'] ?? '' ) !== '' ) {
				$skus[] = (string) $variant['sku'];
			}
			$labels = array();
			foreach ( (array) ( $variant['attributes'] ?? array() ) as $attribute ) {
				$labels[] = (string) ( $attribute['value_label'] ?? '' );
			}
			$label = implode( ', ', array_filter( $labels ) );
			if ( $label === '' && ! $single ) {
				$label = (string) ( $variant['name'] ?? '' );
			}
			$variants[] = array(
				'variant_id'  => (int) ( $variant['variant_id'] ?? 0 ),
				'label'       => $label,
				'price_cents' => (int) ( $variant['price_with_tax_cents'] ?? $variant['price_cents'] ?? 0 ),
			);
		}
		$groups = array();
		foreach ( (array) ( $product['axes'] ?? array() ) as $axis ) {
			if ( ! empty( $axis['required'] ) ) {
				continue;
			}
			$values = array();
			foreach ( (array) ( $axis['values'] ?? array() ) as $value ) {
				$values[] = (string) ( $value['label'] ?? $value['key'] ?? '' );
			}
			$groups[] = array( 'label' => (string) ( $axis['label'] ?? $axis['key'] ?? '' ), 'kind' => (string) ( $axis['input_kind'] ?? 'select' ), 'choices' => $values );
		}
		return array(
			'id'       => (int) ( $product['id'] ?? 0 ),
			'name'     => (string) ( $product['name'] ?? '' ),
			'category' => (string) ( $product['category']['name'] ?? '' ),
			'image'    => (string) ( $product['image'] ?? '' ),
			'variants' => $variants,
			'skus'     => $skus,
			'groups'   => $groups,
		);
	}

	/** The matched items, priced one by one, for a key without the catalog permission. */
	private static function from_quotes(): array {
		$variants = array();
		$count    = 0;
		foreach ( array_unique( array_values( Streamline_Order_Push::item_map() ) ) as $variant_id ) {
			if ( ++$count > self::QUOTE_LIMIT ) {
				break;
			}
			$found = self::quote_variant( (int) $variant_id );
			if ( $found !== null ) {
				$variants[ (string) $variant_id ] = $found;
			}
		}
		$reason = self::$catalog_status === 403 ? 'permission' : ( self::$catalog_status === 404 ? 'not_available' : 'unreachable' );
		return array( 'source' => 'quotes', 'reason' => $reason, 'variants' => (object) $variants, 'products' => array() );
	}

	/** @return array<string, mixed>|null */
	private static function quote_variant( int $variant_id ): ?array {
		$quote = Streamline_Order_Push::call( 'POST', '/quote', array( 'order_type' => 'pickup', 'items' => array( array( 'variant_id' => $variant_id, 'quantity' => 1 ) ) ) );
		if ( $quote['status'] !== 200 ) {
			return null;
		}
		$line = is_array( $quote['body']['data']['lines'][0] ?? null ) ? $quote['body']['data']['lines'][0] : array();
		return array(
			'product_id'  => (int) ( $line['product_id'] ?? 0 ),
			'product'     => (string) ( $line['name'] ?? $line['product_name'] ?? '' ),
			'variant'     => (string) ( $line['variant_name'] ?? '' ),
			'price_cents' => (int) ( $quote['body']['data']['total_cents'] ?? 0 ),
			'category'    => '',
			'image'       => '',
		);
	}

	/** Matches one website product or variation to a register item, or clears the match. */
	public static function match( WP_REST_Request $request ) {
		$website_id = (int) $request->get_param( 'website_id' );
		$variant_id = (int) $request->get_param( 'variant_id' );
		if ( $website_id < 1 || ! wc_get_product( $website_id ) ) {
			return new WP_Error( 'unknown_product', 'That website product no longer exists.', array( 'status' => 404 ) );
		}
		$saved = get_option( Streamline_Order_Push::OPTION, array() );
		$saved = is_array( $saved ) ? $saved : array();
		$map   = Streamline_Order_Push::item_map();
		if ( $variant_id > 0 ) {
			$map[ $website_id ] = $variant_id;
		} else {
			unset( $map[ $website_id ] );
		}
		$saved['map'] = $map;
		unset( $saved['map_text'] );
		update_option( Streamline_Order_Push::OPTION, $saved, false );
		return array( 'matches' => (object) $map );
	}

	/** The website price and Streamline's, one to three at a time, for the match panel. */
	public static function price( WP_REST_Request $request ) {
		$website = wc_get_product( (int) $request->get_param( 'website_id' ) );
		$variant = (int) $request->get_param( 'variant_id' );
		if ( ! $website || $variant < 1 ) {
			return new WP_Error( 'bad_request', 'Pick a website product and a register item.', array( 'status' => 400 ) );
		}
		$each = (int) round( (float) $website->get_price() * 100 );
		$rows = array();
		for ( $quantity = 1; $quantity <= 3; $quantity++ ) {
			$quote  = Streamline_Order_Push::call( 'POST', '/quote', array( 'order_type' => 'pickup', 'items' => array( array( 'variant_id' => $variant, 'quantity' => $quantity ) ) ) );
			$rows[] = array(
				'quantity'       => $quantity,
				'website_cents'  => $each * $quantity,
				'register_cents' => $quote['status'] === 200 ? (int) ( $quote['body']['data']['total_cents'] ?? 0 ) : null,
				'error'          => $quote['status'] === 200 ? '' : (string) ( $quote['body']['error'] ?? $quote['status'] ),
			);
		}
		return array( 'rows' => $rows );
	}

	/** A register item by its number, for a key that cannot search the catalog. */
	public static function lookup( WP_REST_Request $request ) {
		$found = self::quote_variant( (int) $request->get_param( 'variant_id' ) );
		if ( $found === null ) {
			return new WP_Error( 'not_found', 'Streamline has no item with that number that sells online.', array( 'status' => 404 ) );
		}
		return array( 'variant_id' => (int) $request->get_param( 'variant_id' ) ) + $found;
	}

	/**
	 * Adds the website product's choice groups to its register item, named as they are on
	 * the website, and to the product's Website copy, which an order uses instead of the
	 * register item when that item would price a few at a time a cent off. Without the
	 * groups the copy would receive the choices but have nowhere to keep them.
	 */
	public static function option_groups( WP_REST_Request $request ) {
		$product    = wc_get_product( (int) $request->get_param( 'website_id' ) );
		$product_id = (int) $request->get_param( 'product_id' );
		if ( ! $product || $product_id < 1 ) {
			return new WP_Error( 'bad_request', 'Pick a website product and a register item.', array( 'status' => 400 ) );
		}
		$groups = array();
		foreach ( Streamline_Menu::wapf_fields( $product ) as $field ) {
			$choices = array();
			foreach ( $field['choices'] as $choice ) {
				if ( ! in_array( $choice['label'], $choices, true ) ) {
					$choices[] = $choice['label'];
				}
			}
			$groups[] = array( 'label' => $field['label'], 'input_kind' => $field['kind'], 'choices' => $choices );
		}
		if ( ! $groups ) {
			return new WP_Error( 'no_choices', 'This product has no choices to add.', array( 'status' => 400 ) );
		}
		$result = Streamline_Order_Push::call( 'POST', '/catalog/products/' . $product_id . '/option-groups', array( 'groups' => $groups ) );
		if ( $result['status'] === 403 ) {
			return new WP_Error( 'permission', 'This website\'s key may not add option groups. In Streamline, open Online Center, Website & API, and give the key "Add option groups to items".', array( 'status' => 403 ) );
		}
		if ( $result['status'] !== 200 && $result['status'] !== 201 ) {
			return new WP_Error( 'streamline', trim( 'Streamline answered ' . $result['status'] . ' ' . (string) ( $result['body']['message'] ?? $result['body']['error'] ?? '' ) ), array( 'status' => 502 ) );
		}
		// The register item has its groups; a copy that cannot take them is not a failure.
		$copies = 0;
		foreach ( self::website_copies( $product ) as $copy_id ) {
			if ( $copy_id === $product_id ) {
				continue;
			}
			$copy = Streamline_Order_Push::call( 'POST', '/catalog/products/' . $copy_id . '/option-groups', array( 'groups' => $groups ) );
			if ( $copy['status'] === 200 || $copy['status'] === 201 ) {
				$copies++;
			}
		}
		delete_transient( self::REGISTER_KEY );
		return array( 'ok' => true, 'website_copies' => $copies );
	}

	/**
	 * The Streamline ids of a website product's Website copies: the items whose SKU is
	 * WEB-<id> for the product or any of its variations, the same SKUs an order names.
	 *
	 * @return array<int, int>
	 */
	private static function website_copies( WC_Product $product ): array {
		$skus = array( Streamline_Order_Payload::sku_for( (int) $product->get_id(), 0 ) );
		foreach ( $product->get_children() as $child ) {
			$skus[] = Streamline_Order_Payload::sku_for( (int) $product->get_id(), (int) $child );
		}
		$catalog = self::from_catalog();
		$ids     = array();
		foreach ( (array) ( $catalog['products'] ?? array() ) as $entry ) {
			if ( array_intersect( $skus, (array) ( $entry['skus'] ?? array() ) ) ) {
				$ids[] = (int) $entry['id'];
			}
		}
		return array_values( array_unique( $ids ) );
	}

	public static function save_settings( WP_REST_Request $request ) {
		$saved = get_option( Streamline_Order_Push::OPTION, array() );
		$saved = is_array( $saved ) ? $saved : array();
		foreach ( array( 'enabled', 'auto_update' ) as $flag ) {
			if ( $request->has_param( $flag ) ) {
				$saved[ $flag ] = (bool) $request->get_param( $flag );
			}
		}
		$base = trim( (string) $request->get_param( 'api_base' ) );
		if ( $base !== '' ) {
			if ( strpos( $base, 'https://' ) !== 0 ) {
				return new WP_Error( 'bad_address', 'The Streamline address must start with https://.', array( 'status' => 400 ) );
			}
			$saved['api_base'] = esc_url_raw( $base );
		}
		$secret = trim( (string) $request->get_param( 'secret' ) );
		if ( $secret !== '' ) {
			if ( ! preg_match( '/^sk_[A-Za-z0-9_\-]{16,}$/', $secret ) ) {
				return new WP_Error( 'bad_key', 'That does not look like a Streamline secret key. It starts with sk_.', array( 'status' => 400 ) );
			}
			$saved['secret'] = $secret;
			if ( empty( $saved['connected_at'] ) ) {
				$saved['connected_at'] = time();
			}
		}
		update_option( Streamline_Order_Push::OPTION, $saved, false );
		delete_transient( self::REGISTER_KEY );
		return array( 'settings' => self::settings_view() );
	}
}
