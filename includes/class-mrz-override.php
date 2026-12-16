<?php
/**
 * Le zone che il merchant non vuole, anche se noi diciamo di si.
 *
 * E la valvola di sfogo di chi non e d'accordo con i nostri dati: «io a
 * Stromboli ci spedisco a prezzo normale». Senza, l'unica via d'uscita
 * sarebbe spegnere tutta la fascia 3 — isole comprese — o mettere l'importo
 * a zero. Sono le recensioni da una stella.
 *
 * ## La chiave, che e tutto il problema
 *
 * Un'esclusione **non** puo agganciarsi all'`id` ne all'`hash` della riga di
 * Mentora. L'`hash` e l'impronta del contenuto, e l'import idempotente lo usa
 * come identita: il giorno che correggiamo quella zona — un CAP, una nota, la
 * fascia — la riga viene **sostituita**, e l'esclusione resterebbe appesa a
 * una riga che non esiste piu. Il merchant si ritroverebbe il sovrapprezzo
 * tornato senza che nessuno glielo dica.
 *
 * Quindi la chiave e **cosa fa scattare la regola**, non la riga che la
 * contiene: paese, tipo di match, e i valori su cui il motore confronta. Se
 * correggiamo la nota di Stromboli l'esclusione regge; se cambiamo il modo di
 * riconoscerla — da `postcode_city` a un intervallo, per dire — allora e
 * giusto che si stacchi, perche quella non e piu la stessa zona. Ma si
 * stacca **in vista**, non in silenzio: vedi `orfane()`.
 *
 * @package Mentora\RemoteZones
 */

namespace Mentora\RemoteZones;

defined( 'ABSPATH' ) || exit;

/**
 * Le zone che il merchant ha deciso di ignorare.
 */
class Override {

	/**
	 * I campi che formano la chiave, nell'ordine.
	 *
	 * L'ordine fa parte della chiave: cambiarlo stacca tutte le esclusioni
	 * gia salvate, esattamente come cambiare l'ordine di `Rule::FIELDS`
	 * invaliderebbe tutti gli hash.
	 */
	public const CAMPI = array(
		'country',
		'match_type',
		'postcode_norm',
		'city_norm',
		'postcode_from',
		'postcode_to',
		'postcode_prefix',
		'region_code',
		'postcode_regex',
	);

	/** Separatore. Non compare in nessuno dei valori normalizzati. */
	private const SEP = '|';

	/**
	 * La chiave di una zona, dalla riga della tabella regole.
	 *
	 * Pura: nessun database, nessun WordPress. La stessa stringa la sa
	 * costruire anche MySQL, vedi `sql_chiave()`, ed e per questo che il
	 * filtro nel motore puo restare una query sola.
	 *
	 * @param array $rule Riga della tabella regole.
	 * @return string
	 */
	public static function chiave( array $rule ) {
		$pezzi = array();

		foreach ( self::CAMPI as $campo ) {
			$valore = isset( $rule[ $campo ] ) && null !== $rule[ $campo ] ? (string) $rule[ $campo ] : '';

			// Il paese si confronta sempre in maiuscolo, come ovunque.
			if ( 'country' === $campo ) {
				$valore = strtoupper( $valore );
			}

			$pezzi[] = $valore;
		}

		return implode( self::SEP, $pezzi );
	}

	/**
	 * La stessa chiave, detta a MySQL.
	 *
	 * `COALESCE` su ogni campo e obbligatorio: `CONCAT_WS` **salta** gli
	 * argomenti NULL invece di trattarli come vuoti, e un campo saltato
	 * sposterebbe tutti gli altri di un posto. La chiave calcolata in SQL non
	 * corrisponderebbe piu a quella calcolata in PHP, e le esclusioni non si
	 * aggancerebbero mai — in silenzio, perche nessuno dei due lato darebbe
	 * errore.
	 *
	 * @param string $alias Alias della tabella regole nella query.
	 * @return string
	 */
	public static function sql_chiave( $alias = 'r' ) {
		$pezzi = array();

		foreach ( self::CAMPI as $campo ) {
			$pezzi[] = sprintf( "COALESCE(%s.%s,'')", $alias, $campo );
		}

		return sprintf( "CONCAT_WS('%s',%s)", self::SEP, implode( ',', $pezzi ) );
	}

	/**
	 * Le chiavi escluse di un paese.
	 *
	 * @param string $country Codice ISO.
	 * @return array Chiavi.
	 */
	public static function chiavi( $country ) {
		global $wpdb;

		$rows = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own table; WordPress has no API for it, and hot reads are cached in a transient
			$wpdb->prepare(
				'SELECT match_key FROM %i WHERE country = %s',
				Install::table( 'overrides' ),
				strtoupper( (string) $country )
			)
		);

		return array_map( 'strval', (array) $rows );
	}

	/**
	 * Esclude una zona.
	 *
	 * @param array  $rule   Riga della tabella regole.
	 * @param string $motivo Perche, se il merchant lo scrive.
	 * @return bool
	 */
	public static function aggiungi( array $rule, $motivo = '' ) {
		global $wpdb;

		$chiave = self::chiave( $rule );

		if ( '' === trim( str_replace( self::SEP, '', $chiave ) ) ) {
			return false;
		}

		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own table; WordPress has no API for it, and hot reads are cached in a transient
			$wpdb->prepare(
				'INSERT IGNORE INTO %i (country, match_type, match_key, locality, notes, created_at)'
				. ' VALUES (%s, %s, %s, %s, %s, %s)',
				Install::table( 'overrides' ),
				strtoupper( (string) $rule['country'] ),
				(string) $rule['match_type'],
				$chiave,
				(string) ( $rule['locality'] ?? '' ),
				(string) $motivo,
				current_time( 'mysql', true )
			)
		);

		return true;
	}

	/**
	 * Rimette dentro una zona.
	 *
	 * @param string $chiave Chiave.
	 * @return bool
	 */
	public static function togli( $chiave ) {
		global $wpdb;

		return (bool) $wpdb->delete( Install::table( 'overrides' ), array( 'match_key' => (string) $chiave ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own table; WordPress has no API for it, and hot reads are cached in a transient
	}



	/**
	 * Le esclusioni che non si agganciano piu a nessuna regola.
	 *
	 * Succedono quando cambiamo il modo di riconoscere una zona. Non si
	 * cancellano da sole: sparire in silenzio e esattamente l'errore che
	 * questa classe esiste per evitare, solo al contrario — il merchant
	 * crederebbe di avere un'esclusione che non c'e.
	 *
	 * @return array
	 */
	public static function orfane() {
		global $wpdb;

		// Senza esclusioni non ci sono orfane, per definizione — e senza questa
		// riga la domanda costa **227 ms su una tabella vuota**: il `NOT EXISTS`
		// qui sotto diventa un hash join su centonovantamila regole, che MySQL
		// costruisce anche quando l'outer non ha nemmeno una riga. Misurato il
		// 17/11 sul pannello (`remote-zones#221`), dove era il secondo costo
		// dopo l'elenco delle zone.
		// ⚠️ **Con almeno un'esclusione quei 227 ms tornano**, perche il conto
		// dipende da quante **regole** ci sono e non da quante esclusioni. Non
		// e una svista: e il prezzo di tenere la chiave di zona in un posto
		// solo, `sql_chiave()`, invece di riscriverla come confronto fra
		// colonne — che e il genere di seconda definizione che questa classe
		// esiste per non avere.
		if ( 0 === self::quante() ) {
			return array();
		}

		// `{$sql}` e la chiave di zona ricomposta in SQL da `sql_chiave()`:
		// nomi di colonna e separatori scritti in questo file, niente che
		// arrivi da fuori. L'eccezione nomina quella regola sola, cosi se un
		// domani ci finisse dentro un valore, un'altra lo direbbe.
		$sql = self::sql_chiave( 'r' );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the interpolated part is a table name or a placeholder list built in code, never from input
		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own table; WordPress has no API for it, and hot reads are cached in a transient
			$wpdb->prepare(
				"SELECT o.* FROM %i o
				 WHERE NOT EXISTS (
					SELECT 1 FROM %i r WHERE {$sql} = o.match_key
				 )
				 ORDER BY o.country ASC, o.locality ASC",
				Install::table( 'overrides' ),
				Install::table( 'rules' )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return is_array( $rows ) ? $rows : array();
	}

	/** Quante esclusioni ci sono in tutto. */
	public static function quante() {
		global $wpdb;

		return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own table; WordPress has no API for it, and hot reads are cached in a transient
			$wpdb->prepare( 'SELECT COUNT(*) FROM %i', Install::table( 'overrides' ) )
		);
	}
}
