<?php
/**
 * Plugin Name:       WPForms DataLayer Integration
 * Plugin URI:        https://github.com/CreativeMetrics/wpforms-datalayer
 * Description:       Integra WPForms con il dataLayer di Google Tag Manager: evento a ogni invio, campi mappati con chiavi leggibili (lead.email, lead.first_name, ...), dati utente hashati per Google e Meta ed esportazione di un container GTM pronto con il tag GA4 generate_lead.
 * Version:           3.0.0
 * Requires at least: 5.8
 * Requires PHP:      7.4
 * Author:            CreativeMetrics
 * Author URI:        https://www.creativemetrics.it
 * License:           GPL-2.0+
 * Text Domain:       wpforms-datalayer
 * Domain Path:       /languages
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'WPFDL_VERSION', '3.0.0' );
define( 'WPFDL_FILE', __FILE__ );
define( 'WPFDL_PATH', plugin_dir_path( __FILE__ ) );
define( 'WPFDL_URL', plugin_dir_url( __FILE__ ) );

require_once WPFDL_PATH . 'includes/class-wpfdl-normalizer.php';
require_once WPFDL_PATH . 'includes/class-wpfdl-payload.php';
require_once WPFDL_PATH . 'includes/class-wpfdl-plugin.php';
require_once WPFDL_PATH . 'includes/class-wpfdl-gtm-export.php';

WPFDL_Plugin::instance();

if ( is_admin() ) {
	require_once WPFDL_PATH . 'includes/class-wpfdl-admin.php';
	new WPFDL_Admin();
}

/**
 * Migrazione una tantum dalla v2: rimuove le opzioni temporanee lasciate nel database
 * (wpforms_datalayer_ajax_* e wpforms_datalayer_last_submission_id_*).
 */
add_action(
	'admin_init',
	function () {
		if ( get_option( 'wpfdl_db_version' ) === WPFDL_VERSION ) {
			return;
		}
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s",
				$wpdb->esc_like( 'wpforms_datalayer_ajax_' ) . '%',
				$wpdb->esc_like( 'wpforms_datalayer_last_submission_id_' ) . '%',
				$wpdb->esc_like( '_transient_wpforms_datalayer_cleanup_' ) . '%',
				$wpdb->esc_like( '_transient_timeout_wpforms_datalayer_cleanup_' ) . '%'
			)
		);
		update_option( 'wpfdl_db_version', WPFDL_VERSION );
	}
);

/**
 * Aggiornamenti automatici dal repository GitHub.
 */
if ( file_exists( WPFDL_PATH . 'plugin-update-checker/plugin-update-checker.php' ) ) {
	require_once WPFDL_PATH . 'plugin-update-checker/plugin-update-checker.php';

	$wpfdl_update_checker = \YahnisElsts\PluginUpdateChecker\v5\PucFactory::buildUpdateChecker(
		'https://github.com/CreativeMetrics/wpforms-datalayer',
		__FILE__,
		'wpforms-datalayer-integration'
	);
	$wpfdl_update_checker->setBranch( 'main' );

	$wpfdl_update_checker->addResultFilter(
		function ( $info ) {
			$info->icons   = array(
				'default' => WPFDL_URL . 'assets/icon-128x128.png',
				'1x'      => WPFDL_URL . 'assets/icon-128x128.png',
				'2x'      => WPFDL_URL . 'assets/icon-256x256.png',
			);
			$info->banners = array(
				'low'  => WPFDL_URL . 'assets/banner-772x250.jpg',
				'high' => WPFDL_URL . 'assets/banner-1544x500.jpg',
			);
			return $info;
		}
	);
}
