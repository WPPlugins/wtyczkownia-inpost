<?php
/**
 * Global settings: WooCommerce → Settings → Shipping → InPost.
 *
 * @package Wtyczkownia\InPost
 */

namespace Wtyczkownia\InPost;

defined( 'ABSPATH' ) || exit;

/**
 * Settings section.
 */
class Settings {

	const SECTION = 'wtyczkownia-inpost';

	/**
	 * Hooks.
	 */
	public static function init() {
		add_filter( 'woocommerce_get_sections_shipping', array( __CLASS__, 'add_section' ) );
		add_filter( 'woocommerce_get_settings_shipping', array( __CLASS__, 'get_settings' ), 10, 2 );
		add_action( 'woocommerce_admin_field_wtyczkownia_pro_box', array( __CLASS__, 'render_pro_box' ) );
		add_action( 'admin_notices', array( __CLASS__, 'notices' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'admin_styles' ) );
		add_action( 'woocommerce_settings_shipping', array( __CLASS__, 'render_header' ), 1 );
		add_action( 'woocommerce_settings_shipping', array( __CLASS__, 'close_wrap' ), 999 );
	}

	/**
	 * Settings URL.
	 *
	 * @return string
	 */
	public static function url() {
		return admin_url( 'admin.php?page=wc-settings&tab=shipping&section=' . self::SECTION );
	}

	/**
	 * Add section.
	 *
	 * @param array $sections Sections.
	 * @return array
	 */
	public static function add_section( $sections ) {
		$sections[ self::SECTION ] = __( 'InPost Shipping', 'wtyczkownia-inpost' );
		return $sections;
	}

	/**
	 * Section settings.
	 *
	 * @param array  $settings Settings.
	 * @param string $section  Current section.
	 * @return array
	 */
	public static function get_settings( $settings, $section ) {
		if ( self::SECTION !== $section ) {
			return $settings;
		}
		$o = Plugin::OPTION;

		$settings = array(
			array(
				'type'  => 'title',
				'id'    => 'wtyczkownia_inpost_map',
				'title' => __( 'Parcel locker map', 'wtyczkownia-inpost' ),
				'desc'  => sprintf(
					/* translators: %s: link to shipping zones */
					__( 'Add the "InPost Parcel Locker" method to a shipping zone in %s to set prices, free shipping threshold and weight limit.', 'wtyczkownia-inpost' ),
					'<a href="' . esc_url( admin_url( 'admin.php?page=wc-settings&tab=shipping' ) ) . '">' . esc_html__( 'Shipping zones', 'wtyczkownia-inpost' ) . '</a>'
				),
			),
			array(
				'id'       => $o . '[map_mode]',
				'title'    => __( 'Map', 'wtyczkownia-inpost' ),
				'type'     => 'radio',
				'default'  => 'builtin',
				'options'  => array(
					'builtin'   => __( 'Built-in map - works without any InPost account or token', 'wtyczkownia-inpost' ),
					'geowidget' => __( 'Official InPost Geowidget - requires a Geowidget token', 'wtyczkownia-inpost' ),
				),
				'desc_tip' => __( 'The built-in map uses public InPost point data and OpenStreetMap. If no token is entered, the built-in map is always used.', 'wtyczkownia-inpost' ),
			),
			array(
				'id'          => $o . '[token]',
				'title'       => __( 'Geowidget token', 'wtyczkownia-inpost' ),
				'type'        => 'textarea',
				'css'         => 'min-height:90px;font-family:monospace;font-size:12px',
				'default'     => '',
				'placeholder' => 'eyJhbGciOi…',
				'desc'        => sprintf(
					/* translators: %s: Manager Paczek URL */
					__( 'Public token from %s → My account → API → Geowidget → Generate. Add your shop domain when generating it.', 'wtyczkownia-inpost' ),
					'<a href="https://manager.paczkomaty.pl" target="_blank" rel="noopener">Manager Paczek</a>'
				),
			),
			array(
				'id'      => $o . '[environment]',
				'title'   => __( 'Geowidget environment', 'wtyczkownia-inpost' ),
				'type'    => 'select',
				'default' => 'production',
				'options' => array(
					'production' => __( 'Production', 'wtyczkownia-inpost' ),
					'sandbox'    => __( 'Sandbox (test token)', 'wtyczkownia-inpost' ),
				),
			),
			array(
				'id'      => $o . '[point_types]',
				'title'   => __( 'Points shown', 'wtyczkownia-inpost' ),
				'type'    => 'select',
				'default' => 'all',
				'options' => array(
					'all'     => __( 'Parcel lockers and PaczkoPunkty (pick-up points)', 'wtyczkownia-inpost' ),
					'lockers' => __( 'Parcel lockers only', 'wtyczkownia-inpost' ),
				),
			),
			array(
				'type' => 'sectionend',
				'id'   => 'wtyczkownia_inpost_map',
			),
			array(
				'type'  => 'title',
				'id'    => 'wtyczkownia_inpost_cod',
				'title' => __( 'Cash on delivery', 'wtyczkownia-inpost' ),
				'desc'  => __( 'When the customer chooses one of these payment methods, InPost shipping methods with the "Cash on delivery" option turned off are hidden.', 'wtyczkownia-inpost' ),
			),
			array(
				'id'      => $o . '[cod_gateways]',
				'title'   => __( 'Cash on delivery payment methods', 'wtyczkownia-inpost' ),
				'type'    => 'multiselect',
				'class'   => 'wc-enhanced-select',
				'default' => array( 'cod' ),
				'options' => self::gateway_options(),
			),
			array(
				'type' => 'sectionend',
				'id'   => 'wtyczkownia_inpost_cod',
			),
		);

		if ( ! Plugin::is_pro_active() ) {
			$settings[] = array(
				'type' => 'wtyczkownia_pro_box',
				'id'   => 'wtyczkownia_inpost_pro',
			);
		}

		/**
		 * Filter the global settings (used by the PRO add-on to add its own sections).
		 *
		 * @param array $settings Settings.
		 */
		return apply_filters( 'wtyczkownia_inpost_settings', $settings );
	}

	/**
	 * Payment gateways for the COD select.
	 *
	 * @return array
	 */
	protected static function gateway_options() {
		$options = array();
		if ( function_exists( 'WC' ) && WC()->payment_gateways() ) {
			foreach ( WC()->payment_gateways()->payment_gateways() as $id => $gateway ) {
				$options[ $id ] = wp_strip_all_tags( $gateway->get_method_title() ? $gateway->get_method_title() : $gateway->get_title() );
			}
		}
		if ( ! isset( $options['cod'] ) ) {
			$options['cod'] = __( 'Cash on delivery', 'wtyczkownia-inpost' );
		}
		return $options;
	}

	/**
	 * PRO info box (single, static, not a site-wide notice).
	 */
	public static function render_pro_box() {
		$features = array(
			__( 'Create and print InPost labels from the order screen', 'wtyczkownia-inpost' ),
			__( 'Bulk label printing', 'wtyczkownia-inpost' ),
			__( 'Tracking number sent to the customer automatically', 'wtyczkownia-inpost' ),
			__( 'Automatic order status changes', 'wtyczkownia-inpost' ),
			__( 'Cash on delivery, Paczka w Weekend, courier pickup', 'wtyczkownia-inpost' ),
		);
		?>
		<tr><td colspan="2" style="padding:0">
			<div class="wtyczkownia-pro-box">
				<div>
					<strong><?php esc_html_e( 'Ship faster with PRO', 'wtyczkownia-inpost' ); ?></strong>
					<ul>
						<?php foreach ( $features as $feature ) : ?>
							<li><?php echo esc_html( $feature ); ?></li>
						<?php endforeach; ?>
					</ul>
				</div>
				<a class="wtyczkownia-pro-btn" href="<?php echo esc_url( Plugin::PRO_URL ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'See PRO', 'wtyczkownia-inpost' ); ?></a>
			</div>
		</td></tr>
		<?php
	}

	/**
	 * Is the current admin screen one of our settings sections (free or PRO)?
	 *
	 * @return bool
	 */
	public static function is_our_screen() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only screen detection.
		$page    = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		$section = isset( $_GET['section'] ) ? sanitize_key( wp_unslash( $_GET['section'] ) ) : '';
		// phpcs:enable
		return 'wc-settings' === $page && 0 === strpos( $section, self::SECTION );
	}

	/**
	 * Tabs shown in the header: [section => label]. PRO adds its own.
	 *
	 * @return array
	 */
	public static function tabs() {
		return (array) apply_filters(
			'wtyczkownia_inpost_settings_tabs',
			array( self::SECTION => __( 'Map and checkout', 'wtyczkownia-inpost' ) )
		);
	}

	/**
	 * Settings CSS (shared by the free and PRO sections).
	 */
	public static function admin_styles() {
		if ( ! self::is_our_screen() ) {
			return;
		}
		$file = WTYCZKOWNIA_INPOST_DIR . 'assets/css/admin-settings.css';
		wp_enqueue_style(
			'wtyczkownia-inpost-settings',
			WTYCZKOWNIA_INPOST_URL . 'assets/css/admin-settings.css',
			array(),
			WTYCZKOWNIA_INPOST_VERSION . '.' . ( file_exists( $file ) ? filemtime( $file ) : '0' )
		);
	}

	/**
	 * Body class for the scoped styles.
	 *
	 * @param string $classes Classes.
	 * @return string
	 */
	public static function body_class( $classes ) {
		return self::is_our_screen() ? $classes . ' wtyczk-settings' : $classes;
	}

	/**
	 * Header with the plugin name, version, tabs and links.
	 */
	public static function render_header() {
		if ( ! self::is_our_screen() ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$current = isset( $_GET['section'] ) ? sanitize_key( wp_unslash( $_GET['section'] ) ) : self::SECTION;
		$tabs    = self::tabs();
		/**
		 * Version line, e.g. "1.0.0 · PRO 1.0.0" (PRO appends its version).
		 *
		 * @param string $meta Text.
		 */
		$meta = apply_filters( 'wtyczkownia_inpost_settings_meta', sprintf( /* translators: %s: version */ __( 'Version %s', 'wtyczkownia-inpost' ), WTYCZKOWNIA_INPOST_VERSION ) );

		// Name from the plugin header, translated like on the Plugins screen.
		if ( ! function_exists( 'get_plugin_data' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$plugin = get_plugin_data( WTYCZKOWNIA_INPOST_FILE, false, true );
		?>
		<div class="wtyczk-wrap">
		<div class="wtyczk-head">
			<?php
			/**
			 * Icon in the settings header (PRO shows its own, with the PRO badge).
			 *
			 * @param string $url Icon URL.
			 */
			$icon = apply_filters( 'wtyczkownia_inpost_settings_icon', WTYCZKOWNIA_INPOST_URL . 'assets/img/icon.svg' );
			?>
			<img class="wtyczk-head__icon" src="<?php echo esc_url( $icon ); ?>" width="48" height="48" alt="">
			<div>
				<h1 class="wtyczk-head__title">
					<?php echo esc_html( $plugin['Name'] ); ?>
					<span class="wtyczk-head__badge<?php echo Plugin::is_pro_active() ? ' wtyczk-head__badge--pro' : ''; ?>"><?php echo Plugin::is_pro_active() ? 'PRO' : esc_html__( 'Free', 'wtyczkownia-inpost' ); ?></span>
				</h1>
				<p class="wtyczk-head__meta"><?php echo esc_html( $meta ); ?></p>
			</div>
			<nav class="wtyczk-head__links" aria-label="<?php esc_attr_e( 'Plugin links', 'wtyczkownia-inpost' ); ?>">
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=wc-settings&tab=shipping' ) ); ?>"><?php esc_html_e( 'Shipping zones', 'wtyczkownia-inpost' ); ?></a>
				<a href="<?php echo esc_url( Plugin::PRO_URL . 'wtyczki/inpost-woocommerce/dokumentacja/' ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Documentation', 'wtyczkownia-inpost' ); ?></a>
				<a href="<?php echo esc_url( Plugin::PRO_URL . 'kontakt/' ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Help', 'wtyczkownia-inpost' ); ?></a>
			</nav>
		</div>
		<?php if ( count( $tabs ) > 1 ) : ?>
			<nav class="wtyczk-tabs" aria-label="<?php esc_attr_e( 'Settings sections', 'wtyczkownia-inpost' ); ?>">
				<?php foreach ( $tabs as $section => $label ) : ?>
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=wc-settings&tab=shipping&section=' . $section ) ); ?>" class="<?php echo $current === $section ? 'is-active' : ''; ?>" <?php echo $current === $section ? 'aria-current="page"' : ''; ?>><?php echo esc_html( $label ); ?></a>
				<?php endforeach; ?>
			</nav>
		<?php endif; ?>
		<?php
	}

	/**
	 * Close the container opened in render_header() (after WooCommerce printed the fields,
	 * before its own "Save changes" button, which stays untouched).
	 */
	public static function close_wrap() {
		if ( self::is_our_screen() ) {
			echo '</div>';
		}
	}

	/**
	 * Admin notices (only shown when something needs attention).
	 */
	public static function notices() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		$link = '<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Open settings', 'wtyczkownia-inpost' ) . '</a>';

		if ( 'geowidget' === Plugin::setting( 'map_mode' ) && '' === trim( (string) Plugin::setting( 'token' ) ) ) {
			echo '<div class="notice notice-warning"><p>' . esc_html__( 'Shipping for InPost: the Geowidget map is selected but no token is entered, so the built-in map is used.', 'wtyczkownia-inpost' ) . ' ' . wp_kses_post( $link ) . '</p></div>';
		}

		if ( 'builtin' === Plugin::map_mode() && get_option( Points_API::BLOCKED_OPTION ) ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'Shipping for InPost: InPost refused access to public point data. Enter a Geowidget token and switch to the official Geowidget map so customers can still choose a parcel locker.', 'wtyczkownia-inpost' ) . ' ' . wp_kses_post( $link ) . '</p></div>';
		}
	}
}
