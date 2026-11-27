<?php
/**
 * Server-side proxy for the public InPost points API (built-in map mode).
 *
 * The browser never talks to InPost directly: requests go through this
 * REST route, are cached and normalised.
 *
 * @package Wtyczkownia\InPost
 */

namespace Wtyczkownia\InPost;

defined( 'ABSPATH' ) || exit;

/**
 * Points API.
 */
class Points_API {

	const REST_NAMESPACE = 'wtyczkownia-inpost/v1';
	const BLOCKED_OPTION = 'wtyczkownia_inpost_api_blocked';
	const MAX_RESULTS    = 150;

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
	}

	/**
	 * Base URL of the points API.
	 *
	 * @return string
	 */
	public static function base_url() {
		return untrailingslashit( apply_filters( 'wtyczkownia_inpost_points_api_url', 'https://api-shipx-pl.easypack24.net/v1/points' ) );
	}

	/**
	 * Register REST routes.
	 */
	public static function register_routes() {
		register_rest_route(
			self::REST_NAMESPACE,
			'/points',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'rest_points' ),
				'permission_callback' => '__return_true', // Public, read-only data.
				'args'                => array(
					'lat'    => array(
						'type'    => 'number',
						'minimum' => -90,
						'maximum' => 90,
					),
					'lng'    => array(
						'type'    => 'number',
						'minimum' => -180,
						'maximum' => 180,
					),
					'radius' => array(
						'type'    => 'integer',
						'minimum' => 500,
						'maximum' => 30000,
						'default' => 5000,
					),
					'q'      => array(
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			)
		);
	}

	/**
	 * REST callback.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function rest_points( $request ) {
		if ( self::rate_limited() ) {
			return new \WP_REST_Response(
				array(
					'points'  => array(),
					'message' => __( 'Too many searches in a short time. Please wait a moment and try again.', 'wtyczkownia-inpost' ),
					'code'    => 'rate_limited',
				),
				429
			);
		}

		$q      = trim( (string) $request->get_param( 'q' ) );
		$lat    = $request->get_param( 'lat' );
		$lng    = $request->get_param( 'lng' );
		$radius = (int) $request->get_param( 'radius' );
		$center = null;

		if ( '' !== $q ) {
			$q = mb_substr( $q, 0, 100 );

			// Point code, e.g. KRA01M or POP-WAW722.
			if ( preg_match( '/^(POP-)?[A-Z]{3}\d{1,4}[A-Z]{0,4}$/i', $q ) ) {
				$point = self::get_point( strtoupper( $q ) );
				if ( is_wp_error( $point ) ) {
					return self::error_response( $point );
				}
				if ( $point ) {
					return self::response( array( $point ), array( 'lat' => $point['lat'], 'lng' => $point['lng'] ), true );
				}
			}

			$center = self::geocode( $q );
			if ( ! $center ) {
				return self::response( array(), null );
			}
			$lat    = $center['lat'];
			$lng    = $center['lng'];
			$radius = 5000;
		}

		if ( null === $lat || null === $lng ) {
			return new \WP_REST_Response( array( 'message' => 'Missing location.' ), 400 );
		}

		$points = self::get_points_near( (float) $lat, (float) $lng, $radius );
		if ( is_wp_error( $points ) ) {
			return self::error_response( $points );
		}

		return self::response( $points, $center );
	}

	/**
	 * Simple per-visitor limit for the public endpoint, so it cannot be used to flood
	 * the InPost / OpenStreetMap services or fill the cache.
	 *
	 * @return bool True when the visitor made too many requests.
	 */
	protected static function rate_limited() {
		/**
		 * Requests allowed per visitor (IP address) in 5 minutes. 0 turns the limit off.
		 *
		 * @param int $limit Limit.
		 */
		$limit = (int) apply_filters( 'wtyczkownia_inpost_rate_limit', 60 );
		if ( $limit <= 0 ) {
			return false;
		}
		$ip  = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$key = 'wtyczk_rl_' . md5( $ip . '|' . (int) floor( time() / 300 ) );
		$hits = (int) get_transient( $key );
		if ( $hits >= $limit ) {
			return true;
		}
		set_transient( $key, $hits + 1, 300 );
		return false;
	}

	/**
	 * Build response.
	 *
	 * @param array      $points Points.
	 * @param array|null $center Center.
	 * @param bool       $exact  Exact match (single point).
	 * @return \WP_REST_Response
	 */
	protected static function response( $points, $center, $exact = false ) {
		$response = new \WP_REST_Response(
			array(
				'points' => array_values( $points ),
				'center' => $center,
				'exact'  => $exact,
			)
		);
		$response->header( 'Cache-Control', 'public, max-age=900' );
		return $response;
	}

	/**
	 * Error response.
	 *
	 * @param \WP_Error $error Error.
	 * @return \WP_REST_Response
	 */
	protected static function error_response( $error ) {
		return new \WP_REST_Response(
			array(
				'points'  => array(),
				'message' => __( 'Parcel lockers could not be loaded. Please try again in a moment.', 'wtyczkownia-inpost' ),
				'code'    => $error->get_error_code(),
			),
			502
		);
	}

	/**
	 * Points near a location.
	 *
	 * @param float $lat    Latitude.
	 * @param float $lng    Longitude.
	 * @param int   $radius Radius in metres.
	 * @return array|\WP_Error
	 */
	public static function get_points_near( $lat, $lng, $radius ) {
		// InPost points are in Poland only: other places have nothing to show.
		if ( $lat < 48.9 || $lat > 55 || $lng < 14 || $lng > 24.2 ) {
			return array();
		}
		// Round to ~1 km grid and whole kilometres so nearby requests share the cache.
		$lat    = round( $lat, 2 );
		$lng    = round( $lng, 2 );
		$radius = (int) min( 30000, max( 1000, ceil( $radius / 1000 ) * 1000 ) );
		$types  = Plugin::setting( 'point_types' );

		$cache_key = 'wtyczk_pl_' . md5( implode( '|', array( $lat, $lng, $radius, $types ) ) );
		$cached    = get_transient( $cache_key );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		$body = self::request(
			add_query_arg(
				array(
					'relative_point' => $lat . ',' . $lng,
					'max_distance'   => $radius,
					'type'           => 'parcel_locker',
					'status'         => 'Operating',
					'per_page'       => self::MAX_RESULTS,
					'fields'         => 'name,type,status,location,address,address_details,location_description,opening_hours,location_247,distance',
				),
				self::base_url()
			)
		);
		if ( is_wp_error( $body ) ) {
			return $body;
		}

		$points = array();
		foreach ( (array) ( $body['items'] ?? array() ) as $item ) {
			$point = self::normalize( $item );
			if ( $point && self::type_allowed( $point ) ) {
				$points[] = $point;
			}
		}

		set_transient( $cache_key, $points, 6 * HOUR_IN_SECONDS );
		return $points;
	}

	/**
	 * Single point by code.
	 *
	 * @param string $name Code.
	 * @return array|null|\WP_Error
	 */
	public static function get_point( $name ) {
		$cache_key = 'wtyczk_pp_' . md5( $name );
		$cached    = get_transient( $cache_key );
		if ( false !== $cached ) {
			return $cached ? $cached : null;
		}

		$body = self::request( self::base_url() . '/' . rawurlencode( $name ), true );
		if ( is_wp_error( $body ) ) {
			return $body;
		}
		$point = $body ? self::normalize( $body ) : null;
		if ( $point && ! self::type_allowed( $point ) ) {
			$point = null;
		}
		// Unknown codes are remembered only briefly.
		set_transient( $cache_key, $point ? $point : 0, $point ? 12 * HOUR_IN_SECONDS : HOUR_IN_SECONDS );
		return $point;
	}

	/**
	 * Respect the "point types" setting.
	 *
	 * @param array $point Point.
	 * @return bool
	 */
	protected static function type_allowed( $point ) {
		return 'lockers' !== Plugin::setting( 'point_types' ) || 'locker' === $point['type'];
	}

	/**
	 * HTTP GET returning decoded JSON.
	 *
	 * @param string $url          URL.
	 * @param bool   $allow_404    Return null on 404.
	 * @return array|null|\WP_Error
	 */
	protected static function request( $url, $allow_404 = false ) {
		$response = wp_safe_remote_get(
			$url,
			array(
				'timeout' => 10,
				'headers' => array( 'Accept' => 'application/json' ),
			)
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );

		if ( 404 === $code && $allow_404 ) {
			return null;
		}
		if ( 401 === $code || 403 === $code ) {
			// Public access was closed - tell the admin to switch to Geowidget.
			update_option( self::BLOCKED_OPTION, time(), false );
			return new \WP_Error( 'wtyczkownia_api_blocked', 'Access denied by points API.' );
		}
		if ( $code < 200 || $code >= 300 ) {
			return new \WP_Error( 'wtyczkownia_api_http', 'Points API HTTP ' . $code );
		}

		if ( get_option( self::BLOCKED_OPTION ) ) {
			delete_option( self::BLOCKED_OPTION );
		}

		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		return is_array( $body ) ? $body : new \WP_Error( 'wtyczkownia_api_json', 'Invalid JSON.' );
	}

	/**
	 * Normalise an InPost point to the plugin's shape.
	 *
	 * @param array $item Raw item.
	 * @return array|null
	 */
	public static function normalize( $item ) {
		if ( empty( $item['name'] ) || empty( $item['location'] ) ) {
			return null;
		}
		$types   = (array) ( $item['type'] ?? array() );
		$details = (array) ( $item['address_details'] ?? array() );
		$street  = trim( ( $details['street'] ?? '' ) . ' ' . ( $details['building_number'] ?? '' ) );

		return array(
			'name'        => (string) $item['name'],
			'type'        => ( in_array( 'pop', $types, true ) || 0 === strpos( (string) $item['name'], 'POP-' ) ) ? 'pop' : 'locker',
			'line1'       => $street ? $street : (string) ( $item['address']['line1'] ?? '' ),
			'line2'       => trim( ( $details['post_code'] ?? '' ) . ' ' . ( $details['city'] ?? '' ) ),
			'city'        => (string) ( $details['city'] ?? '' ),
			'postcode'    => (string) ( $details['post_code'] ?? '' ),
			'description' => (string) ( $item['location_description'] ?? '' ),
			'hours'       => ! empty( $item['location_247'] ) ? '24/7' : (string) ( $item['opening_hours'] ?? '' ),
			'lat'         => (float) ( $item['location']['latitude'] ?? 0 ),
			'lng'         => (float) ( $item['location']['longitude'] ?? 0 ),
			'distance'    => isset( $item['distance'] ) ? (int) $item['distance'] : null,
		);
	}

	/**
	 * Geocode a free-text query (postcode, city, street) in Poland.
	 *
	 * Uses OpenStreetMap Nominatim. Found places are cached for 30 days, places that
	 * do not exist for a day, errors and rate-limit answers are not cached.
	 *
	 * @param string $query Query.
	 * @return array|null [lat, lng]
	 */
	public static function geocode( $query ) {
		$query = mb_substr( trim( preg_replace( '/\s+/', ' ', (string) $query ) ), 0, 100 );
		if ( '' === $query ) {
			return null;
		}
		if ( preg_match( '/^(\d{2})-?(\d{3})$/', $query, $m ) ) {
			$query = $m[1] . '-' . $m[2];
		}

		/**
		 * Short-circuit geocoding (e.g. to use another provider).
		 *
		 * @param array|null $result Result ['lat' => float, 'lng' => float].
		 * @param string     $query  Query.
		 */
		$pre = apply_filters( 'wtyczkownia_inpost_pre_geocode', null, $query );
		if ( is_array( $pre ) ) {
			return $pre;
		}

		$cache_key = 'wtyczk_geo_' . md5( mb_strtolower( $query ) );
		$cached    = get_transient( $cache_key );
		if ( false !== $cached ) {
			return $cached ? $cached : null;
		}

		$url      = add_query_arg(
			array(
				'q'            => rawurlencode( $query ),
				'countrycodes' => 'pl',
				'format'       => 'jsonv2',
				'limit'        => 1,
			),
			'https://nominatim.openstreetmap.org/search'
		);
		$response = wp_safe_remote_get(
			$url,
			array(
				'timeout' => 8,
				'headers' => array(
					'User-Agent'      => 'WordPress plugin wtyczkownia-inpost/' . WTYCZKOWNIA_INPOST_VERSION . ' (' . home_url( '/' ) . ')',
					'Accept-Language' => 'pl',
				),
			)
		);

		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return null; // Errors and rate limits (429) are not cached.
		}
		$body   = json_decode( wp_remote_retrieve_body( $response ), true );
		$result = null;
		if ( ! empty( $body[0]['lat'] ) ) {
			$result = array(
				'lat' => (float) $body[0]['lat'],
				'lng' => (float) $body[0]['lon'],
			);
		}

		set_transient( $cache_key, $result ? $result : 0, $result ? 30 * DAY_IN_SECONDS : DAY_IN_SECONDS );
		return $result;
	}
}
