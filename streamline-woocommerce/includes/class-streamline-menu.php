<?php
/**
 * The website's side of the Items screen: what the store sells on WooCommerce, with each
 * product's variations and the choices its add-on fields offer.
 *
 * Add-on fields are read from Advanced Product Fields when it is active. Other add-on
 * plugins still reach the register (their choices are read from each order line), but
 * only these fields can be listed before an order exists.
 */

if ( ! defined( 'ABSPATH' ) && PHP_SAPI !== 'cli' ) {
	exit;
}

final class Streamline_Menu {

	const MAX_PRODUCTS = 400;

	/**
	 * How the register asks for an Advanced Product Fields field: one choice, any number,
	 * or a typed answer. Null for fields that collect nothing (headings, images).
	 */
	public static function kind( string $type ): ?string {
		if ( in_array( $type, array( 'checkboxes', 'multi-color-swatch', 'multi-image-swatch', 'multi-text-swatch' ), true ) ) {
			return 'multi';
		}
		if ( in_array( $type, array( 'select', 'radio', 'color-swatch', 'image-swatch', 'text-swatch', 'true-false' ), true ) ) {
			return 'select';
		}
		if ( in_array( $type, array( 'text', 'textarea', 'number', 'email', 'url', 'date' ), true ) ) {
			return 'text';
		}
		return null;
	}

	/**
	 * A product's Advanced Product Fields, by field id. Empty when the plugin is not active
	 * or the product has none.
	 *
	 * @param WC_Product $product the product itself, never a variation
	 * @return array<string, array{id:string, label:string, kind:string, choices:array<int, array{slug:string, label:string}>}>
	 */
	public static function wapf_fields( $product ): array {
		if ( ! class_exists( '\\SW_WAPF\\Includes\\Classes\\Field_Groups' ) || ! is_object( $product ) ) {
			return array();
		}
		$out = array();
		foreach ( (array) \SW_WAPF\Includes\Classes\Field_Groups::get_field_groups_of_product( $product ) as $group ) {
			foreach ( (array) ( $group->fields ?? array() ) as $field ) {
				$kind = self::kind( (string) ( $field->type ?? '' ) );
				if ( $kind === null ) {
					continue;
				}
				$choices = array();
				foreach ( (array) ( $field->options['choices'] ?? array() ) as $choice ) {
					$label = trim( html_entity_decode( (string) ( $choice['label'] ?? '' ), ENT_QUOTES, 'UTF-8' ) );
					if ( $label !== '' ) {
						$choices[] = array( 'slug' => (string) ( $choice['slug'] ?? '' ), 'label' => $label );
					}
				}
				$out[ (string) $field->id ] = array(
					'id'      => (string) $field->id,
					'label'   => trim( html_entity_decode( (string) $field->label, ENT_QUOTES, 'UTF-8' ) ),
					'kind'    => $kind,
					'choices' => $choices,
				);
			}
		}
		return $out;
	}

	/**
	 * Every published product, for the Items screen.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function products(): array {
		$products = wc_get_products( array(
			'status'  => 'publish',
			'limit'   => self::MAX_PRODUCTS,
			'orderby' => array( 'menu_order' => 'ASC', 'title' => 'ASC' ),
			'type'    => array( 'simple', 'variable' ),
		) );
		$out = array();
		foreach ( $products as $product ) {
			$categories = array();
			foreach ( (array) $product->get_category_ids() as $category_id ) {
				$term = get_term( (int) $category_id, 'product_cat' );
				if ( $term && ! is_wp_error( $term ) ) {
					$categories[] = html_entity_decode( $term->name, ENT_QUOTES, 'UTF-8' );
				}
			}
			$variations = array();
			if ( $product->is_type( 'variable' ) ) {
				foreach ( $product->get_children() as $child_id ) {
					$variation = wc_get_product( $child_id );
					if ( ! $variation instanceof WC_Product_Variation || $variation->get_status() !== 'publish' ) {
						continue;
					}
					$variations[] = array(
						'id'          => (int) $variation->get_id(),
						'label'       => self::variation_label( $variation ),
						'price_cents' => self::cents( $variation->get_price() ),
					);
				}
			}
			$fields = array();
			foreach ( self::wapf_fields( $product ) as $field ) {
				$labels = array();
				foreach ( $field['choices'] as $choice ) {
					$labels[] = $choice['label'];
				}
				$fields[] = array( 'id' => $field['id'], 'label' => $field['label'], 'kind' => $field['kind'], 'choices' => $labels );
			}
			$image = $product->get_image_id() ? wp_get_attachment_image_url( (int) $product->get_image_id(), 'thumbnail' ) : '';
			$out[] = array(
				'id'          => (int) $product->get_id(),
				'name'        => html_entity_decode( $product->get_name(), ENT_QUOTES, 'UTF-8' ),
				'price_cents' => self::cents( $product->get_price() ),
				'image'       => $image ? (string) $image : '',
				'categories'  => $categories,
				'variations'  => $variations,
				'fields'      => $fields,
				'edit_url'    => (string) get_edit_post_link( (int) $product->get_id(), 'raw' ),
			);
		}
		return $out;
	}

	/** "Large", or "Large, Red" for a variation of two attributes. */
	private static function variation_label( WC_Product_Variation $variation ): string {
		$parts = array();
		foreach ( $variation->get_variation_attributes( false ) as $taxonomy => $value ) {
			if ( $value === '' ) {
				$parts[] = 'Any ' . wc_attribute_label( (string) $taxonomy );
				continue;
			}
			$term    = taxonomy_exists( (string) $taxonomy ) ? get_term_by( 'slug', (string) $value, (string) $taxonomy ) : null;
			$parts[] = $term ? html_entity_decode( $term->name, ENT_QUOTES, 'UTF-8' ) : (string) $value;
		}
		if ( ! $parts ) {
			return 'Variation ' . $variation->get_id();
		}
		return self::without_prefix( implode( ', ', $parts ), html_entity_decode( (string) get_the_title( $variation->get_parent_id() ), ENT_QUOTES, 'UTF-8' ) );
	}

	/**
	 * A variation named after its product ("Cheese Quesadilla Add Protein" under "Cheese
	 * Quesadilla") reads as just its difference beside the product's name. Display only;
	 * orders still carry the exact names.
	 */
	public static function without_prefix( string $label, string $product ): string {
		$product = trim( $product );
		if ( $product === '' || stripos( $label, $product ) !== 0 ) {
			return $label;
		}
		$rest = (string) preg_replace( '/^[\s\-\x{2013}\x{2014},:]+/u', '', substr( $label, strlen( $product ) ) );
		return $rest === '' ? $label : $rest;
	}

	/** @param mixed $price */
	private static function cents( $price ): int {
		return (int) round( (float) $price * 100 );
	}
}
