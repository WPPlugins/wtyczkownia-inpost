<?php
/**
 * Cash on delivery rules.
 *
 * When the customer picks a cash-on-delivery payment method, our shipping
 * methods where the shop turned cash on delivery off are removed from the rates.
 *
 * @package Wtyczkownia\InPost
 */

namespace Wtyczkownia\InPost;

use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;

defined( 'ABSPATH' ) || exit;

/**
 * COD handling.
 */
class Cod {

	const PACKAGE_FLAG = 'wtyczkownia_cod';

	/**
	 * Hooks.
	 */
	public static function init() {
		add_filter( 'woocommerce_cart_shipping_packages', array( __CLASS__, 'flag_packages' ) );
		add_filter( 'woocommerce_package_rates', array( __CLASS__, 'filter_rates' ), 100, 2 );
		add_action( 'woocommerce_after_checkout_validation', array( __CLASS__, 'validate_classic' ), 20, 2 );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( __CLASS__, 'validate_blocks' ), 5, 2 );
	}

	/**
	 * All shipping method ids that belong to this plugin (and add-ons).
	 *
	 * @return string[]
	 */
	public static function our_method_ids() {
		return (array) apply_filters( 'wtyczkownia_inpost_all_method_ids', array( Plugin::METHOD_ID, Plugin::COURIER_ID ) );
	}

	/**
	 * Method ids that always accept cash on delivery, whatever their options (filterable).
	 *
	 * @return string[]
	 */
	public static function cod_method_ids() {
		return (array) apply_filters( 'wtyczkownia_inpost_cod_method_ids', array() );
	}

	/**
	 * Payment gateway ids treated as cash on delivery.
	 *
	 * @return string[]
	 */
	public static function cod_gateways() {
		$gateways = Plugin::setting( 'cod_gateways', array( 'cod' ) );
		return (array) apply_filters( 'wtyczkownia_inpost_cod_gateways', is_array( $gateways ) ? $gateways : array( 'cod' ) );
	}

	/**
	 * Is the gateway a COD gateway?
	 *
	 * @param string $gateway_id Gateway id.
	 * @return bool
	 */
	public static function is_cod_gateway( $gateway_id ) {
		return '' !== (string) $gateway_id && in_array( (string) $gateway_id, self::cod_gateways(), true );
	}

	/**
	 * Is COD the payment method chosen in the session?
	 *
	 * @return bool
	 */
	public static function session_is_cod() {
		if ( ! function_exists( 'WC' ) || ! WC()->session ) {
			return false;
		}
		return self::is_cod_gateway( WC()->session->get( 'chosen_payment_method', '' ) );
	}

	/**
	 * Should this rate be hidden for COD? Only when the shop turned COD off for the method.
	 *
	 * @param string $method_id   Method id.
	 * @param int    $instance_id Shipping zone method instance.
	 * @return bool
	 */
	public static function blocks_cod( $method_id, $instance_id = 0 ) {
		if ( ! in_array( $method_id, self::our_method_ids(), true ) || in_array( $method_id, self::cod_method_ids(), true ) ) {
			return false;
		}
		$method = $instance_id ? \WC_Shipping_Zones::get_shipping_method( (int) $instance_id ) : null;
		return $method && method_exists( $method, 'supports_cod' ) && ! $method->supports_cod();
	}

	/**
	 * Add the COD flag to packages so cached rates are recalculated when it changes.
	 *
	 * @param array $packages Packages.
	 * @return array
	 */
	public static function flag_packages( $packages ) {
		$cod = self::session_is_cod();
		foreach ( $packages as $i => $package ) {
			$packages[ $i ][ self::PACKAGE_FLAG ] = $cod;
		}
		return $packages;
	}

	/**
	 * Remove non-COD methods when COD is chosen.
	 *
	 * @param \WC_Shipping_Rate[] $rates   Rates.
	 * @param array               $package Package.
	 * @return \WC_Shipping_Rate[]
	 */
	public static function filter_rates( $rates, $package ) {
		if ( empty( $package[ self::PACKAGE_FLAG ] ) ) {
			return $rates;
		}
		foreach ( $rates as $id => $rate ) {
			if ( self::blocks_cod( $rate->get_method_id(), $rate->get_instance_id() ) ) {
				unset( $rates[ $id ] );
			}
		}
		return $rates;
	}

	/**
	 * Classic checkout: block the order as a safety net.
	 *
	 * @param array     $data   Data.
	 * @param \WP_Error $errors Errors.
	 */
	public static function validate_classic( $data, $errors ) {
		if ( ! self::is_cod_gateway( $data['payment_method'] ?? '' ) ) {
			return;
		}
		foreach ( (array) ( $data['shipping_method'] ?? array() ) as $rate_id ) {
			$parts = explode( ':', (string) $rate_id );
			if ( self::blocks_cod( $parts[0], isset( $parts[1] ) ? (int) $parts[1] : 0 ) ) {
				$errors->add( 'shipping', self::message() );
				return;
			}
		}
	}

	/**
	 * Block checkout: block the order as a safety net.
	 *
	 * @param \WC_Order        $order   Order.
	 * @param \WP_REST_Request $request Request.
	 * @throws RouteException When COD is not allowed.
	 */
	public static function validate_blocks( $order, $request ) {
		$gateway = $request->get_param( 'payment_method' );
		$gateway = $gateway ? $gateway : $order->get_payment_method();
		if ( ! self::is_cod_gateway( $gateway ) ) {
			return;
		}
		foreach ( $order->get_shipping_methods() as $item ) {
			if ( self::blocks_cod( $item->get_method_id(), $item->get_instance_id() ) ) {
				throw new RouteException( 'wtyczkownia_cod_not_available', esc_html( self::message() ), 400 );
			}
		}
	}

	/**
	 * Error message.
	 *
	 * @return string
	 */
	public static function message() {
		return __( 'Cash on delivery is not available for the selected InPost shipping method. Please choose another shipping or payment method.', 'wtyczkownia-inpost' );
	}
}
