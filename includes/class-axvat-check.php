<?php
/**
 * Die eigentliche Regel: aus Nummer und Adresse wird ein Ergebnis.
 *
 * Hier liegt die ganze Entscheidung – Format, Land, VIES-Abfrage,
 * Steuerbefreiung und die Frage, ob die Bestellung abgelehnt wird. Beide
 * Kassen (klassisch und Block) benutzen dieselbe Auswertung.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AXVAT_Check {

	private static $instance = null;

	/**
	 * Ergebnis der laufenden Anfrage, damit VIES nicht mehrfach befragt wird.
	 *
	 * @var array|null
	 */
	private static $current = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_action( 'woocommerce_before_calculate_totals', array( $this, 'apply_exemption' ), 5 );
		add_action( 'woocommerce_checkout_update_order_review', array( $this, 'store_posted_number' ), 5 );
		add_filter( 'woocommerce_cart_shipping_packages', array( $this, 'tag_packages' ), 20 );
	}

	/**
	 * Eine Nummer gegen eine Adresse auswerten.
	 *
	 * @param string $number           Eingabe des Kunden.
	 * @param array  $address          Mit billing_country, shipping_country,
	 *                                 billing_company, shipping_company.
	 * @return array {
	 *     @type string    $number    Nummer in gespeicherter Form.
	 *     @type string    $prefix    Präfix.
	 *     @type string    $country   Maßgebliches Land.
	 *     @type bool|null $valid     Ergebnis der Prüfung.
	 *     @type bool      $validated Ob eine belastbare Antwort vorliegt.
	 *     @type bool      $exempt    Ob die Umsatzsteuer entfällt.
	 *     @type bool      $reject    Ob die Bestellung abgelehnt wird.
	 *     @type array     $errors    Meldungen für den Kunden.
	 *     @type string    $name      Firmenname laut Register.
	 *     @type string    $address   Anschrift laut Register.
	 * }
	 */
	public static function evaluate( $number, $address ) {
		$address = wp_parse_args(
			$address,
			array(
				'billing_country'  => '',
				'shipping_country' => '',
				'billing_company'  => '',
				'shipping_company' => '',
			)
		);

		$use_shipping = axvat_option_enabled( 'use_shipping_country' ) && '' !== $address['shipping_country'];
		$country      = $use_shipping ? $address['shipping_country'] : $address['billing_country'];
		$company      = $use_shipping ? $address['shipping_company'] : $address['billing_company'];

		if ( '' === $company ) {
			// Viele Shops führen nur ein Firmenfeld in der Rechnungsadresse.
			$company = $address['billing_company'];
		}

		$result = array(
			'number'    => '',
			'prefix'    => '',
			'country'   => strtoupper( (string) $country ),
			'valid'     => null,
			'validated' => false,
			'exempt'    => false,
			'reject'    => false,
			'errors'    => array(),
			'name'      => '',
			'address'   => '',
			'identifier' => '',
			'error'     => '',
		);

		$raw = trim( (string) $number );

		if ( '' === axvat_clean_number( $raw ) ) {
			// Pflicht nur für Länder der EU. Ein Kunde aus der Schweiz oder den
			// USA hat keine USt-ID der EU und darf daran nicht scheitern.
			if ( axvat_country_requires_vat( $country ) ) {
				$result['reject']   = true;
				$result['errors'][] = sprintf(
					/* translators: %s: label of the VAT number field */
					__( '%s is a required field.', 'axolotl-vat-id-check' ),
					axvat_field_label()
				);
			}
			return self::filter( $result, $raw, $address );
		}

		$parts            = axvat_split_number( $raw, $country );
		$result['prefix'] = $parts['prefix'];
		$result['number'] = axvat_format_number( $raw, $country );

		// Länder außerhalb des EU-Mehrwertsteuergebiets: die Nummer wird
		// gespeichert, aber nicht geprüft, und es entfällt keine Steuer. Das ist
		// kein Fehler – und es wird auch kein EU-Präfix verlangt.
		if ( ! axvat_country_is_eligible( $country, $parts['prefix'] ) ) {
			return self::filter( $result, $raw, $address );
		}

		if ( axvat_option_enabled( 'require_country_code' ) && ! $parts['had_prefix'] ) {
			$result['reject']   = true;
			$result['errors'][] = sprintf(
				/* translators: 1: label of the VAT number field, 2: example number */
				__( 'Please enter %1$s including the country code, for example %2$s.', 'axolotl-vat-id-check' ),
				axvat_field_label(),
				axvat_country_prefix( $country ) . $parts['digits']
			);
			return self::filter( $result, $raw, $address );
		}

		if ( axvat_option_enabled( 'require_company_with_vat' ) && '' === trim( (string) $company ) ) {
			$result['reject']   = true;
			$result['errors'][] = sprintf(
				/* translators: %s: label of the VAT number field */
				__( 'Please enter a company name as well, because you entered a %s.', 'axolotl-vat-id-check' ),
				axvat_field_label()
			);
			return self::filter( $result, $raw, $address );
		}

		$expected = axvat_country_prefix( $country );

		if ( $parts['had_prefix'] && $parts['prefix'] !== $expected ) {
			$result['reject']   = axvat_option_enabled( 'require_country_code' );
			$result['errors'][] = sprintf(
				/* translators: 1: entered country prefix, 2: expected country prefix */
				__( 'The VAT number starts with %1$s but your address is in %2$s. Please check both.', 'axolotl-vat-id-check' ),
				$parts['prefix'],
				$expected
			);
			return self::filter( $result, $raw, $address );
		}

		if ( ! axvat_format_is_valid( $raw, $country ) ) {
			$result['valid']     = false;
			$result['validated'] = true;
			self::apply_handling( $result, 'failure_handling' );
			return self::filter( $result, $raw, $address );
		}

		$check                = AXVAT_VIES::check( $parts['prefix'], $parts['digits'] );
		$result['valid']      = $check['valid'];
		$result['validated']  = null !== $check['valid'];
		$result['name']       = $check['name'];
		$result['address']    = $check['address'];
		$result['identifier'] = isset( $check['identifier'] ) ? $check['identifier'] : '';
		$result['error']      = (string) $check['error'];

		if ( true === $check['valid'] ) {
			$in_base = strtoupper( (string) $country ) === strtoupper( axvat_base_country() );

			if ( $in_base && ! axvat_option_enabled( 'deduct_in_base' ) ) {
				$result['exempt'] = false;
			} else {
				$result['exempt'] = true;
			}

			return self::filter( $result, $raw, $address );
		}

		self::apply_handling( $result, false === $check['valid'] ? 'failure_handling' : 'unavailable_handling' );

		return self::filter( $result, $raw, $address );
	}

	/**
	 * Setzt um, was bei ungültiger oder nicht prüfbarer Nummer gelten soll.
	 *
	 * @param array  $result  Ergebnis, wird verändert.
	 * @param string $setting Name der Einstellung.
	 */
	private static function apply_handling( &$result, $setting ) {
		$handling = (string) axvat_get_option( $setting );
		$unknown  = 'unavailable_handling' === $setting;

		if ( 'accept' === $handling ) {
			$result['exempt'] = true;
			return;
		}

		if ( 'accept_with_vat' === $handling ) {
			$result['exempt'] = false;
			return;
		}

		$result['exempt'] = false;
		$result['reject'] = true;

		if ( $unknown ) {
			$result['errors'][] = sprintf(
				/* translators: %s: the VAT number as entered */
				__( 'We could not reach the EU VAT validation service to check %s. Please try again in a few minutes.', 'axolotl-vat-id-check' ),
				$result['number']
			);
			return;
		}

		$result['errors'][] = sprintf(
			/* translators: %s: the VAT number as entered */
			__( '%s is not a valid VAT number.', 'axolotl-vat-id-check' ),
			$result['number']
		);
	}

	/**
	 * Letzter Haken für Erweiterungen.
	 *
	 * @param array  $result  Ergebnis.
	 * @param string $number  Ursprüngliche Eingabe.
	 * @param array  $address Adressdaten.
	 * @return array
	 */
	private static function filter( $result, $number, $address ) {
		/**
		 * Filtert das vollständige Ergebnis der Auswertung.
		 *
		 * @param array  $result  Ergebnis.
		 * @param string $number  Eingabe des Kunden.
		 * @param array  $address Adressdaten.
		 */
		return apply_filters( 'axvat_evaluation', $result, $number, $address );
	}

	/**
	 * Auswertung für den aktuellen Kunden (Warenkorb und Kasse).
	 *
	 * @param bool $refresh Ergebnis der laufenden Anfrage verwerfen.
	 * @return array|null
	 */
	public static function current( $refresh = false ) {
		if ( ! $refresh && null !== self::$current ) {
			return self::$current;
		}

		if ( ! function_exists( 'WC' ) || ! WC()->customer ) {
			return null;
		}

		$customer = WC()->customer;
		$number   = self::current_number();

		self::$current = self::evaluate(
			$number,
			array(
				'billing_country'  => $customer->get_billing_country(),
				'shipping_country' => $customer->get_shipping_country(),
				'billing_company'  => $customer->get_billing_company(),
				'shipping_company' => $customer->get_shipping_company(),
			)
		);

		return self::$current;
	}

	/**
	 * Die Nummer des aktuellen Kunden – aus der Sitzung, dem Block-Checkout
	 * oder dem Kundenkonto.
	 *
	 * @return string
	 */
	public static function current_number() {
		if ( function_exists( 'WC' ) && WC()->session ) {
			$stored = WC()->session->get( 'axvat_number', null );
			if ( null !== $stored ) {
				return (string) $stored;
			}
		}

		$from_blocks = AXVAT_Blocks::get_customer_number();
		if ( '' !== $from_blocks ) {
			return $from_blocks;
		}

		$user_id = get_current_user_id();
		if ( $user_id ) {
			return (string) get_user_meta( $user_id, 'vat_number', true );
		}

		return '';
	}

	/**
	 * Nummer in der Sitzung merken.
	 *
	 * @param string $number Eingabe des Kunden.
	 */
	public static function remember( $number ) {
		if ( function_exists( 'WC' ) && WC()->session ) {
			WC()->session->set( 'axvat_number', (string) $number );
		}
		self::$current = null;
	}

	/**
	 * Nummer aus der Kasse übernehmen, wenn die Übersicht neu geladen wird.
	 *
	 * @param string $posted Serialisierte Formulardaten.
	 */
	public function store_posted_number( $posted ) {
		$data = array();
		parse_str( (string) $posted, $data );

		if ( ! array_key_exists( 'billing_vat_number', $data ) ) {
			return;
		}

		self::remember( sanitize_text_field( wp_unslash( (string) $data['billing_vat_number'] ) ) );
	}

	/**
	 * Den Befreiungsstand in die Versandpakete schreiben.
	 *
	 * WooCommerce legt berechnete Versandsätze samt Steuer in der Sitzung ab
	 * und erkennt sie am Hash des Pakets. In diesem Hash stecken die Artikel
	 * und die Steueradresse, aber nicht die Frage, ob der Kunde befreit ist.
	 * Ohne diesen Zusatz behält die Versandzeile die Steuer, obwohl die
	 * Bestellung steuerfrei ist – dann stimmt die Summe nicht.
	 *
	 * @param array $packages Versandpakete.
	 * @return array
	 */
	public function tag_packages( $packages ) {
		if ( ! is_array( $packages ) || ! function_exists( 'WC' ) || ! WC()->customer ) {
			return $packages;
		}

		$befreit = WC()->customer->get_is_vat_exempt() ? 'yes' : 'no';

		foreach ( $packages as $index => $package ) {
			if ( is_array( $package ) ) {
				$packages[ $index ]['axvat_vat_exempt'] = $befreit;
			}
		}

		return $packages;
	}

	/**
	 * Steuerbefreiung auf den Warenkorb anwenden.
	 */
	public function apply_exemption() {
		if ( is_admin() && ! wp_doing_ajax() ) {
			return;
		}

		$result = self::current( true );

		if ( null === $result ) {
			return;
		}

		WC()->customer->set_is_vat_exempt( (bool) $result['exempt'] );
	}
}
