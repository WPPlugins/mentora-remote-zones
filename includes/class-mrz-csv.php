<?php
/**
 * Il CSV delle regole, in lettura e in scrittura.
 *
 * Un formato solo per tutte e due le direzioni: quello che esce deve poter
 * rientrare e dare le stesse righe. E il criterio dello step, ed e anche
 * l'unico modo onesto di dire al merchant «queste regole sono tue».
 *
 * Non dipende da WordPress, come `Normalizer`, `Matcher` e `Rule`: per questo
 * il giro completo — scrivi, rileggi, confronta — si prova da riga di comando
 * senza tirarsi dentro mezzo CMS.
 *
 * La validazione **non** e qui. Resta tutta in `Rule`, che e il collo di
 * bottiglia di ogni cosa che entra in tabella: un secondo validatore che
 * diverge dal primo e peggio di nessun validatore.
 *
 * @package Mentora\RemoteZones
 */

namespace Mentora\RemoteZones;

defined( 'ABSPATH' ) || exit;

/**
 * Legge e scrive il CSV delle regole del merchant.
 */
class Csv {

	/**
	 * Le colonne, nell'ordine in cui escono.
	 *
	 * Nomi comodi, non quelli della tabella: `postcode` e non
	 * `postcode_norm`, `city` e non `city_norm`. Sono gli stessi alias che
	 * `Rule::sanitize()` gia accetta, quindi non c'e nessuna traduzione da
	 * mantenere in mezzo.
	 */
	public const COLUMNS = array(
		'country',
		'match_type',
		'postcode',
		'postcode_from',
		'postcode_to',
		'postcode_prefix',
		'postcode_regex',
		'city',
		'region_code',
		'locality',
		'admin_code',
		'zone_type',
		'tier',
		'priority',
		'confidence',
		'notes',
	);

	/** Oltre questo non si legge: un CSV enorme non deve far cadere il sito. */
	public const MAX_RIGHE = 20000;

	/** I caratteri con cui un foglio di calcolo comincia a calcolare. */
	private const PERICOLOSI = array( '=', '+', '-', '@', "\t", "\r" );

	/**
	 * Legge un CSV e restituisce regole gia validate da `Rule`.
	 *
	 * @param string $path   File da leggere.
	 * @param array  $scarti Righe rifiutate, per riferimento: numero, motivo,
	 *                       e com'era la riga.
	 * @param int    $max    Tetto di righe.
	 * @return array|null Regole valide, oppure null se il file non si apre.
	 */
	public static function read( $path, array &$scarti = array(), $max = self::MAX_RIGHE ) {
		$scarti = array();

		if ( ! is_readable( $path ) ) {
			return null;
		}

		$handle = fopen( $path, 'r' ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- the CSV is streamed line by line; WP_Filesystem has no equivalent and would hold the whole file in memory

		if ( ! $handle ) {
			return null;
		}

		$intestazione = fgetcsv( $handle );

		if ( ! $intestazione ) {
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- the CSV is streamed line by line; WP_Filesystem has no equivalent and would hold the whole file in memory
			return null;
		}

		$colonne = self::mappa_intestazione( $intestazione );

		if ( ! isset( $colonne['country'] ) || ! isset( $colonne['match_type'] ) ) {
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- the CSV is streamed line by line; WP_Filesystem has no equivalent and would hold the whole file in memory
			$scarti[] = array(
				'riga'      => 1,
				'codice'    => 'intestazione',
				'motivo'    => 'servono almeno le colonne country e match_type',
				'contenuto' => implode( ', ', array_map( 'strval', $intestazione ) ),
			);
			return array();
		}

		$regole = array();
		$numero = 1;

		while ( ( $riga = fgetcsv( $handle ) ) !== false ) {
			++$numero;

			if ( count( $regole ) + count( $scarti ) >= $max ) {
				$scarti[] = array(
					'riga'      => $numero,
					'codice'    => 'troppe_righe',
					'motivo'    => sprintf( 'oltre il tetto di %d righe: il resto del file non e stato letto', $max ),
					'contenuto' => '',
				);
				break;
			}

			// Una riga vuota in fondo al file non e un errore del merchant.
			if ( self::riga_vuota( $riga ) ) {
				continue;
			}

			$grezza = array();

			foreach ( $colonne as $nome => $posizione ) {
				$valore = isset( $riga[ $posizione ] ) ? self::disarma( (string) $riga[ $posizione ] ) : '';

				// Vuoto vuol dire «non detto», non «stringa vuota»: cosi
				// `Rule` applica i suoi valori di partenza.
				if ( '' !== trim( $valore ) ) {
					$grezza[ $nome ] = trim( $valore );
				}
			}

			$errore = null;
			$regola = Rule::sanitize( $grezza, $errore );

			if ( null === $regola ) {
				$scarti[] = array(
					'riga'      => $numero,
					// Il motivo viaggia come **codice piu parametri**, non
					// come frase: la frase la compone il pannello con i suoi
					// `__()`, perche `Rule` non conosce WordPress e una frase
					// scritta qui non sarebbe traducibile da nessuno.
					'codice'    => 'regola',
					'motivo'    => (array) $errore,
					'contenuto' => self::riassunto( $grezza ),
				);
				continue;
			}

			$regole[] = $regola;
		}

		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- the CSV is streamed line by line; WP_Filesystem has no equivalent and would hold the whole file in memory

		return $regole;
	}

	/**
	 * Scrive le regole in CSV e restituisce il testo.
	 *
	 * @param array $regole Righe della tabella regole.
	 * @return string
	 */
	public static function write( array $regole ) {
		$out = fopen( 'php://temp', 'r+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- the CSV is streamed line by line; WP_Filesystem has no equivalent and would hold the whole file in memory

		fputcsv( $out, self::COLUMNS );

		foreach ( $regole as $regola ) {
			$riga = array();

			foreach ( self::COLUMNS as $colonna ) {
				$riga[] = self::proteggi( (string) self::valore( $regola, $colonna ) );
			}

			fputcsv( $out, $riga );
		}

		rewind( $out );
		$testo = (string) stream_get_contents( $out );
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- the CSV is streamed line by line; WP_Filesystem has no equivalent and would hold the whole file in memory

		// Il BOM serve a Excel per capire che e UTF-8: senza, «Sant'Antioco»
		// si apre storto. In lettura lo togliamo, quindi il giro si chiude.
		return "\xEF\xBB\xBF" . $testo;
	}

	/**
	 * Dal nome di colonna al valore nella riga della tabella.
	 *
	 * @param array  $regola  Riga.
	 * @param string $colonna Nome di colonna.
	 * @return string
	 */
	private static function valore( array $regola, $colonna ) {
		$alias = array(
			'postcode' => 'postcode_norm',
			'city'     => 'city_norm',
		);

		$campo = isset( $alias[ $colonna ] ) ? $alias[ $colonna ] : $colonna;

		return isset( $regola[ $campo ] ) && null !== $regola[ $campo ] ? (string) $regola[ $campo ] : '';
	}

	/**
	 * Intestazione -> posizione, per nome di colonna riconosciuto.
	 *
	 * Non si pretende l'ordine nostro ne tutte le colonne: chi scrive a mano
	 * un CSV con quattro colonne deve poterlo caricare. Quelle che mancano le
	 * riempie `Rule` con i suoi valori di partenza.
	 *
	 * @param array $intestazione Prima riga del file.
	 * @return array
	 */
	private static function mappa_intestazione( array $intestazione ) {
		$colonne = array();

		foreach ( $intestazione as $posizione => $nome ) {
			$nome = strtolower( trim( self::senza_bom( (string) $nome ) ) );
			$nome = str_replace( array( ' ', '-' ), '_', $nome );

			// Chi esporta dal nostro seed ha `match_value`: vale come postcode.
			if ( 'match_value' === $nome ) {
				$nome = 'postcode';
			}

			if ( in_array( $nome, self::COLUMNS, true ) && ! isset( $colonne[ $nome ] ) ) {
				$colonne[ $nome ] = (int) $posizione;
			}
		}

		return $colonne;
	}

	/**
	 * Toglie l'apostrofo di protezione e il BOM.
	 *
	 * @param string $valore Cella letta.
	 * @return string
	 */
	private static function disarma( $valore ) {
		$valore = self::senza_bom( $valore );

		if ( '' !== $valore && "'" === $valore[0] && self::comincia_pericolosa( substr( $valore, 1 ) ) ) {
			return substr( $valore, 1 );
		}

		return $valore;
	}

	/**
	 * Mette al sicuro una cella prima di scriverla.
	 *
	 * Una cella che comincia per `=`, `+`, `-` o `@` in Excel e in Calc non e
	 * testo: e una formula, e si esegue all'apertura del file. I nomi di
	 * localita e le note li scrive il merchant, quindi la cosa ci riguarda.
	 * L'apostrofo davanti la rende testo, e in lettura lo togliamo: il giro
	 * resta chiuso.
	 *
	 * @param string $valore Cella da scrivere.
	 * @return string
	 */
	private static function proteggi( $valore ) {
		return self::comincia_pericolosa( $valore ) ? "'" . $valore : $valore;
	}

	/**
	 * La cella comincia con un carattere che Excel legge come formula?
	 *
	 * @param string $valore Cella.
	 * @return bool
	 */
	private static function comincia_pericolosa( $valore ) {
		return '' !== $valore && in_array( $valore[0], self::PERICOLOSI, true );
	}

	/**
	 * La cella senza il BOM che i fogli di calcolo mettono in testa al file.
	 *
	 * @param string $valore Cella.
	 * @return string
	 */
	private static function senza_bom( $valore ) {
		return 0 === strpos( $valore, "\xEF\xBB\xBF" ) ? substr( $valore, 3 ) : $valore;
	}

	/**
	 * La riga e vuota? Una riga di sole virgole non e un errore, e una riga
	 * in piu che il foglio di calcolo ha salvato in fondo al file.
	 *
	 * @param array $riga Riga letta.
	 * @return bool
	 */
	private static function riga_vuota( array $riga ) {
		foreach ( $riga as $cella ) {
			if ( '' !== trim( (string) $cella ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Come riconoscere la riga scartata, senza stamparla tutta.
	 *
	 * @param array $grezza Riga grezza.
	 * @return string
	 */
	private static function riassunto( array $grezza ) {
		$pezzi = array();

		foreach ( array( 'country', 'match_type', 'postcode', 'city', 'locality' ) as $campo ) {
			if ( isset( $grezza[ $campo ] ) && '' !== $grezza[ $campo ] ) {
				$pezzi[] = $grezza[ $campo ];
			}
		}

		return implode( ' · ', $pezzi );
	}
}
