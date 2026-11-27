<?php
/**
 * Main plugin class.
 *
 * @package Wtyczkownia\InPost
 */

namespace Wtyczkownia\InPost;

defined( 'ABSPATH' ) || exit;

/**
 * Bootstraps the plugin and holds shared helpers.
 */
final class Plugin {

	const SLUG        = 'wtyczkownia-inpost';
	const METHOD_ID   = 'wtyczkownia_parcel_locker';
	const COURIER_ID  = 'wtyczkownia_inpost_courier';
	const OPTION      = 'wtyczkownia_inpost_settings';
	const SESSION_KEY = 'wtyczkownia_inpost_point';
	const META_KEY    = '_wtyczkownia_parcel_locker';
	const PRO_URL     = 'https://wtyczkownia.pl/';

	/**
	 * Singleton.
	 *
	 * @var Plugin|null
	 */
	private static $instance = null;

	/**
	 * Get instance.
	 *
	 * @return Plugin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor.
	 */
	private function __construct() {
		// Translations come from translate.wordpress.org and load just in time.

		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action( 'admin_notices', array( $this, 'notice_missing_woocommerce' ) );
			return;
		}

		require_once WTYCZKOWNIA_INPOST_DIR . 'includes/class-points-api.php';
		require_once WTYCZKOWNIA_INPOST_DIR . 'includes/class-settings.php';
		require_once WTYCZKOWNIA_INPOST_DIR . 'includes/class-assets.php';
		require_once WTYCZKOWNIA_INPOST_DIR . 'includes/class-checkout-classic.php';
		require_once WTYCZKOWNIA_INPOST_DIR . 'includes/class-checkout-blocks.php';
		require_once WTYCZKOWNIA_INPOST_DIR . 'includes/class-order-display.php';
		require_once WTYCZKOWNIA_INPOST_DIR . 'includes/class-cod.php';
		require_once WTYCZKOWNIA_INPOST_DIR . 'includes/class-integrations.php';

		add_action( 'woocommerce_shipping_init', array( $this, 'load_shipping_method' ) );
		add_filter( 'woocommerce_shipping_methods', array( $this, 'register_shipping_method' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( WTYCZKOWNIA_INPOST_FILE ), array( $this, 'action_links' ) );

		Points_API::init();
		Settings::init();
		Assets::init();
		Checkout_Classic::init();
		Checkout_Blocks::init();
		Order_Display::init();
		Cod::init();
		Integrations::init();

		/**
		 * Fires when the free plugin is fully loaded. Add-ons (e.g. PRO) should hook here.
		 *
		 * @param Plugin $plugin Plugin instance.
		 */
		do_action( 'wtyczkownia_inpost_loaded', $this );
	}

	/**
	 * Load the shipping method class.
	 */
	public function load_shipping_method() {
		require_once WTYCZKOWNIA_INPOST_DIR . 'includes/class-shipping-method.php';
	}

	/**
	 * Register shipping method.
	 *
	 * @param array $methods Methods.
	 * @return array
	 */
	public function register_shipping_method( $methods ) {
		$methods[ self::METHOD_ID ]  = Parcel_Locker_Method::class;
		$methods[ self::COURIER_ID ] = Courier_Method::class;
		return $methods;
	}

	/**
	 * Plugin list links.
	 *
	 * @param array $links Links.
	 * @return array
	 */
	public function action_links( $links ) {
		$custom = array(
			'<a href="' . esc_url( Settings::url() ) . '">' . esc_html__( 'Settings', 'wtyczkownia-inpost' ) . '</a>',
		);
		if ( ! self::is_pro_active() ) {
			$custom[] = '<a href="' . esc_url( self::PRO_URL ) . '" target="_blank" rel="noopener">' . esc_html__( 'Get PRO', 'wtyczkownia-inpost' ) . '</a>';
		}
		return array_merge( $custom, $links );
	}

	/**
	 * Missing WooCommerce notice.
	 */
	public function notice_missing_woocommerce() {
		echo '<div class="notice notice-error"><p>' . esc_html__( 'Wtyczkownia - Shipping for InPost requires WooCommerce to be installed and active.', 'wtyczkownia-inpost' ) . '</p></div>';
	}

	/* ---------------------------------------------------------------------
	 * Shared helpers
	 * ------------------------------------------------------------------ */

	/**
	 * Whether the PRO add-on is active.
	 *
	 * @return bool
	 */
	public static function is_pro_active() {
		return (bool) apply_filters( 'wtyczkownia_inpost_is_pro', false );
	}

	/**
	 * Get a plugin setting.
	 *
	 * @param string $key     Key.
	 * @param mixed  $default Default.
	 * @return mixed
	 */
	public static function setting( $key, $default = '' ) {
		$defaults = array(
			'map_mode'    => 'builtin',
			'token'       => '',
			'environment' => 'production',
			'point_types' => 'all',
			'cod_gateways' => array( 'cod' ),
		);
		$options  = wp_parse_args( (array) get_option( self::OPTION, array() ), $defaults );
		return $options[ $key ] ?? $default;
	}

	/**
	 * Effective map mode: Geowidget only when a token is set.
	 *
	 * @return string geowidget|builtin
	 */
	public static function map_mode() {
		$mode = 'geowidget' === self::setting( 'map_mode' ) && '' !== trim( (string) self::setting( 'token' ) ) ? 'geowidget' : 'builtin';
		return apply_filters( 'wtyczkownia_inpost_map_mode', $mode );
	}

	/**
	 * Is the given rate id (e.g. "wtyczkownia_parcel_locker:3") ours?
	 *
	 * @param string $rate_id Rate id.
	 * @return bool
	 */
	public static function is_locker_rate( $rate_id ) {
		return in_array( strtok( (string) $rate_id, ':' ), self::locker_method_ids(), true );
	}

	/**
	 * Shipping method ids that need a parcel locker (PRO adds its COD variant).
	 *
	 * @return string[]
	 */
	public static function locker_method_ids() {
		return (array) apply_filters( 'wtyczkownia_inpost_method_ids', array( self::METHOD_ID ) );
	}

	/**
	 * Selection mode per shipping method instance: [instance_id => both|map|select].
	 *
	 * @return array
	 */
	public static function selection_modes() {
		static $modes = null;
		if ( null !== $modes ) {
			return $modes;
		}
		$modes = array();
		if ( ! class_exists( 'WC_Shipping_Zones' ) ) {
			return $modes;
		}
		$zones   = \WC_Shipping_Zones::get_zones();
		$methods = array();
		foreach ( $zones as $zone ) {
			$methods = array_merge( $methods, array_values( (array) $zone['shipping_methods'] ) );
		}
		$rest    = new \WC_Shipping_Zone( 0 );
		$methods = array_merge( $methods, array_values( $rest->get_shipping_methods() ) );
		foreach ( $methods as $method ) {
			if ( in_array( $method->id, self::locker_method_ids(), true ) ) {
				$modes[ (int) $method->instance_id ] = method_exists( $method, 'get_selection_mode' ) ? $method->get_selection_mode() : 'both';
			}
		}
		return $modes;
	}

	/**
	 * Selection mode for an instance.
	 *
	 * @param int $instance_id Instance id.
	 * @return string
	 */
	public static function selection_mode( $instance_id ) {
		$modes = self::selection_modes();
		return $modes[ (int) $instance_id ] ?? 'both';
	}

	/**
	 * Whether our method is currently chosen in the cart session.
	 *
	 * @return bool
	 */
	public static function is_chosen_in_session() {
		if ( ! function_exists( 'WC' ) || ! WC()->session ) {
			return false;
		}
		$chosen = (array) WC()->session->get( 'chosen_shipping_methods', array() );
		foreach ( $chosen as $rate_id ) {
			if ( self::is_locker_rate( $rate_id ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether the order uses our method.
	 *
	 * @param \WC_Order $order Order.
	 * @return bool
	 */
	public static function order_uses_method( $order ) {
		if ( ! $order instanceof \WC_Order ) {
			return false;
		}
		foreach ( $order->get_shipping_methods() as $item ) {
			if ( self::is_locker_rate( $item->get_method_id() ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Sanitize a point coming from the browser.
	 *
	 * @param mixed $raw Raw data.
	 * @return array|null
	 */
	public static function sanitize_point( $raw ) {
		// Callers pass already unslashed input: unslashing again would strip JSON escapes (\u00f3 -> u00f3).
		if ( is_string( $raw ) ) {
			$raw = json_decode( $raw, true );
		}
		if ( ! is_array( $raw ) || empty( $raw['name'] ) ) {
			return null;
		}
		$name = strtoupper( sanitize_text_field( (string) $raw['name'] ) );
		if ( ! preg_match( '/^[A-Z0-9-]{3,32}$/', $name ) ) {
			return null;
		}
		$text = static function ( $key ) use ( $raw ) {
			return isset( $raw[ $key ] ) ? mb_substr( sanitize_text_field( (string) $raw[ $key ] ), 0, 255 ) : '';
		};
		return array(
			'name'        => $name,
			'type'        => in_array( $raw['type'] ?? '', array( 'locker', 'pop' ), true ) ? $raw['type'] : 'locker',
			'line1'       => $text( 'line1' ),
			'line2'       => $text( 'line2' ),
			'city'        => $text( 'city' ),
			'postcode'    => $text( 'postcode' ),
			'description' => $text( 'description' ),
			'hours'       => $text( 'hours' ),
			'lat'         => isset( $raw['lat'] ) ? (float) $raw['lat'] : 0.0,
			'lng'         => isset( $raw['lng'] ) ? (float) $raw['lng'] : 0.0,
		);
	}

	/**
	 * Check the chosen point against the InPost points API before the order is placed.
	 *
	 * Returns the official point data (so the address can't be tampered with), null when the code
	 * does not exist (or its type is not allowed), or the given point when the API can't be reached.
	 *
	 * @param array|null $point Sanitized point.
	 * @return array|null
	 */
	public static function verify_point( $point ) {
		if ( ! $point || ! apply_filters( 'wtyczkownia_inpost_verify_point', true, $point ) ) {
			return $point;
		}
		$official = Points_Api::get_point( $point['name'] );
		if ( is_wp_error( $official ) ) {
			return $point; // API unavailable: don't block the sale.
		}
		return $official ? self::sanitize_point( $official ) : null;
	}

	/**
	 * Get point from session.
	 *
	 * @return array|null
	 */
	public static function get_session_point() {
		if ( ! function_exists( 'WC' ) || ! WC()->session ) {
			return null;
		}
		$point = WC()->session->get( self::SESSION_KEY );
		return is_array( $point ) && ! empty( $point['name'] ) ? $point : null;
	}

	/**
	 * Store point in session.
	 *
	 * @param array|null $point Point.
	 */
	public static function set_session_point( $point ) {
		if ( function_exists( 'WC' ) && WC()->session ) {
			WC()->session->set( self::SESSION_KEY, $point ? $point : null );
		}
	}

	/**
	 * Get point saved on order.
	 *
	 * @param \WC_Order $order Order.
	 * @return array|null
	 */
	public static function get_order_point( $order ) {
		if ( ! $order instanceof \WC_Order ) {
			return null;
		}
		$point = $order->get_meta( self::META_KEY );
		return is_array( $point ) && ! empty( $point['name'] ) ? $point : null;
	}

	/**
	 * Save point on order (does not call save()).
	 *
	 * @param \WC_Order $order Order.
	 * @param array     $point Point.
	 */
	public static function set_order_point( $order, $point ) {
		$order->update_meta_data( self::META_KEY, $point );
		// Flat copy of the code for easy searching / exports / integrations.
		$order->update_meta_data( '_wtyczkownia_parcel_locker_code', $point['name'] );

		/**
		 * Fires after the point was attached to an order (before save).
		 *
		 * @param \WC_Order $order Order.
		 * @param array     $point Point.
		 */
		do_action( 'wtyczkownia_inpost_point_saved', $order, $point );
	}

	/**
	 * Human readable one-line address.
	 *
	 * @param array $point Point.
	 * @return string
	 */
	public static function format_address( $point ) {
		return trim( implode( ', ', array_filter( array( $point['line1'] ?? '', $point['line2'] ?? '' ) ) ) );
	}

	/**
	 * Validation message.
	 *
	 * @return string
	 */
	public static function missing_point_message() {
		return __( 'Please choose an InPost parcel locker for delivery.', 'wtyczkownia-inpost' );
	}
}
