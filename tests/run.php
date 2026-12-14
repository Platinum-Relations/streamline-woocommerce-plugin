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
check( 'the customer note comes right after the order number', strpos( $text, "(Authorize.Net 80012345)\nNote: Extra napkins\n1x Dessert Bar" ) !== false, $text );
$long = Streamline_Order_Payload::instructions( order( array( 'customer_note' => str_repeat( 'x', 2000 ) ) ) );
check( 'a very long customer note stops at its own limit and says where the rest is', strpos( $long, str_repeat( 'x', 400 ) ) !== false && strpos( $long, '... (the rest is on website order #2003)' ) !== false, $long );
check( 'a very long customer note still leaves room for the items', strpos( $long, "1x Dessert Bar\n   Dessert: Brownies" ) !== false && mb_strlen( $long ) <= Streamline_Order_Payload::INSTRUCTIONS_LIMIT, $long );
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
// When the customer placed it.
$placed = order( array( 'placed_at' => '2026-10-19T11:42:07-06:00' ) );
same( 'the order request carries when the customer placed it', '2026-10-19T11:42:07-06:00', Streamline_Order_Payload::order_body( $placed, $items, 3800 )['placed_at'] );
check( 'an order with no time of its own sends none', ! array_key_exists( 'placed_at', $body ) );
check( 'a time that is not ISO 8601 is left out', ! array_key_exists( 'placed_at', Streamline_Order_Payload::order_body( order( array( 'placed_at' => 'Oct 19' ) ), $items, 3800 ) ) );
same( 'a UTC time is sent with its offset', '2026-10-19T17:42:07+00:00', Streamline_Order_Payload::order_body( order( array( 'placed_at' => '2026-10-19T17:42:07Z' ) ), $items, 3800 )['placed_at'] );
$placed_text = Streamline_Order_Payload::instructions( $placed );
check( 'the notes say when it was placed, in the store\'s time', strpos( $placed_text, 'WEBSITE ORDER #2003 - placed Oct 19, 11:42 AM - paid online (Authorize.Net 80012345)' ) === 0, $placed_text );
$utc_site = order( array( 'placed_at' => '2026-11-11T17:34:20+00:00', 'store_timezone' => 'America/Denver' ) );
check( 'a website on UTC still shows the store\'s time', strpos( Streamline_Order_Payload::instructions( $utc_site ), 'WEBSITE ORDER #2003 - placed Nov 11, 10:34 AM - paid online' ) === 0, Streamline_Order_Payload::instructions( $utc_site ) );
same( 'the order request keeps the website\'s own time', '2026-11-11T17:34:20+00:00', Streamline_Order_Payload::order_body( $utc_site, $items, 3800 )['placed_at'] );
same( 'the store\'s time zone is read from the account', 'America/Denver', Streamline_Order_Payload::store_timezone( array( 'data' => array( 'site' => array( 'timezone' => 'America/Denver' ) ) ) ) );
same( 'an unknown time zone is ignored', '', Streamline_Order_Payload::store_timezone( array( 'data' => array( 'site' => array( 'timezone' => 'Mars/Olympus' ) ) ) ) );
same( 'an account without one has none', '', Streamline_Order_Payload::store_timezone( array() ) );
check( 'without a time the notes start as before', strpos( Streamline_Order_Payload::instructions( order() ), 'WEBSITE ORDER #2003 - paid online' ) === 0 );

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
same( 'a Website copy carries its add-ons too', array( array( 'group' => 'Soups', 'choices' => array( 'Tomato' ) ) ), $items[1]['modifiers'] ?? null );
check( 'a matched line with no choices carries none', ! isset( Streamline_Order_Payload::items_for_lines( array( array( 'quantity' => 1, 'sku' => 'WEB-1', 'product_id' => 1 ) ), array( 1 => 5 ) )[0]['modifiers'] ) );
$swapped = Streamline_Order_Payload::exact_items( array( array( 'quantity' => 2, 'sku' => 'WEB-1321', 'list_cents' => 3000 ) ), array( array_merge( $items[0], array( 'quantity' => 2 ) ) ), array( 3002 ) );
same( 'a line swapped to its Website copy keeps its add-ons', array( 'sku' => 'WEB-1321', 'quantity' => 2, 'modifiers' => array( array( 'group' => 'Dressing', 'choices' => array( 'Italian' ) ) ) ), $swapped[0] );
same( 'a typed answer is kept up to what Streamline stores', 1000, mb_strlen( Streamline_Order_Payload::modifiers( array( array( 'group' => 'Note', 'text' => str_repeat( 'n', 1000 ) ) ) )[0]['text'] ) );
same( 'a long choice name is kept up to what Streamline stores', 255, mb_strlen( Streamline_Order_Payload::modifiers( array( array( 'group' => 'G', 'choices' => array( str_repeat( 'c', 300 ) ) ) ) )[0]['choices'][0] ) );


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

// The worst case: every box ticked on a salad with 84 choices, bought once on its own and
// twice more, plus an item the register does not have, and an allergy note.
function every_choice_salad(): array {
	$groups  = array( 'Dressing' => 15, 'Cheese' => 7, 'Salads' => 7, 'Cold meats' => 6, 'Beans' => 4, 'Veggies' => 28, 'Sprinkle add ons' => 17 );
	$choices = array();
	$options = array();
	foreach ( $groups as $group => $count ) {
		$names = array();
		for ( $i = 1; $i <= $count; $i++ ) {
			$names[] = sprintf( '%s choice %02d', substr( $group, 0, 4 ), $i );
		}
		$choices[]         = array( 'group' => $group, 'choices' => $names );
		$options[ $group ] = implode( ', ', $names ) . ' (+$0.50)';
	}
	return array( 'options' => $options, 'choices' => $choices );
}
$salad = every_choice_salad();
$busy  = order(
	array(
		'number'        => '2061',
		'customer_note' => 'Allergy: no nuts please',
		'lines'         => array(
			array( 'quantity' => 1, 'name' => 'Regular Salad', 'sku' => 'WEB-1321', 'product_id' => 1321, 'variation_id' => 0, 'list_cents' => 1500 ) + $salad,
			array( 'quantity' => 2, 'name' => 'Regular Salad', 'sku' => 'WEB-1321', 'product_id' => 1321, 'variation_id' => 0, 'list_cents' => 3000 ) + $salad,
			array( 'quantity' => 1, 'name' => 'Soup of the day', 'sku' => 'WEB-1500', 'product_id' => 1500, 'variation_id' => 0, 'list_cents' => 600, 'options' => array( 'Size' => 'Bowl', 'Bread' => 'Sourdough' ), 'choices' => array( array( 'group' => 'Bread', 'choices' => array( 'Sourdough' ) ) ) ),
		),
	)
);
$total_choices = 84 + 84 + 2;
same( 'the worst-case salad has 84 choices in 7 groups', 84, array_sum( array_map( static function ( $row ) { return count( $row['values'] ); }, Streamline_Order_Payload::choice_rows( $busy['lines'][0] ) ) ) );
$text = Streamline_Order_Payload::instructions( $busy, 4500 );
check( 'every-choice instructions fit what Streamline keeps', mb_strlen( $text ) <= Streamline_Order_Payload::INSTRUCTIONS_LIMIT, (string) mb_strlen( $text ) );
check( 'every-choice instructions keep the allergy note, second line', explode( "\n", $text )[1] === 'Note: Allergy: no nuts please', $text );
check( 'every-choice instructions name every item', substr_count( $text, "\n1x Regular Salad" ) === 1 && substr_count( $text, "\n2x Regular Salad" ) === 1 && substr_count( $text, "\n1x Soup of the day" ) === 1, $text );
check( 'price hints are left off the register notes', strpos( $text, '(+$0.50)' ) === false, $text );
// Count what is shown and what is counted: together they must be every choice.
$shown   = 0;
$counted = 0;
$under   = 0;
foreach ( explode( "\n", $text ) as $row ) {
	if ( preg_match( '/^   \+(\d+) more choices?$/', $row, $m ) ) {
		$under += (int) $m[1];
	} elseif ( preg_match( '/^   [^:]+: (.+)$/', $row, $m ) ) {
		$shown += count( explode( ', ', $m[1] ) );
	} elseif ( preg_match( '/^\.\.\. (\d+) more choices? on website order #2061$/', $row, $m ) ) {
		$counted = (int) $m[1];
	}
}
same( 'every choice is either shown or counted, none silently dropped', $total_choices, $shown + $counted );
same( 'the counts under the items add up to the last line', $counted, $under );
check( 'some choices are shown, not only counted', $shown > 30, (string) $shown );
check( 'the twice-bought salad says how many of its choices are not shown', (bool) preg_match( '/\n2x Regular Salad(\n   [^\n+][^\n]*)*\n   \+\d+ more choices/', $text ), $text );
check( 'the last line says where to read every choice', substr( $text, -strlen( 'on website order #2061' ) ) === 'on website order #2061', $text );
check( 'a small item is shown whole, not cut short for the salads before it', strpos( $text, "1x Soup of the day\n   Size: Bowl\n   Bread: Sourdough" ) !== false, $text );

// A Streamline that publishes 10,000 characters gets every choice, in full.
$published = array( 'data' => array( 'limits' => array( 'special_instructions' => 10000, 'modifier_groups_per_line' => 30, 'choices_per_group' => 100 ) ) );
same( 'the published limits are used', array( 'special_instructions' => 10000, 'modifier_groups_per_line' => 30, 'choices_per_group' => 100 ), Streamline_Order_Payload::published_limits( $published ) );
same( 'a Streamline that publishes no limits gets the ones every Streamline takes', array( 'special_instructions' => 1000, 'modifier_groups_per_line' => 30, 'choices_per_group' => 50 ), Streamline_Order_Payload::published_limits( array() ) );
same( 'instructions never go below 1,000', 1000, Streamline_Order_Payload::published_limits( array( 'data' => array( 'limits' => array( 'special_instructions' => 400 ) ) ) )['special_instructions'] );
same( 'a published limit that is not a number is not used', 1000, Streamline_Order_Payload::published_limits( array( 'data' => array( 'limits' => array( 'special_instructions' => '99999' ) ) ) )['special_instructions'] );
$sixty = array( array( 'group' => 'Veggies', 'choices' => array_map( static function ( $i ) { return 'Veg ' . $i; }, range( 1, 60 ) ) ) );
same( 'a group sends 50 choices to a Streamline that publishes nothing', 50, count( Streamline_Order_Payload::modifiers( $sixty )[0]['choices'] ) );
same( 'a group sends every choice a Streamline publishes room for', 60, count( Streamline_Order_Payload::modifiers( $sixty, Streamline_Order_Payload::published_limits( $published ) )[0]['choices'] ) );
$roomy = Streamline_Order_Payload::instructions( $busy, 4500, 10000 );
$listed = 0;
foreach ( explode( "\n", $roomy ) as $row ) {
	if ( preg_match( '/^   [^:+]+: (.+)$/', $row, $m ) ) {
		$listed += count( explode( ', ', $m[1] ) );
	}
}
same( 'with 10,000 characters every choice is listed', $total_choices, $listed );
check( 'with 10,000 characters nothing is counted as left out', strpos( $roomy, 'more choice' ) === false && mb_strlen( $roomy ) <= 10000, $roomy );
same( 'the order request carries the larger instructions', $roomy, Streamline_Order_Payload::order_body( $busy, array(), 4500, 10000 )['special_instructions'] );
same( 'a Streamline that takes 1,000 still gets at most 1,000', true, mb_strlen( Streamline_Order_Payload::order_body( $busy, array(), 4500 )['special_instructions'] ) <= 1000 );
$long_note = Streamline_Order_Payload::instructions( order( array( 'customer_note' => str_repeat( 'n', 2000 ) ) ), null, 10000 );
check( 'with 10,000 characters a 2,000-character note is kept whole', strpos( $long_note, 'Note: ' . str_repeat( 'n', 2000 ) . "\n" ) !== false, $long_note );

$busy_items = Streamline_Order_Payload::items_for_lines( $busy['lines'], array( 1321 => 52466 ) );
same( 'each salad carries all 84 choices as add-ons', array( 84, 84 ), array(
	array_sum( array_map( static function ( $m ) { return count( $m['choices'] ); }, $busy_items[0]['modifiers'] ) ),
	array_sum( array_map( static function ( $m ) { return count( $m['choices'] ); }, $busy_items[1]['modifiers'] ) ),
) );
same( 'the item the register lacks goes by SKU with its add-ons', array( 'sku' => 'WEB-1500', 'quantity' => 1, 'modifiers' => array( array( 'group' => 'Bread', 'choices' => array( 'Sourdough' ) ) ) ), $busy_items[2] );
$busy_exact = Streamline_Order_Payload::exact_items( $busy['lines'], $busy_items, array( 0 => 1500, 1 => 3001 ) );
same( 'the twice-bought salad goes in as its Website copy with all 84 add-ons', array( 'WEB-1321', 7, 84 ), array( $busy_exact[1]['sku'] ?? null, count( $busy_exact[1]['modifiers'] ?? array() ), array_sum( array_map( static function ( $m ) { return count( $m['choices'] ); }, $busy_exact[1]['modifiers'] ?? array() ) ) ) );

// An order with more items than fit even as headings: the rest are counted.
$many = array();
for ( $i = 1; $i <= 60; $i++ ) {
	$many[] = array( 'quantity' => 1, 'name' => 'Catering tray number ' . $i, 'sku' => 'WEB-' . $i, 'options' => array( 'Side' => 'Rice, Beans' ) );
}
$text = Streamline_Order_Payload::instructions( order( array( 'lines' => $many ) ) );
preg_match( '/\n\.\.\. (\d+) more items and 120 more choices on website order #2003$/', $text, $m );
check( 'a huge order fits and counts the items left out', mb_strlen( $text ) <= Streamline_Order_Payload::INSTRUCTIONS_LIMIT && isset( $m[1] ), $text );
same( 'every item is either listed or counted', 60, substr_count( $text, "\n1x Catering tray number " ) + (int) ( $m[1] ?? 0 ) );
check( 'a huge order keeps the customer note', strpos( $text, "\nNote: Extra napkins\n" ) !== false );

// A group named with an entity on one side and plain text on the other is one group.
same( 'a group is listed once however its name was encoded', array( array( 'label' => 'Name & date', 'values' => array( 'Sam' ) ) ), Streamline_Order_Payload::choice_rows( array( 'options' => array( 'Name & date' => 'Sam' ), 'choices' => array( array( 'group' => 'Name &amp; date', 'text' => 'Sam' ) ) ) ) );
same( 'a structured group with no visible detail is still listed', array( array( 'label' => 'Size', 'values' => array( 'Bowl' ) ), array( 'label' => 'Bread', 'values' => array( 'Rye' ) ) ), Streamline_Order_Payload::choice_rows( array( 'options' => array( 'Size' => 'Bowl' ), 'choices' => array( array( 'group' => 'Bread', 'choices' => array( 'Rye' ) ) ) ) ) );
same( 'a typed answer with commas is one answer', array( array( 'label' => 'Note', 'values' => array( 'Cut in half, no onions' ) ) ), Streamline_Order_Payload::choice_rows( array( 'options' => array( 'Note' => 'Cut in half, no onions' ), 'choices' => array( array( 'group' => 'Note', 'text' => 'Cut in half, no onions' ) ) ) ) );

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

// Card (Streamline): the payment, and what each answer means at checkout.
$card = Streamline_Order_Payload::card_payment( 3800, 'DC4:TOKEN', ' 81416 ' );
same( 'a card payment carries the token for the total, with the billing ZIP', array( 'type' => 'card', 'amount_cents' => 3800, 'token' => 'DC4:TOKEN', 'billing_zip' => '81416' ), $card );
check( 'a postal code Streamline would refuse is left off', ! isset( Streamline_Order_Payload::card_payment( 3800, 'T', '8' )['billing_zip'] ) );
same( 'a Canadian postal code is kept, upper case', 'K1A 0B1', Streamline_Order_Payload::billing_zip( 'k1a 0b1' ) );
same( 'a postal code with symbols is left off', null, Streamline_Order_Payload::billing_zip( '81416!' ) );
$card_order = order( array( 'gateway_id' => 'streamline_card', 'gateway_title' => 'Credit card', 'gateway' => 'Credit card', 'transaction_id' => '', 'auth_code' => '', 'card_brand' => '', 'last4' => '' ) );
$card_body  = Streamline_Order_Payload::order_body( $card_order, $items, 3800, 1000, $card );
same( 'a card order sends the card payment and nothing else', array( $card ), $card_body['payments'] );
same( 'a card order expects the quoted total', 3800, $card_body['expected_total_cents'] );
check( 'a card order\'s notes do not claim it was paid online', strpos( $card_body['special_instructions'], 'paid online' ) === false && strpos( $card_body['special_instructions'], 'WEBSITE ORDER #2003' ) === 0, $card_body['special_instructions'] );
check( 'other orders still say they were paid online', strpos( Streamline_Order_Payload::instructions( order() ), 'paid online' ) !== false );

$paid_order = array(
	'ticket_number'  => 'ONORD-12345678',
	'payment_status' => 'paid',
	'payments'       => array(
		array( 'type' => 'card', 'amount_cents' => 1800, 'approved' => false, 'card_brand' => 'MC', 'last4' => '5454' ),
		array( 'type' => 'card', 'amount_cents' => 3800, 'approved' => true, 'card_brand' => 'VISA', 'last4' => '0043' ),
	),
);
$paid = Streamline_Order_Payload::card_outcome( array( 'status' => 201, 'body' => array( 'data' => $paid_order ) ) );
same( 'a paid order is paid, with the approved card', array( 'paid', 'ONORD-12345678', 'VISA', '0043' ), array( $paid['state'], $paid['ticket'], $paid['card_brand'], $paid['last4'] ) );
$declined = Streamline_Order_Payload::card_outcome(
	array(
		'status' => 402,
		'body'   => array( 'error' => 'card_not_charged', 'reason' => 'declined', 'message' => 'DECLINED', 'order' => array( 'ticket_number' => 'ONORD-1', 'payment_status' => 'awaiting_payment' ) ),
	)
);
same( 'a decline keeps the ticket for another card', array( 'not_charged', 'ONORD-1' ), array( $declined['state'], $declined['ticket'] ) );
same( 'a decline reads plainly, not as the processor\'s code', 'Your card was declined. Please try another card.', $declined['message'] );
check( 'the note keeps the processor\'s words', strpos( $declined['detail'], 'declined' ) !== false && strpos( $declined['detail'], 'DECLINED' ) !== false, $declined['detail'] );
$attempts = Streamline_Order_Payload::card_outcome(
	array(
		'status' => 409,
		'body'   => array( 'error' => 'card_not_charged', 'reason' => 'too_many_attempts', 'message' => 'Too many payment attempts for this order. Contact the store to complete it.', 'order' => array( 'ticket_number' => 'ONORD-1' ) ),
	)
);
same( 'other reasons use Streamline\'s own words', 'Too many payment attempts for this order. Contact the store to complete it.', $attempts['message'] );
$lost = Streamline_Order_Payload::card_outcome(
	array(
		'status' => 502,
		'body'   => array( 'error' => 'card_not_charged', 'reason' => 'payment_unknown', 'message' => 'We could not confirm the payment. Try again; you will not be charged twice.', 'order' => array( 'ticket_number' => 'ONORD-1' ) ),
	)
);
same( 'a charge Streamline will settle itself keeps the ticket', 'not_charged', $lost['state'] );
$reversed = Streamline_Order_Payload::card_outcome(
	array(
		'status' => 409,
		'body'   => array( 'error' => 'card_not_charged', 'reason' => 'not_payable', 'order' => $paid_order ),
	)
);
same( 'a card refused because the ticket is already paid means paid', 'paid', $reversed['state'] );
foreach ( array( array( 0, array() ), array( 503, array() ), array( 429, array() ), array( 409, array( 'error' => 'idempotency_in_progress' ) ) ) as $case ) {
	same( 'no clear answer (' . $case[0] . ') is unknown', 'unknown', Streamline_Order_Payload::card_outcome( array( 'status' => $case[0], 'body' => $case[1] ) )['state'] );
}
$closed = Streamline_Order_Payload::card_outcome( array( 'status' => 409, 'body' => array( 'error' => 'store_closed', 'message' => 'Online ordering opens at 11:00 AM.' ) ) );
same( 'a closed store says when it opens, and nothing was placed', array( 'refused', 'Online ordering opens at 11:00 AM.' ), array( $closed['state'], $closed['message'] ) );
same( 'a changed total asks the customer to review', 'Prices changed since this page loaded. Please review your order and place it again.', Streamline_Order_Payload::card_outcome( array( 'status' => 409, 'body' => array( 'error' => 'total_mismatch' ) ) )['message'] );
$setup = Streamline_Order_Payload::card_outcome( array( 'status' => 409, 'body' => array( 'error' => 'card_payments_unavailable', 'message' => 'Turn on online card payment with Datacap in the Online Center.' ) ) );
check( 'a store setup problem is not shown to the customer', $setup['state'] === 'refused' && strpos( $setup['message'], 'Online Center' ) === false && strpos( $setup['detail'], 'Online Center' ) !== false, $setup['message'] );

// Whether Card (Streamline) can be offered.
$form    = array( 'environment' => 'production', 'token_key' => 'TK', 'token_script_url' => 'https://token.dcap.com/v1/client/hosted' );
$account = static function ( array $permissions, $card_form, array $missing = array() ): array {
	return array( 'status' => 200, 'body' => array( 'data' => array( 'key' => array( 'permissions' => $permissions ), 'payments' => array( 'card_available' => ! $missing, 'card_missing' => $missing, 'card_form' => $card_form ) ) ) );
};
$ready = Streamline_Order_Payload::card_readiness( true, $account( array( 'orders.write', 'payments.card' ), $form ) );
same( 'a key that may charge cards, at a store taking them, is ready', array( true, $form ), array( $ready['ready'], $ready['form'] ) );
check( 'no secret is not ready', ! Streamline_Order_Payload::card_readiness( false, $account( array( 'payments.card' ), $form ) )['ready'] );
check( 'Streamline unreachable is not ready', ! Streamline_Order_Payload::card_readiness( true, array( 'status' => 0, 'body' => array() ) )['ready'] );
check( 'a key without payments.card says to tick Charge cards', strpos( Streamline_Order_Payload::card_readiness( true, $account( array( 'orders.write' ), $form ) )['problem'], 'Charge cards' ) !== false );
check( 'a store not taking cards online says where to turn it on', strpos( Streamline_Order_Payload::card_readiness( true, $account( array( 'payments.card' ), null ) )['problem'], 'Payments' ) !== false );
check( 'a script that is not Datacap\'s is never loaded', ! Streamline_Order_Payload::card_readiness( true, $account( array( 'payments.card' ), array_merge( $form, array( 'token_script_url' => 'https://evil.example/dcap.com.js' ) ) ) )['ready'] );
check( 'a Datacap script over plain http is never loaded', ! Streamline_Order_Payload::card_readiness( true, $account( array( 'payments.card' ), array_merge( $form, array( 'token_script_url' => 'http://token.dcap.com/v1/client/hosted' ) ) ) )['ready'] );
check( 'Datacap\'s certification script is fine', Streamline_Order_Payload::card_readiness( true, $account( array( 'payments.card' ), array_merge( $form, array( 'token_script_url' => 'https://token-cert.dcap.com/v1/client/hosted' ) ) ) )['ready'] );
same( 'a production Streamline uses the release script', 'https://js.stlpos.com/v1/store.js', Streamline_Order_Payload::sdk_url_for( 'stlpos.com' ) );
same( 'dev uses the dev script', 'https://js.dev.stlpos.com/v1/store.js', Streamline_Order_Payload::sdk_url_for( 'dev.stlpos.com' ) );
same( 'a lookalike host is not dev', 'https://js.stlpos.com/v1/store.js', Streamline_Order_Payload::sdk_url_for( 'notdev.stlpos.com' ) );

// The account says what it lacks: Card (Streamline) shows, greyed out, with the reason.
$no_creds = Streamline_Order_Payload::card_readiness( true, $account( array( 'orders.write' ), null, array( 'online_payment_off', 'api_key', 'token_key' ) ) );
same( 'an account without Datacap online credentials is not set up', array( false, 'account_not_set_up', false ), array( $no_creds['ready'], $no_creds['reason'], $no_creds['account_ready'] ) );
same( 'and says which credentials, and where to add them', 'Card (Streamline) is not an option yet: your Streamline account has no Datacap online credentials configured (Pay API key and token key). Add them and switch on online card payment in Streamline (Online Center, Payments).', $no_creds['problem'] );
check( 'the account is checked before the key: a key without payments.card still hears what the account lacks', $no_creds['reason'] === 'account_not_set_up' );
same( 'every credential missing is listed', 'Card (Streamline) is not an option yet: your Streamline account has no Datacap online credentials configured (e-commerce merchant ID, Pay API key and token key). Add them in Streamline (Online Center, Payments).', Streamline_Order_Payload::card_setup_problem( array( 'ecommerce_merchant', 'api_key', 'token_key' ) ) );
same( 'credentials on file but switched off says so', 'Card (Streamline) is not an option yet: online card payment is switched off for your Streamline account. Switch it on in Streamline (Online Center, Payments).', Streamline_Order_Payload::card_setup_problem( array( 'online_payment_off' ) ) );
check( 'another processor is named', strpos( Streamline_Order_Payload::card_setup_problem( array( 'gateway_unsupported', 'api_key' ) ), 'not Datacap' ) !== false );
$ready_account_key = Streamline_Order_Payload::card_readiness( true, $account( array( 'orders.write' ), null ) );
same( 'a ready account with a key that may not charge cards: tick Charge cards', array( 'key_not_allowed', true ), array( $ready_account_key['reason'], $ready_account_key['account_ready'] ) );
$old = Streamline_Order_Payload::card_readiness( true, array( 'status' => 200, 'body' => array( 'data' => array( 'key' => array( 'permissions' => array( 'payments.card' ) ), 'payments' => array( 'card_available' => false ) ) ) ) );
same( 'a Streamline from before card_missing with no Pay API credentials reads as not set up', 'account_not_set_up', $old['reason'] );

// Apple Pay.
same( 'an Apple Pay token goes as a card payment marked apple_pay', array( 'type' => 'card', 'amount_cents' => 3800, 'token' => 'DC4:APPLE', 'billing_zip' => '81416', 'wallet' => 'apple_pay' ), Streamline_Order_Payload::card_payment( 3800, 'DC4:APPLE', '81416', 'apple_pay' ) );
check( 'any other wallet is not sent', ! isset( Streamline_Order_Payload::card_payment( 3800, 'T', '', 'google_pay' )['wallet'] ) );
$apple            = array( 'merchant_id' => 'merchant.com.dcap.test', 'merchant_name' => 'Soup & Salad', 'script_url' => 'https://wallet.dcap.com/v1/client/applepay', 'domain_file_url' => 'https://wallet-cert.dcap.com/.well-known/apple-developer-merchantid-domain-association' );
$account_with_pay = static function ( $apple_pay, array $permissions = array( 'payments.card' ), $card_form = null ) use ( $form ): array {
	return array( 'status' => 200, 'body' => array( 'data' => array( 'key' => array( 'permissions' => $permissions ), 'payments' => array( 'card_available' => true, 'card_missing' => array(), 'card_form' => $card_form ?? $form, 'apple_pay' => $apple_pay ) ) ) );
};
$with_apple = Streamline_Order_Payload::card_readiness( true, $account_with_pay( $apple ) );
same( 'a store with an Apple Pay merchant ID can show the button', array( 'merchant_id' => 'merchant.com.dcap.test', 'merchant_name' => 'Soup & Salad', 'script_url' => 'https://wallet.dcap.com/v1/client/applepay' ), $with_apple['apple_pay'] );
same( 'without one, no button', null, Streamline_Order_Payload::card_readiness( true, $account_with_pay( null ) )['apple_pay'] );
same( 'an older Streamline that sends no apple_pay: no button', null, $ready['apple_pay'] );
same( 'a wallet script that is not Datacap\'s is never loaded', null, Streamline_Order_Payload::card_readiness( true, $account_with_pay( array_merge( $apple, array( 'script_url' => 'https://evil.example/applepay.js' ) ) ) )['apple_pay'] );
same( 'nor one over plain http', null, Streamline_Order_Payload::apple_pay_from( array_merge( $apple, array( 'script_url' => 'http://wallet.dcap.com/v1/client/applepay' ) ) ) );
same( 'a blank merchant ID is no merchant ID', null, Streamline_Order_Payload::apple_pay_from( array_merge( $apple, array( 'merchant_id' => '  ' ) ) ) );
same( 'a key that may not charge cards gets no button', null, Streamline_Order_Payload::card_readiness( true, $account_with_pay( $apple, array( 'orders.write' ) ) )['apple_pay'] );
// The domain file: Datacap's own, wherever Streamline points, else the live one.
same( 'the domain file Streamline names (a certification account\'s) is used', 'https://wallet-cert.dcap.com/.well-known/apple-developer-merchantid-domain-association', $with_apple['domain_file_url'] );
same( 'with no Apple Pay merchant ID yet, the live file is still served: Datacap issues the ID after the domain is verified', 'https://wallet.dcap.com/.well-known/apple-developer-merchantid-domain-association', Streamline_Order_Payload::card_readiness( true, $account_with_pay( null ) )['domain_file_url'] );
same( 'a store not set up yet still serves the live file', 'https://wallet.dcap.com/.well-known/apple-developer-merchantid-domain-association', $no_creds['domain_file_url'] );
same( 'Streamline unreachable: the live file', 'https://wallet.dcap.com/.well-known/apple-developer-merchantid-domain-association', Streamline_Order_Payload::card_readiness( true, array( 'status' => 0, 'body' => array() ) )['domain_file_url'] );
foreach ( array( 'https://evil.example/.well-known/apple-developer-merchantid-domain-association', 'http://wallet.dcap.com/.well-known/apple-developer-merchantid-domain-association', 'https://wallet.dcap.com/other', 'https://wallet.dcap.com:8443/.well-known/apple-developer-merchantid-domain-association', 'https://wallet.dcap.com.evil.example/.well-known/apple-developer-merchantid-domain-association' ) as $bad ) {
	same( 'a domain file anywhere but Datacap\'s wallet hosts is never fetched (' . $bad . ')', 'https://wallet.dcap.com/.well-known/apple-developer-merchantid-domain-association', Streamline_Order_Payload::apple_pay_domain_file_url( array( 'data' => array( 'payments' => array( 'apple_pay' => array( 'domain_file_url' => $bad ) ) ) ) ) );
}
check( 'the verification address is recognised', Streamline_Order_Payload::is_apple_pay_domain_request( '/.well-known/apple-developer-merchantid-domain-association' ) );
check( 'with a query string too', Streamline_Order_Payload::is_apple_pay_domain_request( '/.well-known/apple-developer-merchantid-domain-association?x=1' ) );
check( 'not a lookalike', ! Streamline_Order_Payload::is_apple_pay_domain_request( '/.well-known/apple-developer-merchantid-domain-association.txt' ) && ! Streamline_Order_Payload::is_apple_pay_domain_request( '/shop/.well-known/apple-developer-merchantid-domain-association' ) && ! Streamline_Order_Payload::is_apple_pay_domain_request( '/' ) );
check( 'Datacap\'s file is taken', Streamline_Order_Payload::is_apple_pay_domain_file( str_repeat( '7b2270', 1500 ) ) );
check( 'an error page is not', ! Streamline_Order_Payload::is_apple_pay_domain_file( '<!DOCTYPE html><html><body>' . str_repeat( 'x', 200 ) . '</body></html>' ) );
check( 'nor an empty answer', ! Streamline_Order_Payload::is_apple_pay_domain_file( '' ) );

// Payment and security checks.
same( 'Authorize.net takes the card on the page', 'page', Streamline_Payment_Checks::entry( 'anet' )['kind'] );
same( 'Stripe\'s other methods are Stripe\'s forms', 'frame', Streamline_Payment_Checks::entry( 'stripe_sepa' )['kind'] );
same( 'an unknown method is "check with your provider"', 'unknown', Streamline_Payment_Checks::entry( 'some_gateway' )['kind'] );
check( 'Authorize.net Debug Mode On is debug logging', Streamline_Payment_Checks::debug_on( array( 'logging' => 'yes' ) ) );
check( 'Debug Mode Off is not', ! Streamline_Payment_Checks::debug_on( array( 'logging' => 'no', 'debug_mode' => 'off' ) ) );
check( 'Authorize.net in production is live', Streamline_Payment_Checks::live( array( 'testmode' => 'production' ) ) );
check( 'Authorize.net in its sandbox is not', ! Streamline_Payment_Checks::live( array( 'testmode' => 'test' ) ) );
check( 'Stripe test mode is not live', ! Streamline_Payment_Checks::live( array( 'testmode' => 'yes' ) ) );
check( 'an environment named sandbox is not live', ! Streamline_Payment_Checks::live( array( 'environment' => 'sandbox' ) ) );

$anet      = array( 'id' => 'anet', 'title' => 'Credit Card', 'settings' => array( 'testmode' => 'production', 'logging' => 'yes' ) );
$findings  = Streamline_Payment_Checks::findings( array( $anet, array( 'id' => 'cod', 'title' => 'Cash on pickup', 'settings' => array() ) ), array( 'plugins' => 8, 'themes' => 0, 'core' => false ) );
$by_id     = array();
foreach ( $findings as $finding ) {
	$by_id[ $finding['id'] ] = $finding;
}
same( 'something to fix now comes first', array( 'payment_debug', 'critical' ), array( $findings[0]['id'], $findings[0]['status'] ) );
check( 'debug logging names the payment method', strpos( $by_id['payment_debug']['paragraphs'][0], 'Authorize.Net (Credit Card): debug logging' ) === 0, $by_id['payment_debug']['paragraphs'][0] );
same( 'debug logging links to that method\'s settings', 'admin.php?page=wc-settings&tab=checkout&section=anet', $by_id['payment_debug']['action']['path'] );
same( 'card fields on the page is recommended, not a verdict', 'recommended', $by_id['card_on_page']['status'] );
check( 'it says SAQ A-EP and whose responsibility it is', strpos( $by_id['card_on_page']['paragraphs'][0], 'SAQ A-EP' ) !== false && strpos( $by_id['card_on_page']['paragraphs'][0], 'merchant\'s responsibility' ) !== false );
check( 'it recommends Card (Streamline) because Streamline and Datacap carry the card-data side', strpos( $by_id['card_on_page']['paragraphs'][1], 'Recommended: Card (Streamline)' ) === 0 && strpos( $by_id['card_on_page']['paragraphs'][1], 'carry the card-data side of PCI compliance' ) !== false );
foreach ( $findings as $finding ) {
	check( 'no finding says the merchant is or is not compliant (' . $finding['id'] . ')', ! preg_match( '/\b(not compliant|non-compliant|are compliant|is compliant)\b/i', implode( ' ', $finding['paragraphs'] ) ) );
}
same( 'updates waiting while card fields are on the page', '8 plugins have updates waiting', $by_id['updates_waiting']['label'] );
$both = Streamline_Payment_Checks::findings( array( $anet, array( 'id' => 'streamline_card', 'title' => 'Card (Streamline)', 'settings' => array() ) ), array( 'plugins' => 0, 'themes' => 0, 'core' => false ) );
$both_page = array_values( array_filter( $both, static function ( $f ) { return $f['id'] === 'card_on_page'; } ) )[0];
check( 'with Card (Streamline) on beside Authorize.net, it says the site stays in A-EP while both are on', strpos( $both_page['paragraphs'][1], 'Card (Streamline) is on' ) === 0 && strpos( $both_page['paragraphs'][1], 'stays in SAQ A-EP' ) !== false );
same( 'with both on, the action opens the payment methods, where the other one is switched off', 'admin.php?page=wc-settings&tab=checkout', $both_page['action']['path'] );
check( 'no updates finding when nothing is waiting', ! in_array( 'updates_waiting', array_column( $both, 'id' ), true ) );
$clean = Streamline_Payment_Checks::findings( array( array( 'id' => 'streamline_card', 'title' => 'Card (Streamline)', 'settings' => array() ), array( 'id' => 'stripe', 'title' => 'Stripe', 'settings' => array( 'testmode' => 'yes', 'logging' => 'yes' ) ) ), array( 'plugins' => 3, 'themes' => 0, 'core' => true ) );
same( 'frames only, and debug logging only in test mode: all good', array( 'good', 'good' ), array_column( $clean, 'status' ) );
$clean_page = array_values( array_filter( $clean, static function ( $f ) { return $f['id'] === 'card_on_page'; } ) )[0];
same( 'each method is named once, by its own title when that already says who it is', 'Card (Streamline): Datacap\'s secure frame, charged through Streamline.', $clean_page['paragraphs'][0] );
check( 'without card fields on the page, updates are left to WordPress\'s own check', ! in_array( 'updates_waiting', array_column( $clean, 'id' ), true ) );
// The report Streamline keeps with this website's key.
$anet_debug = array( 'id' => 'anet', 'title' => 'Authorize.net Payments for WooCommerce', 'settings' => array( 'testmode' => 'production', 'logging' => 'yes', 'login_id' => 'SECRET-LOGIN', 'transaction_key' => 'SECRET-TXKEY' ) );
$report_findings = Streamline_Payment_Checks::findings( array( $anet_debug ), array( 'plugins' => 0, 'themes' => 0, 'core' => false ) );
$report = Streamline_Payment_Checks::report_body( array( $anet_debug ), $report_findings, '11.3.2', '0.6.0', 'https://shop.example.com/' );
same( 'the report names the platform and versions', array( 'woocommerce', '11.3.2', '0.6.0', 'https://shop.example.com/' ), array( $report['platform'], $report['platform_version'], $report['plugin_version'], $report['website_url'] ) );
same( 'each method with how it takes card details', array( array( 'id' => 'anet', 'title' => 'Authorize.net Payments for WooCommerce', 'card_details' => 'page' ) ), $report['payment_methods'] );
same( 'each check with its status, and its paragraphs as one detail', array( 'payment_debug', 'critical' ), array( $report['checks'][0]['id'], $report['checks'][0]['status'] ) );
check( 'a check\'s detail is its paragraphs', strpos( $report['checks'][0]['detail'], 'debug logging (Debug Mode) is on' ) !== false );
check( 'never a setting\'s value', strpos( (string) json_encode( $report ), 'SECRET-' ) === false );
same( 'long text is cut to what Streamline keeps', 200, mb_strlen( Streamline_Payment_Checks::report_body( array(), array( array( 'id' => 'x', 'status' => 'good', 'label' => str_repeat( 'é', 300 ), 'paragraphs' => array() ) ), '', '', '' )['checks'][0]['label'] ) );
$sent = array( 'sig' => Streamline_Payment_Checks::report_signature( $report ), 'at' => 1000000 );
check( 'first report is due', Streamline_Payment_Checks::report_due( $report, false, 1000000 ) );
check( 'unchanged and recent: not sent again', ! Streamline_Payment_Checks::report_due( $report, $sent, 1000000 + 3600 ) );
check( 'unchanged but a day old: sent again', Streamline_Payment_Checks::report_due( $report, $sent, 1000000 + 86400 ) );
$changed = $report;
$changed['checks'][0]['status'] = 'good';
check( 'changed: sent at once', Streamline_Payment_Checks::report_due( $changed, $sent, 1000000 + 60 ) );
check( 'a payment method\'s settings option counts', Streamline_Payment_Checks::is_payment_settings( 'woocommerce_anet_settings' ) && Streamline_Payment_Checks::is_payment_settings( 'woocommerce_ppcp-gateway_settings' ) );
check( 'other options do not', ! Streamline_Payment_Checks::is_payment_settings( 'woocommerce_currency' ) && ! Streamline_Payment_Checks::is_payment_settings( 'streamline_order_push' ) );
same( 'updates read naturally', '1 plugin, 2 themes and WordPress have updates waiting', Streamline_Payment_Checks::updates_waiting( array( 'plugins' => 1, 'themes' => 2, 'core' => true ) ) );
same( 'one update reads naturally', 'WordPress has an update waiting', Streamline_Payment_Checks::updates_waiting( array( 'plugins' => 0, 'themes' => 0, 'core' => true ) ) );
check( 'a dismissed notice comes back when another method turns debug logging on', Streamline_Payment_Checks::signature( $by_id['payment_debug'] ) !== Streamline_Payment_Checks::signature( array_merge( $by_id['payment_debug'], array( 'gateways' => array( 'anet', 'stripe' ) ) ) ) );

echo $passes . ' passed, ' . $failures . " failed\n";
exit( $failures === 0 ? 0 : 1 );
