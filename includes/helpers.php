<?php
/**
 * Zentrale Hilfsfunktionen: Einstellungen, Länderlisten, Nummernformate.
 *
 * Die Einstellungen liegen als einzelne Optionen mit dem Präfix „axvat_",
 * weil die Seite über die WooCommerce-Einstellungs-API läuft.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Meta-Schlüssel auf der Bestellung.
 *
 * Bewusst dieselben Schlüssel wie „WooCommerce EU VAT Number", damit
 * Altbestellungen, Rechnungs-Plugins und Auswertungen weiterlesen können.
 */
define( 'AXVAT_META_NUMBER', '_billing_vat_number' );
define( 'AXVAT_META_VALID', '_vat_number_is_valid' );
define( 'AXVAT_META_VALIDATED', '_vat_number_is_validated' );
define( 'AXVAT_META_EXEMPT', 'is_vat_exempt' );

/**
 * Standardwerte der Einstellungen (ohne Präfix).
 *
 * @return array
 */
function axvat_default_settings() {
	return array(
		'field_label'              => 'VAT number',
		'field_description'        => '',
		'b2b'                      => 'no',              // yes = Nummer ist Pflicht.
		'require_company_with_vat' => 'no',
		'require_country_code'     => 'yes',
		'failure_handling'         => 'reject',          // reject | accept_with_vat | accept
		'unavailable_handling'     => 'accept_with_vat', // VIES nicht erreichbar.
		'deduct_in_base'           => 'yes',
		'use_shipping_country'     => 'yes',
		'cache_days'               => '7',
		'notice_text'              => '',                // Hinweis zur innergemeinschaftlichen Lieferung.
		'show_in_emails'           => 'yes',
	);
}

/**
 * Eine Einstellung lesen.
 *
 * @param string $key Schlüssel ohne Präfix.
 * @return string
 */
function axvat_get_option( $key ) {
	$defaults = axvat_default_settings();
	$default  = isset( $defaults[ $key ] ) ? $defaults[ $key ] : '';
	$value    = get_option( 'axvat_' . $key, $default );

	/**
	 * Filtert eine Einstellung des Plugins.
	 *
	 * @param mixed  $value Wert.
	 * @param string $key   Schlüssel ohne Präfix.
	 */
	return apply_filters( 'axvat_option', $value, $key );
}

/**
 * Kurzform für Ja/Nein-Einstellungen.
 *
 * @param string $key Schlüssel ohne Präfix.
 * @return bool
 */
function axvat_option_enabled( $key ) {
	return 'yes' === axvat_get_option( $key );
}

/**
 * Adresse der eigenen Einstellungsseite (Axolotl-Menü).
 *
 * @return string
 */
function axvat_own_page_url() {
	return admin_url( 'admin.php?page=axvat-settings' );
}

/**
 * Adresse des Abschnitts unter WooCommerce → Einstellungen → Steuern.
 *
 * @return string
 */
function axvat_woocommerce_settings_url() {
	return admin_url( 'admin.php?page=wc-settings&tab=tax&section=axvat' );
}

/**
 * Adresse der Einstellungen. Die eigene Seite ist der Hauptweg.
 *
 * @return string
 */
function axvat_settings_url() {
	return axvat_own_page_url();
}

/**
 * Sind wir auf einer Seite des Plugins? Hinweise erscheinen nur dort
 * (eigene Seite, eigener Abschnitt unter WooCommerce → Steuern) und, wenn
 * gewünscht, in der Plugin-Liste – nie im ganzen Dashboard.
 *
 * @param bool $plugins_list Plugin-Liste mitzählen.
 * @return bool
 */
function axvat_is_own_screen( $plugins_list = false ) {
	$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
	if ( ! $screen ) {
		return false;
	}
	if ( 'toplevel_page_axvat-settings' === $screen->id ) {
		return true;
	}
	if ( $plugins_list && 'plugins' === $screen->id ) {
		return true;
	}
	if ( 'woocommerce_page_wc-settings' === $screen->id ) {
		$tab     = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$section = isset( $_GET['section'] ) ? sanitize_key( wp_unslash( $_GET['section'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		return 'tax' === $tab && 'axvat' === $section;
	}
	return false;
}

/**
 * Ist das Premium-Add-on aktiv?
 *
 * Das kostenlose Plugin kennt das Add-on nicht; das Add-on meldet sich über
 * diesen Filter. Dasselbe Muster wie bei den anderen Axolotl-Plugins.
 *
 * @return bool
 */
function axvat_is_premium_active() {
	return (bool) apply_filters( 'axvat_is_premium_active', false );
}

/**
 * Adresse der Produktseite des Premium-Add-ons.
 *
 * @return string
 */
function axvat_premium_url() {
	/**
	 * Filtert die Adresse der Produktseite.
	 *
	 * @param string $url Adresse.
	 */
	return apply_filters( 'axvat_premium_url', 'https://medienvirus.de/axolotl-ust-id-pruefung-pro/' );
}

/**
 * Feldbezeichnung an der Kasse.
 *
 * @return string
 */
function axvat_field_label() {
	$label = (string) axvat_get_option( 'field_label' );
	if ( '' === trim( $label ) ) {
		$label = _x( 'VAT number', 'Default field label', 'axolotl-vat-id-check' );
	}
	return $label;
}

/**
 * Die 27 EU-Mitgliedsstaaten als WooCommerce-Ländercodes.
 *
 * @return array
 */
function axvat_eu_countries() {
	$countries = array(
		'AT', 'BE', 'BG', 'CY', 'CZ', 'DE', 'DK', 'EE', 'ES', 'FI', 'FR', 'GR', 'HR',
		'HU', 'IE', 'IT', 'LT', 'LU', 'LV', 'MT', 'NL', 'PL', 'PT', 'RO', 'SE', 'SI', 'SK',
	);

	/**
	 * Filtert die Liste der Länder, für die eine Prüfung stattfindet.
	 *
	 * @param array $countries Ländercodes.
	 */
	return apply_filters( 'axvat_eu_countries', $countries );
}

/**
 * Das Präfix, mit dem eine USt-ID des Landes beginnt.
 *
 * Griechenland weicht ab (Ländercode GR, Steuerpräfix EL). Beim Vereinigten
 * Königreich gilt nur Nordirland (XI): es bleibt für Waren im
 * Mehrwertsteuergebiet der EU, hat aber ein eigenes Präfix.
 *
 * @param string $country WooCommerce-Ländercode.
 * @return string
 */
function axvat_country_prefix( $country ) {
	$country = strtoupper( (string) $country );
	$map     = array(
		'GR' => 'EL',
		'GB' => 'XI',
	);
	return isset( $map[ $country ] ) ? $map[ $country ] : $country;
}

/**
 * Darf für dieses Land eine innergemeinschaftliche Lieferung angenommen werden?
 *
 * GB ist nur über das Präfix XI (Nordirland) dabei.
 *
 * @param string $country WooCommerce-Ländercode.
 * @param string $prefix  Präfix der eingegebenen Nummer.
 * @return bool
 */
function axvat_country_is_eligible( $country, $prefix = '' ) {
	$country = strtoupper( (string) $country );

	if ( in_array( $country, axvat_eu_countries(), true ) ) {
		return true;
	}

	return 'GB' === $country && 'XI' === strtoupper( (string) $prefix );
}

/**
 * Ist die Nummer für dieses Land Pflicht?
 *
 * Nur im B2B-Modus und nur für die EU. Ein Kunde aus der Schweiz oder den USA
 * hat keine USt-ID der EU und darf daran nicht scheitern.
 *
 * @param string $country WooCommerce-Ländercode.
 * @return bool
 */
function axvat_country_requires_vat( $country ) {
	if ( ! axvat_option_enabled( 'b2b' ) ) {
		return false;
	}

	$required = in_array( strtoupper( (string) $country ), axvat_eu_countries(), true );

	/**
	 * Filtert, ob die Nummer für dieses Land Pflicht ist.
	 *
	 * @param bool   $required Pflicht.
	 * @param string $country  Ländercode.
	 */
	return (bool) apply_filters( 'axvat_country_requires_vat', $required, $country );
}

/**
 * Nummernformate je Präfix (ohne das Präfix selbst).
 *
 * @return array
 */
function axvat_number_patterns() {
	$patterns = array(
		'AT' => 'U[0-9]{8}',
		'BE' => '[01][0-9]{9}',
		'BG' => '[0-9]{9,10}',
		'CY' => '[0-9]{8}[A-Z]',
		'CZ' => '[0-9]{8,10}',
		'DE' => '[0-9]{9}',
		'DK' => '[0-9]{8}',
		'EE' => '[0-9]{9}',
		'EL' => '[0-9]{9}',
		'ES' => '([A-Z][0-9]{7}[A-Z0-9]|[0-9]{8}[A-Z])',
		'FI' => '[0-9]{8}',
		'FR' => '[0-9A-Z]{2}[0-9]{9}',
		'HR' => '[0-9]{11}',
		'HU' => '[0-9]{8}',
		'IE' => '([0-9]{7}[A-W]|[7-9][A-Z*+][0-9]{5}[A-W]|[0-9]{7}[A-W][AH])',
		'IT' => '[0-9]{11}',
		'LT' => '([0-9]{9}|[0-9]{12})',
		'LU' => '[0-9]{8}',
		'LV' => '[0-9]{11}',
		'MT' => '[0-9]{8}',
		'NL' => '[0-9]{9}B[0-9]{2}',
		'PL' => '[0-9]{10}',
		'PT' => '[0-9]{9}',
		'RO' => '[0-9]{2,10}',
		'SE' => '[0-9]{12}',
		'SI' => '[0-9]{8}',
		'SK' => '[0-9]{10}',
		'XI' => '([0-9]{9}|[0-9]{12}|GD[0-9]{3}|HA[0-9]{3})',
	);

	/**
	 * Filtert die Formatmuster der Nummern.
	 *
	 * @param array $patterns Muster je Präfix.
	 */
	return apply_filters( 'axvat_number_patterns', $patterns );
}

/**
 * Eingabe auf Großbuchstaben, Ziffern und die in IE erlaubten Zeichen reduzieren.
 *
 * @param string $number Eingabe des Kunden.
 * @return string
 */
function axvat_clean_number( $number ) {
	$number = strtoupper( (string) $number );
	$number = preg_replace( '/[^A-Z0-9*+]/', '', $number );
	return (string) $number;
}

/**
 * Eine Eingabe in Präfix und Nummer zerlegen.
 *
 * Fehlt das Präfix, wird das Präfix des Landes ergänzt.
 *
 * @param string $number  Eingabe des Kunden.
 * @param string $country WooCommerce-Ländercode der maßgeblichen Adresse.
 * @return array Mit den Schlüsseln prefix, digits und had_prefix.
 */
function axvat_split_number( $number, $country = '' ) {
	$clean    = axvat_clean_number( $number );
	$patterns = axvat_number_patterns();
	$prefix   = substr( $clean, 0, 2 );

	if ( isset( $patterns[ $prefix ] ) ) {
		return array(
			'prefix'     => $prefix,
			'digits'     => substr( $clean, 2 ),
			'had_prefix' => true,
		);
	}

	// Ohne Präfix wird das des Landes ergänzt – aber nur, wenn es ein Land mit
	// USt-ID ist. Sonst bliebe aus einer schweizerischen Nummer „CHCHE…".
	$country_prefix = $country ? axvat_country_prefix( $country ) : '';

	return array(
		'prefix'     => isset( $patterns[ $country_prefix ] ) ? $country_prefix : '',
		'digits'     => $clean,
		'had_prefix' => false,
	);
}

/**
 * Nummer in der Form, die gespeichert und an VIES geschickt wird.
 *
 * @param string $number  Eingabe des Kunden.
 * @param string $country WooCommerce-Ländercode.
 * @return string Leer, wenn nichts übrig bleibt.
 */
function axvat_format_number( $number, $country = '' ) {
	$parts = axvat_split_number( $number, $country );
	if ( '' === $parts['digits'] ) {
		return '';
	}
	return $parts['prefix'] . $parts['digits'];
}

/**
 * Prüft nur das Format, ohne Netzabfrage.
 *
 * @param string $number  Eingabe des Kunden.
 * @param string $country WooCommerce-Ländercode.
 * @return bool
 */
function axvat_format_is_valid( $number, $country = '' ) {
	$parts    = axvat_split_number( $number, $country );
	$patterns = axvat_number_patterns();

	if ( '' === $parts['prefix'] || ! isset( $patterns[ $parts['prefix'] ] ) ) {
		return false;
	}

	return (bool) preg_match( '/^' . $patterns[ $parts['prefix'] ] . '$/', $parts['digits'] );
}

/**
 * Die USt-ID einer Bestellung.
 *
 * @param WC_Abstract_Order $order Bestellung.
 * @return string
 */
function axvat_get_vat_from_order( $order ) {
	if ( ! is_a( $order, 'WC_Abstract_Order' ) ) {
		return '';
	}
	return (string) $order->get_meta( AXVAT_META_NUMBER, true );
}

/**
 * Wurde die Nummer der Bestellung geprüft und als gültig bestätigt?
 *
 * @param WC_Abstract_Order $order Bestellung.
 * @return bool
 */
function axvat_order_number_is_valid( $order ) {
	if ( ! is_a( $order, 'WC_Abstract_Order' ) ) {
		return false;
	}
	return 'true' === (string) $order->get_meta( AXVAT_META_VALID, true );
}

/**
 * Basisland des Shops.
 *
 * @return string
 */
function axvat_base_country() {
	return WC()->countries ? WC()->countries->get_base_country() : '';
}
