<?php
/**
 * Pulizia alla disinstallazione del plugin.
 *
 * Le impostazioni salvate dentro i singoli moduli WPForms (settings.datalayer_*) non vengono
 * toccate: fanno parte del modulo e vengono ignorate se il plugin non è attivo.
 *
 * @package WPForms_DataLayer
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

global $wpdb;

delete_option( 'wpfdl_settings' );
delete_option( 'wpfdl_gtm_export' );
delete_option( 'wpfdl_db_version' );

$wpfdl_patterns = array(
	'_transient_wpfdl_',
	'_transient_timeout_wpfdl_',
	'wpforms_datalayer_ajax_',
	'wpforms_datalayer_last_submission_id_',
	'_transient_wpforms_datalayer_cleanup_',
	'_transient_timeout_wpforms_datalayer_cleanup_',
);

foreach ( $wpfdl_patterns as $wpfdl_pattern ) {
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( $wpfdl_pattern ) . '%' ) );
}
