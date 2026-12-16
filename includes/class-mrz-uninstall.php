<?php
/**
 * La pulizia della disinstallazione, in un posto solo.
 *
 * @package Mentora\RemoteZones
 */

namespace Mentora\RemoteZones;

defined( 'ABSPATH' ) || exit;

/**
 * Toglie dal sito tutto quello che il plugin ha scritto.
 *
 * **Perche sta qui e non in `uninstall.php`.** I due pacchetti arrivano alla
 * disinstallazione da due strade diverse, e questa classe e il punto in cui si
 * ricongiungono:
 *
 * - il **gratuito** ha `uninstall.php`, che e la forma che wordpress.org si
 *   aspetta, e da li chiama `pulisci()`;
 * - il **Pro** quel file non ce l'ha — Freemius rifiuta il pacchetto se c'e —
 *   e chiama `pulisci()` dal gancio `after_uninstall` dell'SDK.
 *
 * E non e un capriccio di Freemius: `uninstall_plugin()` nel nucleo di
 * WordPress, se trova `uninstall.php`, lo include e **torna**, dopo aver tolto
 * dall'opzione `uninstall_plugins` il gancio che qualcun altro aveva
 * registrato. Con il nostro file al suo posto, la pulizia di Freemius non
 * girava mai.
 *
 * ⚠️ **Deve bastare a se stessa.** Alla disinstallazione WordPress carica un
 * file solo: `uninstall.php` nel primo caso, il file principale del plugin nel
 * secondo. Niente qui dentro puo dare per scontato che il resto del plugin sia
 * caricato — per questo i nomi delle tabelle si compongono a mano invece di
 * passare da `Install::table()`.
 */
class Uninstall {

	/**
	 * Le tabelle nostre, senza il prefisso del sito.
	 *
	 * @var string[]
	 */
	private const TABELLE = array( 'rules', 'datasets', 'city_aliases', 'tiers', 'log', 'overrides' );

	/**
	 * Cancella tabelle, opzioni, transient ed eventi.
	 *
	 * @return void
	 */
	public static function pulisci() {
		global $wpdb;

		foreach ( self::TABELLE as $nome ) {
			$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own table; WordPress has no API for it, and hot reads are cached in a transient
				$wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'mrzones_' . $nome )
			);
		}

		// L'elenco a mano **non si fida di se stesso**: la scopa qui sotto
		// prende qualsiasi opzione che cominci per `mrz_`, comprese quelle che
		// un domani qualcuno aggiungera senza ricordarsi di questo file.
		// `mrzones_changelog` mancava dall'elenco fino all'1/11, e l'elenco
		// sembrava completo.
		$opzioni = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own table; WordPress has no API for it, and hot reads are cached in a transient
			$wpdb->prepare(
				"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the interpolated part is a table name or a placeholder list built in code, never from input
				$wpdb->esc_like( 'mrzones_' ) . '%'
			)
		);

		foreach ( (array) $opzioni as $opzione ) {
			delete_option( $opzione );
		}

		// I transient stanno in **due** righe, `_transient_X` e
		// `_transient_timeout_X`: cercare solo la prima lascia indietro la
		// seconda. Erano cinque, l'1/11, e sopravvivevano alla
		// disinstallazione.
		$transient = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own table; WordPress has no API for it, and hot reads are cached in a transient
			$wpdb->prepare(
				"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the interpolated part is a table name or a placeholder list built in code, never from input
				$wpdb->esc_like( '_transient_mrzones_' ) . '%',
				$wpdb->esc_like( '_transient_timeout_mrzones_' ) . '%'
			)
		);

		foreach ( (array) $transient as $chiave ) {
			// `delete_option()` sulla riga esatta, non `delete_transient()`:
			// quest'ultima cancella la scadenza **solo se** e riuscita a
			// cancellare il valore, quindi una sveglia rimasta sola le sfugge.
			delete_option( (string) $chiave );
		}

		wp_clear_scheduled_hook( 'mrzones_refresh_base_country' );

		// `mrz_weekly_sync` era un evento wp_cron della prima ora, senza
		// nessuno che lo ascoltasse: si toglie dalle installazioni che ce
		// l'hanno ancora.
		wp_clear_scheduled_hook( 'mrz_weekly_sync' );

		// La sincronizzazione settimanale sta su **Action Scheduler**, che
		// `wp_clear_scheduled_hook()` non tocca: sono tabelle diverse. Di
		// solito l'ha gia cancellata la disattivazione, che WordPress esegue
		// prima di arrivare qui — ma «di solito» non e «sempre», e un'azione
		// ricorrente rimasta in tabella scrive un errore ogni settimana senza
		// che nessuno sappia di cosa si tratti.
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( 'mrzones_sync_settimanale', array(), 'mentora-remote-zones' );
		}

		// **Il meta degli ordini resta, ed e voluto.** `_mrz_tier` e compagni
		// dicono perche quel cliente ha pagato quel supplemento. La riga di
		// costo nell'ordine la tiene WooCommerce e non sparisce togliendo il
		// plugin: cancellare il meta trasformerebbe un addebito spiegato in un
		// addebito inspiegato, dentro un documento contabile. Si toglie quello
		// che e nostro, non si riscrive lo storico del negozio.
	}
}
