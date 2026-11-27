<?php
/**
 * Frontend assets.
 *
 * @package Wtyczkownia\InPost
 */

namespace Wtyczkownia\InPost;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the shared map picker.
 */
class Assets {

	const PICKER = 'wtyczkownia-inpost-picker';

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'register' ), 5 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'register' ), 5 );
	}

	/**
	 * Asset URL helper.
	 *
	 * @param string $path Relative path.
	 * @return string
	 */
	public static function url( $path ) {
		return WTYCZKOWNIA_INPOST_URL . 'assets/' . ltrim( $path, '/' );
	}

	/**
	 * Asset version: plugin version + file modification time (cache busting after updates).
	 *
	 * @param string $path Relative path.
	 * @return string
	 */
	public static function ver( $path ) {
		$file = WTYCZKOWNIA_INPOST_DIR . 'assets/' . ltrim( $path, '/' );
		return WTYCZKOWNIA_INPOST_VERSION . ( file_exists( $file ) ? '.' . filemtime( $file ) : '' );
	}

	/**
	 * Register picker assets (enqueued only on cart / checkout).
	 */
	public static function register() {
		wp_register_style( self::PICKER, self::url( 'css/picker.css' ), array(), self::ver( 'css/picker.css' ) );
		wp_register_script( self::PICKER, self::url( 'js/picker.js' ), array(), self::ver( 'js/picker.js' ), true );
	}

	/**
	 * Enqueue picker.
	 */
	public static function enqueue() {
		if ( ! wp_script_is( self::PICKER, 'registered' ) ) {
			self::register();
		}
		static $localized = false;
		if ( ! $localized ) {
			$localized = true;
			wp_localize_script( self::PICKER, 'wtyczkowniaInPost', self::config() );
			/**
			 * Extra CSS for the picker, added after picker.css (e.g. colour variables from an add-on).
			 *
			 * @param string $css CSS.
			 */
			$css = (string) apply_filters( 'wtyczkownia_inpost_picker_css', '' );
			if ( '' !== trim( $css ) ) {
				wp_add_inline_style( self::PICKER, wp_strip_all_tags( $css ) );
			}
		}
		wp_enqueue_style( self::PICKER );
		wp_enqueue_script( self::PICKER );
	}

	/**
	 * JS config.
	 *
	 * @return array
	 */
	public static function config() {
		$sandbox = 'sandbox' === Plugin::setting( 'environment' );
		$config  = array(
			'mode'       => Plugin::map_mode(),
			'restUrl'    => esc_url_raw( rest_url( Points_API::REST_NAMESPACE . '/points' ) ),
			'pointTypes' => Plugin::setting( 'point_types' ),
			'lockerIds'  => array_values( Plugin::locker_method_ids() ),
			'selection'  => (object) Plugin::selection_modes(),
			'cod'        => array(
				'gateways'  => array_values( Cod::cod_gateways() ),
				'methodIds' => array_values( Cod::our_method_ids() ),
			),
			'leaflet'    => array(
				'js'  => self::url( 'vendor/leaflet/leaflet.js' ),
				'css' => self::url( 'vendor/leaflet/leaflet.css' ),
			),
			'tiles'      => array(
				'url'         => 'https://tile.openstreetmap.org/{z}/{x}/{y}.png',
				'attribution' => '&copy; <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener">OpenStreetMap</a>',
			),
			'geowidget'  => array(
				'js'     => $sandbox ? 'https://sandbox-easy-geowidget-sdk.easypack24.net/inpost-geowidget.js' : 'https://geowidget.inpost.pl/inpost-geowidget.js',
				'css'    => $sandbox ? 'https://sandbox-easy-geowidget-sdk.easypack24.net/inpost-geowidget.css' : 'https://geowidget.inpost.pl/inpost-geowidget.css',
				'token'  => 'geowidget' === Plugin::map_mode() ? trim( (string) Plugin::setting( 'token' ) ) : '',
				'config' => 'lockers' === Plugin::setting( 'point_types' ) ? 'parcelCollect247' : 'parcelCollect',
			),
			'classic'    => array(
				'ajaxUrl' => class_exists( 'WC_AJAX' ) ? \WC_AJAX::get_endpoint( 'wtyczkownia_inpost_set_point' ) : '',
				'nonce'   => wp_create_nonce( 'wtyczkownia_inpost' ),
			),
			'i18n'       => array(
				'title'        => __( 'Choose a parcel locker', 'wtyczkownia-inpost' ),
				'choose'       => __( 'Choose parcel locker', 'wtyczkownia-inpost' ),
				'chooseOnMap'  => __( 'Choose on map', 'wtyczkownia-inpost' ),
				'or'           => __( 'or', 'wtyczkownia-inpost' ),
				'viewTitle'    => __( 'Parcel locker location', 'wtyczkownia-inpost' ),
				'change'       => __( 'Change', 'wtyczkownia-inpost' ),
				'cancel'       => __( 'Cancel', 'wtyczkownia-inpost' ),
				'select'       => __( 'Select', 'wtyczkownia-inpost' ),
				'selected'     => __( 'Selected parcel locker', 'wtyczkownia-inpost' ),
				'close'        => __( 'Close', 'wtyczkownia-inpost' ),
				'search'       => __( 'City, postcode, street or locker code', 'wtyczkownia-inpost' ),
				'searchBtn'    => __( 'Search', 'wtyczkownia-inpost' ),
				'locate'       => __( 'Use my location', 'wtyczkownia-inpost' ),
				'loading'      => __( 'Loading parcel lockers…', 'wtyczkownia-inpost' ),
				'empty'        => __( 'No parcel lockers found here. Try another address or move the map.', 'wtyczkownia-inpost' ),
				'start'        => __( 'Enter your address or use your location to see the nearest parcel lockers.', 'wtyczkownia-inpost' ),
				'zoomIn'       => __( 'Zoom in to see parcel lockers.', 'wtyczkownia-inpost' ),
				'error'        => __( 'Parcel lockers could not be loaded. Please try again in a moment.', 'wtyczkownia-inpost' ),
				'locateError'  => __( 'Could not get your location.', 'wtyczkownia-inpost' ),
				'saveError'    => __( 'The parcel locker could not be saved. Please try again.', 'wtyczkownia-inpost' ),
				'locker'       => __( 'Parcel locker', 'wtyczkownia-inpost' ),
				'pop'          => __( 'PaczkoPunkt', 'wtyczkownia-inpost' ),
				'missingPoint' => Plugin::missing_point_message(),
				'list'         => __( 'List', 'wtyczkownia-inpost' ),
				'map'          => __( 'Map', 'wtyczkownia-inpost' ),
			),
		);

		/**
		 * Filter picker config.
		 *
		 * @param array $config Config.
		 */
		return apply_filters( 'wtyczkownia_inpost_picker_config', $config );
	}

	/**
	 * Initial search query from the customer's shipping address.
	 *
	 * @return string
	 */
	public static function customer_query() {
		if ( ! function_exists( 'WC' ) || ! WC()->customer ) {
			return '';
		}
		$c = WC()->customer;
		return trim( implode( ' ', array_filter( array( $c->get_shipping_address_1(), $c->get_shipping_postcode(), $c->get_shipping_city() ) ) ) );
	}
}
