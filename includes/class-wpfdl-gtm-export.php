<?php
/**
 * Generatore di un container GTM (formato di esportazione v2) da importare in Google Tag Manager
 * (Amministrazione > Importa container > Unisci).
 *
 * Contenuto:
 *  - Cartella "WPForms DataLayer"
 *  - Variabili Livello dati "dl - <chiave>" per tutte le chiavi del payload (lead.*, user_data, value, ...)
 *  - Un trigger "Evento personalizzato" per ogni evento configurato nei moduli, chiamato come l'evento
 *  - Tag "GA4 - Event - generate_lead" con l'ID di misurazione scritto nel tag (segnaposto se non indicato)
 *  - (opzionale) Tag Conversione Google Ads con orderId = submissionId
 *  - (opzionale) Tag Meta Pixel "Lead" con eventID = submissionId (deduplica con CAPI)
 *
 * @package WPForms_DataLayer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPFDL_GTM_Export {

	const FOLDER_NAME  = 'WPForms DataLayer';
	const VAR_PREFIX   = 'dl - ';
	const GA4_FAKE_ID  = 'G-XXXXXXXXXX';

	private $next_id = 1;
	private $fingerprint;
	private $variables = array();

	/**
	 * Eventi e chiavi del dataLayer effettivamente inviate dai moduli WPForms del sito.
	 *
	 * @return array{events: string[], keys: string[], forms: array, steps: bool}
	 */
	public static function scan_forms() {
		$posts = get_posts(
			array(
				'post_type'      => 'wpforms',
				'post_status'    => array( 'publish', 'draft', 'private' ),
				'posts_per_page' => -1,
				'orderby'        => 'ID',
				'order'          => 'ASC',
			)
		);

		$events   = array();
		$keys     = array();
		$forms    = array();
		$any_step = false;
		foreach ( $posts as $post ) {
			$form_data = function_exists( 'wpforms_decode' ) ? wpforms_decode( $post->post_content ) : json_decode( $post->post_content, true );
			if ( ! is_array( $form_data ) ) {
				continue;
			}
			$form_data['id'] = $post->ID;
			$expected        = WPFDL_Payload::expected_keys( $form_data );

			$steps    = $expected['settings']['steps'] ? count( WPFDL_Payload::step_titles( $form_data ) ) : 0;
			$any_step = $any_step || $steps > 0;
			$events[] = $expected['settings']['event'];
			$keys     = array_merge( $keys, $expected['keys'] );
			$forms[]  = array(
				'id'        => $post->ID,
				'title'     => $post->post_title,
				'form_data' => $form_data,
				'settings'  => $expected['settings'],
				'sources'   => $expected['sources'],
				'keys'      => $expected['keys'],
				'steps'     => $steps,
			);
		}

		if ( empty( $events ) ) {
			$events[] = WPFDL_Payload::DEFAULT_EVENT;
		}

		return array(
			'events' => array_values( array_unique( $events ) ),
			'keys'   => array_values( array_unique( $keys ) ),
			'forms'  => $forms,
			'steps'  => $any_step,
		);
	}

	/**
	 * Costruisce il container.
	 *
	 * @param array $opts ga4_id, ads_id, ads_label, meta_lead (bool).
	 */
	public function build( $opts ) {
		$opts = wp_parse_args(
			$opts,
			array(
				'ga4_id'    => '',
				'ads_id'    => '',
				'ads_label' => '',
				'meta_lead' => false,
			)
		);

		$this->fingerprint = (string) round( microtime( true ) * 1000 );
		$scan              = self::scan_forms();

		$folder = array(
			'accountId'   => '0',
			'containerId' => '0',
			'folderId'    => '1',
			'name'        => self::FOLDER_NAME,
			'fingerprint' => $this->fingerprint,
		);
		$this->next_id = 2;

		// --- Variabili ---
		$ga4_id = preg_match( '/^G-[A-Z0-9]+$/i', $opts['ga4_id'] ) ? strtoupper( $opts['ga4_id'] ) : self::GA4_FAKE_ID;

		// Solo le chiavi che almeno un modulo invia davvero (campi presenti, mappatura, modalità dati personali).
		foreach ( $scan['keys'] as $path ) {
			$this->add_dlv( $path );
		}

		// --- Trigger: uno per evento, con il nome dell'evento ---
		$triggers = array();
		foreach ( $scan['events'] as $event ) {
			$triggers[] = array(
				'accountId'         => '0',
				'containerId'       => '0',
				'triggerId'         => (string) $this->next_id++,
				'name'              => $event,
				'type'              => 'CUSTOM_EVENT',
				'customEventFilter' => array(
					array(
						'type'      => 'EQUALS',
						'parameter' => array(
							$this->p( 'TEMPLATE', 'arg0', '{{_event}}' ),
							$this->p( 'TEMPLATE', 'arg1', $event ),
						),
					),
				),
				'fingerprint'       => $this->fingerprint,
				'parentFolderId'    => '1',
			);
		}
		$trigger_ids = wp_list_pluck( $triggers, 'triggerId' );

		// --- Tag ---
		$has_value = in_array( 'value', $scan['keys'], true );
		$ga4_rows  = array(
			$this->param_row( 'form_id', $this->ref( 'formId' ) ),
			$this->param_row( 'form_name', $this->ref( 'formTitle' ) ),
			$this->param_row( 'lead_source', $this->ref( 'formTitle' ) ),
		);
		if ( $has_value ) {
			$ga4_rows[] = $this->param_row( 'value', $this->ref( 'value' ) );
			$ga4_rows[] = $this->param_row( 'currency', $this->ref( 'currency' ) );
		}

		$tags   = array();
		$tags[] = $this->tag(
			'GA4 - Event - generate_lead',
			'gaawe',
			array(
				$this->p( 'BOOLEAN', 'sendEcommerceData', 'false' ),
				$this->p( 'TEMPLATE', 'eventName', 'generate_lead' ),
				$this->p( 'TEMPLATE', 'measurementIdOverride', $ga4_id ),
				array(
					'type' => 'LIST',
					'key'  => 'eventSettingsTable',
					'list' => $ga4_rows,
				),
			),
			$trigger_ids
		);

		$ads_id = preg_replace( '/\D+/', '', (string) $opts['ads_id'] );
		$label  = preg_replace( '/[^A-Za-z0-9_\-]/', '', (string) $opts['ads_label'] );
		if ( $ads_id !== '' && $label !== '' ) {
			$ads_params = array(
				$this->p( 'TEMPLATE', 'conversionId', $ads_id ),
				$this->p( 'TEMPLATE', 'conversionLabel', $label ),
				$this->p( 'TEMPLATE', 'orderId', $this->ref( 'submissionId' ) ),
				$this->p( 'BOOLEAN', 'enableConversionLinker', 'true' ),
			);
			if ( $has_value ) {
				$ads_params[] = $this->p( 'TEMPLATE', 'conversionValue', $this->ref( 'value' ) );
				$ads_params[] = $this->p( 'TEMPLATE', 'currencyCode', $this->ref( 'currency' ) );
			}
			$tags[] = $this->tag(
				'Google Ads - Conversion - generate_lead',
				'awct',
				$ads_params,
				$trigger_ids
			);
		}

		if ( ! empty( $opts['meta_lead'] ) ) {
			$html   = "<script>\n"
				. "  (function () {\n"
				. "    if (typeof fbq !== 'function') { return; }\n"
				. "    var params = { content_name: " . $this->ref( 'formTitle' ) . " };\n"
				. ( $has_value
					? "    var value = " . $this->ref( 'value' ) . ";\n"
						. "    if (value) { params.value = value; params.currency = " . $this->ref( 'currency' ) . "; }\n"
					: '' )
				. "    fbq('track', 'Lead', params, { eventID: " . $this->ref( 'submissionId' ) . " });\n"
				. "  })();\n"
				. '</script>';
			$tags[] = $this->tag(
				'Meta Pixel - Event - Lead',
				'html',
				array(
					$this->p( 'TEMPLATE', 'html', $html ),
					$this->p( 'BOOLEAN', 'supportDocumentWrite', 'false' ),
				),
				$trigger_ids
			);
		}

		// --- Step dei moduli a più pagine ---
		if ( $scan['steps'] ) {
			foreach ( array( 'stepNumber', 'stepName', 'stepTotal' ) as $path ) {
				$this->add_dlv( $path );
			}
			$step_trigger = array(
				'accountId'         => '0',
				'containerId'       => '0',
				'triggerId'         => (string) $this->next_id++,
				'name'              => WPFDL_Payload::STEP_EVENT,
				'type'              => 'CUSTOM_EVENT',
				'customEventFilter' => array(
					array(
						'type'      => 'EQUALS',
						'parameter' => array(
							$this->p( 'TEMPLATE', 'arg0', '{{_event}}' ),
							$this->p( 'TEMPLATE', 'arg1', WPFDL_Payload::STEP_EVENT ),
						),
					),
				),
				'fingerprint'       => $this->fingerprint,
				'parentFolderId'    => '1',
			);
			$triggers[] = $step_trigger;
			$tags[]     = $this->tag(
				'GA4 - Event - form_step',
				'gaawe',
				array(
					$this->p( 'BOOLEAN', 'sendEcommerceData', 'false' ),
					$this->p( 'TEMPLATE', 'eventName', 'form_step' ),
					$this->p( 'TEMPLATE', 'measurementIdOverride', $ga4_id ),
					array(
						'type' => 'LIST',
						'key'  => 'eventSettingsTable',
						'list' => array(
							$this->param_row( 'form_id', $this->ref( 'formId' ) ),
							$this->param_row( 'form_name', $this->ref( 'formTitle' ) ),
							$this->param_row( 'step_number', $this->ref( 'stepNumber' ) ),
							$this->param_row( 'step_name', $this->ref( 'stepName' ) ),
							$this->param_row( 'step_total', $this->ref( 'stepTotal' ) ),
						),
					),
				),
				array( $step_trigger['triggerId'] )
			);
		}

		return array(
			'exportFormatVersion' => 2,
			'exportTime'          => gmdate( 'Y-m-d H:i:s' ),
			'containerVersion'    => array(
				'path'               => 'accounts/0/containers/0/versions/0',
				'accountId'          => '0',
				'containerId'        => '0',
				'containerVersionId' => '0',
				'container'          => array(
					'path'          => 'accounts/0/containers/0',
					'accountId'     => '0',
					'containerId'   => '0',
					'name'          => 'WPForms DataLayer',
					'publicId'      => 'GTM-XXXXXXX',
					'usageContext'  => array( 'WEB' ),
					'fingerprint'   => $this->fingerprint,
				),
				'tag'                => $tags,
				'trigger'            => $triggers,
				'variable'           => array_values( $this->variables ),
				'folder'             => array( $folder ),
				'builtInVariable'    => array(
					array(
						'accountId'   => '0',
						'containerId' => '0',
						'type'        => 'EVENT',
						'name'        => 'Event',
					),
				),
				'fingerprint'        => $this->fingerprint,
			),
		);
	}

	/* ------------------------------------------------------------------ */

	private function p( $type, $key, $value ) {
		return array(
			'type'  => $type,
			'key'   => $key,
			'value' => (string) $value,
		);
	}

	private function param_row( $name, $value ) {
		return array(
			'type' => 'MAP',
			'map'  => array(
				$this->p( 'TEMPLATE', 'parameter', $name ),
				$this->p( 'TEMPLATE', 'parameterValue', $value ),
			),
		);
	}

	private function var_name( $path ) {
		return self::VAR_PREFIX . $path;
	}

	private function ref( $path ) {
		return '{{' . $this->var_name( $path ) . '}}';
	}

	private function add_dlv( $path ) {
		$name                     = $this->var_name( $path );
		$this->variables[ $name ] = array(
			'accountId'      => '0',
			'containerId'    => '0',
			'variableId'     => (string) $this->next_id++,
			'name'           => $name,
			'type'           => 'v',
			'parameter'      => array(
				$this->p( 'INTEGER', 'dataLayerVersion', '2' ),
				$this->p( 'BOOLEAN', 'setDefaultValue', 'false' ),
				$this->p( 'TEMPLATE', 'name', $path ),
			),
			'fingerprint'    => $this->fingerprint,
			'parentFolderId' => '1',
			'formatValue'    => new stdClass(),
		);
	}

	private function tag( $name, $type, $parameters, $trigger_ids ) {
		return array(
			'accountId'         => '0',
			'containerId'       => '0',
			'tagId'             => (string) $this->next_id++,
			'name'              => $name,
			'type'              => $type,
			'parameter'         => $parameters,
			'fingerprint'       => $this->fingerprint,
			'firingTriggerId'   => array_values( (array) $trigger_ids ),
			'parentFolderId'    => '1',
			'tagFiringOption'   => 'ONCE_PER_EVENT',
			'monitoringMetadata' => array( 'type' => 'MAP' ),
			'consentSettings'   => array( 'consentStatus' => 'NOT_SET' ),
		);
	}
}
