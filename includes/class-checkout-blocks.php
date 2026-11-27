<?php
/**
 * Cart & Checkout blocks (Store API).
 *
 * @package Wtyczkownia\InPost
 */

namespace Wtyczkownia\InPost;

use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use Automattic\WooCommerce\StoreApi\Schemas\V1\CartSchema;

defined( 'ABSPATH' ) || exit;

/**
 * Block checkout integration.
 */
class Checkout_Blocks {

	const NAMESPACE = 'wtyczkownia-inpost';

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'woocommerce_blocks_loaded', array( __CLASS__, 'register_store_api' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ), 20 );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( __CLASS__, 'save_order' ), 10, 2 );

		// woocommerce_blocks_loaded may already have fired.
		if ( did_action( 'woocommerce_blocks_loaded' ) ) {
			self::register_store_api();
		}
	}

	/**
	 * Expose the point on the cart and accept updates from the client.
	 */
	public static function register_store_api() {
		static $done = false;
		if ( $done || ! function_exists( 'woocommerce_store_api_register_endpoint_data' ) ) {
			return;
		}
		$done = true;

		woocommerce_store_api_register_endpoint_data(
			array(
				'endpoint'        => CartSchema::IDENTIFIER,
				'namespace'       => self::NAMESPACE,
				'data_callback'   => static function () {
					return array( 'point' => Plugin::get_session_point() );
				},
				'schema_callback' => static function () {
					return array(
						'point' => array(
							'description' => 'Selected InPost point.',
							'type'        => array( 'object', 'null' ),
							'context'     => array( 'view', 'edit' ),
							'readonly'    => true,
						),
					);
				},
				'schema_type'     => ARRAY_A,
			)
		);

		woocommerce_store_api_register_update_callback(
			array(
				'namespace' => self::NAMESPACE,
				'callback'  => static function ( $data ) {
					if ( array_key_exists( 'point', $data ) ) {
						Plugin::set_session_point( Plugin::sanitize_point( $data['point'] ) );
					}
					// Block checkout does not send the payment method until the order is placed;
					// store it so COD rules can update the available shipping rates.
					if ( isset( $data['payment_method'] ) && WC()->session ) {
						WC()->session->set( 'chosen_payment_method', sanitize_key( $data['payment_method'] ) );
					}
				},
			)
		);
	}

	/**
	 * Enqueue block integration script when a cart/checkout block is on the page.
	 */
	public static function enqueue() {
		if ( ! ( is_cart() || is_checkout() ) || is_order_received_page() ) {
			return;
		}
		if ( ! has_block( 'woocommerce/cart' ) && ! has_block( 'woocommerce/checkout' ) ) {
			return;
		}
		Assets::enqueue();
		wp_enqueue_script(
			'wtyczkownia-inpost-blocks',
			Assets::url( 'js/blocks.js' ),
			array( 'wc-blocks-checkout', 'wp-plugins', 'wp-element', 'wp-data', Assets::PICKER ),
			Assets::ver( 'js/blocks.js' ),
			true
		);
		wp_add_inline_script(
			'wtyczkownia-inpost-blocks',
			'window.wtyczkowniaInPostQuery = ' . wp_json_encode( Assets::customer_query() ) . ';',
			'before'
		);
	}

	/**
	 * Validate and save the point when a block checkout order is placed.
	 *
	 * @param \WC_Order        $order   Order.
	 * @param \WP_REST_Request $request Request.
	 * @throws RouteException When no point is selected.
	 */
	public static function save_order( $order, $request ) {
		if ( ! Plugin::order_uses_method( $order ) ) {
			return;
		}
		$point = Plugin::verify_point( Plugin::get_session_point() );
		if ( ! $point ) {
			throw new RouteException( 'wtyczkownia_parcel_locker_missing', esc_html( Plugin::missing_point_message() ), 400 );
		}
		Plugin::set_order_point( $order, $point );
	}
}
