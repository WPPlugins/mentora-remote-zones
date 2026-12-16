<?php
/**
 * Gli ordini che la free non ha potuto valutare.
 *
 * L'invito alla Pro e **il numero vero del negozio**, non un banner: «3
 * ordini verso Spagna, Grecia e Svizzera non sono stati valutati». Se quel
 * numero e zero non si dice niente, perche a quel merchant la Pro non serve.
 *
  * In checkout non succede nulla di diverso: dove il plugin non sa
  * dire niente, tace, e un ordine che non ha potuto valutare **non
  * prende una fascia**.
 *
 * Il conteggio parte da quando il plugin e attivo: non si inventa niente
 * sugli ordini di prima, perche di quelli non sappiamo se fossero zone
 * remote.
 *
 * @package Mentora\RemoteZones
 */

namespace Mentora\RemoteZones;

defined( 'ABSPATH' ) || exit;

/**
 * Gli ordini che la versione gratuita non ha valutato.
 */
class Upsell {

	/** Dove sta il conteggio: paese => quanti ordini. */
	private const OPZIONE = 'mrzones_ordini_non_valutati';

	/** Quanti paesi si nominano prima di dire «e altri». */
	private const PAESI_NOMINATI = 3;

	/**
	 * Registra un ordine verso un paese fuori dal perimetro.
	 *
	 * Chiamata una volta per ordine, alla creazione. Sull'ordine resta anche
	 * una meta: il conteggio e un totale, la meta dice **quale** ordine, e
	 * senza di quella fra sei mesi nessuno saprebbe ricostruire il numero.
	 *
	 * @param \WC_Order $order   Ordine.
	 * @param string    $country Paese della destinazione.
	 * @return void
	 */
	public static function record( $order, $country ) {
		$country = strtoupper( (string) $country );

		if ( ! preg_match( '/^[A-Z]{2}$/', $country ) ) {
			return;
		}

		$order->update_meta_data( '_mrz_unrated_country', $country );

		$conteggio             = self::conteggio();
		$conteggio[ $country ] = (int) ( $conteggio[ $country ] ?? 0 ) + 1;

		update_option( self::OPZIONE, $conteggio, false );
	}

	/**
	 * Il conteggio grezzo: paese => ordini.
	 *
	 * @return array
	 */
	public static function conteggio() {
		$valore = get_option( self::OPZIONE, array() );

		return is_array( $valore ) ? $valore : array();
	}

	/**
	 * Quanti ordini in tutto.
	 *
	 * @return int
	 */
	public static function totale() {
		return (int) array_sum( self::conteggio() );
	}

	/**
	 * La frase da mostrare, oppure stringa vuota se non c'e niente da dire.
	 *
	 * Vuota in tre casi: piano Pro attivo (il perimetro e gia il mondo),
	 * nessun ordine fuori perimetro, nessun paese riconoscibile.
	 *
	 * @return string
	 */
	public static function message() {

		$conteggio = self::conteggio();
		$totale    = (int) array_sum( $conteggio );

		if ( $totale < 1 ) {
			return '';
		}

		arsort( $conteggio );

		$codici  = array_keys( $conteggio );
		$nomi    = self::nomi( array_slice( $codici, 0, self::PAESI_NOMINATI ) );
		$restano = count( $codici ) - count( $nomi );

		if ( ! $nomi ) {
			return '';
		}

		$elenco = implode( ', ', $nomi );

		if ( $restano > 0 ) {
			$elenco = sprintf(
				/* translators: 1: list of country names, 2: how many more countries. */
				_n( '%1$s and %2$d more country', '%1$s and %2$d more countries', $restano, 'mentora-remote-zones' ),
				$elenco,
				$restano
			);
		}

		return sprintf(
			/* translators: 1: number of orders, 2: list of country names. */
			_n(
				'%1$d order to %2$s was not evaluated: worldwide coverage comes with Pro.',
				'%1$d orders to %2$s were not evaluated: worldwide coverage comes with Pro.',
				$totale,
				'mentora-remote-zones'
			),
			$totale,
			$elenco
		);
	}

	/**
	 * Da codici ISO a nomi leggibili, chiedendoli a WooCommerce.
	 *
	 * @param array $codici Codici ISO.
	 * @return array
	 */
	private static function nomi( array $codici ) {
		$elenco = function_exists( 'WC' ) && WC()->countries ? WC()->countries->get_countries() : array();
		$nomi   = array();

		foreach ( $codici as $codice ) {
			$nomi[] = isset( $elenco[ $codice ] ) ? $elenco[ $codice ] : $codice;
		}

		return $nomi;
	}

	/**
	 * Azzera il conteggio.
	 *
	 * Serve dopo l'attivazione della Pro: tenere in vista i vecchi mancati
	 * quando ormai sono coperti sarebbe insistere su una cosa gia comprata.
	 *
	 * @return void
	 */
	public static function reset() {
		delete_option( self::OPZIONE );
	}
}
