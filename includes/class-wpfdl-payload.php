<?php
/**
 * Costruzione del payload dataLayer a partire dai campi elaborati da WPForms.
 *
 * Struttura del payload:
 *  - event, formId, formTitle, submissionId, entryId, timestamp
 *  - value, currency                 (se è presente un campo "valore")
 *  - lead {email, phone, first_name, ...}   chiavi "umane" stabili + alias personalizzati
 *  - user_data {...}                 formato Google (Enhanced Conversions / GA4 user_data)
 *  - meta_user_data {em, ph, ...}    formato Meta (Advanced Matching / CAPI), sempre SHA-256
 *  - formFields {Etichetta: valore}  retrocompatibilità con la v2
 *  - formFieldsById {field_3: valore}
 *
 * @package WPForms_DataLayer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPFDL_Payload {

	const DEFAULT_EVENT = 'wpforms_submission';

	/** Evento pushato a ogni step completato nei moduli a più pagine. */
	const STEP_EVENT = 'wpforms_step';

	/** Numero massimo di campi personalizzati mappabili nel builder. */
	const CUSTOM_ROWS = 20;

	/** Modalità dati personali. */
	const PII_HASHED = 'hashed';
	const PII_PLAIN  = 'plain';
	const PII_NONE   = 'none';

	/** Ruoli che contengono dati personali (mai in chiaro salvo modalità "plain"). */
	const PII_ROLES = array( 'email', 'phone', 'full_name', 'first_name', 'last_name', 'street', 'date_of_birth', 'gender' );

	/** Tipi di campo che contengono dati personali per natura. */
	const PII_TYPES = array( 'email', 'phone', 'name', 'signature', 'file-upload' );

	/** Tipi di campo mai inviati al dataLayer. */
	const BLOCKED_TYPES = array(
		'credit-card',
		'stripe-credit-card',
		'square',
		'authorize_net',
		'paypal-commerce',
		'password',
		'captcha',
		'turnstile',
		'html',
		'content',
		'divider',
		'pagebreak',
		'entry-preview',
		'layout',
		'repeater',
		'internal-information',
	);

	/** Tipi con più valori separati da "a capo" nel valore elaborato. */
	const MULTI_TYPES = array( 'checkbox', 'payment-checkbox', 'select', 'ranking' );

	/**
	 * Ruoli mappabili. key => [etichetta, tipi di campo selezionabili nel builder, regex etichetta per auto-rilevamento].
	 */
	public static function roles() {
		$text = array( 'text', 'hidden' );
		return array(
			'email'         => array( __( 'Email', 'wpforms-datalayer' ), array_merge( array( 'email' ), $text ), '/e-?mail|posta elettronica/iu' ),
			'phone'         => array( __( 'Telefono', 'wpforms-datalayer' ), array_merge( array( 'phone', 'number' ), $text ), '/telefono|cellulare|phone|mobile|\btel\b/iu' ),
			'full_name'     => array( __( 'Nome completo', 'wpforms-datalayer' ), array_merge( array( 'name' ), $text ), '/nome\s*(e|\+|&|\/)\s*cognome|nome completo|full\s*name|nominativo/iu' ),
			'first_name'    => array( __( 'Nome', 'wpforms-datalayer' ), array_merge( array( 'name' ), $text ), '/^\s*(il tuo\s+)?nome\s*\*?\s*$|first\s*name|given\s*name/iu' ),
			'last_name'     => array( __( 'Cognome', 'wpforms-datalayer' ), array_merge( array( 'name' ), $text ), '/^\s*(il tuo\s+)?cognome\s*\*?\s*$|last\s*name|surname|family\s*name/iu' ),
			'company'       => array( __( 'Azienda', 'wpforms-datalayer' ), array_merge( array( 'select', 'radio' ), $text ), '/azienda|societ[aà]|ragione sociale|company|organi[sz]{1,2}a[tz]i/iu' ),
			'street'        => array( __( 'Indirizzo (via)', 'wpforms-datalayer' ), array_merge( array( 'address', 'textarea' ), $text ), '/^\s*(indirizzo|via|street|address)\s*\*?\s*$/iu' ),
			'city'          => array( __( 'Città', 'wpforms-datalayer' ), array_merge( array( 'address', 'select' ), $text ), '/citt[aà]|\bcity\b|comune|localit[aà]/iu' ),
			'region'        => array( __( 'Provincia / Regione', 'wpforms-datalayer' ), array_merge( array( 'address', 'select' ), $text ), '/provincia|regione|region|\bstate\b/iu' ),
			'postal_code'   => array( __( 'CAP', 'wpforms-datalayer' ), array_merge( array( 'address', 'number' ), $text ), '/\bcap\b|\bzip\b|postal|codice postale/iu' ),
			'country'       => array( __( 'Paese', 'wpforms-datalayer' ), array_merge( array( 'address', 'select' ), $text ), '/\bpaese\b|nazione|country/iu' ),
			'date_of_birth' => array( __( 'Data di nascita', 'wpforms-datalayer' ), array_merge( array( 'date-time' ), $text ), '/nascita|birth|\bdob\b|compleanno/iu' ),
			'gender'        => array( __( 'Genere', 'wpforms-datalayer' ), array_merge( array( 'select', 'radio' ), $text ), '/\bsesso\b|genere|gender/iu' ),
			'value'         => array( __( 'Valore del lead', 'wpforms-datalayer' ), array( 'payment-total', 'payment-single', 'payment-select', 'payment-multiple', 'number', 'hidden' ), '/^\s*(valore|budget|importo|value)\s*\*?\s*$/iu' ),
		);
	}

	/**
	 * WPForms salva alcuni valori con entità HTML (es. "&#36;20.00" per gli importi, "&amp;" nelle scelte):
	 * nel dataLayer servono i caratteri veri. Ricorsivo sugli array.
	 */
	public static function decode_entities( $value ) {
		if ( is_array( $value ) ) {
			return array_map( array( __CLASS__, 'decode_entities' ), $value );
		}
		if ( ! is_string( $value ) || strpos( $value, '&' ) === false ) {
			return $value;
		}
		return html_entity_decode( $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}

	/**
	 * Step di un modulo a più pagine: titoli delle pagine nell'ordine.
	 * In WPForms il separatore "top" contiene il titolo della prima pagina e ogni separatore
	 * "normale" quello della pagina che segue; il separatore "bottom" chiude il modulo.
	 *
	 * @return string[] Titoli (stringa vuota se non impostato); array vuoto se il modulo ha una sola pagina.
	 */
	public static function step_titles( $form_data ) {
		$titles = array( '' );
		$breaks = 0;
		foreach ( isset( $form_data['fields'] ) ? (array) $form_data['fields'] : array() as $field ) {
			if ( ! isset( $field['type'] ) || $field['type'] !== 'pagebreak' ) {
				continue;
			}
			$position = isset( $field['position'] ) ? (string) $field['position'] : '';
			$title    = isset( $field['title'] ) ? sanitize_text_field( self::decode_entities( $field['title'] ) ) : '';
			if ( $position === 'top' ) {
				$titles[0] = $title;
			} elseif ( $position !== 'bottom' ) {
				$titles[] = $title;
				$breaks++;
			}
		}
		return $breaks > 0 ? $titles : array();
	}

	/**
	 * Nome chiave sicuro per GTM: minuscolo, senza accenti, solo lettere, numeri e _.
	 */
	public static function alias_key( $text ) {
		// Prima i simboli (€, %, ...) diventano separatori, poi si tolgono gli accenti dalle lettere.
		$text = preg_replace( '/[^\p{L}\p{N}]+/u', ' ', self::decode_entities( (string) $text ) );
		$text = strtolower( remove_accents( $text ) );
		return substr( trim( preg_replace( '/[^a-z0-9]+/', '_', $text ), '_' ), 0, 40 );
	}

	/**
	 * Legge e normalizza le impostazioni del modulo.
	 */
	public static function form_settings( $form_data ) {
		$s = isset( $form_data['settings'] ) && is_array( $form_data['settings'] ) ? $form_data['settings'] : array();

		$event = isset( $s['datalayer_event'] ) ? preg_replace( '/[^A-Za-z0-9_.\-]/', '', (string) $s['datalayer_event'] ) : '';

		$mode = isset( $s['datalayer_pii_mode'] ) ? (string) $s['datalayer_pii_mode'] : self::PII_HASHED;
		if ( ! in_array( $mode, array( self::PII_HASHED, self::PII_PLAIN, self::PII_NONE ), true ) ) {
			$mode = self::PII_HASHED;
		}

		$exclude = array();
		if ( isset( $s['datalayer_exclude_ids'] ) && trim( (string) $s['datalayer_exclude_ids'] ) !== '' ) {
			foreach ( explode( ',', (string) $s['datalayer_exclude_ids'] ) as $id ) {
				$id = trim( $id );
				if ( $id !== '' && ctype_digit( $id ) ) {
					$exclude[] = $id;
				}
			}
		}

		$map = array();
		foreach ( array_keys( self::roles() ) as $role ) {
			$key          = 'datalayer_map_' . $role;
			$map[ $role ] = isset( $s[ $key ] ) && ctype_digit( (string) $s[ $key ] ) ? (string) $s[ $key ] : '';
		}

		// Campi personalizzati: righe "campo -> nome chiave" del builder.
		// Se il nome è vuoto si usa l'etichetta del campo (es. "Servizio richiesto" -> servizio_richiesto).
		$aliases = array();
		for ( $i = 1; $i <= self::CUSTOM_ROWS; $i++ ) {
			$field_id = isset( $s[ 'datalayer_custom_field_' . $i ] ) ? (string) $s[ 'datalayer_custom_field_' . $i ] : '';
			if ( $field_id === '' || ! ctype_digit( $field_id ) || isset( $aliases[ $field_id ] ) ) {
				continue;
			}
			$key = isset( $s[ 'datalayer_custom_key_' . $i ] ) ? self::alias_key( $s[ 'datalayer_custom_key_' . $i ] ) : '';
			if ( $key === '' ) {
				$label = isset( $form_data['fields'][ $field_id ]['label'] ) ? $form_data['fields'][ $field_id ]['label'] : '';
				$key   = self::alias_key( $label );
			}
			$aliases[ $field_id ] = $key !== '' ? $key : 'field_' . $field_id;
		}

		// Compatibilità: vecchia casella di testo "ID=chiave" (versioni 3.0.0 di sviluppo).
		if ( ! empty( $s['datalayer_aliases'] ) ) {
			foreach ( preg_split( '/[\r\n,;]+/', (string) $s['datalayer_aliases'] ) as $line ) {
				if ( preg_match( '/^\s*(\d+)\s*[=:]\s*(.+?)\s*$/u', $line, $m ) && ! isset( $aliases[ $m[1] ] ) ) {
					$alias = self::alias_key( $m[2] );
					if ( $alias !== '' ) {
						$aliases[ $m[1] ] = $alias;
					}
				}
			}
		}

		return array(
			'event'      => $event !== '' ? $event : self::DEFAULT_EVENT,
			'pii_mode'   => $mode,
			'exclude'    => $exclude,
			'debug'      => ! empty( $s['datalayer_debug'] ),
			'autodetect' => empty( $s['datalayer_disable_autodetect'] ),
			'steps'      => empty( $s['datalayer_steps_disable'] ),
			'map'        => $map,
			'aliases'    => $aliases,
		);
	}

	/**
	 * Costruisce il payload.
	 *
	 * @param array $fields    Campi elaborati ($fields di wpforms_process_complete).
	 * @param array $form_data Dati del modulo.
	 * @param int   $entry_id  ID voce (0 in WPForms Lite).
	 * @param array $global    Impostazioni globali del plugin.
	 */
	public static function build( $fields, $form_data, $entry_id = 0, $global = array() ) {
		$settings = self::form_settings( $form_data );
		$global   = wp_parse_args(
			$global,
			array(
				'country_code' => '39',
				'country'      => 'it',
				'currency'     => '',
			)
		);
		$mode     = $settings['pii_mode'];

		// Campi utilizzabili (escluse le esclusioni GDPR e i tipi bloccati), indicizzati per ID stringa.
		$usable = array();
		foreach ( (array) $fields as $key => $field ) {
			if ( ! is_array( $field ) ) {
				continue;
			}
			$id   = isset( $field['id'] ) ? (string) $field['id'] : (string) $key;
			$type = isset( $field['type'] ) ? (string) $field['type'] : ( isset( $form_data['fields'][ $id ]['type'] ) ? (string) $form_data['fields'][ $id ]['type'] : '' );
			if ( in_array( $id, $settings['exclude'], true ) || in_array( $type, self::BLOCKED_TYPES, true ) ) {
				continue;
			}
			$field['type'] = $type;
			$field['id']   = $id;
			$usable[ $id ] = self::decode_entities( $field );
		}

		$resolved = self::resolve_roles( $usable, $form_data, $settings );
		$roles    = $resolved['values'];

		$payload = array(
			'event'        => $settings['event'],
			'formId'       => absint( $form_data['id'] ),
			'formTitle'    => isset( $form_data['settings']['form_title'] ) ? sanitize_text_field( $form_data['settings']['form_title'] ) : '',
			'submissionId' => wp_generate_uuid4(),
			'timestamp'    => time(),
		);
		if ( $entry_id ) {
			$payload['entryId'] = absint( $entry_id );
		}

		if ( isset( $roles['value'] ) && $roles['value'] !== '' ) {
			$payload['value']    = round( (float) $roles['value'], 2 );
			$payload['currency'] = $global['currency'] !== '' ? strtoupper( $global['currency'] ) : ( function_exists( 'wpforms_get_currency' ) ? wpforms_get_currency() : 'EUR' );
		}

		// --- lead: chiavi umane ---
		$lead = array();
		foreach ( $roles as $role => $value ) {
			if ( $role === 'value' || $value === '' || $value === null ) {
				continue;
			}
			if ( $mode !== self::PII_PLAIN && in_array( $role, self::PII_ROLES, true ) ) {
				continue;
			}
			$lead[ $role ] = $role === 'date_of_birth' ? gmdate( 'Y-m-d', (int) $value ) : $value;
		}
		if ( isset( $lead['country'] ) ) {
			$iso = WPFDL_Normalizer::country( $lead['country'] );
			if ( $iso !== '' ) {
				$lead['country'] = strtoupper( $iso );
			}
		}

		// --- formFields (per etichetta) e formFieldsById ---
		$form_fields = array();
		$by_id       = array();
		foreach ( $usable as $id => $field ) {
			$id     = (string) $id; // Le chiavi numeriche degli array PHP diventano int.
			$is_pii = in_array( $field['type'], self::PII_TYPES, true )
				|| $field['type'] === 'address' // Solo via/civico vengono nascosti, città/CAP/paese restano.
				|| in_array( $id, $resolved['pii_field_ids'], true );
			$label  = self::field_label( $field, $form_data );

			$entries = self::field_entries( $field, $form_data, $mode !== self::PII_PLAIN && $is_pii );

			// Campi lasciati vuoti: non vengono inviati (in GTM la variabile resta "undefined").
			$entries = array_filter(
				$entries,
				function ( $v, $suffix ) {
					return ! ( $v === '' || $v === null || $v === array() || ( $suffix === '_count' && $v === 0 ) );
				},
				ARRAY_FILTER_USE_BOTH
			);
			if ( empty( $entries ) ) {
				continue;
			}

			if ( isset( $form_fields[ $label ] ) ) {
				$label .= ' (' . $id . ')';
			}
			foreach ( $entries as $suffix => $value ) {
				$form_fields[ $label . $suffix ] = $value;
			}
			if ( isset( $entries[''] ) ) {
				$by_id[ 'field_' . $id ] = $entries[''];
				if ( isset( $settings['aliases'][ $id ] ) && ! isset( $lead[ $settings['aliases'][ $id ] ] ) ) {
					// Campi pagamento: in lead va il numero (20), non la stringa formattata ("$20.00").
					$lead[ $settings['aliases'][ $id ] ] = isset( $entries['_numeric'] ) && strpos( $field['type'], 'payment-' ) === 0
						? $entries['_numeric']
						: $entries[''];
				}
			}
		}

		if ( ! empty( $lead ) ) {
			$payload['lead'] = $lead;
		}

		if ( $mode !== self::PII_NONE ) {
			$google = self::google_user_data( $roles, $mode, $global );
			if ( ! empty( $google ) ) {
				$payload['user_data'] = $google;
			}
			$meta = self::meta_user_data( $roles, $global );
			if ( ! empty( $meta ) ) {
				$payload['meta_user_data'] = $meta;
			}
		}

		$payload['formFields']     = $form_fields;
		$payload['formFieldsById'] = $by_id;

		/**
		 * Filtra il payload prima dell'invio al dataLayer.
		 *
		 * @param array $payload   Payload.
		 * @param array $fields    Campi elaborati.
		 * @param array $form_data Dati del modulo.
		 * @param array $roles     Valori dei ruoli risolti (in chiaro, non inviati).
		 */
		return apply_filters( 'wpforms_datalayer_payload', $payload, $fields, $form_data, $roles );
	}

	/**
	 * Individua quale campo alimenta ciascun ruolo: prima la mappatura manuale,
	 * poi (se attivo) l'auto-rilevamento per tipo di campo ed etichetta.
	 *
	 * @param array $usable    Campi utilizzabili indicizzati per ID (servono almeno 'type' e 'id').
	 * @param array $form_data Dati del modulo.
	 * @param array $settings  Risultato di form_settings().
	 * @return array<string, string> ruolo => ID campo.
	 */
	public static function detect_sources( $usable, $form_data, $settings ) {
		$sources = array(); // role => field id.
		$used    = array(); // field id => true (per l'auto-rilevamento).

		// 1) Mappatura manuale.
		foreach ( $settings['map'] as $role => $field_id ) {
			if ( $field_id !== '' && isset( $usable[ $field_id ] ) ) {
				$sources[ $role ]  = $field_id;
				$used[ $field_id ] = true;
			}
		}

		// 2) Auto-rilevamento per i ruoli non mappati.
		if ( $settings['autodetect'] ) {
			$by_type = function ( $type ) use ( $usable, &$used ) {
				foreach ( $usable as $id => $f ) {
					if ( $f['type'] === $type && empty( $used[ $id ] ) ) {
						return (string) $id;
					}
				}
				return null;
			};

			$type_roles = array(
				'email'   => 'email',
				'phone'   => 'phone',
				'name'    => array( 'full_name', 'first_name', 'last_name' ),
				'address' => array( 'street', 'city', 'region', 'postal_code', 'country' ),
				'payment-total' => 'value',
			);
			foreach ( $type_roles as $type => $roles ) {
				$roles   = (array) $roles;
				$missing = array_diff( $roles, array_keys( $sources ) );
				if ( count( $missing ) === count( $roles ) ) {
					$id = $by_type( $type );
					if ( $id !== null ) {
						foreach ( $roles as $r ) {
							$sources[ $r ] = $id;
						}
						$used[ $id ] = true;
					}
				}
			}

			// Per etichetta (ordine importante: nome completo prima di nome/cognome).
			foreach ( self::roles() as $role => $def ) {
				if ( isset( $sources[ $role ] ) ) {
					continue;
				}
				foreach ( $usable as $id => $f ) {
					if ( ! empty( $used[ $id ] ) || ! in_array( $f['type'], $def[1], true ) ) {
						continue;
					}
					if ( preg_match( $def[2], self::field_label( $f, $form_data ) ) ) {
						$sources[ $role ] = (string) $id;
						$used[ $id ]      = true;
						break;
					}
				}
			}
		}

		return $sources;
	}

	/**
	 * Chiavi che il push di questo modulo conterrà, calcolate dalla sola struttura del modulo
	 * (campi presenti, mappatura, auto-rilevamento, esclusioni e modalità dati personali).
	 * Usato per il riepilogo in admin e per creare in GTM solo le variabili utili.
	 *
	 * @return array{keys: string[], sources: array<string, string>, settings: array}
	 */
	public static function expected_keys( $form_data ) {
		$settings = self::form_settings( $form_data );
		$mode     = $settings['pii_mode'];
		$plain    = $mode === self::PII_PLAIN;

		$usable = array();
		foreach ( isset( $form_data['fields'] ) ? (array) $form_data['fields'] : array() as $id => $f ) {
			$id   = (string) ( isset( $f['id'] ) ? $f['id'] : $id );
			$type = isset( $f['type'] ) ? (string) $f['type'] : '';
			if ( $type === '' || in_array( $id, $settings['exclude'], true ) || in_array( $type, self::BLOCKED_TYPES, true ) ) {
				continue;
			}
			$usable[ $id ] = array(
				'id'   => $id,
				'type' => $type,
			);
		}

		$sources = self::detect_sources( $usable, $form_data, $settings );
		$roles   = array_keys( $sources );

		// Nome/cognome <-> nome completo vengono derivati l'uno dall'altro.
		if ( array_intersect( array( 'full_name', 'first_name', 'last_name' ), $roles ) ) {
			$roles = array_unique( array_merge( $roles, array( 'full_name', 'first_name', 'last_name' ) ) );
		}

		$keys = array( 'formId', 'formTitle', 'submissionId' );
		if ( in_array( 'value', $roles, true ) ) {
			$keys[] = 'value';
			$keys[] = 'currency';
		}

		foreach ( array_keys( self::roles() ) as $role ) {
			if ( $role === 'value' || ! in_array( $role, $roles, true ) ) {
				continue;
			}
			if ( $plain || ! in_array( $role, self::PII_ROLES, true ) ) {
				$keys[] = 'lead.' . $role;
			}
		}

		$pii_ids = array();
		foreach ( $sources as $role => $id ) {
			if ( in_array( $role, self::PII_ROLES, true ) ) {
				$pii_ids[] = $id;
			}
		}
		foreach ( $settings['aliases'] as $id => $alias ) {
			$id = (string) $id;
			if ( ! isset( $usable[ $id ] ) ) {
				continue;
			}
			$is_pii = in_array( $usable[ $id ]['type'], self::PII_TYPES, true ) || $usable[ $id ]['type'] === 'address' || in_array( $id, $pii_ids, true );
			if ( $plain || ! $is_pii ) {
				$keys[] = 'lead.' . $alias;
			}
		}

		if ( $mode !== self::PII_NONE && $roles ) {
			$user_data = array();
			if ( in_array( 'email', $roles, true ) ) {
				$user_data[] = $plain ? 'user_data.email' : 'user_data.sha256_email_address';
			}
			if ( in_array( 'phone', $roles, true ) ) {
				$user_data[] = $plain ? 'user_data.phone_number' : 'user_data.sha256_phone_number';
			}
			$address = false;
			foreach ( array( 'first_name', 'last_name', 'street' ) as $r ) {
				if ( in_array( $r, $roles, true ) ) {
					$user_data[] = 'user_data.address.' . ( $plain ? '' : 'sha256_' ) . $r;
					$address     = true;
				}
			}
			foreach ( array( 'city', 'region', 'postal_code' ) as $r ) {
				if ( in_array( $r, $roles, true ) ) {
					$user_data[] = 'user_data.address.' . $r;
					$address     = true;
				}
			}
			if ( $address ) {
				$user_data[] = 'user_data.address.country';
			}
			if ( $user_data ) {
				$keys[] = 'user_data';
				$keys   = array_merge( $keys, $user_data );
			}
			$keys[] = 'meta_user_data';
		}

		return array(
			'keys'     => array_values( array_unique( $keys ) ),
			'sources'  => $sources,
			'settings' => $settings,
		);
	}

	/**
	 * Risolve i ruoli (mappatura manuale, poi auto-rilevamento).
	 *
	 * @return array{values: array, pii_field_ids: string[]}
	 */
	private static function resolve_roles( $usable, $form_data, $settings ) {
		$values  = array();
		$sources = self::detect_sources( $usable, $form_data, $settings );

		// 3) Estrazione dei valori.
		foreach ( $sources as $role => $id ) {
			if ( in_array( $role, array( 'first_name', 'last_name' ), true ) && self::is_full_name_source( $id, $usable[ $id ], $sources ) ) {
				// Un unico campo con nome e cognome insieme: lo tratta come nome completo (diviso più sotto).
				$full = sanitize_text_field( (string) ( $usable[ $id ]['value'] ?? '' ) );
				if ( $full !== '' && empty( $values['full_name'] ) ) {
					$values['full_name'] = $full;
				}
				continue;
			}
			$v = self::role_value( $role, $usable[ $id ], $form_data );
			if ( $v !== '' && $v !== null ) {
				$values[ $role ] = $v;
			}
		}

		// Nome completo -> nome/cognome se mancano (e viceversa).
		if ( ! empty( $values['full_name'] ) && ( empty( $values['first_name'] ) || empty( $values['last_name'] ) ) ) {
			$parts = preg_split( '/\s+/u', trim( $values['full_name'] ) );
			if ( count( $parts ) >= 2 ) {
				if ( empty( $values['first_name'] ) ) {
					$values['first_name'] = array_shift( $parts );
				} else {
					array_shift( $parts );
				}
				if ( empty( $values['last_name'] ) ) {
					$values['last_name'] = implode( ' ', $parts );
				}
			}
		}
		if ( empty( $values['full_name'] ) && ( ! empty( $values['first_name'] ) || ! empty( $values['last_name'] ) ) ) {
			$values['full_name'] = trim( ( $values['first_name'] ?? '' ) . ' ' . ( $values['last_name'] ?? '' ) );
		}

		// ID dei campi che alimentano ruoli personali (per nasconderli in formFields).
		$pii_ids = array();
		foreach ( $sources as $role => $id ) {
			if ( in_array( $role, self::PII_ROLES, true ) ) {
				$pii_ids[] = (string) $id;
			}
		}

		return array(
			'values'        => $values,
			'pii_field_ids' => array_values( array_unique( $pii_ids ) ),
		);
	}

	/**
	 * True se il campo usato per nome/cognome contiene in realtà nome e cognome insieme:
	 * - campo Nome di WPForms in formato "semplice" (first/last vuoti, tutto in value);
	 * - campo di altro tipo (testo, nascosto) mappato sia su Nome sia su Cognome.
	 */
	private static function is_full_name_source( $id, $field, $sources ) {
		if ( $field['type'] === 'name' ) {
			return ( $field['first'] ?? '' ) === '' && ( $field['last'] ?? '' ) === '';
		}
		return isset( $sources['first_name'], $sources['last_name'] ) && (string) $sources['first_name'] === (string) $sources['last_name'];
	}

	/**
	 * Valore di un ruolo a partire da un campo.
	 */
	private static function role_value( $role, $field, $form_data ) {
		$type  = $field['type'];
		$value = isset( $field['value'] ) && ! is_array( $field['value'] ) ? (string) $field['value'] : '';

		if ( $type === 'name' ) {
			$first = isset( $field['first'] ) ? (string) $field['first'] : '';
			$last  = isset( $field['last'] ) ? (string) $field['last'] : '';
			if ( ! empty( $field['middle'] ) && $first !== '' ) {
				$first .= ' ' . $field['middle'];
			}
			switch ( $role ) {
				case 'first_name':
					return sanitize_text_field( $first );
				case 'last_name':
					return sanitize_text_field( $last );
				default:
					return sanitize_text_field( $value );
			}
		}

		if ( $type === 'address' ) {
			$parts = array(
				'street'      => trim( ( $field['address1'] ?? '' ) . ' ' . ( $field['address2'] ?? '' ) ),
				'city'        => $field['city'] ?? '',
				'region'      => $field['state'] ?? '',
				'postal_code' => $field['postal'] ?? '',
				'country'     => $field['country'] ?? '',
			);
			return isset( $parts[ $role ] ) ? sanitize_text_field( $parts[ $role ] ) : sanitize_text_field( $value );
		}

		switch ( $role ) {
			case 'email':
				return sanitize_email( $value );
			case 'date_of_birth':
				$format = isset( $form_data['fields'][ $field['id'] ]['date_format'] ) ? (string) $form_data['fields'][ $field['id'] ]['date_format'] : '';
				$date   = isset( $field['date'] ) && $field['date'] !== '' ? $field['date'] : $value;
				return WPFDL_Normalizer::date_to_timestamp( $date, $field['unix'] ?? null, $format );
			case 'value':
				if ( isset( $field['amount_raw'] ) && $field['amount_raw'] !== '' ) {
					return (float) $field['amount_raw'];
				}
				return $value === '' ? '' : WPFDL_Normalizer::amount( $value );
			default:
				return sanitize_text_field( $value );
		}
	}

	/**
	 * Voci da inserire in formFields per un campo: '' => valore principale, '_suffisso' => extra.
	 * Se $hide_pii è true restituisce solo dati non identificativi.
	 */
	private static function field_entries( $field, $form_data, $hide_pii ) {
		$type  = $field['type'];
		$value = isset( $field['value'] ) ? $field['value'] : '';
		$out   = array();

		if ( $type === 'address' ) {
			$parts = array(
				'_city'    => $field['city'] ?? '',
				'_state'   => $field['state'] ?? '',
				'_postal'  => $field['postal'] ?? '',
				'_country' => $field['country'] ?? '',
			);
			if ( ! $hide_pii ) {
				$out['']          = sanitize_text_field( str_replace( "\n", ', ', (string) $value ) );
				$out['_address1'] = sanitize_text_field( $field['address1'] ?? '' );
				$out['_address2'] = sanitize_text_field( $field['address2'] ?? '' );
			}
			foreach ( $parts as $k => $v ) {
				$out[ $k ] = sanitize_text_field( $v );
			}
			return array_filter( $out, 'strlen' );
		}

		if ( $type === 'file-upload' ) {
			$urls = isset( $field['value_raw'] ) && is_array( $field['value_raw'] )
				? wp_list_pluck( $field['value_raw'], 'value' )
				: array_filter( array_map( 'trim', explode( "\n", (string) $value ) ) );
			$urls = array_values( array_filter( array_map( 'esc_url_raw', $urls ) ) );
			if ( ! $hide_pii ) {
				$out[''] = $urls;
			}
			$out['_count'] = count( $urls );
			return $out;
		}

		if ( $hide_pii ) {
			return array();
		}

		if ( in_array( $type, self::MULTI_TYPES, true ) && is_string( $value ) && strpos( $value, "\n" ) !== false ) {
			$items         = array_values( array_filter( array_map( 'sanitize_text_field', explode( "\n", $value ) ), 'strlen' ) );
			$out['']       = $items;
			$out['_text']  = implode( ', ', $items );
			return $out;
		}

		if ( is_array( $value ) ) {
			$out[''] = array_map( 'sanitize_text_field', array_filter( $value, 'is_scalar' ) );
			return $out;
		}

		$out[''] = $type === 'textarea' ? sanitize_textarea_field( (string) $value ) : sanitize_text_field( (string) $value );

		if ( strpos( $type, 'payment-' ) === 0 ) {
			$out['_numeric'] = isset( $field['amount_raw'] ) && $field['amount_raw'] !== '' ? (float) $field['amount_raw'] : WPFDL_Normalizer::amount( $value );
		} elseif ( $type === 'date-time' ) {
			$format = isset( $form_data['fields'][ $field['id'] ]['date_format'] ) ? (string) $form_data['fields'][ $field['id'] ]['date_format'] : '';
			$ts     = WPFDL_Normalizer::date_to_timestamp( isset( $field['date'] ) && $field['date'] !== '' ? $field['date'] : $value, $field['unix'] ?? null, $format );
			if ( $ts ) {
				$out['_iso'] = gmdate( 'Y-m-d', $ts );
			}
		} elseif ( $type === 'number' || $type === 'number-slider' ) {
			$out['_numeric'] = WPFDL_Normalizer::amount( $value );
		}

		return $out;
	}

	/**
	 * user_data nel formato Google (gtag / Enhanced Conversions).
	 */
	private static function google_user_data( $roles, $mode, $global ) {
		$plain = $mode === self::PII_PLAIN;
		$out   = array();

		if ( ! empty( $roles['email'] ) ) {
			$email = WPFDL_Normalizer::email_google( $roles['email'] );
			if ( $email !== '' ) {
				$out[ $plain ? 'email' : 'sha256_email_address' ] = $plain ? $email : WPFDL_Normalizer::hash( $email );
			}
		}
		if ( ! empty( $roles['phone'] ) ) {
			$phone = WPFDL_Normalizer::phone_e164( $roles['phone'], $global['country_code'] );
			if ( $phone !== '' ) {
				$out[ $plain ? 'phone_number' : 'sha256_phone_number' ] = $plain ? $phone : WPFDL_Normalizer::hash( $phone );
			}
		}

		$address = array();
		foreach ( array( 'first_name', 'last_name', 'street' ) as $k ) {
			if ( ! empty( $roles[ $k ] ) ) {
				$v = WPFDL_Normalizer::name_google( $roles[ $k ] );
				$address[ $plain ? $k : 'sha256_' . $k ] = $plain ? $v : WPFDL_Normalizer::hash( $v );
			}
		}
		if ( ! empty( $roles['city'] ) ) {
			$address['city'] = WPFDL_Normalizer::lower( $roles['city'] );
		}
		if ( ! empty( $roles['region'] ) ) {
			$address['region'] = WPFDL_Normalizer::lower( $roles['region'] );
		}
		if ( ! empty( $roles['postal_code'] ) ) {
			$address['postal_code'] = WPFDL_Normalizer::postal_code( $roles['postal_code'] );
		}
		if ( ! empty( $address ) ) {
			$country = WPFDL_Normalizer::country( $roles['country'] ?? '', $global['country'] );
			if ( $country !== '' ) {
				$address['country'] = strtoupper( $country );
			}
			$out['address'] = $address;
		}

		return $out;
	}

	/**
	 * Dati per Meta (Advanced Matching / CAPI), tutti normalizzati e hashati SHA-256.
	 */
	private static function meta_user_data( $roles, $global ) {
		$out = array();

		if ( ! empty( $roles['email'] ) ) {
			$out['em'] = WPFDL_Normalizer::hash( WPFDL_Normalizer::email( $roles['email'] ) );
		}
		if ( ! empty( $roles['phone'] ) ) {
			$out['ph'] = WPFDL_Normalizer::hash( ltrim( WPFDL_Normalizer::phone_e164( $roles['phone'], $global['country_code'] ), '+' ) );
		}
		if ( ! empty( $roles['first_name'] ) ) {
			$out['fn'] = WPFDL_Normalizer::hash( WPFDL_Normalizer::name_meta( $roles['first_name'] ) );
		}
		if ( ! empty( $roles['last_name'] ) ) {
			$out['ln'] = WPFDL_Normalizer::hash( WPFDL_Normalizer::name_meta( $roles['last_name'] ) );
		}
		if ( ! empty( $roles['gender'] ) ) {
			$out['ge'] = WPFDL_Normalizer::hash( WPFDL_Normalizer::gender( $roles['gender'] ) );
		}
		if ( ! empty( $roles['date_of_birth'] ) ) {
			$out['db'] = WPFDL_Normalizer::hash( gmdate( 'Ymd', (int) $roles['date_of_birth'] ) );
		}
		if ( ! empty( $roles['city'] ) ) {
			$out['ct'] = WPFDL_Normalizer::hash( WPFDL_Normalizer::city_meta( $roles['city'] ) );
		}
		if ( ! empty( $roles['region'] ) ) {
			$out['st'] = WPFDL_Normalizer::hash( WPFDL_Normalizer::city_meta( $roles['region'] ) );
		}
		if ( ! empty( $roles['postal_code'] ) ) {
			$out['zp'] = WPFDL_Normalizer::hash( WPFDL_Normalizer::postal_code( $roles['postal_code'] ) );
		}
		if ( ! empty( $out ) ) {
			$country = WPFDL_Normalizer::country( $roles['country'] ?? '', $global['country'] );
			if ( $country !== '' ) {
				$out['country'] = WPFDL_Normalizer::hash( $country );
			}
		}

		return array_filter( $out, 'strlen' );
	}

	/**
	 * Etichetta del campo (o "Field N").
	 */
	public static function field_label( $field, $form_data ) {
		$id = $field['id'];
		if ( ! empty( $form_data['fields'][ $id ]['label'] ) ) {
			return sanitize_text_field( self::decode_entities( $form_data['fields'][ $id ]['label'] ) );
		}
		if ( ! empty( $field['name'] ) ) {
			return sanitize_text_field( self::decode_entities( $field['name'] ) );
		}
		return 'Field ' . $id;
	}
}
