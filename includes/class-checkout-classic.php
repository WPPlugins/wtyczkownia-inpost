<?php
/**
 * Classic (shortcode) cart & checkout.
 *
 * @package Wtyczkownia\InPost
 */

namespace Wtyczkownia\InPost;

defined( 'ABSPATH' ) || exit;

/**
 * Classic checkout integration.
 */
class Checkout_Classic {

	const FIELD = 'wtyczkownia_parcel_locker';

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_action( 'woocommerce_after_shipping_rate', array( __CLASS__, 'render_field' ), 10, 2 );
		add_action( 'wc_ajax_wtyczkownia_inpost_set_point', array( __CLASS__, 'ajax_set_point' ) );
		add_action( 'woocommerce_after_checkout_validation', array( __CLASS__, 'validate' ), 10, 2 );
		add_action( 'woocommerce_checkout_create_order', array( __CLASS__, 'save_order' ), 10, 2 );
	}

	/**
	 * Enqueue on cart / checkout pages (classic and blocks share the picker).
	 */
	public static function enqueue() {
		if ( ! ( is_cart() || is_checkout() ) || is_order_received_page() ) {
			return;
		}
		Assets::enqueue();
		// Block pages have their own integration (blocks.js).
		if ( has_block( 'woocommerce/cart' ) || has_block( 'woocommerce/checkout' ) ) {
			return;
		}
		wp_enqueue_script(
			'wtyczkownia-inpost-classic',
			Assets::url( 'js/classic.js' ),
			array( 'jquery', Assets::PICKER ),
			Assets::ver( 'js/classic.js' ),
			true
		);
	}

	/**
	 * Render the picker under our shipping rate (cart & checkout).
	 *
	 * @param \WC_Shipping_Rate $rate  Rate.
	 * @param int               $index Package index.
	 */
	public static function render_field( $rate, $index ) {
		if ( ! Plugin::is_locker_rate( $rate->get_id() ) ) {
			return;
		}
		$chosen = WC()->session ? (array) WC()->session->get( 'chosen_shipping_methods', array() ) : array();
		if ( ( $chosen[ $index ] ?? '' ) !== $rate->get_id() ) {
			return;
		}
		echo self::field_html( Plugin::get_session_point(), Assets::customer_query(), Plugin::selection_mode( $rate->get_instance_id() ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside.
	}

	/**
	 * Field markup.
	 *
	 * @param array|null $point Point.
	 * @param string     $query Initial search.
	 * @param string     $mode  both|map|select.
	 * @return string
	 */
	public static function field_html( $point, $query = '', $mode = 'both' ) {
		$mode = in_array( $mode, array( 'both', 'map', 'select' ), true ) ? $mode : 'both';
		ob_start();
		?>
		<div class="wtyczk-pl-field" data-query="<?php echo esc_attr( $query ); ?>" data-selection="<?php echo esc_attr( $mode ); ?>">
			<input type="hidden" name="<?php echo esc_attr( self::FIELD ); ?>" value="<?php echo esc_attr( $point ? wp_json_encode( $point, JSON_UNESCAPED_UNICODE ) : '' ); ?>" />
			<?php if ( $point ) : ?>
				<div class="wtyczk-pl-card">
					<span class="wtyczk-pl-card-icon" aria-hidden="true"></span>
					<span class="wtyczk-pl-card-text">
						<strong><?php echo esc_html( $point['name'] ); ?></strong>
						<span><?php echo esc_html( Plugin::format_address( $point ) ); ?></span>
						<?php if ( ! empty( $point['description'] ) ) : ?>
							<em><?php echo esc_html( $point['description'] ); ?></em>
						<?php endif; ?>
					</span>
					<button type="button" class="wtyczk-pl-change"><?php esc_html_e( 'Change', 'wtyczkownia-inpost' ); ?></button>
				</div>
			<?php endif; ?>
			<div class="wtyczk-pl-chooser"<?php echo $point ? ' hidden' : ''; ?>>
				<?php if ( 'map' !== $mode ) : ?>
					<div class="wtyczk-pl-combo-slot"></div>
				<?php endif; ?>
				<?php if ( 'both' === $mode ) : ?>
					<span class="wtyczk-pl-or"><?php esc_html_e( 'or', 'wtyczkownia-inpost' ); ?></span>
				<?php endif; ?>
				<?php if ( 'select' !== $mode ) : ?>
					<button type="button" class="wtyczk-pl-trigger"><?php echo 'both' === $mode ? esc_html__( 'Choose on map', 'wtyczkownia-inpost' ) : esc_html__( 'Choose parcel locker', 'wtyczkownia-inpost' ); ?></button>
				<?php endif; ?>
				<?php if ( $point ) : ?>
					<button type="button" class="wtyczk-pl-cancel"><?php esc_html_e( 'Cancel', 'wtyczkownia-inpost' ); ?></button>
				<?php endif; ?>
			</div>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Save the chosen point in the session (WC AJAX).
	 */
	public static function ajax_set_point() {
		check_ajax_referer( 'wtyczkownia_inpost', 'nonce' );

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized by sanitize_point().
		$point = Plugin::sanitize_point( isset( $_POST['point'] ) ? wp_unslash( $_POST['point'] ) : null );
		if ( ! $point ) {
			wp_send_json_error( array( 'message' => __( 'Invalid parcel locker.', 'wtyczkownia-inpost' ) ), 400 );
		}
		Plugin::set_session_point( $point );
		wp_send_json_success(
			array(
				'point' => $point,
				// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified above.
				'html'  => self::field_html( $point, Assets::customer_query(), isset( $_POST['selection'] ) ? sanitize_key( wp_unslash( $_POST['selection'] ) ) : 'both' ),
			)
		);
	}

	/**
	 * Point posted with the checkout form, falling back to the session.
	 *
	 * @return array|null
	 */
	protected static function posted_point() {
		$point = null;
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- WooCommerce verifies the checkout nonce.
		if ( ! empty( $_POST[ self::FIELD ] ) ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized by sanitize_point().
			$point = Plugin::sanitize_point( wp_unslash( $_POST[ self::FIELD ] ) );
		}
		// phpcs:enable
		return Plugin::verify_point( $point ? $point : Plugin::get_session_point() );
	}

	/**
	 * Whether posted shipping methods include ours.
	 *
	 * @param array $data Checkout data.
	 * @return bool
	 */
	protected static function posted_uses_method( $data ) {
		foreach ( (array) ( $data['shipping_method'] ?? array() ) as $rate_id ) {
			if ( Plugin::is_locker_rate( $rate_id ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Validate checkout.
	 *
	 * @param array     $data   Data.
	 * @param \WP_Error $errors Errors.
	 */
	public static function validate( $data, $errors ) {
		if ( self::posted_uses_method( $data ) && ! self::posted_point() ) {
			$errors->add( 'shipping', Plugin::missing_point_message(), array( 'id' => self::FIELD ) );
		}
	}

	/**
	 * Save point on the order.
	 *
	 * @param \WC_Order $order Order.
	 * @param array     $data  Data.
	 */
	public static function save_order( $order, $data ) {
		if ( ! self::posted_uses_method( $data ) ) {
			return;
		}
		$point = self::posted_point();
		if ( $point ) {
			Plugin::set_order_point( $order, $point );
		}
	}
}
