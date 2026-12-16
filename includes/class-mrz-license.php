<?php
/**
 * Il paese del negozio, e due domande a cui risponde qualcun altro.
 *
  * **Qui dentro non si decide piu niente** (27/11, `remote-zones#333`).
  * Questa classe diceva «free o pro» e da li ricavava il perimetro;
  * adesso espone due filtri e tiene l'unica cosa che e sua davvero, il
  * paese base.
 *
 * @package Mentora\RemoteZones
 */

namespace Mentora\RemoteZones;

defined( 'ABSPATH' ) || exit;

/**
 * Il paese del negozio, e le due domande sul perimetro.
 */
class License {

	/**
	 * Questo sito ha il Pro?
	 *
	 * **Qui non c'e nessun controllo di licenza, ed e voluto** (27/11,
	 * `remote-zones#333`). Fino al 26/11 questa funzione chiamava l'SDK di
	 * Freemius e decideva; adesso **chiede e basta**, e chi sa rispondere sta
	 * esiste. Li dentro la risposta e sempre «no», e niente la puo cambiare
	 * perche non c'e niente che decida.
	 *
	 * ⓘ Cosa ne resta nel gratuito: l'etichetta «Free version» e la frase che
	 * dice quale prodotto a parte contiene il resto. Dire quello la linea
	 * guida lo permette — «Your plugin may point out which features are
	 * available through a separated plugin».
	 *
	 * @return bool
	 */
	public static function is_pro() {
		/**
		 * Il piano di questo sito.
		 *
		 * Lo aggancia il pacchetto Pro: l'SDK a priorita 5, il ponte del
		 * fornitore `mentora` a 10 (`remote-zones#52`). Nel gratuito non lo
		 * aggancia nessuno.
		 *
		 * ⚠️ Chi lo forza da un tema **non sblocca niente**: misurato il
		 * 24/11 su un sito nuovo (`remote-zones#308`), e da oggi vale a
		 * maggior ragione, perche nel gratuito non c'e piu nemmeno un
		 * perimetro da riaprire.
		 *
		 * @param bool $is_pro Falso finche qualcuno non dice altro.
		 */
		return (bool) apply_filters( 'mrzones_is_pro', false );
	}

	/**
	 * Paese base del negozio.
	 *
	 * WooCommerce salva "IT:IM": a noi serve solo la parte prima dei due punti.
	 *
	 * @return string Codice ISO a due lettere, maiuscolo.
	 */
	public static function base_country() {
		$raw = (string) get_option( 'woocommerce_default_country', '' );
		$cc  = strtoupper( substr( $raw, 0, 2 ) );

		return preg_match( '/^[A-Z]{2}$/', $cc ) ? $cc : '';
	}
}
