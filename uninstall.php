<?php
/**
 * Uninstall: remove plugin options. Order data (chosen lockers) is kept.
 *
 * @package Wtyczkownia\InPost
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'wtyczkownia_inpost_settings' );
delete_option( 'wtyczkownia_inpost_api_blocked' );

global $wpdb;
// phpcs:ignore WordPress.DB.DirectDatabaseQuery
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\_transient\_wtyczk\_%' OR option_name LIKE '\_transient\_timeout\_wtyczk\_%'" );
