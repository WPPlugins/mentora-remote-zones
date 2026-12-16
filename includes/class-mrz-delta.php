<?php
/**
 * La differenza fra due versioni di un dataset.
 *
 * Classe **pura**: nessun WordPress, nessun database. La usano in due, e
 * apposta — il generatore offline per **produrre** i delta e il plugin per
 * **applicarli**. Se le due parti calcolassero la differenza a modo loro, un
 * giorno il server manderebbe un `removed` che il plugin non sa agganciare, e
 * lo scoprirebbe un negozio con una localita che sovrapprezza per sempre.
 *
 * ## Perche `removed` non contiene hash
 *
 * Il contratto diceva: *«`removed`: [ "sha1-della-regola" ]»*. **Non si puo
 * fare**, e si vede guardando come l'hash nasce in `Importer::import_rules()`:
 *
 *     $rule['dataset_id'] = $dataset_id;
 *     $rule['hash']       = sha1( wp_json_encode( $rule ) );
 *
 * L'hash copre anche `dataset_id`, che e l'autoincrement **di quel sito**: lo
 * stesso dataset ha id 3 da un negozio e id 11 da un altro. Il server non lo
 * conosce e non puo conoscerlo, quindi non puo calcolare quell'hash per
 * nessuno.
 *
 * Quindi `removed` contiene la **chiave di zona**: paese, tipo di match e
 * valori di confronto. Non e una chiave nuova — e la stessa che
 * `Override::chiave()` usa per le esclusioni, e di cui `Override::sql_chiave()`
 * sa dire la versione in SQL. Due test controllano gia che le due definizioni
 * non divergano, e adesso quella coppia di test protegge anche i delta.
 *
 * La chiave e stabile per costruzione: non contiene ne l'`id` ne l'hash, che
 * l'import idempotente sostituisce a ogni aggiornamento.
 *
 * ## Perche esiste `updated`, se l'hash cambia comunque
 *
 * Per il plugin, una regola con l'hash diverso e una regola nuova: l'import
 * inserisce e cancella, non aggiorna. Ma per **chi legge il changelog** c'e
 * differenza fra «Stromboli e passata alla fascia 3» e «Stromboli e sparita e
 * ne e comparsa un'altra». `updated` e la stessa zona con attributi diversi,
 * e si riconosce perche la chiave regge mentre il contenuto cambia.
 *
 * @package Mentora\RemoteZones
 */

namespace Mentora\RemoteZones;

defined( 'ABSPATH' ) || exit;

/**
 * La differenza fra due versioni di un dataset.
 */
class Delta {

	/** Il valore del campo `format` in un payload delta. */
	public const FORMATO = 'delta';

	/**
	 * La chiave di zona di una regola nel formato del filo.
	 *
	 * Passa da `Rule::sanitize()` perche la chiave si costruisce sui campi
	 * **normalizzati** — `postcode_norm`, `city_norm` — che sono quelli che
	 * finiscono in tabella e su cui il motore confronta. Costruirla sui campi
	 * grezzi darebbe chiavi diverse per `Sant'Antioco` e `SANT ANTIOCO`, cioe
	 * per la stessa zona.
	 *
	 * @param array $wire Regola come la scrive il dataset.
	 * @return string Chiave, o stringa vuota se la regola non e valida.
	 */
	public static function chiave( array $wire ) {
		$rule = Rule::sanitize( $wire );

		return null === $rule ? '' : Override::chiave( $rule );
	}

	/**
	 * Le chiavi che compaiono piu di una volta in un elenco.
	 *
	 * Due regole con la stessa chiave sono la stessa zona detta due volte, e
	 * in un delta non si distinguerebbero: la seconda coprirebbe la prima in
	 * silenzio. Il generatore le segnala invece di scegliere da solo quale
	 * vince.
	 *
	 * @param array $regole Regole nel formato del filo.
	 * @return array<string,int> Chiave => quante volte.
	 */
	public static function collisioni( array $regole ) {
		$conta = array();

		foreach ( $regole as $wire ) {
			$chiave = self::chiave( (array) $wire );

			if ( '' === $chiave ) {
				continue;
			}

			$conta[ $chiave ] = ( $conta[ $chiave ] ?? 0 ) + 1;
		}

		return array_filter(
			$conta,
			static function ( $quante ) {
				return $quante > 1;
			}
		);
	}

	/**
	 * La differenza fra due elenchi di regole.
	 *
	 * @param array $prima Regole della versione vecchia.
	 * @param array $dopo  Regole della versione nuova.
	 * @return array{added:array,updated:array,removed:array,changelog:array}
	 */
	public static function diff( array $prima, array $dopo ) {
		$vecchie = self::per_chiave( $prima );
		$nuove   = self::per_chiave( $dopo );

		$added   = array();
		$updated = array();
		$fascia  = 0;

		foreach ( $nuove as $chiave => $voce ) {
			if ( ! isset( $vecchie[ $chiave ] ) ) {
				$added[] = $voce['wire'];
				continue;
			}

			// Il confronto e sulla riga **normalizzata**, non sul JSON del
			// filo: due regole identiche scritte con le chiavi in ordine
			// diverso, o con un campo vuoto presente da una parte e assente
			// dall'altra, sono la stessa regola e non devono comparire fra le
			// modifiche.
			if ( $vecchie[ $chiave ]['rule'] === $voce['rule'] ) {
				continue;
			}

			$updated[] = $voce['wire'];

			if ( ( $vecchie[ $chiave ]['rule']['tier'] ?? 0 ) !== ( $voce['rule']['tier'] ?? 0 ) ) {
				++$fascia;
			}
		}

		$removed = array_values( array_diff( array_keys( $vecchie ), array_keys( $nuove ) ) );

		return array(
			'added'     => $added,
			'updated'   => $updated,
			'removed'   => $removed,
			'changelog' => array(
				'added'      => count( $added ),
				'updated'    => count( $updated ),
				'removed'    => count( $removed ),
				'tier'       => $fascia,
				'summary_it' => self::riassunto_it( count( $added ), count( $updated ), count( $removed ), $fascia ),
			),
		);
	}

	/**
	 * La frase del changelog, in italiano.
	 *
	 * Sta nel payload perche il contratto la chiede li (`summary_it`) e perche
	 * si genera offline, dove non c'e nessuna lingua dell'utente da
	 * rispettare. **Il pannello non la mostra**: le stringhe visibili del
	 * plugin sono in inglese e tradotte in `languages/`, quindi la frase che
	 * legge il merchant la compone il plugin coi suoi `_n()`. Questa serve a
	 * noi, nei file e nei log, e a un changelog pubblico in italiano.
	 *
	 * @param int $added   Aggiunte.
	 * @param int $updated Modificate.
	 * @param int $removed Rimosse.
	 * @param int $fascia  Quante delle modificate hanno cambiato fascia.
	 * @return string
	 */
	public static function riassunto_it( $added, $updated, $removed, $fascia = 0 ) {
		$pezzi = array();

		if ( $added > 0 ) {
			$pezzi[] = 1 === $added ? '1 zona aggiunta' : $added . ' zone aggiunte';
		}

		if ( $updated > 0 ) {
			$voce = 1 === $updated ? '1 zona modificata' : $updated . ' zone modificate';

			// Il cambio di fascia e la sola modifica che il negozio sente nel
			// carrello: se c'e, si dice.
			if ( $fascia > 0 ) {
				$voce .= 1 === $fascia ? ', di cui 1 di fascia' : ', di cui ' . $fascia . ' di fascia';
			}

			$pezzi[] = $voce;
		}

		if ( $removed > 0 ) {
			$pezzi[] = 1 === $removed ? '1 zona rimossa' : $removed . ' zone rimosse';
		}

		return empty( $pezzi ) ? 'Nessuna modifica' : implode( ', ', $pezzi );
	}

	/**
	 * Un payload delta e utilizzabile?
	 *
	 * Severa di proposito: un delta applicato a meta e peggio di un delta
	 * rifiutato, perche il secondo si ripiega sul file intero e il primo
	 * lascia il dataset in uno stato che nessuno ha mai previsto.
	 *
	 * @param array $payload Payload letto dal server.
	 * @return array|null Payload normalizzato, o null se non va.
	 */
	public static function valida( array $payload ) {
		foreach ( array( 'slug', 'version', 'from_checksum', 'checksum' ) as $campo ) {
			if ( ! isset( $payload[ $campo ] ) || ! is_string( $payload[ $campo ] ) || '' === $payload[ $campo ] ) {
				return null;
			}
		}

		if ( self::FORMATO !== ( $payload['format'] ?? '' ) ) {
			return null;
		}

		// Un delta che porta dalla versione X alla versione X non vuol dire
		// niente: o il server ha sbagliato a generarlo, o noi a chiederlo.
		if ( $payload['from_checksum'] === $payload['checksum'] ) {
			return null;
		}

		foreach ( array( 'added', 'updated', 'removed' ) as $campo ) {
			if ( isset( $payload[ $campo ] ) && ! is_array( $payload[ $campo ] ) ) {
				return null;
			}
		}

		$removed = array();

		foreach ( (array) ( $payload['removed'] ?? array() ) as $chiave ) {
			// Le chiavi sono stringhe: un elenco di regole intere al posto
			// delle chiavi vorrebbe dire che il server parla un'altra lingua.
			if ( ! is_string( $chiave ) || '' === $chiave ) {
				return null;
			}

			$removed[] = $chiave;
		}

		return array(
			'slug'          => (string) $payload['slug'],
			'version'       => (string) $payload['version'],
			'from_checksum' => (string) $payload['from_checksum'],
			'checksum'      => (string) $payload['checksum'],
			'format'        => self::FORMATO,
			'added'         => array_values( (array) ( $payload['added'] ?? array() ) ),
			'updated'       => array_values( (array) ( $payload['updated'] ?? array() ) ),
			'removed'       => $removed,
			'changelog'     => (array) ( $payload['changelog'] ?? array() ),
		);
	}

	/**
	 * Indicizza un elenco di regole per chiave di zona.
	 *
	 * @param array $regole Regole nel formato del filo.
	 * @return array<string,array{wire:array,rule:array}>
	 */
	private static function per_chiave( array $regole ) {
		$out = array();

		foreach ( $regole as $wire ) {
			$wire = (array) $wire;
			$rule = Rule::sanitize( $wire );

			if ( null === $rule ) {
				continue;
			}

			// L'ultima vince, ed e segnalata da `collisioni()`: meglio un
			// comportamento dichiarato che un `array_merge` che decide da solo.
			$out[ Override::chiave( $rule ) ] = array(
				'wire' => $wire,
				'rule' => $rule,
			);
		}

		return $out;
	}
}
