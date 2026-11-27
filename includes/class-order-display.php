<?php
/**
 * Show the chosen point in admin, emails, thank-you page and My Account.
 *
 * @package Wtyczkownia\InPost
 */

namespace Wtyczkownia\InPost;

defined( 'ABSPATH' ) || exit;

/**
 * Order display.
 */
class Order_Display {

	const BOX = 'wtyczkownia-inpost';

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'add_meta_boxes', array( __CLASS__, 'add_meta_box' ), 40, 2 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'admin_scripts' ) );
		add_action( 'woocommerce_process_shop_order_meta', array( __CLASS__, 'admin_save' ), 50 );
		add_action( 'woocommerce_order_details_after_customer_details', array( __CLASS__, 'customer_view' ) );
		// Block themes: Order Confirmation blocks don't run the classic hook above.
		add_filter( 'render_block_woocommerce/order-confirmation-shipping-address', array( __CLASS__, 'confirmation_block' ), 10, 2 );
		add_action( 'woocommerce_email_customer_details', array( __CLASS__, 'email' ), 15, 4 );
	}

	/**
	 * One "InPost" box in the order sidebar: delivery method, pick-up point and (PRO) the shipment.
	 *
	 * @param string                  $screen_id    Screen / post type.
	 * @param \WP_Post|\WC_Order|mixed $post_or_order Post (legacy) or order (HPOS).
	 */
	public static function add_meta_box( $screen_id, $post_or_order = null ) {
		$screen = function_exists( 'wc_get_page_screen_id' ) ? wc_get_page_screen_id( 'shop-order' ) : 'shop_order';
		if ( $screen_id !== $screen && 'shop_order' !== $screen_id ) {
			return;
		}
		$order = $post_or_order instanceof \WC_Order ? $post_or_order : wc_get_order( $post_or_order instanceof \WP_Post ? $post_or_order->ID : 0 );
		if ( ! $order || ! self::shipping_item( $order ) ) {
			return;
		}

		add_meta_box(
			self::BOX,
			'InPost',
			array( __CLASS__, 'render_meta_box' ),
			$screen_id,
			'side',
			'high'
		);

		// Place the box right under "Order actions", above attribution and customer history.
		global $wp_meta_boxes;
		$high = $wp_meta_boxes[ $screen_id ]['side']['high'] ?? null;
		if ( is_array( $high ) && isset( $high[ self::BOX ] ) ) {
			$ours = $high[ self::BOX ];
			unset( $high[ self::BOX ] );
			$sorted = array();
			$placed = false;
			foreach ( $high as $id => $box ) {
				$sorted[ $id ] = $box;
				if ( 'woocommerce-order-actions' === $id ) {
					$sorted[ self::BOX ] = $ours;
					$placed              = true;
				}
			}
			if ( ! $placed ) {
				$sorted = array( self::BOX => $ours ) + $sorted;
			}
			$wp_meta_boxes[ $screen_id ]['side']['high'] = $sorted; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		}
	}

	/**
	 * The order's InPost shipping line (parcel locker or courier), if any.
	 *
	 * @param \WC_Order $order Order.
	 * @return \WC_Order_Item_Shipping|null
	 */
	public static function shipping_item( $order ) {
		foreach ( $order->get_shipping_methods() as $item ) {
			if ( in_array( $item->get_method_id(), Cod::our_method_ids(), true ) ) {
				return $item;
			}
		}
		return null;
	}

	/**
	 * Meta box content.
	 *
	 * @param \WP_Post|\WC_Order $post_or_order Post or order.
	 */
	public static function render_meta_box( $post_or_order ) {
		$order  = $post_or_order instanceof \WC_Order ? $post_or_order : wc_get_order( $post_or_order->ID );
		$item   = self::shipping_item( $order );
		$locker = $item && Plugin::is_locker_rate( $item->get_method_id() );
		$point  = $locker ? Plugin::get_order_point( $order ) : null;
		?>
		<div class="wtyczk-pl-admin">
			<div class="wtyczk-pl-admin-method">
				<span class="wtyczk-pl-admin-icon<?php echo $locker ? '' : ' is-courier'; ?>" aria-hidden="true"></span>
				<div>
					<strong><?php echo esc_html( $item ? $item->get_name() : 'InPost' ); ?></strong>
					<span><?php echo $locker ? esc_html__( 'Pick-up at a parcel locker', 'wtyczkownia-inpost' ) : esc_html__( 'Delivery to the shipping address', 'wtyczkownia-inpost' ); ?></span>
				</div>
			</div>

			<?php if ( $locker ) : ?>
				<div class="wtyczk-pl-admin-point">
					<?php if ( $point ) : ?>
						<div class="wtyczk-pl-admin-code">
							<?php echo esc_html( $point['name'] ); ?>
							<span class="wtyczk-pl-admin-tag"><?php echo 'pop' === $point['type'] ? esc_html__( 'PaczkoPunkt', 'wtyczkownia-inpost' ) : esc_html__( 'Parcel locker', 'wtyczkownia-inpost' ); ?></span>
						</div>
						<div class="wtyczk-pl-admin-addr"><?php echo esc_html( Plugin::format_address( $point ) ); ?></div>
						<?php if ( ! empty( $point['description'] ) || ! empty( $point['hours'] ) ) : ?>
							<div class="wtyczk-pl-admin-meta"><?php echo esc_html( implode( ' · ', array_filter( array( $point['description'] ?? '', $point['hours'] ?? '' ) ) ) ); ?></div>
						<?php endif; ?>
						<?php self::show_map_button( $point ); ?>
					<?php else : ?>
						<div class="wtyczk-pl-admin-missing"><?php esc_html_e( 'No parcel locker selected.', 'wtyczkownia-inpost' ); ?></div>
					<?php endif; ?>
				</div>
				<div class="wtyczk-pl-admin-edit">
					<span class="wtyczk-pl-admin-label"><?php esc_html_e( 'Change parcel locker', 'wtyczkownia-inpost' ); ?></span>
					<div class="wtyczk-pl-combo-slot"></div>
					<button type="button" class="button wtyczk-pl-admin-pick"><?php esc_html_e( 'Choose on map', 'wtyczkownia-inpost' ); ?></button>
					<p class="wtyczk-pl-admin-pending" hidden></p>
					<input type="hidden" name="wtyczkownia_parcel_locker_point" value="" />
					<?php wp_nonce_field( 'wtyczkownia_parcel_locker_admin', 'wtyczkownia_parcel_locker_admin_nonce' ); ?>
				</div>
			<?php else : ?>
				<div class="wtyczk-pl-admin-point wtyczk-pl-admin-addr">
					<?php echo wp_kses( $order->get_formatted_shipping_address() ? $order->get_formatted_shipping_address() : $order->get_formatted_billing_address(), array( 'br' => array() ) ); ?>
				</div>
			<?php endif; ?>

			<?php
			/**
			 * Extra sections in the InPost box (PRO: shipment, label, tracking).
			 *
			 * @param \WC_Order  $order Order.
			 * @param array|null $point Point (null for courier orders).
			 */
			do_action( 'wtyczkownia_inpost_admin_box', $order, $point );
			?>
		</div>
		<?php
	}

	/**
	 * Save a manually changed point code.
	 *
	 * @param int $order_id Order id.
	 */
	public static function admin_save( $order_id ) {
		if ( ! isset( $_POST['wtyczkownia_parcel_locker_admin_nonce'], $_POST['wtyczkownia_parcel_locker_point'] )
			|| ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['wtyczkownia_parcel_locker_admin_nonce'] ) ), 'wtyczkownia_parcel_locker_admin' )
			|| ! current_user_can( 'edit_shop_orders' ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized by sanitize_point().
		$point = Plugin::sanitize_point( wp_unslash( $_POST['wtyczkownia_parcel_locker_point'] ) );
		$order = wc_get_order( $order_id );
		if ( ! $point || ! $order ) {
			return;
		}
		$current = Plugin::get_order_point( $order );
		if ( $current && $current['name'] === $point['name'] ) {
			return;
		}
		Plugin::set_order_point( $order, $point );
		/* translators: %s: parcel locker code */
		$order->add_order_note( sprintf( __( 'Parcel locker changed to %s.', 'wtyczkownia-inpost' ), $point['name'] ), false, true );
		$order->save();
	}

	/**
	 * "Show on map" button opening the plugin's own map.
	 *
	 * @param array $point Point.
	 */
	public static function show_map_button( $point ) {
		if ( empty( $point['lat'] ) || empty( $point['lng'] ) ) {
			return;
		}
		Assets::enqueue();
		printf(
			'<button type="button" class="wtyczk-pl-showmap" data-wtyczk-pl-show="%s">%s</button>',
			esc_attr( wp_json_encode( $point ) ),
			esc_html__( 'Show on map', 'wtyczkownia-inpost' )
		);
	}

	/**
	 * Scripts on the order edit screen.
	 */
	public static function admin_scripts() {
		$screen = get_current_screen();
		if ( ! $screen || ! in_array( $screen->id, array( 'shop_order', function_exists( 'wc_get_page_screen_id' ) ? wc_get_page_screen_id( 'shop-order' ) : '' ), true ) ) {
			return;
		}
		Assets::enqueue();
		wp_enqueue_style( 'wtyczkownia-inpost-admin-order', Assets::url( 'css/admin-order.css' ), array( Assets::PICKER ), Assets::ver( 'css/admin-order.css' ) );
		wp_enqueue_script(
			'wtyczkownia-inpost-admin-order',
			Assets::url( 'js/admin-order.js' ),
			array( Assets::PICKER ),
			Assets::ver( 'js/admin-order.js' ),
			true
		);
		wp_localize_script(
			'wtyczkownia-inpost-admin-order',
			'wtyczkowniaInPostAdmin',
			array(
				/* translators: %s: parcel locker code and address */
				'pending' => __( 'New parcel locker: %s. Click "Update" to save the order.', 'wtyczkownia-inpost' ),
			)
		);
	}

	/**
	 * Thank-you page / My Account → View order.
	 *
	 * @param \WC_Order $order Order.
	 */
	public static function customer_view( $order ) {
		static $shown = array();
		$point = Plugin::get_order_point( $order );
		if ( ! $point || isset( $shown[ $order->get_id() ] ) ) {
			return;
		}
		$shown[ $order->get_id() ] = true;
		Assets::enqueue();
		?>
		<section class="wtyczk-pl-order">
			<h2 class="woocommerce-column__title"><?php esc_html_e( 'InPost parcel locker', 'wtyczkownia-inpost' ); ?></h2>
			<div class="wtyczk-pl-card">
				<span class="wtyczk-pl-card-icon" aria-hidden="true"></span>
				<span class="wtyczk-pl-card-text">
					<strong><?php echo esc_html( $point['name'] ); ?></strong>
					<span><?php echo esc_html( Plugin::format_address( $point ) ); ?></span>
					<?php if ( ! empty( $point['description'] ) ) : ?>
						<em><?php echo esc_html( $point['description'] ); ?></em>
					<?php endif; ?>
					<?php if ( ! empty( $point['hours'] ) ) : ?>
						<em><?php echo esc_html( $point['hours'] ); ?></em>
					<?php endif; ?>
					<?php self::show_map_button( $point ); ?>
				</span>
			</div>
		</section>
		<?php
	}

	/**
	 * Block Order Confirmation: append the locker after the shipping address block.
	 *
	 * @param string $content Block HTML.
	 * @param array  $block   Block.
	 * @return string
	 */
	public static function confirmation_block( $content, $block ) {
		if ( ! is_order_received_page() ) {
			return $content;
		}
		global $wp;
		$order_id = absint( $wp->query_vars['order-received'] ?? 0 );
		$order    = $order_id ? wc_get_order( $order_id ) : null;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- order key check, same as WooCommerce.
		$key = isset( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : '';
		if ( ! $order || ! hash_equals( $order->get_order_key(), $key ) ) {
			return $content;
		}
		ob_start();
		self::customer_view( $order );
		return $content . ob_get_clean();
	}

	/**
	 * Emails: block under customer details.
	 *
	 * @param \WC_Order $order         Order.
	 * @param bool      $sent_to_admin Sent to admin.
	 * @param bool      $plain_text    Plain text.
	 * @param \WC_Email $email         Email.
	 */
	public static function email( $order, $sent_to_admin = false, $plain_text = false, $email = null ) {
		$point = Plugin::get_order_point( $order );
		if ( ! $point ) {
			return;
		}
		$title = __( 'InPost parcel locker', 'wtyczkownia-inpost' );

		if ( $plain_text ) {
			echo "\n" . esc_html( mb_strtoupper( $title ) ) . "\n";
			echo esc_html( $point['name'] ) . "\n" . esc_html( Plugin::format_address( $point ) ) . "\n";
			if ( ! empty( $point['description'] ) ) {
				echo esc_html( $point['description'] ) . "\n";
			}
			echo "\n";
			return;
		}
		?>
		<div style="margin:0 0 24px;padding:14px 16px;border-left:4px solid #ff5a00;background:#fafafa">
			<h2 style="margin:0 0 6px"><?php echo esc_html( $title ); ?></h2>
			<p style="margin:0">
				<strong><?php echo esc_html( $point['name'] ); ?></strong><br />
				<?php echo esc_html( Plugin::format_address( $point ) ); ?>
				<?php if ( ! empty( $point['description'] ) ) : ?>
					<br /><em><?php echo esc_html( $point['description'] ); ?></em>
				<?php endif; ?>
			</p>
		</div>
		<?php
	}
}
