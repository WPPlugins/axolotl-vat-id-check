<?php
/**
 * Plugin Name:       Axolotl VAT ID Check
 * Description:       Collect and verify EU VAT identification numbers at checkout (VIES), remove VAT for valid intra-community business customers, and keep the proof on the order.
 * Version:           1.1.3
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * Author:            medienvirus
 * Author URI:        https://medienvirus.de/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       axolotl-vat-id-check
 * Domain Path:       /languages
 * WC requires at least: 8.0
 * WC tested up to:   11.3
 *
 * Note: This plugin is a technical tool and does not constitute tax or legal advice.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Direktaufruf verhindern.
}

define( 'AXVAT_VERSION', '1.1.3' );
define( 'AXVAT_FILE', __FILE__ );
define( 'AXVAT_DIR', plugin_dir_path( __FILE__ ) );
define( 'AXVAT_URL', plugin_dir_url( __FILE__ ) );

require_once AXVAT_DIR . 'includes/helpers.php';
require_once AXVAT_DIR . 'includes/class-axvat-vies.php';
require_once AXVAT_DIR . 'includes/class-axvat-check.php';
require_once AXVAT_DIR . 'includes/class-axvat-settings.php';
require_once AXVAT_DIR . 'includes/class-axvat-admin.php';
require_once AXVAT_DIR . 'includes/class-axvat-field.php';
require_once AXVAT_DIR . 'includes/class-axvat-blocks.php';
require_once AXVAT_DIR . 'includes/class-axvat-order.php';
require_once AXVAT_DIR . 'includes/class-axvat-migration.php';

/**
 * Kompatibilität gegenüber WooCommerce erklären (HPOS und Block-Checkout).
 *
 * Läuft vor dem Laden von WooCommerce, deshalb nicht in axvat_init().
 */
add_action(
	'before_woocommerce_init',
	function () {
		if ( ! class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			return;
		}
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', AXVAT_FILE, true );
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', AXVAT_FILE, true );
	}
);

/**
 * Übersetzungen anmelden.
 *
 * Seit WordPress 6.7 lädt load_plugin_textdomain() die Datei nicht mehr selbst,
 * sondern meldet nur den Pfad an; geladen wird beim ersten übersetzten Text.
 * Deshalb muss das früh geschehen – und der Kopf dieser Datei braucht
 * „Domain Path", sonst sucht WordPress im Wurzelordner des Plugins.
 */
function axvat_load_textdomain() {
	load_plugin_textdomain(
		'axolotl-vat-id-check',
		false,
		dirname( plugin_basename( AXVAT_FILE ) ) . '/languages'
	);
}
add_action( 'init', 'axvat_load_textdomain', 1 );

/**
 * Bootstrap. Ohne WooCommerce passiert nichts außer einem Hinweis.
 */
function axvat_init() {
	if ( ! class_exists( 'WooCommerce' ) ) {
		add_action( 'admin_notices', 'axvat_notice_missing_woocommerce' );
		return;
	}

	AXVAT_Settings::instance();

	if ( is_admin() ) {
		AXVAT_Admin::instance();
	}

	AXVAT_Check::instance();
	AXVAT_Field::instance();
	AXVAT_Blocks::instance();
	AXVAT_Order::instance();
	AXVAT_Migration::instance();
}
add_action( 'plugins_loaded', 'axvat_init' );

/**
 * Hinweis, wenn WooCommerce fehlt.
 */
function axvat_notice_missing_woocommerce() {
	$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
	if ( ! current_user_can( 'activate_plugins' ) || ! $screen || 'plugins' !== $screen->id ) {
		return;
	}
	echo '<div class="notice notice-error"><p>';
	esc_html_e( 'Axolotl VAT ID Check needs WooCommerce to be installed and active.', 'axolotl-vat-id-check' );
	echo '</p></div>';
}

/**
 * Bei Aktivierung: einmalig die Einstellungen der Erweiterung
 * „WooCommerce EU VAT Number" übernehmen (nur bei der allerersten Aktivierung
 * und nur, solange es keine eigenen Einstellungen gibt), danach fehlende
 * Standardwerte anlegen. Vorhandene Werte bleiben immer unangetastet.
 * Kein Aufruf nach außen, keine Ausgabe.
 */
function axvat_activate() {
	AXVAT_Migration::maybe_migrate_on_activation();

	foreach ( axvat_default_settings() as $key => $value ) {
		if ( false === get_option( 'axvat_' . $key ) ) {
			add_option( 'axvat_' . $key, $value );
		}
	}
}
register_activation_hook( __FILE__, 'axvat_activate' );

/**
 * Einstellungs-Link in der Plugin-Liste.
 */
function axvat_action_links( $links ) {
	array_unshift(
		$links,
		'<a href="' . esc_url( axvat_settings_url() ) . '">' . esc_html__( 'Settings', 'axolotl-vat-id-check' ) . '</a>'
	);
	return $links;
}
add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), 'axvat_action_links' );
