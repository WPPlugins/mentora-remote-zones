<?php
/**
 * Normalizzazione di codice postale e localita.
 *
 * Classe pura: nessuna dipendenza da WordPress, cosi e testabile da CLI.
 * La stessa normalizzazione deve essere applicata AL SEED e AL CHECKOUT,
 * altrimenti i confronti falliscono in modo silenzioso.
 *
 * @package Mentora\RemoteZones
 */

namespace Mentora\RemoteZones;

defined( 'ABSPATH' ) || exit;

/**
 * Riduce CAP e localita a una forma confrontabile.
 */
class Normalizer {

	/**
	 * Paesi in cui si confronta solo la parte iniziale del codice postale.
	 * GB: outward code (IV51 2XX -> IV51). CA: FSA (K1A 0B1 -> K1A).
	 */
	/* Normalizzazioni per paese: vedi gb_outward() e il ramo CA in postcode(). */

	/** Paesi in cui si usano solo le prime 4 cifre (NL: 1234 AB -> 1234). */
	private const FIRST_FOUR_DIGITS = array( 'NL' );

	/**
	 * Normalizza un codice postale per il paese dato.
	 *
	 * @param string $postcode Codice postale cosi come lo ha scritto il cliente.
	 * @param string $country  Codice paese ISO 3166-1 alpha-2.
	 * @return string Codice normalizzato, stringa vuota se non valorizzato.
	 */
	public static function postcode( $postcode, $country ) {
		$country = strtoupper( (string) $country );
		$value   = strtoupper( trim( (string) $postcode ) );

		// Via spazi, punti e trattini: PT 1234-567, SE 123 45, PL 00-001.
		$value = preg_replace( '/[\s.\-]/', '', $value );
		$value = preg_replace( '/[^A-Z0-9]/', '', (string) $value );

		if ( '' === $value ) {
			return '';
		}

		if ( 'GB' === $country ) {
			return self::gb_outward( $value );
		}

		if ( 'CA' === $country ) {
			// Il Forward Sortation Area sono sempre i primi tre caratteri.
			return substr( $value, 0, 3 );
		}

		if ( in_array( $country, self::FIRST_FOUR_DIGITS, true ) ) {
			return substr( $value, 0, 4 );
		}

		if ( 'IE' === $country ) {
			return substr( $value, 0, 3 ); // Eircode routing key.
		}

		return $value;
	}

	/**
	 * Estrae l'outward code di un codice postale britannico.
	 *
	 * Nel Regno Unito l'inward code sono SEMPRE gli ultimi tre caratteri
	 * (cifra + due lettere). Tagliare da li e l'unico modo affidabile:
	 * leggere l'outward con una regex iniziale sbaglia su PA6 7AA, che
	 * compattato diventa PA67AA e verrebbe letto come PA67 — cioe dentro
	 * l'intervallo PA60-PA78 delle Ebridi, che non c'entra nulla.
	 *
	 * @param string $value Codice gia compattato e in maiuscolo.
	 * @return string
	 */
	private static function gb_outward( $value ) {
		// Codice completo: outward + cifra + due lettere finali.
		if ( preg_match( '/^[A-Z]{1,2}[0-9][A-Z0-9]?[0-9][A-Z]{2}$/', $value ) ) {
			return substr( $value, 0, -3 );
		}

		// Il cliente ha scritto solo l'outward (IV51, PA6, HS1).
		if ( preg_match( '/^[A-Z]{1,2}[0-9][A-Z0-9]?$/', $value ) ) {
			return $value;
		}

		// Qualunque altra cosa: si prende la parte iniziale riconoscibile.
		if ( preg_match( '/^[A-Z]{1,2}[0-9][A-Z0-9]?/', $value, $m ) ) {
			return $m[0];
		}

		return $value;
	}

	/**
	 * Normalizza il nome di una localita.
	 *
	 * Toglie accenti e apostrofi, cosi "Sant'Antioco" e "SANT ANTIOCO"
	 * diventano la stessa cosa, e collassa gli spazi multipli.
	 *
	 * @param string $city Nome scritto dal cliente.
	 * @return string
	 */
	public static function city( $city ) {
		$value = (string) $city;

		if ( function_exists( 'transliterator_transliterate' ) ) {
			$t = transliterator_transliterate( 'Any-Latin; Latin-ASCII', $value );
			if ( is_string( $t ) ) {
				$value = $t;
			}
		} else {
			$value = self::strip_accents( $value );
		}

		$value = strtoupper( $value );
		$value = preg_replace( '/[^A-Z0-9]+/', ' ', $value );
		$value = preg_replace( '/\s+/', ' ', (string) $value );

		return trim( (string) $value );
	}

	/**
	 * Rimozione accenti senza intl, per installazioni minime.
	 *
	 * @param string $value Testo.
	 * @return string
	 */
	private static function strip_accents( $value ) {
		$map = array(
			'À' => 'A',
			'Á' => 'A',
			'Â' => 'A',
			'Ã' => 'A',
			'Ä' => 'A',
			'Å' => 'A',
			'È' => 'E',
			'É' => 'E',
			'Ê' => 'E',
			'Ë' => 'E',
			'Ì' => 'I',
			'Í' => 'I',
			'Î' => 'I',
			'Ï' => 'I',
			'Ò' => 'O',
			'Ó' => 'O',
			'Ô' => 'O',
			'Õ' => 'O',
			'Ö' => 'O',
			'Ø' => 'O',
			'Ù' => 'U',
			'Ú' => 'U',
			'Û' => 'U',
			'Ü' => 'U',
			'Ç' => 'C',
			'Ñ' => 'N',
			'Ý' => 'Y',
			'ß' => 'SS',
			'à' => 'a',
			'á' => 'a',
			'â' => 'a',
			'ã' => 'a',
			'ä' => 'a',
			'å' => 'a',
			'è' => 'e',
			'é' => 'e',
			'ê' => 'e',
			'ë' => 'e',
			'ì' => 'i',
			'í' => 'i',
			'î' => 'i',
			'ï' => 'i',
			'ò' => 'o',
			'ó' => 'o',
			'ô' => 'o',
			'õ' => 'o',
			'ö' => 'o',
			'ø' => 'o',
			'ù' => 'u',
			'ú' => 'u',
			'û' => 'u',
			'ü' => 'u',
			'ç' => 'c',
			'ñ' => 'n',
			'ý' => 'y',
			'ÿ' => 'y',
		);

		return strtr( $value, $map );
	}

	/**
	 * Spezza un codice postale in parte alfabetica e parte numerica,
	 * per confrontare gli intervalli alfanumerici (PA20-PA49).
	 *
	 * @param string $postcode Codice gia normalizzato.
	 * @return array{area:string,number:int}|null
	 */
	public static function split( $postcode ) {
		if ( preg_match( '/^([A-Z]*)([0-9]+)/', (string) $postcode, $m ) ) {
			return array(
				'area'   => $m[1],
				'number' => (int) $m[2],
			);
		}

		return null;
	}
}
