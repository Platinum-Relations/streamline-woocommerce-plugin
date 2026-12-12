<?php
/**
 * Tests for the parts of the plugin that do not need WordPress: building the Streamline
 * requests from an order, reading the item mapping, and checking a release manifest.
 *
 * Run: php tests/run.php
 */

require __DIR__ . '/../streamline-woocommerce/streamline-woocommerce.php';

$failures = 0;
$passes   = 0;

function check( string $name, bool $ok, string $detail = '' ): void {
	global $failures, $passes;
	if ( $ok ) {
		$passes++;
		return;
	}
	$failures++;
	fwrite( STDERR, "FAIL: $name" . ( $detail !== '' ? " ($detail)" : '' ) . "\n" );
}

function same( string $name, $expected, $actual ): void {
	check( $name, $expected === $actual, 'expected ' . var_export( $expected, true ) . ', got ' . var_export( $actual, true ) );
}

function throws( string $name, callable $fn ): void {
	try {
		$fn();
		check( $name, false, 'no exception' );
	} catch ( InvalidArgumentException $e ) {
		check( $name, true );
	}
}

function order( array $overrides = array() ): array {
	return array_merge(
		array(
			'number'         => '2003',
			'total_cents'    => 3800,
			'customer_name'  => 'Test Customer',
			'customer_email' => 'test@example.invalid',
			'customer_phone' => '555-0100',
			'transaction_id' => '80012345',
			'auth_code'      => 'A1B2C3',
			'card_brand'     => 'Visa',
			'last4'          => '1111',
			'gateway_id'     => 'anet_credit_card',
			'gateway_title'  => 'Credit Card',
			'gateway'        => 'Authorize.Net',
			'customer_note'  => 'Extra napkins',
			'lines'          => array(
				array( 'quantity' => 1, 'name' => 'Dessert Bar', 'sku' => 'WEB-1675', 'product_id' => 1675, 'variation_id' => 0, 'options' => array( 'Dessert' => 'Brownies', 'Fruit' => 'Peaches, Grapes' ) ),
				array( 'quantity' => 2, 'name' => 'Canned Drinks', 'sku' => 'WEB-1350', 'product_id' => 1350, 'variation_id' => 0, 'options' => array() ),
				array( 'quantity' => 1, 'name' => 'Cheese Quesadilla', 'sku' => 'WEB-1433', 'product_id' => 1432, 'variation_id' => 1433, 'options' => array() ),
			),
		),
		$overrides
	);
}

// SKUs and item lines.
same( 'sku uses the variation when there is one', 'WEB-1433', Streamline_Order_Payload::sku_for( 1432, 1433 ) );
same( 'sku uses the product otherwise', 'WEB-1675', Streamline_Order_Payload::sku_for( 1675, 0 ) );

$items = Streamline_Order_Payload::items_for_lines( order()['lines'], array( 1675 => 52470, 1433 => 50192 ) );
same( 'a mapped product becomes the register item', array( 'variant_id' => 52470, 'quantity' => 1 ), $items[0] );
same( 'an unmapped product goes by its website SKU', array( 'sku' => 'WEB-1350', 'quantity' => 2 ), $items[1] );
same( 'a mapped variation becomes the register item', array( 'variant_id' => 50192, 'quantity' => 1 ), $items[2] );
same( 'no mapping sends every line by SKU', 'WEB-1675', Streamline_Order_Payload::items_for_lines( order()['lines'] )[0]['sku'] );
same( 'a zero quantity is sent as one', 1, Streamline_Order_Payload::items_for_lines( array( array( 'quantity' => 0, 'sku' => 'WEB-1' ) ) )[0]['quantity'] );

// Exact totals: a mapped line that does not price to the cent goes in as its Website copy.
$lines = array(
	array( 'quantity' => 2, 'sku' => 'WEB-1675', 'list_cents' => 1000 ),
	array( 'quantity' => 1, 'sku' => 'WEB-1321', 'list_cents' => 1500 ),
	array( 'quantity' => 3, 'sku' => 'WEB-1350', 'list_cents' => 1200 ),
);
$mapped = array(
	array( 'variant_id' => 52470, 'quantity' => 2 ),
	array( 'variant_id' => 52466, 'quantity' => 1 ),
	array( 'sku' => 'WEB-1350', 'quantity' => 3 ),
);
$exact = Streamline_Order_Payload::exact_items( $lines, $mapped, array( 0 => 1001, 1 => 1500 ) );
same( 'a line a cent off goes in as its Website copy', array( 'sku' => 'WEB-1675', 'quantity' => 2 ), $exact[0] );
same( 'a line that prices exactly keeps the register item', array( 'variant_id' => 52466, 'quantity' => 1 ), $exact[1] );
same( 'an unmapped line is left alone', array( 'sku' => 'WEB-1350', 'quantity' => 3 ), $exact[2] );
same( 'a failed quote falls back to the Website copy', array( 'sku' => 'WEB-1321', 'quantity' => 1 ), Streamline_Order_Payload::exact_items( $lines, $mapped, array( 0 => 1000, 1 => null ) )[1] );
same( 'without a website line price the mapping stands', $mapped, Streamline_Order_Payload::exact_items( array( array( 'quantity' => 2, 'sku' => 'WEB-1675' ), array( 'quantity' => 1, 'sku' => 'WEB-1321' ), array( 'quantity' => 3, 'sku' => 'WEB-1350' ) ), $mapped, array() ) );

// The mapping text.
$parsed = Streamline_Order_Payload::parse_map( "1675 = 52470   # Dessert Bar\n\n# a comment\n1433=50192\r\nnonsense line\n12 = x" );
same( 'mapping lines are read', array( 1675 => 52470, 1433 => 50192 ), $parsed['map'] );
same( 'lines that are not "id = id" are reported', array( 'nonsense line', '12 = x' ), $parsed['bad'] );
same( 'an empty mapping is empty', array( 'map' => array(), 'bad' => array() ), Streamline_Order_Payload::parse_map( '' ) );

// The $1.00 + $0.01 fallback.
same( 'an amount splits into dollars and cents', array( array( 'variant_id' => 7, 'quantity' => 38 ), array( 'variant_id' => 8, 'quantity' => 5 ) ), Streamline_Order_Payload::items_for_amount( 3805, 7, 8 ) );
same( 'a whole-dollar amount has no cent line', 1, count( Streamline_Order_Payload::items_for_amount( 3800, 7, 8 ) ) );
throws( 'zero is refused', static function () { Streamline_Order_Payload::items_for_amount( 0, 7, 8 ); } );
throws( 'over $999.99 is refused', static function () { Streamline_Order_Payload::items_for_amount( 100000, 7, 8 ); } );

// What the kitchen reads.
$text = Streamline_Order_Payload::instructions( order() );
check( 'instructions start with the website order', strpos( $text, 'WEBSITE ORDER #2003 - paid online (Authorize.Net 80012345)' ) === 0, $text );
check( 'instructions carry every choice', strpos( $text, "1x Dessert Bar\n   Dessert: Brownies\n   Fruit: Peaches, Grapes" ) !== false, $text );
check( 'instructions carry the customer note', strpos( $text, 'Note: Extra napkins' ) !== false );
check( 'a total that differs is called out', strpos( Streamline_Order_Payload::instructions( order(), 3801 ), 'Website charged $38.00, Streamline total $38.01.' ) !== false );
check( 'a matching total is not called out', strpos( Streamline_Order_Payload::instructions( order(), 3800 ), 'Website charged' ) === false );
$long = Streamline_Order_Payload::instructions( order( array( 'customer_note' => str_repeat( 'x', 2000 ) ) ) );
check( 'long instructions are cut to the limit', mb_strlen( $long ) === Streamline_Order_Payload::INSTRUCTIONS_LIMIT );
check( 'cut instructions point to the website order', substr( $long, -strlen( 'more on website order #2003' ) ) === 'more on website order #2003' );
check( 'an order with no gateway still reads cleanly', strpos( Streamline_Order_Payload::instructions( order( array( 'gateway' => '' ) ) ), 'paid online (80012345)' ) !== false );

// The payment's name.
same( 'Authorize.net is named outright', 'Website, Authorize.Net', Streamline_Order_Payload::payment_label( 'anet_credit_card', 'Credit Card' ) );
same( 'another gateway uses its checkout title', 'Website, Stripe', Streamline_Order_Payload::payment_label( 'stripe', 'Stripe' ) );
same( 'no gateway is just Website', 'Website', Streamline_Order_Payload::payment_label( '', '' ) );
same( 'a long title fits Streamline', 60, mb_strlen( Streamline_Order_Payload::payment_label( 'x', str_repeat( 'y', 90 ) ) ) );

// The order request.
$body = Streamline_Order_Payload::order_body( order(), $items, 3800 );
same( 'the order is a pickup', 'pickup', $body['order_type'] );
same( 'the website number is the external reference', 'WEB-2003', $body['external_reference'] );
same( 'the expected total is the quoted total', 3800, $body['expected_total_cents'] );
same( 'the customer is not emailed by Streamline', false, $body['notify_customer'] );
same( 'the payment is external for the quoted total', array( 'type' => 'external', 'amount_cents' => 3800 ), array_intersect_key( $body['payments'][0], array_flip( array( 'type', 'amount_cents' ) ) ) );
same( 'the payment is named after the gateway', 'Website, Authorize.Net', $body['payments'][0]['label'] );
same( 'the auth code is the authorization', 'A1B2C3', $body['payments'][0]['authorization'] );
same( 'card brand and last 4 travel', array( 'Visa', '1111' ), array( $body['payments'][0]['card_brand'], $body['payments'][0]['last4'] ) );
$no_card = Streamline_Order_Payload::order_body( order( array( 'card_brand' => '', 'last4' => '12', 'auth_code' => '' ) ), $items, 3800 );
check( 'no brand and a bad last 4 are left out', ! isset( $no_card['payments'][0]['card_brand'] ) && ! isset( $no_card['payments'][0]['last4'] ) );
same( 'without an auth code the transaction id is the authorization', '80012345', $no_card['payments'][0]['authorization'] );
same( 'a nameless customer is "Website customer"', 'Website customer', Streamline_Order_Payload::order_body( order( array( 'customer_name' => '' ) ), $items, 3800 )['customer_name'] );

// Web orders never put an alert on the registers.
$source = file_get_contents( __DIR__ . '/../streamline-woocommerce/streamline-woocommerce.php' );
check( 'the plugin never calls the register notices API', strpos( $source, "'/notices'" ) === false );

// One key per website order.
same( 'the idempotency key is stable', 'woo-shop.example.com-2003', Streamline_Order_Payload::idempotency_key( 'Shop.Example.com', '2003' ) );

// Release manifests.
// Choices as order-line add-ons.
same( 'choices become add-ons by group name', array( array( 'group' => 'Dressing', 'choices' => array( 'Italian', 'Ranch' ) ) ), Streamline_Order_Payload::modifiers( array( array( 'group' => ' Dressing ', 'choices' => array( 'Italian', ' Ranch', 'Italian', '' ) ) ) ) );
same( 'a typed answer travels as text', array( array( 'group' => 'Name on cake', 'text' => 'Happy birthday' ) ), Streamline_Order_Payload::modifiers( array( array( 'group' => 'Name on cake', 'text' => ' Happy birthday ' ) ) ) );
same( 'empty groups and answers are left out', array(), Streamline_Order_Payload::modifiers( array( array( 'group' => '', 'choices' => array( 'x' ) ), array( 'group' => 'Cheese', 'choices' => array() ), array( 'group' => 'Note', 'text' => ' ' ) ) ) );
check( 'no more than the group limit is sent', count( Streamline_Order_Payload::modifiers( array_fill( 0, 40, array( 'group' => 'G', 'choices' => array( 'a' ) ) ) ) ) === Streamline_Order_Payload::MAX_MODIFIER_GROUPS );
$with_choices = array(
	array( 'quantity' => 1, 'sku' => 'WEB-1321', 'product_id' => 1321, 'variation_id' => 0, 'choices' => array( array( 'group' => 'Dressing', 'choices' => array( 'Italian' ) ) ) ),
	array( 'quantity' => 1, 'sku' => 'WEB-1324', 'product_id' => 1324, 'variation_id' => 0, 'choices' => array( array( 'group' => 'Soups', 'choices' => array( 'Tomato' ) ) ) ),
);
$items = Streamline_Order_Payload::items_for_lines( $with_choices, array( 1321 => 52466 ) );
same( 'a matched line carries its add-ons', array( array( 'group' => 'Dressing', 'choices' => array( 'Italian' ) ) ), $items[0]['modifiers'] ?? null );
check( 'a Website copy carries none', ! isset( $items[1]['modifiers'] ) );
check( 'a matched line with no choices carries none', ! isset( Streamline_Order_Payload::items_for_lines( array( array( 'quantity' => 1, 'sku' => 'WEB-1', 'product_id' => 1 ) ), array( 1 => 5 ) )[0]['modifiers'] ) );
$swapped = Streamline_Order_Payload::exact_items( array( array( 'quantity' => 2, 'sku' => 'WEB-1321', 'list_cents' => 3000 ) ), array( $items[0] + array( 'quantity' => 2 ) ), array( 3002 ) );
check( 'a line swapped to its Website copy drops its add-ons', ! isset( $swapped[0]['modifiers'] ) && $swapped[0]['sku'] === 'WEB-1321' );

$fields = array(
	'6ae8ca04a2bec' => array( 'label' => 'Dressing', 'kind' => 'multi', 'choices' => array( array( 'slug' => '3d50m', 'label' => 'Vinaigrette' ), array( 'slug' => 'brqza', 'label' => 'Italian' ), array( 'slug' => 'x1', 'label' => 'Salt, pepper' ) ) ),
	'note1'         => array( 'label' => 'Note', 'kind' => 'text', 'choices' => array() ),
);
$wapf = array(
	'6ae8ca04a2bec' => array( 'id' => '6ae8ca04a2bec', 'label' => 'Dressing', 'value' => 'Italian, Salt, pepper', 'raw' => array( 'brqza', 'x1' ) ),
	'note1'         => array( 'id' => 'note1', 'label' => 'Note', 'value' => 'No onions', 'raw' => 'No onions' ),
	'gone'          => array( 'id' => 'gone', 'label' => 'Cheese', 'value' => 'Feta, Swiss (+$0.50)', 'raw' => array( 'a', 'b' ) ),
	'oldtext'       => array( 'id' => 'oldtext', 'label' => 'Name &amp; date', 'value' => 'Sam', 'raw' => 'Sam' ),
);
same( 'Advanced Product Fields choices come back as labels, commas and all', array(
	array( 'group' => 'Dressing', 'choices' => array( 'Italian', 'Salt, pepper' ) ),
	array( 'group' => 'Note', 'text' => 'No onions' ),
	array( 'group' => 'Cheese', 'choices' => array( 'Feta', 'Swiss' ) ),
	array( 'group' => 'Name & date', 'text' => 'Sam' ),
), Streamline_Order_Payload::choices_from_wapf( $wapf, $fields ) );
same( 'unknown slugs are skipped', array(), Streamline_Order_Payload::choices_from_wapf( array( 'f' => array( 'id' => '6ae8ca04a2bec', 'label' => 'Dressing', 'value' => '?', 'raw' => array( 'zzz' ) ) ), $fields ) );
same( 'price hints are taken off split choices', array( 'Feta', 'Goat cheese', 'Swiss' ), Streamline_Order_Payload::split_choices( 'Feta, Goat cheese (+$1.00), Swiss' ) );
same( 'an Advanced Product Fields checkbox field asks for any number', 'multi', Streamline_Menu::kind( 'checkboxes' ) );
same( 'a select field asks for one', 'select', Streamline_Menu::kind( 'select' ) );
same( 'a text field asks for a typed answer', 'text', Streamline_Menu::kind( 'textarea' ) );
same( 'Check again on the Updates screen looks for a new release at once', true, Streamline_Woo_Updater::wants_fresh_check( array( 'force-check' => '1' ) ) );
same( 'opening the Updates screen alone keeps the cached answer', false, Streamline_Woo_Updater::wants_fresh_check( array() ) );
same( 'a variation named after its product shows only its difference', 'Add Protein', Streamline_Menu::without_prefix( 'Cheese Quesadilla Add Protein', 'Cheese Quesadilla' ) );
same( 'a variation named exactly like its product keeps its name', 'Cheese Quesadilla', Streamline_Menu::without_prefix( 'Cheese Quesadilla', 'Cheese Quesadilla' ) );
same( 'a dash after the product name is dropped too', 'Large', Streamline_Menu::without_prefix( "Charcuterie board \u{2013} Large", 'Charcuterie board' ) );
same( 'any other variation name is unchanged', 'Medium', Streamline_Menu::without_prefix( 'Medium', 'Charcuterie boards' ) );
same( 'a heading collects nothing', null, Streamline_Menu::kind( 'p' ) );

$good = array(
	'version'      => '0.4.0',
	'package'      => 'https://github.com/Platinum-Relations/streamline-woocommerce-plugin/releases/download/v0.4.0/streamline-woocommerce.zip',
	'url'          => 'https://github.com/Platinum-Relations/streamline-woocommerce-plugin/releases/tag/v0.4.0',
	'requires'     => '6.0',
	'requires_php' => '7.4',
);
same( 'a good manifest is accepted', $good, Streamline_Woo_Updater::parse_manifest( $good ) );
same( 'a manifest that is not an object is refused', null, Streamline_Woo_Updater::parse_manifest( 'nope' ) );
same( 'a bad version is refused', null, Streamline_Woo_Updater::parse_manifest( array_merge( $good, array( 'version' => 'latest' ) ) ) );
same( 'a package from anywhere else is refused', null, Streamline_Woo_Updater::parse_manifest( array_merge( $good, array( 'package' => 'https://example.com/streamline-woocommerce.zip' ) ) ) );
same( 'a package from another repository is refused', null, Streamline_Woo_Updater::parse_manifest( array_merge( $good, array( 'package' => 'https://github.com/someone/streamline-woocommerce-plugin/releases/download/v9.9.9/x.zip' ) ) ) );

echo $passes . ' passed, ' . $failures . " failed\n";
exit( $failures === 0 ? 0 : 1 );
