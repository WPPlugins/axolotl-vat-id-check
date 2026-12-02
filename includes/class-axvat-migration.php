<?php
/**
 * Übernahme der Einstellungen von „WooCommerce EU VAT Number".
 *
 * Gelesen wird nur; an der alten Erweiterung wird nichts verändert. Sie kann
 * danach ohne Eile abgeschaltet werden.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AXVAT_Migration {

	private static $instance = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_action( 'admin_post_axvat_import_legacy', array( $this, 'handle_import' ) );
		add_action( 'admin_notices', array( $this, 'maybe_show_notice' ) );
	}

	/**
	 * Welche Option von wo kommt.
	 *
	 * @return array
	 */
	public static function map() {
		return array(
			'axvat_field_label'              => 'woocommerce_eu_vat_number_field_label',
			'axvat_field_description'        => 'woocommerce_eu_vat_number_field_description',
			'axvat_deduct_in_base'           => 'woocommerce_eu_vat_number_deduct_in_base',
			'axvat_failure_handling'         => 'woocommerce_eu_vat_number_failure_handling',
			'axvat_use_shipping_country'     => 'woocommerce_eu_vat_number_use_shipping_country',
			'axvat_require_country_code'     => 'woocommerce_eu_vat_number_require_country_code',
			'axvat_require_company_with_vat' => 'woocommerce_eu_vat_number_require_company_with_vat',
			'axvat_b2b'                      => 'woocommerce_eu_vat_number_b2b',
		);
	}

	/**
	 * Liegen überhaupt Einstellungen der alten Erweiterung vor?
	 *
	 * @return bool
	 */
	public static function legacy_settings_exist() {
		foreach ( self::map() as $legacy ) {
			if ( false !== get_option( $legacy, false ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Option, die festhält, dass die automatische Übernahme bei der Aktivierung
	 * schon gelaufen ist. Danach läuft sie nie wieder.
	 */
	const DONE_OPTION = 'axvat_migration_done';

	/**
	 * Gibt es schon eigene Einstellungen dieses Plugins?
	 *
	 * @return bool
	 */
	public static function own_settings_exist() {
		foreach ( array_keys( axvat_default_settings() ) as $key ) {
			if ( false !== get_option( 'axvat_' . $key, false ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Automatische Übernahme bei der Aktivierung – genau einmal.
	 *
	 * Läuft nur, wenn sie noch nie gelaufen ist und das Plugin noch keine
	 * eigenen Einstellungen hat. Vorhandene USt-Regeln werden nie überschrieben,
	 * auch nicht bei erneuter Aktivierung. Danach bleibt nur der Knopf auf der
	 * Einstellungsseite, den der Shopbetreiber bewusst drückt.
	 */
	public static function maybe_migrate_on_activation() {
		if ( false !== get_option( self::DONE_OPTION, false ) ) {
			return;
		}

		if ( ! self::own_settings_exist() ) {
			self::import_legacy_settings( false );
		}

		update_option( self::DONE_OPTION, AXVAT_VERSION, false );
	}

	/**
	 * Einstellungen übernehmen.
	 *
	 * @param bool $overwrite Vorhandene eigene Werte ersetzen. Nur der Knopf auf
	 *                        der Einstellungsseite tut das, nie die Aktivierung.
	 * @return int Anzahl der übernommenen Werte.
	 */
	public static function import_legacy_settings( $overwrite = true ) {
		$count = 0;

		foreach ( self::map() as $own => $legacy ) {
			$value = get_option( $legacy, null );

			if ( null === $value || false === $value ) {
				continue;
			}

			if ( ! $overwrite && false !== get_option( $own, false ) ) {
				continue;
			}

			// Die alte Erweiterung kennt bei der Fehlerbehandlung dieselben drei
			// Werte; alles Unbekannte wird nicht übernommen.
			if ( 'axvat_failure_handling' === $own
				&& ! in_array( $value, array( 'reject', 'accept_with_vat', 'accept' ), true ) ) {
				continue;
			}

			update_option( $own, $value );
			++$count;
		}

		if ( $count ) {
			update_option( 'axvat_legacy_imported', time() );
		}

		return $count;
	}

	/**
	 * Knopf auf der Einstellungsseite.
	 */
	public function handle_import() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'axolotl-vat-id-check' ) );
		}

		check_admin_referer( 'axvat_import_legacy' );

		$count = self::import_legacy_settings();

		wp_safe_redirect( add_query_arg( 'axvat_imported', (int) $count, axvat_settings_url() ) );
		exit;
	}

	/**
	 * Hinweis, solange beide Erweiterungen aktiv sind oder nichts übernommen wurde.
	 */
	public function maybe_show_notice() {
		if ( ! current_user_can( 'manage_woocommerce' ) || ! axvat_is_own_screen( true ) ) {
			return;
		}

		if ( isset( $_GET['axvat_imported'] ) && axvat_is_own_screen() ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$count = absint( $_GET['axvat_imported'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			echo '<div class="notice notice-success is-dismissible"><p>';
			printf(
				/* translators: %d: number of settings taken over */
				esc_html( _n( '%d setting taken over.', '%d settings taken over.', $count, 'axolotl-vat-id-check' ) ),
				(int) $count
			);
			echo '</p></div>';
		}

		if ( class_exists( 'WC_EU_VAT_Number' ) ) {
			echo '<div class="notice notice-warning"><p>';
			echo esc_html__( 'Axolotl VAT ID Check and WooCommerce EU VAT Number are both active. Both ask for a VAT number at checkout – deactivate one of them.', 'axolotl-vat-id-check' );
			echo ' <a href="' . esc_url( axvat_settings_url() ) . '">' . esc_html__( 'Open settings', 'axolotl-vat-id-check' ) . '</a>';
			echo '</p></div>';
			return;
		}

		if ( ! axvat_is_own_screen() || get_option( 'axvat_legacy_imported' ) || ! self::legacy_settings_exist() ) {
			return;
		}

		echo '<div class="notice notice-info"><p>';
		echo esc_html__( 'Settings of WooCommerce EU VAT Number were found. Axolotl VAT ID Check can take them over.', 'axolotl-vat-id-check' );
		echo ' <a href="' . esc_url( axvat_settings_url() ) . '">' . esc_html__( 'Open settings', 'axolotl-vat-id-check' ) . '</a>';
		echo '</p></div>';
	}
}
