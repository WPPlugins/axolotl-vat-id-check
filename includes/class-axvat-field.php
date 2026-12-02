<?php
/**
 * Das Feld: klassische Kasse, Kundenkonto und Bestellbearbeitung im Backend.
 *
 * Der Feldschlüssel ist „vat_number" und liegt damit an Rechnungs- und
 * Lieferadresse („billing_vat_number", „shipping_vat_number") – dieselben
 * Schlüssel wie bei der Erweiterung, die ersetzt wird. Themes, Snippets und
 * Rechnungs-Plugins finden alles dort, wo sie es erwarten.
 *
 * Pflicht ist die Nummer nur für Länder der EU: ein Kunde aus der Schweiz oder
 * den USA soll ohne USt-ID bestellen können, auch im B2B-Modus.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AXVAT_Field {

	/**
	 * Feldschlüssel ohne Adress-Präfix.
	 */
	const FIELD = 'vat_number';

	/**
	 * Schlüssel an der Rechnungsadresse.
	 */
	const KEY = 'billing_vat_number';

	/**
	 * Schlüssel an der Lieferadresse.
	 */
	const SHIPPING_KEY = 'shipping_vat_number';

	private static $instance = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_filter( 'woocommerce_default_address_fields', array( $this, 'add_field' ), 20 );
		add_filter( 'woocommerce_get_country_locale', array( $this, 'add_locale_rules' ), 20 );
		add_filter( 'woocommerce_billing_fields', array( $this, 'set_required_billing' ), 20, 2 );
		add_filter( 'woocommerce_shipping_fields', array( $this, 'set_required_shipping' ), 20, 2 );

		add_filter( 'woocommerce_checkout_get_value', array( $this, 'default_value' ), 10, 2 );
		add_action( 'woocommerce_after_checkout_validation', array( $this, 'validate_checkout' ), 10, 2 );
		add_action( 'woocommerce_checkout_create_order', array( $this, 'save_order' ), 10, 2 );
		add_action( 'woocommerce_checkout_update_customer', array( $this, 'save_customer' ), 10, 2 );

		add_action( 'woocommerce_after_save_address_validation', array( $this, 'validate_address' ), 10, 4 );
		add_action( 'woocommerce_customer_save_address', array( $this, 'mirror_user_meta' ), 10, 2 );

		add_filter( 'woocommerce_admin_billing_fields', array( $this, 'add_admin_field' ) );
		add_filter( 'woocommerce_found_customer_details', array( $this, 'add_customer_details' ) );
	}

	/**
	 * Feld anlegen – an Rechnungs- und Lieferadresse, an Kasse und Kundenkonto.
	 *
	 * Pflicht wird hier noch nicht entschieden: das hängt am Land und steht in
	 * set_required_billing() und in den Länderregeln.
	 *
	 * @param array $fields Adressfelder ohne Präfix.
	 * @return array
	 */
	public function add_field( $fields ) {
		$description = (string) axvat_get_option( 'field_description' );

		$feld = array(
			'label'    => axvat_field_label(),
			'required' => false,
			// „update_totals_on_change" lässt WooCommerce die Summen neu
			// rechnen, sobald der Kunde die Nummer eingibt. Ohne das sieht er
			// den Wegfall der Steuer erst auf der Bestätigungsseite.
			'class'        => array( 'form-row-wide', 'update_totals_on_change' ),
			'clear'        => true,
			'priority'     => 31, // Direkt hinter dem Firmennamen (30).
			'autocomplete' => 'off',
			'description'  => '' !== $description ? $description : null,
		);

		/**
		 * Filtert die Felddefinition.
		 *
		 * @param array $feld Definition.
		 */
		$fields[ self::FIELD ] = apply_filters( 'axvat_field_args', $feld );

		return $fields;
	}

	/**
	 * Pflicht je Land in die Länderregeln von WooCommerce schreiben.
	 *
	 * Dadurch setzt die Kasse das Sternchen auch dann richtig, wenn der Kunde
	 * das Land wechselt, ohne die Seite neu zu laden.
	 *
	 * @param array $locale Regeln je Land.
	 * @return array
	 */
	public function add_locale_rules( $locale ) {
		if ( ! is_array( $locale ) ) {
			return $locale;
		}

		$eu = axvat_eu_countries();

		foreach ( $eu as $country ) {
			if ( ! isset( $locale[ $country ] ) || ! is_array( $locale[ $country ] ) ) {
				$locale[ $country ] = array();
			}
			$locale[ $country ][ self::FIELD ]['required'] = axvat_country_requires_vat( $country );
		}

		foreach ( $locale as $country => $regeln ) {
			if ( in_array( $country, $eu, true ) || ! is_array( $regeln ) ) {
				continue;
			}
			$locale[ $country ][ self::FIELD ]['required'] = false;
		}

		return $locale;
	}

	/**
	 * Pflicht an der Rechnungsadresse.
	 *
	 * @param array  $fields  Felder.
	 * @param string $country Land der Adresse.
	 * @return array
	 */
	public function set_required_billing( $fields, $country = '' ) {
		if ( isset( $fields[ self::KEY ] ) ) {
			$fields[ self::KEY ]['required'] = axvat_country_requires_vat( $country );
		}
		return $fields;
	}

	/**
	 * An der Lieferadresse wird die Nummer nicht erzwungen.
	 *
	 * Sonst müsste ein Kunde, der an eine abweichende Adresse liefern lässt,
	 * dieselbe Nummer zweimal eintragen. Geprüft wird sie trotzdem.
	 *
	 * @param array  $fields  Felder.
	 * @param string $country Land der Adresse.
	 * @return array
	 */
	public function set_required_shipping( $fields, $country = '' ) {
		if ( isset( $fields[ self::SHIPPING_KEY ] ) ) {
			$fields[ self::SHIPPING_KEY ]['required'] = false;
		}
		return $fields;
	}

	/**
	 * Vorbelegung an der Kasse.
	 *
	 * @param mixed  $value Bisheriger Wert.
	 * @param string $input Feldschlüssel.
	 * @return mixed
	 */
	public function default_value( $value, $input ) {
		if ( self::KEY !== $input || ! empty( $value ) ) {
			return $value;
		}

		return AXVAT_Check::current_number();
	}

	/**
	 * Die Nummer, die für diese Bestellung gilt.
	 *
	 * Ist das Lieferland maßgeblich und liefert der Kunde an eine abweichende
	 * Adresse, gilt die Nummer der Lieferadresse – so hält es auch die
	 * Erweiterung, die ersetzt wird. Bleibt dieses Feld leer, greifen wir auf
	 * die Rechnungsadresse zurück, statt den Kunden abzuweisen.
	 *
	 * @param array $data Gepostete Daten.
	 * @return string
	 */
	public static function number_from_data( $data ) {
		$different = ! empty( $data['ship_to_different_address'] );
		$billing   = isset( $data[ self::KEY ] ) ? (string) $data[ self::KEY ] : '';
		$shipping  = isset( $data[ self::SHIPPING_KEY ] ) ? (string) $data[ self::SHIPPING_KEY ] : '';

		if ( $different && axvat_option_enabled( 'use_shipping_country' ) && '' !== axvat_clean_number( $shipping ) ) {
			return $shipping;
		}

		return '' !== axvat_clean_number( $billing ) ? $billing : $shipping;
	}

	/**
	 * Prüfung an der klassischen Kasse.
	 *
	 * @param array    $data   Gepostete Daten.
	 * @param WP_Error $errors Fehlerobjekt von WooCommerce.
	 */
	public function validate_checkout( $data, $errors ) {
		$number = self::number_from_data( $data );

		AXVAT_Check::remember( $number );

		$result = AXVAT_Check::evaluate( $number, self::address_from_data( $data ) );

		if ( ! $result['reject'] ) {
			return;
		}

		// Ist das Feld an der Rechnungsadresse Pflicht und leer, meldet
		// WooCommerce das selbst. Ohne diese Weiche stünde dieselbe Meldung
		// zweimal an der Kasse.
		$billing_country = isset( $data['billing_country'] ) ? $data['billing_country'] : '';

		if ( '' === axvat_clean_number( $number ) && axvat_country_requires_vat( $billing_country ) ) {
			return;
		}

		foreach ( $result['errors'] as $message ) {
			$errors->add( 'axvat', $message );
		}
	}

	/**
	 * Adressdaten aus dem Kassenformular.
	 *
	 * Ohne abweichende Lieferadresse gilt die Rechnungsadresse auch als
	 * Lieferadresse – sonst würde die Einstellung „Lieferland ist maßgeblich"
	 * ins Leere greifen.
	 *
	 * @param array $data Gepostete Daten.
	 * @return array
	 */
	private static function address_from_data( $data ) {
		$different = ! empty( $data['ship_to_different_address'] );

		return array(
			'billing_country'  => isset( $data['billing_country'] ) ? $data['billing_country'] : '',
			'shipping_country' => $different && ! empty( $data['shipping_country'] )
				? $data['shipping_country']
				: ( isset( $data['billing_country'] ) ? $data['billing_country'] : '' ),
			'billing_company'  => isset( $data['billing_company'] ) ? $data['billing_company'] : '',
			'shipping_company' => $different && isset( $data['shipping_company'] ) ? $data['shipping_company'] : '',
		);
	}

	/**
	 * Nummer und Prüfergebnis auf die Bestellung schreiben.
	 *
	 * @param WC_Order $order Bestellung.
	 * @param array    $data  Gepostete Daten.
	 */
	public function save_order( $order, $data ) {
		AXVAT_Order::save_to_order( $order, self::number_from_data( $data ) );
	}

	/**
	 * Nummer im Kundenkonto merken, damit sie bei der nächsten Bestellung steht.
	 *
	 * @param WC_Customer $customer Kunde.
	 * @param array       $data     Gepostete Daten.
	 */
	public function save_customer( $customer, $data ) {
		$number = self::number_from_data( $data );

		if ( '' === axvat_clean_number( $number ) ) {
			return;
		}

		$number = axvat_format_number( $number, $customer->get_billing_country() );

		$customer->update_meta_data( self::KEY, $number );

		if ( $customer->get_id() ) {
			update_user_meta( $customer->get_id(), 'vat_number', $number );
		}
	}

	/**
	 * Prüfung im Kundenkonto (Adresse bearbeiten).
	 *
	 * Eine Störung bei VIES blockiert hier nichts – gespeichert wird nur eine
	 * Adresse, abgerechnet wird später an der Kasse.
	 *
	 * @param int         $user_id      Benutzer.
	 * @param string      $address_type billing oder shipping.
	 * @param array       $address      Felder.
	 * @param WC_Customer $customer     Kunde.
	 */
	public function validate_address( $user_id, $address_type, $address, $customer ) {
		if ( 'billing' !== $address_type ) {
			return;
		}

		$number = isset( $_POST[ self::KEY ] ) // phpcs:ignore WordPress.Security.NonceVerification.Missing
			? sanitize_text_field( wp_unslash( $_POST[ self::KEY ] ) ) // phpcs:ignore WordPress.Security.NonceVerification.Missing
			: '';

		if ( '' === axvat_clean_number( $number ) ) {
			return;
		}

		$result = AXVAT_Check::evaluate(
			$number,
			array(
				'billing_country'  => $customer->get_billing_country(),
				'shipping_country' => $customer->get_billing_country(),
				'billing_company'  => $customer->get_billing_company(),
			)
		);

		if ( false !== $result['valid'] ) {
			return;
		}

		wc_add_notice(
			sprintf(
				/* translators: %s: the VAT number as entered */
				__( '%s is not a valid VAT number.', 'axolotl-vat-id-check' ),
				$result['number']
			),
			'error'
		);
	}

	/**
	 * Den zweiten Schlüssel mitführen, den ältere Rechnungs-Plugins lesen.
	 *
	 * @param int    $user_id      Benutzer.
	 * @param string $address_type billing oder shipping.
	 */
	public function mirror_user_meta( $user_id, $address_type ) {
		if ( 'billing' !== $address_type ) {
			return;
		}

		update_user_meta( $user_id, 'vat_number', (string) get_user_meta( $user_id, self::KEY, true ) );
	}

	/**
	 * Feld in der Bestellbearbeitung im Backend.
	 *
	 * WooCommerce speichert diese Felder unter „_billing_<schlüssel>",
	 * also genau unter dem Meta-Schlüssel, den wir ohnehin führen.
	 *
	 * @param array $fields Felder.
	 * @return array
	 */
	public function add_admin_field( $fields ) {
		$fields[ self::FIELD ] = array(
			'label' => axvat_field_label(),
			'show'  => true,
		);
		return $fields;
	}

	/**
	 * Nummer mitliefern, wenn im Backend ein Kunde in eine Bestellung geladen wird.
	 *
	 * @param array $details Adressdaten.
	 * @return array
	 */
	public function add_customer_details( $details ) {
		$user_id = isset( $_POST['user_id'] ) ? absint( $_POST['user_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing

		if ( ! $user_id ) {
			return $details;
		}

		$number = (string) get_user_meta( $user_id, 'vat_number', true );

		if ( isset( $details['billing'] ) && is_array( $details['billing'] ) ) {
			$details['billing'][ self::FIELD ] = $number;
		} else {
			$details[ self::KEY ] = $number;
		}

		return $details;
	}
}
