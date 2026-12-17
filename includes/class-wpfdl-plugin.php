<?php
/**
 * Hook principali: impostazioni nel builder, cattura dell'invio e consegna del payload al browser.
 *
 * Consegna del payload:
 *  - Invio AJAX con messaggio di conferma -> il payload viaggia nella risposta AJAX (response.data.datalayer)
 *    e il JS lo pusha all'evento wpformsAjaxSubmitSuccess.
 *  - Invio AJAX con redirect verso lo stesso sito, oppure invio non-AJAX (messaggio o redirect) ->
 *    il payload viene salvato in un transient monouso (10 minuti) e nel browser viene impostato un
 *    cookie con il solo token. Alla pagina successiva il JS legge il token, recupera il payload via
 *    admin-ajax e lo pusha. Funziona anche con la cache di pagina attiva perché tutto avviene lato client.
 *  - Invio AJAX con redirect verso un altro dominio -> payload nella risposta AJAX, pushato prima del redirect.
 *
 * Niente sessioni PHP, niente opzioni condivise tra utenti, niente query a ogni caricamento.
 *
 * @package WPForms_DataLayer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPFDL_Plugin {

	const COOKIE           = 'wpfdl_pending';
	const TRANSIENT_PREFIX = 'wpfdl_';
	const TTL              = 600;
	const OPTION           = 'wpfdl_settings';

	/** @var WPFDL_Plugin|null */
	private static $instance = null;

	/**
	 * Payload in attesa per la richiesta corrente, per ID modulo.
	 *
	 * @var array<int, array{payload: array, debug: bool}>
	 */
	private $pending = array();

	public static function instance() {
		if ( self::$instance === null ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_action( 'init', array( $this, 'load_textdomain' ) );
		add_action( 'admin_notices', array( $this, 'wpforms_inactive_notice' ) );

		// Copia della v2 ancora attiva (es. installata in un'altra cartella): va neutralizzata,
		// altrimenti ogni invio produce più push e il builder mostra due sezioni DataLayer.
		add_action( 'plugins_loaded', array( $this, 'disable_legacy_copy' ), PHP_INT_MAX );
		add_action( 'admin_notices', array( $this, 'legacy_copy_notice' ) );

		// Builder.
		add_filter( 'wpforms_builder_settings_sections', array( $this, 'add_settings_section' ), 20 );
		add_action( 'wpforms_form_settings_panel_content', array( $this, 'add_settings_content' ), 20 );

		// Invio.
		add_action( 'wpforms_process_complete', array( $this, 'handle_form_submit' ), 10, 4 );
		add_filter( 'wpforms_ajax_submit_success_response', array( $this, 'add_to_ajax_response' ), 10, 2 );
		add_filter( 'wpforms_ajax_submit_redirect', array( $this, 'add_to_ajax_redirect' ), 10, 3 );

		// Frontend.
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_scripts' ) );
		add_action( 'wpforms_frontend_output', array( $this, 'output_steps_config' ), 5, 1 );
		add_action( 'wp_ajax_wpfdl_pending', array( $this, 'ajax_get_pending' ) );
		add_action( 'wp_ajax_nopriv_wpfdl_pending', array( $this, 'ajax_get_pending' ) );
	}

	/**
	 * Impostazioni globali con valori di default.
	 */
	public static function global_settings() {
		$saved = get_option( self::OPTION, array() );
		return wp_parse_args(
			is_array( $saved ) ? $saved : array(),
			array(
				'country_code' => '39',
				'country'      => 'it',
				'currency'     => '',
			)
		);
	}

	public function load_textdomain() {
		load_plugin_textdomain( 'wpforms-datalayer', false, dirname( plugin_basename( WPFDL_FILE ) ) . '/languages' );
	}

	/** @var string|null File principale della vecchia copia rilevata. */
	private $legacy_file = null;

	/**
	 * Rimuove tutti gli hook registrati dalla v2 (classe WPForms_DataLayer_Integration),
	 * comprese le closure definite nel suo file (es. la pulizia su "init").
	 */
	public function disable_legacy_copy() {
		if ( ! class_exists( 'WPForms_DataLayer_Integration', false ) ) {
			return;
		}
		$reflection        = new ReflectionClass( 'WPForms_DataLayer_Integration' );
		$this->legacy_file = (string) $reflection->getFileName();

		global $wp_filter;
		foreach ( (array) $wp_filter as $hook_name => $hook ) {
			if ( ! $hook instanceof WP_Hook ) {
				continue;
			}
			foreach ( $hook->callbacks as $priority => $callbacks ) {
				foreach ( $callbacks as $callback ) {
					$fn = $callback['function'];
					if ( is_array( $fn ) && isset( $fn[0] ) && $fn[0] instanceof WPForms_DataLayer_Integration ) {
						remove_filter( $hook_name, $fn, $priority );
					} elseif ( $fn instanceof Closure ) {
						$rf = new ReflectionFunction( $fn );
						if ( $rf->getFileName() === $this->legacy_file ) {
							remove_filter( $hook_name, $fn, $priority );
						}
					}
				}
			}
		}
	}

	public function legacy_copy_notice() {
		if ( $this->legacy_file === null || ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		$basename = plugin_basename( $this->legacy_file );
		$url      = wp_nonce_url( admin_url( 'plugins.php?action=deactivate&plugin=' . rawurlencode( $basename ) ), 'deactivate-plugin_' . $basename );
		printf(
			'<div class="notice notice-warning"><p><strong>%1$s</strong> %2$s <code>%3$s</code>. %4$s <a href="%5$s">%6$s</a></p></div>',
			esc_html__( 'WPForms DataLayer:', 'wpforms-datalayer' ),
			esc_html__( 'è ancora attiva una versione precedente del plugin in', 'wpforms-datalayer' ),
			esc_html( dirname( $basename ) ),
			esc_html__( 'I suoi hook sono stati disattivati per evitare push doppi, ma va disattivata ed eliminata.', 'wpforms-datalayer' ),
			esc_url( $url ),
			esc_html__( 'Disattiva la vecchia versione', 'wpforms-datalayer' )
		);
	}

	public function wpforms_inactive_notice() {
		if ( function_exists( 'wpforms' ) || ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		echo '<div class="notice notice-error"><p>' . esc_html__( 'Il plugin WPForms DataLayer Integration richiede che WPForms sia installato e attivato.', 'wpforms-datalayer' ) . '</p></div>';
	}

	/* ---------------------------------------------------------------------
	 * Builder
	 * ------------------------------------------------------------------- */

	public function add_settings_section( $sections ) {
		$sections['datalayer'] = esc_html__( 'DataLayer', 'wpforms-datalayer' );
		return $sections;
	}

	public function add_settings_content( $instance ) {
		if ( ! function_exists( 'wpforms_panel_field' ) ) {
			return;
		}
		$form_data = ( isset( $instance->form_data ) && is_array( $instance->form_data ) ) ? $instance->form_data : array();

		echo '<div class="wpforms-panel-content-section wpforms-panel-content-section-datalayer">';
		echo '<div class="wpforms-panel-content-section-title">' . esc_html__( 'Impostazioni DataLayer', 'wpforms-datalayer' ) . '</div>';

		wpforms_panel_field(
			'text',
			'settings',
			'datalayer_event',
			$form_data,
			esc_html__( 'Nome evento DataLayer', 'wpforms-datalayer' ),
			array(
				'default' => WPFDL_Payload::DEFAULT_EVENT,
				'tooltip' => esc_html__( "Nome dell'evento pushato nel dataLayer (solo lettere, numeri, _ . -). In GTM il trigger ascolta questo evento e il tag GA4 invia generate_lead.", 'wpforms-datalayer' ),
			)
		);

		wpforms_panel_field(
			'select',
			'settings',
			'datalayer_pii_mode',
			$form_data,
			esc_html__( 'Dati personali', 'wpforms-datalayer' ),
			array(
				'default' => WPFDL_Payload::PII_HASHED,
				'options' => array(
					WPFDL_Payload::PII_HASHED => esc_html__( 'Solo hash SHA-256 (consigliato)', 'wpforms-datalayer' ),
					WPFDL_Payload::PII_PLAIN  => esc_html__( 'In chiaro + hash (sconsigliato: GA4 vieta i dati personali)', 'wpforms-datalayer' ),
					WPFDL_Payload::PII_NONE   => esc_html__( 'Nessun dato personale, nemmeno hashato', 'wpforms-datalayer' ),
				),
				'tooltip' => esc_html__( 'Con "Solo hash" email, telefono, nome, cognome, via e data di nascita non compaiono mai in chiaro nel dataLayer: sono disponibili solo in user_data (Google) e meta_user_data (Meta) come SHA-256.', 'wpforms-datalayer' ),
			)
		);

		wpforms_panel_field(
			'text',
			'settings',
			'datalayer_exclude_ids',
			$form_data,
			esc_html__( 'ID campi da escludere', 'wpforms-datalayer' ),
			array(
				'tooltip' => esc_html__( 'ID dei campi da NON inviare in nessuna forma (né in chiaro né hashati), separati da virgola (es. 2, 5, 8).', 'wpforms-datalayer' ),
			)
		);

		wpforms_panel_field(
			'checkbox',
			'settings',
			'datalayer_debug',
			$form_data,
			esc_html__( 'Modalità debug (console del browser)', 'wpforms-datalayer' ),
			array(
				'tooltip' => esc_html__( 'Mostra il payload nella console del browser. Da disattivare in produzione.', 'wpforms-datalayer' ),
			)
		);

		wpforms_panel_field(
			'checkbox',
			'settings',
			'datalayer_steps_disable',
			$form_data,
			esc_html__( 'Non inviare gli eventi degli step (moduli a più pagine)', 'wpforms-datalayer' ),
			array(
				'tooltip' => esc_html__( 'Nei moduli con interruzioni di pagina, a ogni step completato viene pushato l\'evento "wpforms_step" con stepNumber, stepName e stepTotal (nessun dato personale). Utile per vedere in quale step gli utenti abbandonano.', 'wpforms-datalayer' ),
			)
		);

		echo '<div class="wpforms-panel-content-section-title" style="margin-top:30px">' . esc_html__( 'Mappatura campi', 'wpforms-datalayer' ) . '</div>';
		echo '<p class="wpforms-alert wpforms-alert-info" style="margin-bottom:20px">' . esc_html__( 'Indica quale campo contiene ciascun dato. I valori finiscono in chiavi fisse (lead.email, lead.first_name, user_data, ...) che non cambiano se rinomini le etichette, così le variabili di GTM continuano a funzionare. I ruoli lasciati su "Rilevamento automatico" vengono dedotti da tipo ed etichetta del campo.', 'wpforms-datalayer' ) . '</p>';

		foreach ( WPFDL_Payload::roles() as $role => $def ) {
			wpforms_panel_field(
				'select',
				'settings',
				'datalayer_map_' . $role,
				$form_data,
				esc_html( $def[0] ),
				array(
					'field_map'   => $def[1],
					'placeholder' => esc_html__( '— Rilevamento automatico —', 'wpforms-datalayer' ),
				)
			);
		}

		$this->render_custom_fields( $form_data );

		wpforms_panel_field(
			'checkbox',
			'settings',
			'datalayer_disable_autodetect',
			$form_data,
			esc_html__( 'Disattiva il rilevamento automatico (usa solo la mappatura manuale)', 'wpforms-datalayer' )
		);

		echo '</div>';
	}

	/**
	 * Righe "Campo del modulo → nome chiave" per i campi personalizzati, con pulsante "Aggiungi".
	 */
	private function render_custom_fields( $form_data ) {
		$types = array( 'text', 'textarea', 'select', 'radio', 'checkbox', 'number', 'number-slider', 'hidden', 'email', 'phone', 'name', 'address', 'date-time', 'url', 'rating', 'net_promoter_score', 'likert_scale', 'gdpr-checkbox', 'payment-single', 'payment-select', 'payment-multiple', 'payment-checkbox', 'payment-total', 'richtext', 'ranking', 'file-upload' );
		// Migrazione della vecchia casella "ID=chiave": le voci diventano righe del nuovo menu
		// (al salvataggio la casella sparisce, quindi vanno riportate qui per non perderle).
		if ( ! empty( $form_data['settings']['datalayer_aliases'] ) ) {
			$aliases = WPFDL_Payload::form_settings( $form_data )['aliases'];
			for ( $i = 1; $i <= WPFDL_Payload::CUSTOM_ROWS; $i++ ) {
				unset( $form_data['settings'][ 'datalayer_custom_field_' . $i ], $form_data['settings'][ 'datalayer_custom_key_' . $i ] );
			}
			$i = 1;
			foreach ( $aliases as $field_id => $key ) {
				if ( $i > WPFDL_Payload::CUSTOM_ROWS ) {
					break;
				}
				$form_data['settings'][ 'datalayer_custom_field_' . $i ] = (string) $field_id;
				$form_data['settings'][ 'datalayer_custom_key_' . $i ]   = $key;
				$i++;
			}
			unset( $form_data['settings']['datalayer_aliases'] );
		}
		$s = isset( $form_data['settings'] ) ? (array) $form_data['settings'] : array();

		// Mostra le righe compilate più una vuota.
		$last = 0;
		for ( $i = 1; $i <= WPFDL_Payload::CUSTOM_ROWS; $i++ ) {
			if ( ! empty( $s[ 'datalayer_custom_field_' . $i ] ) || ( isset( $s[ 'datalayer_custom_field_' . $i ] ) && $s[ 'datalayer_custom_field_' . $i ] === '0' ) ) {
				$last = $i;
			}
		}
		$visible = min( WPFDL_Payload::CUSTOM_ROWS, $last + 1 );

		echo '<div class="wpforms-panel-content-section-title" style="margin-top:30px">' . esc_html__( 'Altri campi', 'wpforms-datalayer' ) . '</div>';
		echo '<p class="wpforms-alert wpforms-alert-info" style="margin-bottom:20px">' . esc_html__( 'Aggiungi qualsiasi altro campo del modulo (servizio richiesto, budget, sede…). Il valore viene pubblicato in lead.<nome chiave> e il JSON per GTM crea la variabile "dl - lead.<nome chiave>". Se lasci vuoto il nome chiave viene ricavato dall\'etichetta del campo.', 'wpforms-datalayer' ) . '</p>';
		echo '<div class="wpfdl-custom-fields">';

		for ( $i = 1; $i <= WPFDL_Payload::CUSTOM_ROWS; $i++ ) {
			$first = $i === 1;
			echo '<div class="wpfdl-custom-row" style="display:' . ( $i <= $visible ? 'flex' : 'none' ) . ';gap:16px;align-items:flex-end">';
			echo '<div style="flex:1">';
			wpforms_panel_field(
				'select',
				'settings',
				'datalayer_custom_field_' . $i,
				$form_data,
				$first ? esc_html__( 'Campo del modulo', 'wpforms-datalayer' ) : '',
				array(
					'field_map'   => $types,
					'placeholder' => esc_html__( '— Seleziona un campo —', 'wpforms-datalayer' ),
				)
			);
			echo '</div><div style="flex:1">';
			wpforms_panel_field(
				'text',
				'settings',
				'datalayer_custom_key_' . $i,
				$form_data,
				$first ? esc_html__( 'Nome chiave (lead.…)', 'wpforms-datalayer' ) : '',
				array(
					'placeholder' => esc_attr__( 'automatico dall\'etichetta', 'wpforms-datalayer' ),
				)
			);
			echo '</div></div>';
		}

		echo '<p style="margin:10px 0 30px"><button type="button" class="wpforms-btn wpforms-btn-sm wpforms-btn-light-grey wpfdl-add-row"' . ( $visible >= WPFDL_Payload::CUSTOM_ROWS ? ' style="display:none"' : '' ) . '>+ ' . esc_html__( 'Aggiungi campo', 'wpforms-datalayer' ) . '</button></p>';
		echo '</div>';
		?>
		<script>
			( function () {
				var wrap = document.querySelector( '.wpfdl-custom-fields' );
				if ( ! wrap ) { return; }
				wrap.querySelector( '.wpfdl-add-row' ).addEventListener( 'click', function () {
					var rows = wrap.querySelectorAll( '.wpfdl-custom-row' );
					for ( var i = 0; i < rows.length; i++ ) {
						if ( rows[ i ].style.display === 'none' ) {
							rows[ i ].style.display = 'flex';
							if ( i === rows.length - 1 ) { this.style.display = 'none'; }
							return;
						}
					}
				} );
			} )();
		</script>
		<?php
	}

	/* ---------------------------------------------------------------------
	 * Invio
	 * ------------------------------------------------------------------- */

	public function handle_form_submit( $fields, $entry, $form_data, $entry_id ) {
		if ( empty( $form_data['id'] ) ) {
			return;
		}

		$settings = WPFDL_Payload::form_settings( $form_data );
		$payload  = WPFDL_Payload::build( $fields, $form_data, $entry_id, self::global_settings() );

		if ( empty( $payload ) || ! is_array( $payload ) ) {
			return;
		}

		$data = array(
			'payload' => $payload,
			'debug'   => (bool) $settings['debug'],
		);

		if ( wp_doing_ajax() ) {
			// Verrà aggiunto alla risposta AJAX (o rinviato se c'è un redirect interno).
			$this->pending[ (int) $form_data['id'] ] = $data;
			return;
		}

		// Invio non-AJAX: la pagina successiva (conferma o redirect) leggerà il token dal cookie.
		$this->defer( $data );
	}

	/**
	 * Risposta AJAX con messaggio di conferma.
	 */
	public function add_to_ajax_response( $response, $form_id ) {
		$form_id = (int) $form_id;
		if ( isset( $this->pending[ $form_id ] ) && is_array( $response ) ) {
			$response['datalayer']       = $this->pending[ $form_id ]['payload'];
			$response['datalayer_debug'] = $this->pending[ $form_id ]['debug'];
			unset( $this->pending[ $form_id ] );
		}
		return $response;
	}

	/**
	 * Risposta AJAX con redirect.
	 */
	public function add_to_ajax_redirect( $response, $form_id, $url ) {
		$form_id = (int) $form_id;
		if ( ! isset( $this->pending[ $form_id ] ) || ! is_array( $response ) ) {
			return $response;
		}

		$data = $this->pending[ $form_id ];
		unset( $this->pending[ $form_id ] );

		if ( $this->is_internal_url( $url ) && $this->defer( $data ) ) {
			// La pagina di destinazione farà il push: i tag hanno tutto il tempo di partire.
			return $response;
		}

		// Redirect esterno: push immediato prima di lasciare la pagina.
		$response['datalayer']       = $data['payload'];
		$response['datalayer_debug'] = $data['debug'];
		return $response;
	}

	/**
	 * Salva il payload in un transient monouso e imposta il cookie con il token.
	 *
	 * @return bool True se il cookie è stato impostato.
	 */
	private function defer( $data ) {
		$token = wp_generate_password( 32, false, false );
		set_transient( self::TRANSIENT_PREFIX . $token, $data, self::TTL );

		if ( headers_sent() ) {
			// Ultima risorsa: push inline nel footer della pagina corrente.
			delete_transient( self::TRANSIENT_PREFIX . $token );
			add_action(
				'wp_footer',
				function () use ( $data ) {
					echo self::inline_push_script( $data );
				},
				99
			);
			return false;
		}

		setcookie(
			self::COOKIE,
			$token,
			array(
				'expires'  => time() + self::TTL,
				'path'     => COOKIEPATH ? COOKIEPATH : '/',
				'domain'   => COOKIE_DOMAIN ? COOKIE_DOMAIN : '',
				'secure'   => is_ssl(),
				'httponly' => false, // Deve essere letto dal JS.
				'samesite' => 'Lax',
			)
		);
		return true;
	}

	/**
	 * Script inline di emergenza (usato solo se gli header sono già stati inviati).
	 */
	private static function inline_push_script( $data ) {
		$json = wp_json_encode( $data['payload'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT );
		$log  = $data['debug'] ? 'console.log("[WPForms DataLayer] push (inline):",p);' : '';
		return '<script>(function(){var p=' . $json . ';window.dataLayer=window.dataLayer||[];window.dataLayer.push(p);' . $log . '})();</script>';
	}

	private function is_internal_url( $url ) {
		$host = wp_parse_url( (string) $url, PHP_URL_HOST );
		if ( empty( $host ) ) {
			return true; // URL relativo.
		}
		$home = wp_parse_url( home_url(), PHP_URL_HOST );
		return strtolower( $host ) === strtolower( (string) $home );
	}

	/**
	 * Endpoint admin-ajax: restituisce (una sola volta) il payload associato al token.
	 */
	public function ajax_get_pending() {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Token monouso casuale a 32 caratteri, nessuna azione privilegiata.
		$token = isset( $_POST['token'] ) ? (string) wp_unslash( $_POST['token'] ) : '';
		if ( ! preg_match( '/^[A-Za-z0-9]{32}$/', $token ) ) {
			wp_send_json_error( null, 400 );
		}

		$key  = self::TRANSIENT_PREFIX . $token;
		$data = get_transient( $key );
		delete_transient( $key );

		if ( ! is_array( $data ) || empty( $data['payload'] ) ) {
			wp_send_json_error( null, 404 );
		}

		wp_send_json_success( $data );
	}

	/* ---------------------------------------------------------------------
	 * Frontend
	 * ------------------------------------------------------------------- */

	/**
	 * Configurazione degli step per i moduli a più pagine (titoli e totale), letta dal JS
	 * all'evento wpformsPageChange. Stampata accanto al modulo, quindi funziona anche in cache.
	 */
	public function output_steps_config( $form_data ) {
		if ( empty( $form_data['id'] ) ) {
			return;
		}
		$settings = WPFDL_Payload::form_settings( $form_data );
		$titles   = WPFDL_Payload::step_titles( $form_data );
		if ( ! $settings['steps'] || empty( $titles ) ) {
			return;
		}
		$config = array(
			'event'     => WPFDL_Payload::STEP_EVENT,
			'formTitle' => isset( $form_data['settings']['form_title'] ) ? sanitize_text_field( WPFDL_Payload::decode_entities( $form_data['settings']['form_title'] ) ) : '',
			'titles'    => $titles,
			'debug'     => (bool) $settings['debug'],
		);
		printf(
			'<script>window.wpformsDataLayerSteps=window.wpformsDataLayerSteps||{};window.wpformsDataLayerSteps[%d]=%s;</script>',
			absint( $form_data['id'] ),
			wp_json_encode( $config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		);
	}

	/**
	 * Lo script (vanilla JS, ~2 KB, defer) è caricato su tutte le pagine perché deve funzionare
	 * anche sulle pagine di ringraziamento, che di solito non contengono un modulo.
	 */
	public function enqueue_scripts() {
		wp_register_script(
			'wpforms-datalayer',
			WPFDL_URL . 'js/wpforms-datalayer.js',
			array(),
			WPFDL_VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);

		$config = array(
			'ajaxUrl'      => admin_url( 'admin-ajax.php' ),
			'cookie'       => self::COOKIE,
			'cookiePath'   => COOKIEPATH ? COOKIEPATH : '/',
			'cookieDomain' => COOKIE_DOMAIN ? COOKIE_DOMAIN : '',
		);
		wp_add_inline_script( 'wpforms-datalayer', 'window.wpformsDataLayerConfig=' . wp_json_encode( $config ) . ';', 'before' );
		wp_enqueue_script( 'wpforms-datalayer' );
	}
}
