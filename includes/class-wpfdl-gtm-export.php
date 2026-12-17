<?php
/**
 * Generatore di un container GTM (formato di esportazione v2) da importare in Google Tag Manager
 * (Amministrazione > Importa container > Unisci).
 *
 * Contenuto:
 *  - Cartella "WPForms DataLayer"
 *  - Variabili Livello dati per tutte le chiavi del payload (lead.*, user_data, meta_user_data, value, ...)
 *  - Trigger "Evento personalizzato" sugli eventi configurati nei moduli
 *  - Tag GA4 "generate_lead"
 *  - (opzionale) Tag Conversione Google Ads con orderId = submissionId
 *  - (opzionale) Tag Meta Pixel "Lead" con eventID = submissionId (deduplica con CAPI)
 *
 * @package WPForms_DataLayer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPFDL_GTM_Export {

	const FOLDER_NAME = 'WPForms DataLayer';
	const PREFIX      = 'WPForms DL - ';

	private $next_id = 1;
	private $fingerprint;
	private $variables = array();

	/**
	 * Eventi e alias configurati in tutti i moduli WPForms del sito.
	 *
	 * @return array{events: string[], aliases: string[], forms: array}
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

		$events  = array();
		$aliases = array();
		$forms   = array();
		foreach ( $posts as $post ) {
			$form_data = function_exists( 'wpforms_decode' ) ? wpforms_decode( $post->post_content ) : json_decode( $post->post_content, true );
			if ( ! is_array( $form_data ) ) {
				continue;
			}
			$form_data['id'] = $post->ID;
			$settings        = WPFDL_Payload::form_settings( $form_data );

			$events[] = $settings['event'];
			$aliases  = array_merge( $aliases, array_values( $settings['aliases'] ) );
			$forms[]  = array(
				'id'       => $post->ID,
				'title'    => $post->post_title,
				'settings' => $settings,
			);
		}

		if ( empty( $events ) ) {
			$events[] = WPFDL_Payload::DEFAULT_EVENT;
		}

		return array(
			'events'  => array_values( array_unique( $events ) ),
			'aliases' => array_values( array_unique( $aliases ) ),
			'forms'   => $forms,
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
		$ga4_id = preg_match( '/^G-[A-Z0-9]+$/i', $opts['ga4_id'] ) ? strtoupper( $opts['ga4_id'] ) : 'G-XXXXXXXXXX';
		$this->add_constant( 'GA4 Measurement ID', $ga4_id );

		$dlv = array(
			'formId',
			'formTitle',
			'submissionId',
			'entryId',
			'value',
			'currency',
			'lead.email',
			'lead.phone',
			'lead.full_name',
			'lead.first_name',
			'lead.last_name',
			'lead.company',
			'lead.street',
			'lead.city',
			'lead.region',
			'lead.postal_code',
			'lead.country',
			'lead.date_of_birth',
			'lead.gender',
			'user_data',
			'user_data.sha256_email_address',
			'user_data.sha256_phone_number',
			'user_data.email',
			'user_data.phone_number',
			'meta_user_data',
			'meta_user_data.em',
			'meta_user_data.ph',
			'formFields',
			'formFieldsById',
		);
		foreach ( $scan['aliases'] as $alias ) {
			$dlv[] = 'lead.' . $alias;
		}
		foreach ( array_unique( $dlv ) as $path ) {
			$this->add_dlv( $path );
		}

		// --- Trigger ---
		$quoted  = array_map(
			function ( $e ) {
				return preg_quote( $e, '/' );
			},
			$scan['events']
		);
		$trigger = array(
			'accountId'         => '0',
			'containerId'       => '0',
			'triggerId'         => (string) $this->next_id++,
			'name'              => self::PREFIX . 'Invio modulo',
			'type'              => 'CUSTOM_EVENT',
			'customEventFilter' => array(
				array(
					'type'      => 'MATCH_REGEX',
					'parameter' => array(
						$this->p( 'TEMPLATE', 'arg0', '{{_event}}' ),
						$this->p( 'TEMPLATE', 'arg1', '^(' . implode( '|', $quoted ) . ')$' ),
					),
				),
			),
			'fingerprint'       => $this->fingerprint,
			'parentFolderId'    => '1',
		);

		// --- Tag ---
		$tags   = array();
		$tags[] = $this->tag(
			'GA4 - generate_lead',
			'gaawe',
			array(
				$this->p( 'BOOLEAN', 'sendEcommerceData', 'false' ),
				$this->p( 'TEMPLATE', 'eventName', 'generate_lead' ),
				$this->p( 'TEMPLATE', 'measurementIdOverride', '{{' . self::PREFIX . 'GA4 Measurement ID}}' ),
				array(
					'type' => 'LIST',
					'key'  => 'eventSettingsTable',
					'list' => array(
						$this->param_row( 'form_id', $this->ref( 'formId' ) ),
						$this->param_row( 'form_name', $this->ref( 'formTitle' ) ),
						$this->param_row( 'lead_source', $this->ref( 'formTitle' ) ),
						$this->param_row( 'value', $this->ref( 'value' ) ),
						$this->param_row( 'currency', $this->ref( 'currency' ) ),
					),
				),
			),
			$trigger['triggerId']
		);

		$ads_id = preg_replace( '/\D+/', '', (string) $opts['ads_id'] );
		$label  = preg_replace( '/[^A-Za-z0-9_\-]/', '', (string) $opts['ads_label'] );
		if ( $ads_id !== '' && $label !== '' ) {
			$tags[] = $this->tag(
				'Google Ads - Conversione lead',
				'awct',
				array(
					$this->p( 'TEMPLATE', 'conversionId', $ads_id ),
					$this->p( 'TEMPLATE', 'conversionLabel', $label ),
					$this->p( 'TEMPLATE', 'conversionValue', $this->ref( 'value' ) ),
					$this->p( 'TEMPLATE', 'currencyCode', $this->ref( 'currency' ) ),
					$this->p( 'TEMPLATE', 'orderId', $this->ref( 'submissionId' ) ),
					$this->p( 'BOOLEAN', 'enableConversionLinker', 'true' ),
				),
				$trigger['triggerId']
			);
		}

		if ( ! empty( $opts['meta_lead'] ) ) {
			$html   = "<script>\n"
				. "  (function () {\n"
				. "    if (typeof fbq !== 'function') { return; }\n"
				. "    var params = { content_name: " . $this->ref( 'formTitle' ) . " };\n"
				. "    var value = " . $this->ref( 'value' ) . ";\n"
				. "    if (value) { params.value = value; params.currency = " . $this->ref( 'currency' ) . "; }\n"
				. "    fbq('track', 'Lead', params, { eventID: " . $this->ref( 'submissionId' ) . " });\n"
				. "  })();\n"
				. '</script>';
			$tags[] = $this->tag(
				'Meta Pixel - Lead',
				'html',
				array(
					$this->p( 'TEMPLATE', 'html', $html ),
					$this->p( 'BOOLEAN', 'supportDocumentWrite', 'false' ),
				),
				$trigger['triggerId']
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
				'trigger'            => array( $trigger ),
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
		return self::PREFIX . $path;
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

	private function add_constant( $label, $value ) {
		$name                     = self::PREFIX . $label;
		$this->variables[ $name ] = array(
			'accountId'      => '0',
			'containerId'    => '0',
			'variableId'     => (string) $this->next_id++,
			'name'           => $name,
			'type'           => 'c',
			'parameter'      => array(
				$this->p( 'TEMPLATE', 'value', $value ),
			),
			'fingerprint'    => $this->fingerprint,
			'parentFolderId' => '1',
			'formatValue'    => new stdClass(),
		);
	}

	private function tag( $label, $type, $parameters, $trigger_id ) {
		return array(
			'accountId'         => '0',
			'containerId'       => '0',
			'tagId'             => (string) $this->next_id++,
			'name'              => self::PREFIX . $label,
			'type'              => $type,
			'parameter'         => $parameters,
			'fingerprint'       => $this->fingerprint,
			'firingTriggerId'   => array( $trigger_id ),
			'parentFolderId'    => '1',
			'tagFiringOption'   => 'ONCE_PER_EVENT',
			'monitoringMetadata' => array( 'type' => 'MAP' ),
			'consentSettings'   => array( 'consentStatus' => 'NOT_SET' ),
		);
	}
}
