<?php
/**
 * Normalizzazione e hashing dei dati personali secondo le specifiche
 * di Google (Enhanced Conversions / user_data) e Meta (Advanced Matching / CAPI).
 *
 * @package WPForms_DataLayer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPFDL_Normalizer {

	/**
	 * SHA-256 di una stringa già normalizzata. Restituisce stringa vuota se il valore è vuoto.
	 */
	public static function hash( $value ) {
		$value = (string) $value;
		return $value === '' ? '' : hash( 'sha256', $value );
	}

	/**
	 * Minuscolo + trim, multibyte-safe.
	 */
	public static function lower( $value ) {
		$value = trim( (string) $value );
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $value, 'UTF-8' ) : strtolower( $value );
	}

	/**
	 * Email normalizzata (minuscolo, senza spazi). Vuota se non valida.
	 */
	public static function email( $value ) {
		$email = sanitize_email( self::lower( $value ) );
		return is_email( $email ) ? $email : '';
	}

	/**
	 * Email normalizzata per Google: per gmail.com / googlemail.com i punti
	 * prima della @ vanno rimossi (specifica sha256_email_address).
	 */
	public static function email_google( $value ) {
		$email = self::email( $value );
		if ( $email === '' ) {
			return '';
		}
		list( $local, $domain ) = explode( '@', $email, 2 );
		if ( in_array( $domain, array( 'gmail.com', 'googlemail.com' ), true ) ) {
			$local = str_replace( '.', '', $local );
		}
		return $local . '@' . $domain;
	}

	/**
	 * Telefono in formato E.164 (es. +393331234567).
	 *
	 * - "+39 333..." o "0039 333..." vengono considerati già internazionali.
	 * - Altrimenti si antepone il prefisso di default (impostazioni globali).
	 * - Lo zero iniziale viene mantenuto per l'Italia (+39 02...), rimosso per gli altri paesi
	 *   (prefisso di trunk nazionale, es. 0171 UK -> +44 171).
	 */
	public static function phone_e164( $value, $default_cc = '39' ) {
		$raw = trim( (string) $value );
		if ( $raw === '' ) {
			return '';
		}

		$international = false;
		if ( strpos( $raw, '+' ) === 0 ) {
			$international = true;
		}

		$digits = preg_replace( '/\D+/', '', $raw );
		if ( $digits === '' ) {
			return '';
		}

		if ( ! $international && strpos( $digits, '00' ) === 0 ) {
			$digits        = substr( $digits, 2 );
			$international = true;
		}

		if ( ! $international ) {
			$cc = preg_replace( '/\D+/', '', (string) $default_cc );
			if ( $cc === '' ) {
				return '';
			}
			if ( $cc !== '39' ) {
				$digits = ltrim( $digits, '0' );
			}
			$digits = $cc . $digits;
		}

		// E.164: massimo 15 cifre, minimo ragionevole 8.
		if ( strlen( $digits ) < 8 || strlen( $digits ) > 15 ) {
			return '';
		}

		return '+' . $digits;
	}

	/**
	 * Nome / cognome per Google: minuscolo e trim.
	 */
	public static function name_google( $value ) {
		return self::lower( $value );
	}

	/**
	 * Nome / cognome per Meta: minuscolo, senza punteggiatura.
	 */
	public static function name_meta( $value ) {
		$value = self::lower( $value );
		$value = preg_replace( '/[^\p{L}\p{N}\s]+/u', '', $value );
		return trim( preg_replace( '/\s+/u', ' ', $value ) );
	}

	/**
	 * Città per Meta: minuscolo, senza accenti, spazi e punteggiatura.
	 */
	public static function city_meta( $value ) {
		$value = self::lower( remove_accents( (string) $value ) );
		return preg_replace( '/[^a-z0-9]+/', '', $value );
	}

	/**
	 * CAP: minuscolo e senza spazi.
	 */
	public static function postal_code( $value ) {
		return preg_replace( '/\s+/', '', self::lower( $value ) );
	}

	/**
	 * Paese ISO 3166-1 alpha-2 minuscolo. Accetta "IT", "it" e i nomi più comuni.
	 */
	public static function country( $value, $fallback = '' ) {
		$value = self::lower( remove_accents( (string) $value ) );
		if ( preg_match( '/^[a-z]{2}$/', $value ) ) {
			return $value;
		}
		$map = array(
			'italia'         => 'it',
			'italy'          => 'it',
			'san marino'     => 'sm',
			'svizzera'       => 'ch',
			'switzerland'    => 'ch',
			'francia'        => 'fr',
			'france'         => 'fr',
			'germania'       => 'de',
			'germany'        => 'de',
			'spagna'         => 'es',
			'spain'          => 'es',
			'austria'        => 'at',
			'regno unito'    => 'gb',
			'united kingdom' => 'gb',
			'stati uniti'    => 'us',
			'united states'  => 'us',
			'usa'            => 'us',
		);
		if ( isset( $map[ $value ] ) ) {
			return $map[ $value ];
		}
		$fallback = self::lower( $fallback );
		return preg_match( '/^[a-z]{2}$/', $fallback ) ? $fallback : '';
	}

	/**
	 * Genere per Meta: "m" o "f".
	 */
	public static function gender( $value ) {
		$value = self::lower( $value );
		if ( $value === '' ) {
			return '';
		}
		if ( preg_match( '/^(m|maschio|uomo|male|man|signor|sig\.?)$/u', $value ) ) {
			return 'm';
		}
		if ( preg_match( '/^(f|femmina|donna|female|woman|signora|sig\.ra)$/u', $value ) ) {
			return 'f';
		}
		return '';
	}

	/**
	 * Converte una data in timestamp. Usa (in ordine): unix già calcolato da WPForms,
	 * il formato configurato nel campo, poi i formati più comuni (gg/mm/aaaa prima di mm/gg/aaaa).
	 *
	 * @return int|null
	 */
	public static function date_to_timestamp( $value, $unix = null, $format = '' ) {
		if ( is_numeric( $unix ) && (int) $unix > 0 ) {
			return (int) $unix;
		}
		$value = trim( (string) $value );
		if ( $value === '' ) {
			return null;
		}

		$tz      = new DateTimeZone( 'UTC' );
		$formats = array();
		if ( $format !== '' ) {
			$formats[] = $format;
		}
		$formats = array_merge( $formats, array( 'Y-m-d', 'd/m/Y', 'd-m-Y', 'd.m.Y', 'Y/m/d', 'm/d/Y' ) );

		foreach ( $formats as $f ) {
			$date = DateTime::createFromFormat( '!' . $f, $value, $tz );
			$errs = DateTime::getLastErrors();
			if ( $date && ( ! $errs || ( $errs['warning_count'] === 0 && $errs['error_count'] === 0 ) ) ) {
				return $date->getTimestamp();
			}
		}
		return null;
	}

	/**
	 * Importo numerico da stringhe come "1.234,56 €", "€ 1,234.56" o "5000".
	 * L'ultimo separatore (punto o virgola) è considerato quello decimale, a meno che
	 * sia seguito da esattamente 3 cifre e sia l'unico (es. "1.000" = mille).
	 * Per i campi pagamento si usa comunque amount_raw fornito da WPForms.
	 */
	public static function amount( $value ) {
		if ( is_int( $value ) || is_float( $value ) ) {
			return (float) $value;
		}
		$value = preg_replace( '/[^0-9.,\-]/', '', (string) $value );
		$last_dot   = strrpos( $value, '.' );
		$last_comma = strrpos( $value, ',' );
		$last       = max( (int) $last_dot, (int) $last_comma );
		if ( $last_dot === false && $last_comma === false ) {
			return (float) $value;
		}
		$sep      = $value[ $last ];
		$decimals = substr( $value, $last + 1 );
		$single   = substr_count( $value, '.' ) + substr_count( $value, ',' ) === 1;
		if ( $single && strlen( $decimals ) === 3 ) {
			// "1.000" o "1,000": separatore delle migliaia.
			return (float) str_replace( array( '.', ',' ), '', $value );
		}
		$int = str_replace( array( '.', ',' ), '', substr( $value, 0, $last ) );
		return (float) ( $int . '.' . preg_replace( '/\D/', '', $decimals ) );
	}
}
