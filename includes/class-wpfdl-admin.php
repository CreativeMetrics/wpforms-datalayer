<?php
/**
 * Pagina di amministrazione "WPForms > DataLayer & GTM": impostazioni globali,
 * riepilogo dei moduli ed esportazione del container GTM.
 *
 * @package WPForms_DataLayer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPFDL_Admin {

	const PAGE          = 'wpforms-datalayer';
	const EXPORT_OPTION = 'wpfdl_gtm_export';

	public function __construct() {
		add_action( 'admin_menu', array( $this, 'menu' ), 20 );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'admin_post_wpfdl_gtm_export', array( $this, 'download_export' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( WPFDL_FILE ), array( $this, 'action_links' ) );
	}

	private function page_url() {
		return admin_url( ( function_exists( 'wpforms' ) ? 'admin.php' : 'options-general.php' ) . '?page=' . self::PAGE );
	}

	public function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( $this->page_url() ) . '">' . esc_html__( 'Impostazioni', 'wpforms-datalayer' ) . '</a>' );
		return $links;
	}

	public function menu() {
		$title = __( 'DataLayer & GTM', 'wpforms-datalayer' );
		if ( function_exists( 'wpforms' ) ) {
			add_submenu_page( 'wpforms-overview', $title, $title, 'manage_options', self::PAGE, array( $this, 'render' ) );
		} else {
			add_options_page( $title, $title, 'manage_options', self::PAGE, array( $this, 'render' ) );
		}
	}

	public function register_settings() {
		register_setting(
			'wpfdl_settings_group',
			WPFDL_Plugin::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize_settings' ),
				'default'           => array(),
			)
		);
	}

	public function sanitize_settings( $input ) {
		$input = is_array( $input ) ? $input : array();
		$cc    = isset( $input['country_code'] ) ? preg_replace( '/\D+/', '', (string) $input['country_code'] ) : '39';
		$cn    = isset( $input['country'] ) ? strtolower( preg_replace( '/[^A-Za-z]/', '', (string) $input['country'] ) ) : 'it';
		$cur   = isset( $input['currency'] ) ? strtoupper( preg_replace( '/[^A-Za-z]/', '', (string) $input['currency'] ) ) : '';

		return array(
			'country_code' => ( strlen( $cc ) >= 1 && strlen( $cc ) <= 4 ) ? $cc : '39',
			'country'      => strlen( $cn ) === 2 ? $cn : 'it',
			'currency'     => strlen( $cur ) === 3 ? $cur : '',
		);
	}

	public function download_export() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Permessi insufficienti.', 'wpforms-datalayer' ), 403 );
		}
		check_admin_referer( 'wpfdl_gtm_export' );

		$opts = array(
			'ga4_id'    => isset( $_POST['ga4_id'] ) ? sanitize_text_field( wp_unslash( $_POST['ga4_id'] ) ) : '',
			'ads_id'    => isset( $_POST['ads_id'] ) ? sanitize_text_field( wp_unslash( $_POST['ads_id'] ) ) : '',
			'ads_label' => isset( $_POST['ads_label'] ) ? sanitize_text_field( wp_unslash( $_POST['ads_label'] ) ) : '',
			'meta_lead' => ! empty( $_POST['meta_lead'] ),
		);
		update_option( self::EXPORT_OPTION, $opts, false );

		$exporter  = new WPFDL_GTM_Export();
		$container = $exporter->build( $opts );
		$filename  = 'gtm-wpforms-datalayer-' . sanitize_title( wp_parse_url( home_url(), PHP_URL_HOST ) ) . '-' . gmdate( 'Ymd' ) . '.json';

		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
		echo wp_json_encode( $container, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		exit;
	}

	public function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$settings = WPFDL_Plugin::global_settings();
		$export   = wp_parse_args(
			(array) get_option( self::EXPORT_OPTION, array() ),
			array(
				'ga4_id'    => '',
				'ads_id'    => '',
				'ads_label' => '',
				'meta_lead' => false,
			)
		);
		$scan     = WPFDL_GTM_Export::scan_forms();
		$roles    = WPFDL_Payload::roles();
		$modes    = array(
			WPFDL_Payload::PII_HASHED => __( 'Solo hash', 'wpforms-datalayer' ),
			WPFDL_Payload::PII_PLAIN  => __( 'In chiaro + hash', 'wpforms-datalayer' ),
			WPFDL_Payload::PII_NONE   => __( 'Nessun dato personale', 'wpforms-datalayer' ),
		);
		?>
		<style>
			/* Le pagine WPForms azzerano il padding di #wpcontent per l'header a tutta larghezza. */
			.wpfdl-wrap { padding: 0 20px 40px 20px; max-width: 1200px; }
			.wpfdl-wrap h1 { margin-top: 20px; }
			.wpfdl-wrap .form-table th { padding-left: 0; }
			.wpfdl-forms td { vertical-align: top; line-height: 1.9; }
			.wpfdl-forms code { display: inline-block; margin: 0 2px 4px 0; font-size: 12px; }
		</style>
		<div class="wrap wpfdl-wrap">
			<h1><?php esc_html_e( 'WPForms DataLayer & Google Tag Manager', 'wpforms-datalayer' ); ?></h1>

			<h2><?php esc_html_e( '1. Impostazioni generali', 'wpforms-datalayer' ); ?></h2>
			<form method="post" action="options.php">
				<?php settings_fields( 'wpfdl_settings_group' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="wpfdl-cc"><?php esc_html_e( 'Prefisso telefonico di default', 'wpforms-datalayer' ); ?></label></th>
						<td>
							+<input id="wpfdl-cc" type="text" class="small-text" name="<?php echo esc_attr( WPFDL_Plugin::OPTION ); ?>[country_code]" value="<?php echo esc_attr( $settings['country_code'] ); ?>">
							<p class="description"><?php esc_html_e( 'Usato per i numeri inseriti senza prefisso internazionale, per creare il formato E.164 richiesto da Google e Meta (es. 333 1234567 → +393331234567).', 'wpforms-datalayer' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="wpfdl-country"><?php esc_html_e( 'Paese di default (ISO a 2 lettere)', 'wpforms-datalayer' ); ?></label></th>
						<td>
							<input id="wpfdl-country" type="text" class="small-text" maxlength="2" name="<?php echo esc_attr( WPFDL_Plugin::OPTION ); ?>[country]" value="<?php echo esc_attr( strtoupper( $settings['country'] ) ); ?>">
							<p class="description"><?php esc_html_e( 'Aggiunto a user_data e meta_user_data quando il modulo non chiede il paese.', 'wpforms-datalayer' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="wpfdl-currency"><?php esc_html_e( 'Valuta', 'wpforms-datalayer' ); ?></label></th>
						<td>
							<input id="wpfdl-currency" type="text" class="small-text" maxlength="3" placeholder="<?php echo esc_attr( function_exists( 'wpforms_get_currency' ) ? wpforms_get_currency() : 'EUR' ); ?>" name="<?php echo esc_attr( WPFDL_Plugin::OPTION ); ?>[currency]" value="<?php echo esc_attr( $settings['currency'] ); ?>">
							<p class="description"><?php esc_html_e( 'Lascia vuoto per usare la valuta impostata in WPForms.', 'wpforms-datalayer' ); ?></p>
						</td>
					</tr>
				</table>
				<?php submit_button(); ?>
			</form>

			<hr>
			<h2><?php esc_html_e( '2. Moduli', 'wpforms-datalayer' ); ?></h2>
			<p><?php esc_html_e( 'La mappatura dei campi si configura in ogni modulo: Builder → Impostazioni → DataLayer. I dati senza "(manuale)" sono riconosciuti in automatico. Qui vedi quale campo alimenta ciascun dato e quali chiavi conterrà il push: sono le stesse per cui il JSON crea le variabili "dl - …".', 'wpforms-datalayer' ); ?></p>
			<table class="widefat striped wpfdl-forms">
				<thead>
					<tr>
						<th style="width:18%"><?php esc_html_e( 'Modulo', 'wpforms-datalayer' ); ?></th>
						<th style="width:12%"><?php esc_html_e( 'Evento', 'wpforms-datalayer' ); ?></th>
						<th style="width:30%"><?php esc_html_e( 'Campi del modulo → dati', 'wpforms-datalayer' ); ?></th>
						<th><?php esc_html_e( 'Chiavi nel push', 'wpforms-datalayer' ); ?></th>
					</tr>
				</thead>
				<tbody>
				<?php if ( empty( $scan['forms'] ) ) : ?>
					<tr><td colspan="4"><?php esc_html_e( 'Nessun modulo trovato.', 'wpforms-datalayer' ); ?></td></tr>
				<?php endif; ?>
				<?php foreach ( $scan['forms'] as $form ) : ?>
					<?php
					// Un campo può alimentare più dati (es. Nome -> nome completo, nome, cognome): raggruppa per campo.
					$by_field = array();
					foreach ( $form['sources'] as $role => $field_id ) {
						if ( ! isset( $roles[ $role ] ) ) {
							continue;
						}
						$manual                   = $form['settings']['map'][ $role ] === (string) $field_id;
						$by_field[ $field_id ][] = '<strong>' . esc_html( $roles[ $role ][0] ) . '</strong>' . ( $manual ? ' <span class="description">(' . esc_html__( 'manuale', 'wpforms-datalayer' ) . ')</span>' : '' );
					}
					$rows = array();
					foreach ( $by_field as $field_id => $items ) {
						$rows[] = sprintf(
							'%s <span class="description">(#%s)</span> → %s',
							esc_html( WPFDL_Payload::field_label( array( 'id' => (string) $field_id ), $form['form_data'] ) ),
							esc_html( $field_id ),
							implode( ', ', $items )
						);
					}
					foreach ( $form['settings']['aliases'] as $field_id => $alias ) {
						if ( isset( $form['form_data']['fields'][ $field_id ] ) ) {
							$rows[] = sprintf(
								'%s <span class="description">(#%s)</span> → <strong>lead.%s</strong> <span class="description">(%s)</span>',
								esc_html( WPFDL_Payload::field_label( array( 'id' => (string) $field_id ), $form['form_data'] ) ),
								esc_html( $field_id ),
								esc_html( $alias ),
								esc_html__( 'alias', 'wpforms-datalayer' )
							);
						}
					}
					$edit = admin_url( 'admin.php?page=wpforms-builder&view=settings&form_id=' . absint( $form['id'] ) );
					?>
					<tr>
						<td>
							<a href="<?php echo esc_url( $edit ); ?>"><strong><?php echo esc_html( $form['title'] ); ?></strong></a> <span class="description">#<?php echo absint( $form['id'] ); ?></span><br>
							<span class="description"><?php echo esc_html( $modes[ $form['settings']['pii_mode'] ] ); ?></span>
							<?php if ( ! empty( $form['steps'] ) ) : ?>
								<br><span class="description">
								<?php
								/* translators: %d: number of steps */
								printf( esc_html__( '%d step → evento wpforms_step', 'wpforms-datalayer' ), absint( $form['steps'] ) );
								?>
								</span>
							<?php endif; ?>
						</td>
						<td><code><?php echo esc_html( $form['settings']['event'] ); ?></code></td>
						<td><?php echo $rows ? implode( '<br>', $rows ) : '<em>' . esc_html__( 'Nessun campo riconosciuto: imposta la mappatura nel modulo.', 'wpforms-datalayer' ) . '</em>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Elementi già escapati. ?></td>
						<td>
							<?php foreach ( $form['keys'] as $key ) : ?>
								<code><?php echo esc_html( $key ); ?></code>
							<?php endforeach; ?>
						</td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>

			<hr>
			<h2><?php esc_html_e( '3. Esporta container per Google Tag Manager', 'wpforms-datalayer' ); ?></h2>
			<p style="max-width:800px">
				<?php esc_html_e( 'Genera un file JSON da importare in GTM (Amministrazione → Importa container → scegli il file → area di lavoro esistente → Unisci → Sovrascrivi gli elementi in conflitto). Contiene: le variabili del livello dati "dl - …", un trigger per ogni evento dei tuoi moduli (con il nome dell\'evento) e il tag "GA4 - Event - generate_lead". In più, se lo vuoi, la conversione Google Ads e il Pixel Meta "Lead".', 'wpforms-datalayer' ); ?>
			</p>
			<p>
				<?php esc_html_e( 'Eventi rilevati:', 'wpforms-datalayer' ); ?>
				<?php foreach ( $scan['events'] as $event ) : ?>
					<code><?php echo esc_html( $event ); ?></code>
				<?php endforeach; ?>
			</p>
			<p style="max-width:1000px">
				<?php esc_html_e( 'Il file è unico per tutto il sito: contiene le variabili di tutti i moduli qui sopra. Se cambi la mappatura di un modulo, scarica di nuovo il file e reimportalo (Unisci → Sovrascrivi gli elementi in conflitto). Variabili che verranno create:', 'wpforms-datalayer' ); ?>
				<br>
				<?php
				$wpfdl_vars = $scan['keys'];
				if ( ! empty( $scan['steps'] ) ) {
					$wpfdl_vars = array_merge( $wpfdl_vars, array( 'stepNumber', 'stepName', 'stepTotal' ) );
				}
				foreach ( $wpfdl_vars as $wpfdl_key ) :
					?>
					<code><?php echo esc_html( WPFDL_GTM_Export::VAR_PREFIX . $wpfdl_key ); ?></code>
				<?php endforeach; ?>
			</p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="wpfdl_gtm_export">
				<?php wp_nonce_field( 'wpfdl_gtm_export' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="wpfdl-ga4"><?php esc_html_e( 'ID misurazione GA4', 'wpforms-datalayer' ); ?></label></th>
						<td>
							<input id="wpfdl-ga4" type="text" class="regular-text" placeholder="G-XXXXXXXXXX" name="ga4_id" value="<?php echo esc_attr( $export['ga4_id'] ); ?>">
							<p class="description"><?php esc_html_e( 'Viene scritto direttamente nel tag. Se lo lasci vuoto viene inserito il segnaposto G-XXXXXXXXXX da sostituire in GTM.', 'wpforms-datalayer' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Google Ads (opzionale)', 'wpforms-datalayer' ); ?></th>
						<td>
							<input type="text" class="regular-text" placeholder="AW-123456789" name="ads_id" value="<?php echo esc_attr( $export['ads_id'] ); ?>" aria-label="<?php esc_attr_e( 'ID conversione Google Ads', 'wpforms-datalayer' ); ?>">
							<input type="text" class="regular-text" placeholder="<?php esc_attr_e( 'Etichetta conversione', 'wpforms-datalayer' ); ?>" name="ads_label" value="<?php echo esc_attr( $export['ads_label'] ); ?>" aria-label="<?php esc_attr_e( 'Etichetta conversione Google Ads', 'wpforms-datalayer' ); ?>">
							<p class="description"><?php esc_html_e( 'Compila entrambi per aggiungere un tag di conversione Google Ads (orderId = submissionId, per evitare doppi conteggi).', 'wpforms-datalayer' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Meta Pixel (opzionale)', 'wpforms-datalayer' ); ?></th>
						<td>
							<label><input type="checkbox" name="meta_lead" value="1" <?php checked( ! empty( $export['meta_lead'] ) ); ?>> <?php esc_html_e( 'Aggiungi il tag "Lead" del Pixel Meta (richiede che il codice base del Pixel sia già installato; eventID = submissionId per la deduplica con la CAPI)', 'wpforms-datalayer' ); ?></label>
						</td>
					</tr>
				</table>
				<?php submit_button( __( 'Scarica JSON per GTM', 'wpforms-datalayer' ), 'primary', 'submit', false ); ?>
			</form>

			<h3 style="margin-top:30px"><?php esc_html_e( 'Enhanced Conversions (consigliato)', 'wpforms-datalayer' ); ?></h3>
			<p style="max-width:800px">
				<?php
				printf(
					/* translators: %s: variable name */
					esc_html__( 'Per inviare a Google anche i dati utente hashati: in GTM crea una variabile "Dati forniti dall\'utente" (User-Provided Data), scegli "Codice" e seleziona la variabile %s. Poi, nel tag Google (o nel tag di conversione Ads), abilita "Includi dati forniti dall\'utente" e scegli quella variabile.', 'wpforms-datalayer' ),
					'<code>' . esc_html( WPFDL_GTM_Export::VAR_PREFIX . 'user_data' ) . '</code>'
				);
				?>
			</p>
		</div>
		<?php
	}
}
