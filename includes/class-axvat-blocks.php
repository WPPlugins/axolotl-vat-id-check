<?php
/**
 * Block-Checkout (WooCommerce Blocks / Store API).
 *
 * Das Feld wird als zusätzliches Adressfeld registriert. WooCommerce rendert
 * und speichert es dann selbst; wir prüfen den Wert und schreiben zusätzlich
 * die Meta-Schlüssel, die auch die klassische Kasse schreibt.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AXVAT_Blocks {

	/**
	 * Schlüssel des zusätzlichen Feldes.
	 */
	const FIELD_ID = 'axolotl-vat-id-check/vat-number';

	/**
	 * Präfix, unter dem WooCommerce zusätzliche Felder der Rechnungsadresse ablegt.
	 */
	const BILLING_PREFIX = '_wc_billing/';

	/**
	 * Präfix für die Lieferadresse.
	 */
	const SHIPPING_PREFIX = '_wc_shipping/';

	private static $instance = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_action( 'woocommerce_init', array( $this, 'register_field' ) );
		add_filter( 'woocommerce_sanitize_additional_field', array( $this, 'sanitize' ), 10, 2 );
		add_action( 'woocommerce_blocks_validate_location_address_fields', array( $this, 'validate' ), 10, 3 );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( $this, 'save_order' ), 10, 2 );
	}

	/**
	 * Feld anmelden.
	 */
	public function register_field() {
		if ( ! function_exists( 'woocommerce_register_additional_checkout_field' ) ) {
			return;
		}

		try {
			woocommerce_register_additional_checkout_field(
				array(
					'id'         => self::FIELD_ID,
					'label'      => axvat_field_label(),
					'location'   => 'address',
					'type'       => 'text',
					// Nicht pauschal Pflicht: das entscheidet das Land, und das
					// prüft validate() unten. Sonst müsste ein Kunde aus der
					// Schweiz eine USt-ID der EU eintragen.
					'required'   => false,
					'attributes' => array(
						'autocomplete' => 'off',
					),
				)
			);
		} catch ( Exception $e ) {
			// Doppelte Anmeldung oder eine zu alte WooCommerce-Fassung: dann bleibt
			// es beim klassischen Feld, der Shop läuft weiter.
			return;
		}
	}

	/**
	 * Eingabe aufräumen, bevor WooCommerce sie speichert.
	 *
	 * @param mixed  $value     Wert.
	 * @param string $field_key Feldschlüssel.
	 * @return mixed
	 */
	public function sanitize( $value, $field_key ) {
		if ( self::FIELD_ID !== $field_key ) {
			return $value;
		}

		return axvat_clean_number( $value );
	}

	/**
	 * Prüfung im Block-Checkout.
	 *
	 * Geprüft wird an der Rechnungsadresse. Ist das Lieferland maßgeblich, hat
	 * die Prüfung bei der Bestellannahme das letzte Wort – dort liegen beide
	 * Adressen vor.
	 *
	 * @param WP_Error $errors Fehlerobjekt.
	 * @param array    $fields Felder dieser Adresse.
	 * @param string   $group  billing oder shipping.
	 */
	public function validate( $errors, $fields, $group ) {
		if ( 'billing' !== $group || ! is_array( $fields ) ) {
			return;
		}

		$number = isset( $fields[ self::FIELD_ID ] ) ? (string) $fields[ self::FIELD_ID ] : '';
		$country = isset( $fields['country'] ) ? (string) $fields['country'] : '';

		$result = AXVAT_Check::evaluate(
			$number,
			array(
				'billing_country'  => $country,
				'shipping_country' => $country,
				'billing_company'  => isset( $fields['company'] ) ? (string) $fields['company'] : '',
			)
		);

		if ( ! $result['reject'] ) {
			return;
		}

		// Beim leeren Pflichtfeld meldet WooCommerce den Fehler selbst.
		if ( '' === axvat_clean_number( $number ) && axvat_country_requires_vat( $country ) ) {
			return;
		}

		foreach ( $result['errors'] as $message ) {
			$errors->add( self::FIELD_ID, $message );
		}
	}

	/**
	 * Bestellung aus dem Block-Checkout: Meta-Schlüssel schreiben und notfalls ablehnen.
	 *
	 * @param WC_Order        $order   Bestellung.
	 * @param WP_REST_Request $request Anfrage.
	 * @throws \Automattic\WooCommerce\StoreApi\Exceptions\RouteException Wenn die Nummer abgelehnt wird.
	 */
	public function save_order( $order, $request ) {
		$number = self::get_order_number( $order );

		if ( '' === $number ) {
			$number = AXVAT_Check::current_number();
		}

		$result = AXVAT_Order::save_to_order( $order, $number );

		if ( ! $result['reject'] ) {
			return;
		}

		$message = $result['errors'] ? reset( $result['errors'] ) : __( 'The VAT number could not be accepted.', 'axolotl-vat-id-check' );

		if ( class_exists( '\Automattic\WooCommerce\StoreApi\Exceptions\RouteException' ) ) {
			throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException(
				'axvat_invalid_vat_number',
				esc_html( $message ),
				400
			);
		}
	}

	/**
	 * Die Nummer, die der Block-Checkout auf der Bestellung abgelegt hat.
	 *
	 * @param WC_Abstract_Order $order Bestellung.
	 * @return string
	 */
	public static function get_order_number( $order ) {
		if ( ! is_a( $order, 'WC_Abstract_Order' ) ) {
			return '';
		}

		$billing = (string) $order->get_meta( self::BILLING_PREFIX . self::FIELD_ID, true );

		if ( '' !== $billing ) {
			return $billing;
		}

		return (string) $order->get_meta( self::SHIPPING_PREFIX . self::FIELD_ID, true );
	}

	/**
	 * Die Nummer, die am Kunden hängt – während der Kasse schon vor der Bestellung.
	 *
	 * @return string
	 */
	public static function get_customer_number() {
		if ( ! function_exists( 'WC' ) || ! WC()->customer ) {
			return '';
		}

		$customer = WC()->customer;
		$billing  = (string) $customer->get_meta( self::BILLING_PREFIX . self::FIELD_ID, true );

		if ( '' !== $billing ) {
			return $billing;
		}

		return (string) $customer->get_meta( self::SHIPPING_PREFIX . self::FIELD_ID, true );
	}
}
