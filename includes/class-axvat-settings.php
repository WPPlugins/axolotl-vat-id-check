<?php
/**
 * Die Einstellungsfelder – einmal beschrieben, an zwei Stellen gezeigt:
 *
 *   1. Auf der eigenen Seite „VAT ID Check" (Axolotl-Hausform), siehe
 *      class-axvat-admin.php.
 *   2. Als Abschnitt unter WooCommerce → Einstellungen → Steuern, weil viele
 *      Shopbetreiber Steuerliches dort suchen.
 *
 * Beide Wege schreiben dieselben Optionen. Gespeichert wird über die
 * Einstellungs-API von WooCommerce, damit die Prüfung der Werte an einer
 * Stelle liegt.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AXVAT_Settings {

	private static $instance = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_filter( 'woocommerce_get_sections_tax', array( $this, 'add_section' ) );
		add_filter( 'woocommerce_get_settings_tax', array( $this, 'add_settings' ), 10, 2 );
		add_action( 'woocommerce_admin_field_axvat_migration', array( $this, 'render_migration_field' ) );
	}

	/**
	 * Abschnitt in der Steuer-Navigation.
	 *
	 * @param array $sections Vorhandene Abschnitte.
	 * @return array
	 */
	public function add_section( $sections ) {
		$sections['axvat'] = __( 'VAT ID check', 'axolotl-vat-id-check' );
		return $sections;
	}

	/**
	 * Die Felder in Gruppen. Beide Oberflächen bauen daraus ihre Ansicht.
	 *
	 * @return array
	 */
	public static function field_groups() {
		$defaults = axvat_default_settings();

		$groups = array(
			'field'   => array(
				'title'  => __( 'The field at checkout', 'axolotl-vat-id-check' ),
				'desc'   => __( 'What your customers see and what they have to fill in.', 'axolotl-vat-id-check' ),
				'fields' => array(
					array(
						'name'        => __( 'Field label', 'axolotl-vat-id-check' ),
						'desc_tip'    => __( 'The label of the field at checkout and in the customer account.', 'axolotl-vat-id-check' ),
						'id'          => 'axvat_field_label',
						'type'        => 'text',
						'default'     => $defaults['field_label'],
						'placeholder' => $defaults['field_label'],
					),
					array(
						'name'     => __( 'Field description', 'axolotl-vat-id-check' ),
						'desc_tip' => __( 'Shown below the field. Leave empty for no description.', 'axolotl-vat-id-check' ),
						'id'       => 'axvat_field_description',
						'type'     => 'text',
						'default'  => $defaults['field_description'],
					),
					array(
						'name'    => __( 'Business customers only', 'axolotl-vat-id-check' ),
						'desc'    => __( 'Make the VAT number a required field. This applies to customers in the EU only – a customer in Switzerland or the USA has no EU VAT number and can order without one.', 'axolotl-vat-id-check' ),
						'id'      => 'axvat_b2b',
						'type'    => 'checkbox',
						'default' => $defaults['b2b'],
					),
					array(
						'name'    => __( 'Require a company name', 'axolotl-vat-id-check' ),
						'desc'    => __( 'Customers who enter a VAT number must also enter a company name. Make sure the company field is visible at checkout.', 'axolotl-vat-id-check' ),
						'id'      => 'axvat_require_company_with_vat',
						'type'    => 'checkbox',
						'default' => $defaults['require_company_with_vat'],
					),
					array(
						'name'     => __( 'Country code', 'axolotl-vat-id-check' ),
						'desc_tip' => __( 'With the country code the number can be checked exactly as the register holds it. Without it, the country of the customer address is assumed.', 'axolotl-vat-id-check' ),
						'id'       => 'axvat_require_country_code',
						'type'     => 'select',
						'class'    => 'wc-enhanced-select',
						'default'  => $defaults['require_country_code'],
						'options'  => array(
							'yes' => __( 'Require the country code, for example DE123456789', 'axolotl-vat-id-check' ),
							'no'  => __( 'Allow numbers without a country code', 'axolotl-vat-id-check' ),
						),
					),
				),
			),
			'check'   => array(
				'title'  => __( 'Check and tax', 'axolotl-vat-id-check' ),
				'desc'   => __( 'Every number is checked against VIES, the VAT register of the European Commission. These settings decide what happens with the answer.', 'axolotl-vat-id-check' ),
				'fields' => array(
					array(
						'name'     => __( 'Invalid number', 'axolotl-vat-id-check' ),
						'desc_tip' => __( 'What happens when the register answers that the number is not valid.', 'axolotl-vat-id-check' ),
						'id'       => 'axvat_failure_handling',
						'type'     => 'select',
						'class'    => 'wc-enhanced-select',
						'default'  => $defaults['failure_handling'],
						'options'  => self::handling_options(),
					),
					array(
						'name'     => __( 'Service unavailable', 'axolotl-vat-id-check' ),
						'desc_tip' => __( 'What happens when VIES cannot be reached. VIES has maintenance windows and slow member states, so rejecting every order can cost you sales.', 'axolotl-vat-id-check' ),
						'id'       => 'axvat_unavailable_handling',
						'type'     => 'select',
						'class'    => 'wc-enhanced-select',
						'default'  => $defaults['unavailable_handling'],
						'options'  => self::handling_options(),
					),
					array(
						'name'    => __( 'Remove VAT in your own country', 'axolotl-vat-id-check' ),
						'desc'    => __( 'Also remove VAT for businesses in your base country. For a German shop selling to German businesses this is usually wrong.', 'axolotl-vat-id-check' ),
						'id'      => 'axvat_deduct_in_base',
						'type'    => 'checkbox',
						'default' => $defaults['deduct_in_base'],
					),
					array(
						'name'    => __( 'Use the shipping country', 'axolotl-vat-id-check' ),
						'desc'    => __( 'Decide by the shipping country instead of the billing country.', 'axolotl-vat-id-check' ),
						'id'      => 'axvat_use_shipping_country',
						'type'    => 'checkbox',
						'default' => $defaults['use_shipping_country'],
					),
					array(
						'name'              => __( 'Keep results for', 'axolotl-vat-id-check' ),
						'desc'              => __( 'days', 'axolotl-vat-id-check' ),
						'desc_tip'          => __( 'A number confirmed as valid is not asked again within this period. Numbers that came back invalid are kept for one hour only.', 'axolotl-vat-id-check' ),
						'id'                => 'axvat_cache_days',
						'type'              => 'number',
						'default'           => $defaults['cache_days'],
						'custom_attributes' => array(
							'min'  => '1',
							'max'  => '365',
							'step' => '1',
						),
					),
				),
			),
		);

		if ( AXVAT_Migration::legacy_settings_exist() ) {
			$groups['migration'] = array(
				'title'  => __( 'Settings of the old extension', 'axolotl-vat-id-check' ),
				'desc'   => __( 'Settings of “WooCommerce EU VAT Number” were found on this site.', 'axolotl-vat-id-check' ),
				'fields' => array(
					array(
						'type' => 'axvat_migration',
						'id'   => 'axvat_migration',
					),
				),
			);
		}

		/**
		 * Filtert die Gruppen der Einstellungsfelder.
		 *
		 * @param array $groups Gruppen.
		 */
		return apply_filters( 'axvat_field_groups', $groups );
	}

	/**
	 * Alle Felder flach, wie die Einstellungs-API sie zum Speichern braucht.
	 *
	 * @return array
	 */
	public static function flat_fields() {
		$felder = array();

		foreach ( self::field_groups() as $gruppe ) {
			foreach ( $gruppe['fields'] as $feld ) {
				$felder[] = $feld;
			}
		}

		return $felder;
	}

	/**
	 * Eine Gruppe in der Form, die WC_Admin_Settings::output_fields() braucht.
	 *
	 * Ohne die Klammer aus „title" und „sectionend" öffnet WooCommerce keine
	 * Tabelle, und die Felder stehen nackt in der Seite.
	 *
	 * @param string $key    Schlüssel der Gruppe.
	 * @param array  $gruppe Gruppe.
	 * @return array
	 */
	public static function group_for_output( $key, $gruppe ) {
		$felder = array(
			array(
				'type' => 'title',
				'id'   => 'axvat_group_' . $key,
			),
		);

		foreach ( $gruppe['fields'] as $feld ) {
			$felder[] = $feld;
		}

		$felder[] = array(
			'type' => 'sectionend',
			'id'   => 'axvat_group_' . $key,
		);

		return $felder;
	}

	/**
	 * Die Felder des Abschnitts unter WooCommerce → Einstellungen → Steuern.
	 *
	 * @param array  $settings   Felder des aktuellen Abschnitts.
	 * @param string $section_id Aktueller Abschnitt.
	 * @return array
	 */
	public function add_settings( $settings, $section_id ) {
		if ( 'axvat' !== $section_id ) {
			return $settings;
		}

		$felder = array(
			array(
				'type'  => 'title',
				'title' => __( 'VAT ID check', 'axolotl-vat-id-check' ),
				'desc'  => sprintf(
					/* translators: %s: link to the plugin's own settings page */
					__( 'Collects a VAT identification number at checkout, verifies it against the VIES service of the European Commission and removes VAT for valid intra-community business customers. The same settings, a number check and the premium features are on the plugin\'s own page: %s', 'axolotl-vat-id-check' ),
					'<a href="' . esc_url( axvat_own_page_url() ) . '">' . esc_html__( 'VAT ID Check', 'axolotl-vat-id-check' ) . '</a>'
				),
				'id'    => 'axvat_options',
			),
		);

		foreach ( self::field_groups() as $key => $gruppe ) {
			// Je Gruppe eine Zwischenüberschrift, damit die lange Liste lesbar bleibt.
			$felder[] = array(
				'type'  => 'sectionend',
				'id'    => 'axvat_vor_' . $key,
			);
			$felder[] = array(
				'type'  => 'title',
				'title' => $gruppe['title'],
				'desc'  => isset( $gruppe['desc'] ) ? $gruppe['desc'] : '',
				'id'    => 'axvat_abschnitt_' . $key,
			);

			foreach ( $gruppe['fields'] as $feld ) {
				$felder[] = $feld;
			}
		}

		$felder[] = array(
			'type' => 'sectionend',
			'id'   => 'axvat_options',
		);

		return $felder;
	}

	/**
	 * Die drei Möglichkeiten, mit einer nicht bestätigten Nummer umzugehen.
	 *
	 * @return array
	 */
	private static function handling_options() {
		return array(
			'reject'          => __( 'Reject the order and show an error', 'axolotl-vat-id-check' ),
			'accept_with_vat' => __( 'Accept the order, but charge VAT', 'axolotl-vat-id-check' ),
			'accept'          => __( 'Accept the order and remove VAT', 'axolotl-vat-id-check' ),
		);
	}

	/**
	 * Zeile für die Übernahme der Einstellungen der alten Erweiterung.
	 */
	public function render_migration_field() {
		if ( ! AXVAT_Migration::legacy_settings_exist() ) {
			return;
		}

		$done = get_option( 'axvat_legacy_imported' );
		$url  = wp_nonce_url(
			admin_url( 'admin-post.php?action=axvat_import_legacy' ),
			'axvat_import_legacy'
		);
		?>
		<tr valign="top">
			<th scope="row" class="titledesc">
				<?php esc_html_e( 'Take over settings', 'axolotl-vat-id-check' ); ?>
			</th>
			<td class="forminp">
				<p>
					<a href="<?php echo esc_url( $url ); ?>" class="button">
						<?php esc_html_e( 'Take over settings from WooCommerce EU VAT Number', 'axolotl-vat-id-check' ); ?>
					</a>
				</p>
				<p class="description">
					<?php
					if ( $done ) {
						printf(
							/* translators: %s: date and time of the import */
							esc_html__( 'Already taken over on %s. Running it again overwrites the settings above.', 'axolotl-vat-id-check' ),
							esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $done ) )
						);
					} else {
						esc_html_e( 'Copies field label, handling, countries and the B2B switch. Nothing is changed in the old extension.', 'axolotl-vat-id-check' );
					}
					?>
				</p>
			</td>
		</tr>
		<?php
	}
}
