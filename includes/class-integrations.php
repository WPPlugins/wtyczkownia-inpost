<?php
/**
 * Parcel locker data for external systems (Base/BaseLinker, Apilo, Sellasist, ERPs...)
 * reading orders through the WooCommerce REST API.
 *
 * The point is written as meta of the parcel locker shipping line, so it comes in
 * shipping_lines[].meta_data of GET /wp-json/wc/v3/orders/<id>:
 * delivery_point_id, delivery_point_name, delivery_point_address, delivery_point_postcode,
 * delivery_point_city, _paczkomat_id, _parcel_machine_id.
 *
 * @package Wtyczkownia\InPost
 */

namespace Wtyczkownia\InPost;

defined( 'ABSPATH' ) || exit;

/**
 * Integration fields.
 */
class Integrations {

	const BACKFILL = 'wtyczkownia_inpost_backfill';
	const VERSION  = 3; // Bump to rewrite the fields on existing orders.

	/**
	 * Shipping line meta keys.
	 */
	const KEYS = array( 'delivery_point_id', 'delivery_point_name', 'delivery_point_address', 'delivery_point_postcode', 'delivery_point_city', '_paczkomat_id', '_parcel_machine_id' );

	/**
	 * Order meta written by earlier versions (removed on update).
	 */
	const OLD_ORDER_KEYS = array( '_parcel_machine_id', '_parcel_machine_desc', '_paczkomat_id', 'delivery_point_id', 'delivery_point_name', 'delivery_point_address', 'delivery_point_postcode', 'delivery_point_city' );

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'wtyczkownia_inpost_point_saved', array( __CLASS__, 'write' ), 10, 2 );
		add_filter( 'woocommerce_hidden_order_itemmeta', array( __CLASS__, 'hide_in_admin' ) );
		add_filter( 'woocommerce_order_item_get_formatted_meta_data', array( __CLASS__, 'hide_on_front' ), 10, 2 );
		add_action( self::BACKFILL, array( __CLASS__, 'backfill' ) );
		add_action( 'admin_init', array( __CLASS__, 'maybe_schedule_backfill' ) );
	}

	/**
	 * Point as shipping line meta.
	 *
	 * @param array $point Point.
	 * @return array
	 */
	public static function fields( $point ) {
		$code     = (string) $point['name'];
		$address  = trim( (string) ( $point['line1'] ?? '' ) );
		$postcode = trim( (string) ( $point['postcode'] ?? '' ) );
		$city     = trim( (string) ( $point['city'] ?? '' ) );
		$full     = trim( $address . ( $postcode || $city ? ', ' . trim( $postcode . ' ' . $city ) : '' ), ', ' );
		return array(
			'delivery_point_id'       => $code,
			'delivery_point_name'     => $full ? $code . ', ' . $full : $code, // "KRA10HO, Bobrzyńskiego 37, 30-348 Kraków".
			'delivery_point_address'  => $address,
			'delivery_point_postcode' => $postcode,
			'delivery_point_city'     => $city,
			'_paczkomat_id'           => $code,
			'_parcel_machine_id'      => $code,
		);
	}

	/**
	 * Write the point on the parcel locker shipping line (called before the order is saved).
	 *
	 * @param \WC_Order $order Order.
	 * @param array     $point Point.
	 */
	public static function write( $order, $point ) {
		$fields = self::fields( $point );
		foreach ( $order->get_shipping_methods() as $item ) {
			if ( ! Plugin::is_locker_rate( $item->get_method_id() ) ) {
				continue;
			}
			foreach ( $fields as $key => $value ) {
				$item->update_meta_data( $key, $value );
			}
			$item->delete_meta_data( 'Paczkomat' ); // Written by 1.0.0 builds before this change.
			if ( $item->get_id() ) { // A new item is saved together with the order.
				$item->save_meta_data();
			}
		}

		/**
		 * After the point was written on the shipping line (add keys for other systems here).
		 *
		 * @param \WC_Order $order  Order.
		 * @param array     $fields Shipping line meta.
		 */
		do_action( 'wtyczkownia_inpost_integration_fields', $order, $fields );
	}

	/**
	 * The admin shows the point in its own box: hide the raw keys under the shipping method.
	 *
	 * @param string[] $keys Hidden keys.
	 * @return string[]
	 */
	public static function hide_in_admin( $keys ) {
		return array_merge( $keys, self::KEYS );
	}

	/**
	 * The point has its own box in e-mails and on the order page: hide the keys there,
	 * keep them in the REST API.
	 *
	 * @param array          $meta Formatted meta.
	 * @param \WC_Order_Item $item Item.
	 * @return array
	 */
	public static function hide_on_front( $meta, $item ) {
		if ( ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ! $item instanceof \WC_Order_Item_Shipping ) {
			return $meta;
		}
		foreach ( $meta as $id => $entry ) {
			if ( in_array( $entry->key, self::KEYS, true ) || 'Paczkomat' === $entry->key ) {
				unset( $meta[ $id ] );
			}
		}
		return $meta;
	}

	/* ------------------------------------------------------------------ existing orders */

	/**
	 * Once per field version: rewrite the fields on orders made before.
	 */
	public static function maybe_schedule_backfill() {
		if ( (int) get_option( 'wtyczkownia_inpost_fields_version' ) >= self::VERSION ) {
			return;
		}
		update_option( 'wtyczkownia_inpost_fields_version', self::VERSION, false );
		self::queue( 1 );
	}

	/**
	 * Queue a backfill page.
	 *
	 * @param int $page Page.
	 */
	protected static function queue( $page ) {
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( self::BACKFILL, array( (int) $page ), 'wtyczkownia-inpost' );
		} else {
			wp_schedule_single_event( time() + 30, self::BACKFILL, array( (int) $page ) );
		}
	}

	/**
	 * Backfill in batches of 100 orders.
	 *
	 * @param int $page Page.
	 */
	public static function backfill( $page = 1 ) {
		$orders = wc_get_orders(
			array(
				'limit'      => 100,
				'page'       => max( 1, (int) $page ),
				'type'       => 'shop_order',
				'orderby'    => 'ID',
				'order'      => 'ASC',
				'meta_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					array(
						'key'     => Plugin::META_KEY,
						'compare' => 'EXISTS',
					),
				),
			)
		);
		foreach ( $orders as $order ) {
			$point = Plugin::get_order_point( $order );
			if ( ! $point ) {
				continue;
			}
			self::write( $order, $point );
			foreach ( self::OLD_ORDER_KEYS as $key ) {
				$order->delete_meta_data( $key );
			}
			$order->save();
		}
		if ( 100 === count( $orders ) ) {
			self::queue( (int) $page + 1 );
		}
	}
}
