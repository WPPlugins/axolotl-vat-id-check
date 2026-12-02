<?php
/**
 * Alles an der Bestellung: Meta-Schlüssel schreiben und das Ergebnis im Backend
 * und in der Bestellübersicht anzeigen. Die Anzeige auf der Bestätigungsseite und
 * in den Kundenmails gehört zum Premium-Add-on.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AXVAT_Order {

	/**
	 * Eigene Schlüssel für den Nachweis. Die vier gemeinsamen Schlüssel stehen
	 * in helpers.php und sind dieselben wie bei der Erweiterung, die ersetzt wird.
	 */
	const META_NAME    = '_axvat_register_name';
	const META_CHECKED = '_axvat_checked_at';
	const META_REQUEST = '_axvat_request_id';
	const META_ERROR   = '_axvat_check_error';

	private static $instance = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		// Backend.
		add_action( 'woocommerce_admin_order_data_after_billing_address', array( $this, 'render_admin_status' ) );

		// Bestellübersicht im Backend – einmal für HPOS, einmal für Bestellungen als Posts.
		add_filter( 'woocommerce_shop_order_list_table_columns', array( $this, 'add_column' ) );
		add_action( 'woocommerce_shop_order_list_table_custom_column', array( $this, 'render_column_hpos' ), 10, 2 );
		add_filter( 'manage_edit-shop_order_columns', array( $this, 'add_column' ) );
		add_action( 'manage_shop_order_posts_custom_column', array( $this, 'render_column_posts' ), 10, 2 );
	}

	/**
	 * Nummer prüfen und zusammen mit dem Ergebnis auf die Bestellung schreiben.
	 *
	 * @param WC_Abstract_Order $order  Bestellung.
	 * @param string            $number Eingabe des Kunden.
	 * @return array Ergebnis der Auswertung.
	 */
	public static function save_to_order( $order, $number ) {
		$shipping = $order->get_shipping_country();

		$result = AXVAT_Check::evaluate(
			$number,
			array(
				'billing_country'  => $order->get_billing_country(),
				'shipping_country' => '' !== $shipping ? $shipping : $order->get_billing_country(),
				'billing_company'  => $order->get_billing_company(),
				'shipping_company' => $order->get_shipping_company(),
			)
		);

		if ( '' === $result['number'] ) {
			return $result;
		}

		$order->update_meta_data( AXVAT_META_NUMBER, $result['number'] );
		$order->update_meta_data( AXVAT_META_VALIDATED, $result['validated'] ? 'true' : 'false' );
		$order->update_meta_data( AXVAT_META_VALID, true === $result['valid'] ? 'true' : 'false' );
		$order->update_meta_data( AXVAT_META_EXEMPT, $result['exempt'] ? 'yes' : 'no' );
		$order->update_meta_data( self::META_CHECKED, time() );

		if ( '' !== $result['name'] ) {
			$order->update_meta_data( self::META_NAME, $result['name'] );
		}

		if ( ! empty( $result['identifier'] ) ) {
			$order->update_meta_data( self::META_REQUEST, $result['identifier'] );
		}

		// Konnte nicht geprüft werden: den Grund festhalten, sonst steht später
		// nur „nicht geprüft" da und niemand weiß, woran es lag.
		if ( ! $result['validated'] && ! empty( $result['error'] ) ) {
			$order->update_meta_data( self::META_ERROR, $result['error'] );
		} else {
			$order->delete_meta_data( self::META_ERROR );
		}

		/**
		 * Nach dem Schreiben der Meta-Schlüssel.
		 *
		 * @param WC_Abstract_Order $order  Bestellung.
		 * @param array             $result Ergebnis.
		 */
		do_action( 'axvat_order_saved', $order, $result );

		return $result;
	}

	/**
	 * Status im Bestellbildschirm, unter der Rechnungsadresse.
	 *
	 * @param WC_Order $order Bestellung.
	 */
	public function render_admin_status( $order ) {
		$number = axvat_get_vat_from_order( $order );

		if ( '' === $number ) {
			return;
		}

		$validated = 'true' === (string) $order->get_meta( AXVAT_META_VALIDATED, true );
		$valid     = axvat_order_number_is_valid( $order );
		$exempt    = 'yes' === (string) $order->get_meta( AXVAT_META_EXEMPT, true );
		$name      = (string) $order->get_meta( self::META_NAME, true );
		$checked   = (int) $order->get_meta( self::META_CHECKED, true );

		if ( ! $validated ) {
			$grund  = (string) $order->get_meta( self::META_ERROR, true );
			$status = 'timeout' === $grund
				? __( 'could not be checked (the register did not answer in time)', 'axolotl-vat-id-check' )
				: __( 'could not be checked', 'axolotl-vat-id-check' );
		} elseif ( $valid ) {
			$status = __( 'valid', 'axolotl-vat-id-check' );
		} else {
			$status = __( 'not valid', 'axolotl-vat-id-check' );
		}

		echo '<p><strong>' . esc_html( axvat_field_label() ) . ':</strong><br />';
		echo esc_html( $number ) . ' &ndash; ' . esc_html( $status );

		if ( '' !== $name ) {
			echo '<br /><span class="description">' . esc_html( $name ) . '</span>';
		}

		$request_id = (string) $order->get_meta( self::META_REQUEST, true );

		if ( '' !== $request_id ) {
			echo '<br /><span class="description">';
			printf(
				/* translators: %s: the consultation number returned by VIES */
				esc_html__( 'VIES consultation number: %s', 'axolotl-vat-id-check' ),
				esc_html( $request_id )
			);
			echo '</span>';
		}

		if ( $checked ) {
			echo '<br /><span class="description">';
			printf(
				/* translators: %s: date and time of the check */
				esc_html__( 'Checked on %s', 'axolotl-vat-id-check' ),
				esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $checked ) )
			);
			echo '</span>';
		}

		echo '<br /><span class="description">';
		echo $exempt
			? esc_html__( 'VAT was removed from this order.', 'axolotl-vat-id-check' )
			: esc_html__( 'VAT was charged on this order.', 'axolotl-vat-id-check' );
		echo '</span></p>';
	}

	/**
	 * Spalte in der Bestellübersicht.
	 *
	 * @param array $columns Spalten.
	 * @return array
	 */
	public function add_column( $columns ) {
		if ( ! is_array( $columns ) ) {
			return $columns;
		}

		$new = array();

		foreach ( $columns as $key => $label ) {
			$new[ $key ] = $label;

			if ( 'billing_address' === $key ) {
				$new['axvat_number'] = axvat_field_label();
			}
		}

		if ( ! isset( $new['axvat_number'] ) ) {
			$new['axvat_number'] = axvat_field_label();
		}

		return $new;
	}

	/**
	 * Inhalt der Spalte bei aktivierten Bestelltabellen (HPOS).
	 *
	 * @param string   $column Spaltenschlüssel.
	 * @param WC_Order $order  Bestellung.
	 */
	public function render_column_hpos( $column, $order ) {
		if ( 'axvat_number' !== $column ) {
			return;
		}

		$this->render_column_value( $order );
	}

	/**
	 * Inhalt der Spalte, wenn Bestellungen als Beiträge liegen.
	 *
	 * @param string $column  Spaltenschlüssel.
	 * @param int    $post_id Beitrag.
	 */
	public function render_column_posts( $column, $post_id ) {
		if ( 'axvat_number' !== $column ) {
			return;
		}

		$order = wc_get_order( $post_id );

		if ( $order ) {
			$this->render_column_value( $order );
		}
	}

	/**
	 * Nummer mit Häkchen oder Kreuz.
	 *
	 * @param WC_Abstract_Order $order Bestellung.
	 */
	private function render_column_value( $order ) {
		$number = axvat_get_vat_from_order( $order );

		if ( '' === $number ) {
			echo '<span aria-hidden="true">&ndash;</span>';
			return;
		}

		$validated = 'true' === (string) $order->get_meta( AXVAT_META_VALIDATED, true );
		$valid     = axvat_order_number_is_valid( $order );

		if ( ! $validated ) {
			$mark  = '?';
			$title = __( 'could not be checked', 'axolotl-vat-id-check' );
		} elseif ( $valid ) {
			$mark  = '&#10004;';
			$title = __( 'valid', 'axolotl-vat-id-check' );
		} else {
			$mark  = '&#10008;';
			$title = __( 'not valid', 'axolotl-vat-id-check' );
		}

		printf(
			'<span title="%1$s">%2$s %3$s</span>',
			esc_attr( $title ),
			wp_kses_post( $mark ),
			esc_html( $number )
		);
	}
}
