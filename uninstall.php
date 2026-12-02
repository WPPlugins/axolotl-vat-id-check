<?php
/**
 * Deinstallation: eigene Optionen und Zwischenspeicher entfernen.
 *
 * Die Meta-Schlüssel der Bestellungen bleiben bewusst stehen. Dort steht die
 * Umsatzsteuer-Identifikationsnummer, die zur Rechnung gehört, und dieselben
 * Schlüssel liest auch die Erweiterung „WooCommerce EU VAT Number".
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/**
 * Räumt Optionen und Transients auf.
 */
function axvat_uninstall_cleanup() {
	global $wpdb;

	$options = array(
		'axvat_field_label',
		'axvat_field_description',
		'axvat_b2b',
		'axvat_require_company_with_vat',
		'axvat_require_country_code',
		'axvat_failure_handling',
		'axvat_unavailable_handling',
		'axvat_deduct_in_base',
		'axvat_use_shipping_country',
		'axvat_cache_days',
		'axvat_notice_text',
		'axvat_show_in_emails',
		'axvat_legacy_imported',
		'axvat_migration_done',
	);

	foreach ( $options as $option ) {
		delete_option( $option );
	}

	// Zwischengespeicherte Prüfergebnisse.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$wpdb->query(
		"DELETE FROM {$wpdb->options}
		 WHERE option_name LIKE '\_transient\_axvat\_v1\_%'
		    OR option_name LIKE '\_transient\_timeout\_axvat\_v1\_%'"
	);
}

axvat_uninstall_cleanup();
