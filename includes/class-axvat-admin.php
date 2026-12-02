<?php
/**
 * Die eigene Seite im Backend, in der Hausform der Axolotl-Plugins:
 * eigener Menüeintrag mit Axolotl-Kopf, Reiter, Karten, und ein Premium-Reiter,
 * an dessen Stelle das Add-on später seine echten Bedienelemente rendert.
 *
 * Die Felder kommen aus AXVAT_Settings, gespeichert wird über die
 * Einstellungs-API von WooCommerce. Derselbe Satz Optionen liegt zusätzlich
 * unter WooCommerce → Einstellungen → Steuern.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AXVAT_Admin {

	/**
	 * Schlüssel der Seite.
	 */
	const PAGE = 'axvat-settings';

	private static $instance = null;

	/**
	 * Von add_menu_page() zurückgegebener Haken, um nur hier zu laden.
	 *
	 * @var string
	 */
	private $hook_suffix = '';

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_action( 'admin_menu', array( $this, 'add_page' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'menu_icon_style' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_action( 'admin_post_axvat_save_settings', array( $this, 'handle_save' ) );
	}

	/**
	 * Eigener Menüeintrag.
	 */
	public function add_page() {
		// Menü-Icon als PNG über eine Adresse, nicht als Data-URI: esc_url
		// würde data:image/png herausfiltern. Die Datei liegt in doppelter
		// Auflösung vor und wird per CSS auf 28 × 16 px gezeigt.
		$datei = AXVAT_DIR . 'assets/menu-icon.png';
		$icon  = add_query_arg(
			'v',
			file_exists( $datei ) ? (int) filemtime( $datei ) : AXVAT_VERSION,
			AXVAT_URL . 'assets/menu-icon.png'
		);

		$this->hook_suffix = add_menu_page(
			__( 'VAT ID Check', 'axolotl-vat-id-check' ),
			__( 'VAT ID Check', 'axolotl-vat-id-check' ),
			'manage_woocommerce',
			self::PAGE,
			array( $this, 'render_page' ),
			$icon,
			57
		);
	}

	/**
	 * Größe und Ausrichtung des Menü-Icons an die übrigen Einträge angleichen.
	 * Auf jeder Backend-Seite, weil das Menü überall steht; wordpress.org verlangt
	 * dafür wp_add_inline_style() statt eines <style>-Blocks.
	 */
	public function menu_icon_style() {
		wp_register_style( 'axvat-menu', false, array(), AXVAT_VERSION );
		wp_enqueue_style( 'axvat-menu' );
		wp_add_inline_style( 'axvat-menu', '#adminmenu #toplevel_page_' . self::PAGE . ' .wp-menu-image img{display:block;width:28px;height:16px;padding:9px 0 0 5px;box-sizing:content-box;}' );
	}

	/**
	 * Gestaltung nur auf dieser Seite laden.
	 *
	 * @param string $hook Aktuelle Seite.
	 */
	public function enqueue( $hook ) {
		if ( $hook !== $this->hook_suffix ) {
			return;
		}

		wp_enqueue_style( 'axvat-admin', AXVAT_URL . 'assets/admin.css', array(), AXVAT_VERSION );
		wp_enqueue_script( 'axvat-admin', AXVAT_URL . 'assets/admin.js', array(), AXVAT_VERSION, true );

		/**
		 * Das Premium-Add-on lädt hier seine eigenen Dateien.
		 *
		 * @param string $hook Aktuelle Seite.
		 */
		do_action( 'axvat_settings_enqueue', $hook );
	}

	/**
	 * Speichern.
	 */
	public function handle_save() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'axolotl-vat-id-check' ) );
		}

		check_admin_referer( 'axvat_save_settings' );

		self::load_wc_settings_api();
		WC_Admin_Settings::save_fields( AXVAT_Settings::flat_fields() );

		/**
		 * Nach dem Speichern auf der eigenen Seite – das Add-on sichert hier
		 * seine zusätzlichen Felder.
		 */
		do_action( 'axvat_settings_saved' );

		wp_safe_redirect( add_query_arg( 'axvat_saved', '1', axvat_own_page_url() ) );
		exit;
	}

	/**
	 * Die Einstellungs-API von WooCommerce nachladen, falls nötig.
	 */
	private static function load_wc_settings_api() {
		if ( ! class_exists( 'WC_Admin_Settings' ) && defined( 'WC_ABSPATH' ) ) {
			require_once WC_ABSPATH . 'includes/admin/class-wc-admin-settings.php';
		}
	}

	/**
	 * Die Seite.
	 */
	public function render_page() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		self::load_wc_settings_api();

		$premium   = axvat_is_premium_active();
		$gespart   = isset( $_GET['axvat_saved'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$gruppen   = AXVAT_Settings::field_groups();
		?>
		<div class="wrap axvat-wrap">

			<div class="axvat-header">
				<div class="axvat-brand">
					<?php
					// Jedes Plugin der Suite hat seinen eigenen Axolotl. Solange der
					// für die USt-ID-Prüfung nicht vorliegt, bleibt der Kopf ohne Bild –
					// lieber kein Maskottchen als das eines anderen Plugins.
					if ( file_exists( AXVAT_DIR . 'assets/axolotl.png' ) ) :
						?>
						<img class="axvat-logo-img" src="<?php echo esc_url( AXVAT_URL . 'assets/axolotl.png' ); ?>" alt="" aria-hidden="true" />
					<?php endif; ?>
					<div class="axvat-brand-text">
						<h1><?php esc_html_e( 'VAT ID Check', 'axolotl-vat-id-check' ); ?></h1>
						<p>
							<?php
							/* translators: %s: plugin version number */
							printf( esc_html__( 'by medienvirus · Version %s', 'axolotl-vat-id-check' ), esc_html( AXVAT_VERSION ) );
							?>
						</p>
					</div>
				</div>
			</div>

			<?php // WordPress schiebt Hinweise hinter die erste Überschrift – dieser Marker hält sie unter dem Banner. ?>
			<hr class="wp-header-end" style="margin:0;border:0;height:0;" />

			<?php if ( $gespart ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Settings saved.', 'axolotl-vat-id-check' ); ?></p></div>
			<?php endif; ?>

			<div class="axvat-legal">
				<strong><?php esc_html_e( 'Note:', 'axolotl-vat-id-check' ); ?></strong>
				<?php esc_html_e( 'This plugin performs the check and records the answer. Whether a delivery is tax-free in your specific case is a tax question, not a technical one.', 'axolotl-vat-id-check' ); ?>
			</div>

			<nav class="axvat-tabs" role="tablist">
				<button type="button" class="axvat-tab is-active" data-axvat-tab="settings" role="tab" aria-selected="true">
					<?php esc_html_e( 'Settings', 'axolotl-vat-id-check' ); ?>
				</button>
				<button type="button" class="axvat-tab <?php echo $premium ? 'axvat-tab--on' : 'axvat-tab--pro'; ?>" data-axvat-tab="premium" role="tab" aria-selected="false">
					<span class="dashicons <?php echo $premium ? 'dashicons-yes-alt' : 'dashicons-star-filled'; ?>"></span>
					<?php esc_html_e( 'Premium features', 'axolotl-vat-id-check' ); ?>
				</button>
			</nav>

			<div class="axvat-layout">
				<div class="axvat-main">

					<div class="axvat-tabpanel" data-axvat-panel="settings">
						<form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post">
							<input type="hidden" name="action" value="axvat_save_settings" />
							<?php wp_nonce_field( 'axvat_save_settings' ); ?>

							<?php foreach ( $gruppen as $key => $gruppe ) : ?>
								<div class="axvat-card">
									<h2 class="axvat-card-title"><?php echo esc_html( $gruppe['title'] ); ?></h2>
									<?php if ( ! empty( $gruppe['desc'] ) ) : ?>
										<p class="axvat-hint"><?php echo wp_kses_post( $gruppe['desc'] ); ?></p>
									<?php endif; ?>
									<?php WC_Admin_Settings::output_fields( AXVAT_Settings::group_for_output( $key, $gruppe ) ); ?>
								</div>
							<?php endforeach; ?>

							<p class="submit axvat-save">
								<?php submit_button( __( 'Save changes', 'axolotl-vat-id-check' ), 'primary', 'submit', false ); ?>
							</p>
						</form>
					</div>

					<div class="axvat-tabpanel" data-axvat-panel="premium" hidden>
						<?php
						if ( $premium ) {
							/**
							 * Das Premium-Add-on rendert hier – an genau derselben Stelle
							 * wie das Schaufenster – seine Bedienelemente.
							 */
							do_action( 'axvat_settings_after_fields' );
						} else {
							$this->render_premium_showcase();
						}
						?>
					</div>
				</div>

				<div class="axvat-side">
					<div class="axvat-tabpanel" data-axvat-panel="settings">
						<?php
						if ( $premium ) {
							/**
							 * Das Premium-Add-on setzt hier seine Karten in die Seitenspalte,
							 * zum Beispiel die Prüfmaske für einzelne Nummern.
							 */
							do_action( 'axvat_settings_side' );
						}
						?>

						<div class="axvat-card axvat-card--muted">
							<h2 class="axvat-card-title"><?php esc_html_e( 'Also in WooCommerce', 'axolotl-vat-id-check' ); ?></h2>
							<p class="axvat-hint">
								<?php esc_html_e( 'The same settings are available where shop owners look for tax matters:', 'axolotl-vat-id-check' ); ?>
							</p>
							<p>
								<a class="button" href="<?php echo esc_url( axvat_woocommerce_settings_url() ); ?>">
									<?php esc_html_e( 'WooCommerce → Settings → Tax', 'axolotl-vat-id-check' ); ?>
								</a>
							</p>
						</div>
					</div>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Das Schaufenster für das Premium-Add-on (nur Text und ein Link, nichts Gesperrtes).
	 */
	private function render_premium_showcase() {
		$merkmale = array(
			array(
				'icon'  => 'search',
				'title' => __( 'Check a number by hand', 'axolotl-vat-id-check' ),
				'desc'  => __( 'Ask VIES directly from the backend, past the cache, when a customer insists their number is valid. Shows name, address and response time.', 'axolotl-vat-id-check' ),
			),
			array(
				'icon'  => 'email-alt',
				'title' => __( 'Number and note in customer emails', 'axolotl-vat-id-check' ),
				'desc'  => __( 'The VAT number appears in the order emails and on the order confirmation, together with your note on the tax-free intra-community supply.', 'axolotl-vat-id-check' ),
			),
			array(
				'icon'  => 'shield',
				'title' => __( 'Qualified confirmation from the German tax office', 'axolotl-vat-id-check' ),
				'desc'  => __( 'Asks the Bundeszentralamt für Steuern, which confirms company name and address along with the number, and files the confirmation with the order.', 'axolotl-vat-id-check' ),
			),
			array(
				'icon'  => 'id',
				'title' => __( 'VIES consultation number', 'axolotl-vat-id-check' ),
				'desc'  => __( 'Enter your own VAT number once; every check then returns an official request identifier, stored on the order.', 'axolotl-vat-id-check' ),
			),
			array(
				'icon'  => 'update',
				'title' => __( 'Re-check returning customers', 'axolotl-vat-id-check' ),
				'desc'  => __( 'Numbers are checked again after a period you choose, and you get a note when one stops being valid.', 'axolotl-vat-id-check' ),
			),
			array(
				'icon'  => 'media-spreadsheet',
				'title' => __( 'Log and export', 'axolotl-vat-id-check' ),
				'desc'  => __( 'Every check with date, answer and proof, as a list in the backend and as a CSV export for your accounting.', 'axolotl-vat-id-check' ),
			),
			array(
				'icon'  => 'admin-site-alt3',
				'title' => __( 'Registers outside VIES', 'axolotl-vat-id-check' ),
				'desc'  => __( 'Switzerland, Norway and the United Kingdom keep their own registers. Premium asks those as well.', 'axolotl-vat-id-check' ),
			),
			array(
				'icon'  => 'filter',
				'title' => __( 'Finer rules', 'axolotl-vat-id-check' ),
				'desc'  => __( 'Limit the check to certain countries, tax classes or customer roles, and write your own messages.', 'axolotl-vat-id-check' ),
			),
		);
		?>
		<div class="axvat-locked-intro">
			<div>
				<span class="axvat-badge-pro"><?php esc_html_e( 'PREMIUM', 'axolotl-vat-id-check' ); ?></span>
				<h2><?php esc_html_e( 'What you get with Premium', 'axolotl-vat-id-check' ); ?></h2>
				<p><?php esc_html_e( 'Premium is a separate add-on. This free plugin stays fully usable on its own – Premium adds the manual check, the number in your customer emails, the qualified confirmation and the proof for your accounting.', 'axolotl-vat-id-check' ); ?></p>
			</div>
			<a class="button button-primary button-hero" href="<?php echo esc_url( axvat_premium_url() ); ?>" target="_blank" rel="noopener noreferrer">
				<?php esc_html_e( 'Get Premium', 'axolotl-vat-id-check' ); ?>
			</a>
		</div>

		<ul class="axvat-pro-list">
			<?php foreach ( $merkmale as $merkmal ) : ?>
				<li>
					<span class="dashicons dashicons-<?php echo esc_attr( $merkmal['icon'] ); ?>"></span>
					<div class="axvat-pro-text">
						<strong><?php echo esc_html( $merkmal['title'] ); ?></strong>
						<span><?php echo esc_html( $merkmal['desc'] ); ?></span>
					</div>
				</li>
			<?php endforeach; ?>
		</ul>

		<div class="axvat-locked-foot">
			<p class="axvat-hint">
				<?php esc_html_e( 'The free plugin keeps checking against VIES, removing VAT and recording the result. Nothing here stops working without Premium.', 'axolotl-vat-id-check' ); ?>
			</p>
		</div>
		<?php
	}
}
