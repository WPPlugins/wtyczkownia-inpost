<?php
/**
 * Shipping methods: InPost parcel locker and InPost courier.
 *
 * @package Wtyczkownia\InPost
 */

namespace Wtyczkownia\InPost;

defined( 'ABSPATH' ) || exit;

/**
 * Shared base for InPost shipping methods (shipping zones compatible).
 */
abstract class Shipping_Method extends \WC_Shipping_Method {

	/**
	 * Default max weight in kg ('' = no limit).
	 *
	 * @var string|int
	 */
	protected $default_max_weight = '';

	/**
	 * Max weight field description.
	 *
	 * @var string
	 */
	protected $max_weight_desc = '';

	/**
	 * Constructor.
	 *
	 * @param int $instance_id Instance id.
	 */
	public function __construct( $instance_id = 0 ) {
		$this->instance_id = absint( $instance_id );
		$this->supports    = array( 'shipping-zones', 'instance-settings', 'instance-settings-modal' );
		$this->setup();
		$this->init();
	}

	/**
	 * Set id, titles and defaults.
	 */
	abstract protected function setup();

	/**
	 * Whether this method accepts cash on delivery (the "Cash on delivery" option of the method).
	 *
	 * @return bool
	 */
	public function supports_cod() {
		return 'no' !== $this->get_option( 'cod', 'yes' );
	}

	/**
	 * Init settings.
	 */
	public function init() {
		$this->instance_form_fields = $this->get_fields();
		$this->title                = $this->get_option( 'title' );
		$this->tax_status           = $this->get_option( 'tax_status' );

		add_action( 'woocommerce_update_options_shipping_' . $this->id, array( $this, 'process_admin_options' ) );
	}

	/**
	 * Instance settings fields.
	 *
	 * @return array
	 */
	protected function get_fields() {
		$weight_unit = get_option( 'woocommerce_weight_unit', 'kg' );
		$fields      = array(
			'title'           => array(
				'title'       => __( 'Title', 'wtyczkownia-inpost' ),
				'type'        => 'text',
				'description' => __( 'Name shown to the customer at checkout.', 'wtyczkownia-inpost' ),
				'default'     => $this->method_title,
				'desc_tip'    => true,
			),
			'tax_status'      => array(
				'title'   => __( 'Tax status', 'wtyczkownia-inpost' ),
				'type'    => 'select',
				'class'   => 'wc-enhanced-select',
				'default' => 'taxable',
				'options' => array(
					'taxable' => __( 'Taxable', 'wtyczkownia-inpost' ),
					'none'    => _x( 'None', 'Tax status', 'wtyczkownia-inpost' ),
				),
			),
			'cost'            => array(
				'title'             => __( 'Cost', 'wtyczkownia-inpost' ),
				'type'              => 'text',
				'placeholder'       => '0.00',
				'description'       => __( 'Flat shipping cost.', 'wtyczkownia-inpost' ),
				'default'           => '',
				'desc_tip'          => true,
				'sanitize_callback' => array( $this, 'sanitize_decimal' ),
			),
			'free_min_amount' => array(
				'title'             => __( 'Free shipping from', 'wtyczkownia-inpost' ),
				'type'              => 'text',
				'placeholder'       => __( 'disabled', 'wtyczkownia-inpost' ),
				'description'       => __( 'Order value (after discounts) from which this method is free. Leave empty to disable.', 'wtyczkownia-inpost' ),
				'default'           => '',
				'desc_tip'          => true,
				'sanitize_callback' => array( $this, 'sanitize_decimal' ),
			),
			'free_coupon'     => array(
				'title'   => __( 'Free shipping coupons', 'wtyczkownia-inpost' ),
				'type'    => 'checkbox',
				'label'   => __( 'Make this method free when a coupon with "Allow free shipping" is applied', 'wtyczkownia-inpost' ),
				'default' => 'yes',
			),
			'max_weight'      => array(
				/* translators: %s: weight unit */
				'title'             => sprintf( __( 'Maximum weight (%s)', 'wtyczkownia-inpost' ), $weight_unit ),
				'type'              => 'text',
				'placeholder'       => __( 'no limit', 'wtyczkownia-inpost' ),
				'description'       => $this->max_weight_desc,
				'default'           => '' === $this->default_max_weight ? '' : (string) wc_get_weight( $this->default_max_weight, $weight_unit, 'kg' ),
				'desc_tip'          => true,
				'sanitize_callback' => array( $this, 'sanitize_decimal' ),
			),
			'cod'             => array(
				'title'       => __( 'Cash on delivery', 'wtyczkownia-inpost' ),
				'type'        => 'checkbox',
				'label'       => __( 'Allow cash on delivery with this method', 'wtyczkownia-inpost' ),
				'description' => __( 'Untick if you do not send this method with cash on delivery. The method is then hidden when the customer chooses a cash on delivery payment.', 'wtyczkownia-inpost' ),
				'default'     => 'yes',
				'desc_tip'    => true,
			),
		);

		$fields = $this->add_fields( $fields );

		/**
		 * Filter instance settings fields (used by the PRO add-on).
		 *
		 * @param array           $fields Fields.
		 * @param Shipping_Method $method Method.
		 */
		return apply_filters( 'wtyczkownia_inpost_method_fields', $fields, $this );
	}

	/**
	 * Let subclasses add their own fields.
	 *
	 * @param array $fields Fields.
	 * @return array
	 */
	protected function add_fields( $fields ) {
		return $fields;
	}

	/**
	 * Sanitize decimal fields.
	 *
	 * @param string $value Value.
	 * @return string
	 */
	public function sanitize_decimal( $value ) {
		$value = trim( (string) $value );
		return '' === $value ? '' : wc_format_decimal( $value );
	}

	/**
	 * Calculate shipping.
	 *
	 * @param array $package Package.
	 */
	public function calculate_shipping( $package = array() ) {
		$max_weight = $this->get_option( 'max_weight' );
		if ( '' !== $max_weight && (float) $max_weight > 0 && $this->get_package_weight( $package ) > (float) $max_weight ) {
			return;
		}

		$cost = '' === $this->get_option( 'cost' ) ? 0 : (float) $this->get_option( 'cost' );

		if ( $this->is_free( $package ) ) {
			$cost = 0;
		}

		$rate = array(
			'id'      => $this->get_rate_id(),
			'label'   => $this->title,
			'cost'    => $cost,
			'package' => $package,
		);

		/**
		 * Filter the rate before it is added.
		 *
		 * @param array           $rate    Rate.
		 * @param array           $package Package.
		 * @param Shipping_Method $method  Method.
		 */
		$rate = apply_filters( 'wtyczkownia_inpost_rate', $rate, $package, $this );

		if ( $rate ) {
			$this->add_rate( $rate );
		}
	}

	/**
	 * Package weight in store units.
	 *
	 * @param array $package Package.
	 * @return float
	 */
	protected function get_package_weight( $package ) {
		$weight = 0.0;
		foreach ( (array) ( $package['contents'] ?? array() ) as $item ) {
			$product = $item['data'] ?? null;
			if ( $product instanceof \WC_Product && $product->needs_shipping() && $product->get_weight() ) {
				$weight += (float) $product->get_weight() * (float) $item['quantity'];
			}
		}
		return $weight;
	}

	/**
	 * Whether free shipping applies.
	 *
	 * @param array $package Package.
	 * @return bool
	 */
	protected function is_free( $package ) {
		if ( 'yes' === $this->get_option( 'free_coupon' ) && ! empty( $package['applied_coupons'] ) ) {
			foreach ( $package['applied_coupons'] as $code ) {
				$coupon = new \WC_Coupon( $code );
				if ( $coupon->get_free_shipping() ) {
					return true;
				}
			}
		}

		$min = $this->get_option( 'free_min_amount' );
		if ( '' === $min || ! WC()->cart ) {
			return false;
		}

		$total = WC()->cart->get_displayed_subtotal();
		if ( WC()->cart->display_prices_including_tax() ) {
			$total = $total - WC()->cart->get_discount_total() - WC()->cart->get_discount_tax();
		} else {
			$total = $total - WC()->cart->get_discount_total();
		}

		return round( $total, wc_get_price_decimals() ) >= (float) $min;
	}
}

/**
 * InPost parcel locker - customer picks a point on the map.
 */
class Parcel_Locker_Method extends Shipping_Method {

	/**
	 * Setup.
	 */
	protected function setup() {
		$this->id                 = Plugin::METHOD_ID;
		$this->method_title       = __( 'InPost Parcel Locker', 'wtyczkownia-inpost' );
		$this->method_description = __( 'Delivery to an InPost parcel locker (Paczkomat) chosen by the customer on a map.', 'wtyczkownia-inpost' );
		$this->default_max_weight = 25;
		$this->max_weight_desc    = __( 'Hide this method when the cart is heavier. InPost parcel lockers accept up to 25 kg.', 'wtyczkownia-inpost' );
	}

	/**
	 * Add the "how to choose" field right after the title.
	 *
	 * @param array $fields Fields.
	 * @return array
	 */
	protected function add_fields( $fields ) {
		$selection = array(
			'selection' => array(
				'title'       => __( 'How the customer chooses', 'wtyczkownia-inpost' ),
				'type'        => 'select',
				'class'       => 'wc-enhanced-select',
				'default'     => 'both',
				'options'     => array(
					'both'   => __( 'Search field with list + map', 'wtyczkownia-inpost' ),
					'map'    => __( 'Map only', 'wtyczkownia-inpost' ),
					'select' => __( 'Search field with list only', 'wtyczkownia-inpost' ),
				),
				'description' => __( 'Search field: the customer types a city, postcode or locker code and picks from a drop-down list.', 'wtyczkownia-inpost' ),
				'desc_tip'    => true,
			),
		);
		$pos = array_search( 'title', array_keys( $fields ), true );
		return array_slice( $fields, 0, $pos + 1, true ) + $selection + array_slice( $fields, $pos + 1, null, true );
	}

	/**
	 * Selection mode.
	 *
	 * @return string both|map|select
	 */
	public function get_selection_mode() {
		$mode = $this->get_option( 'selection', 'both' );
		return in_array( $mode, array( 'both', 'map', 'select' ), true ) ? $mode : 'both';
	}
}

/**
 * InPost courier - delivery to the customer's address.
 */
class Courier_Method extends Shipping_Method {

	/**
	 * Setup.
	 */
	protected function setup() {
		$this->id                 = Plugin::COURIER_ID;
		$this->method_title       = __( 'InPost Courier', 'wtyczkownia-inpost' );
		$this->method_description = __( 'Delivery by InPost courier to the customer\'s address.', 'wtyczkownia-inpost' );
		$this->max_weight_desc    = __( 'Hide this method when the cart is heavier. Leave empty for no limit.', 'wtyczkownia-inpost' );
	}
}
