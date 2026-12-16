<?php
/**
 * Chi puo guardare e chi puo scrivere.
 *
 * Due capacita nostre, concesse a runtime a chi ha gia `manage_woocommerce`.
 * Servono a un'agenzia che vuole dare al cliente un accesso che tocca questo
 * plugin e nient'altro, e servono alla demo, che fa entrare il visitatore con
 * un ruolo ridotto.
 *
 * @package Mentora\RemoteZones
 */

namespace Mentora\RemoteZones;

defined( 'ABSPATH' ) || exit;

/**
 * Le capacita del plugin.
 */
class Caps {

	/** Guardare il pannello e provare un indirizzo. */
	public const GESTISCI = 'mentora_remote_zones_manage';

	/** Scrivere: fasce, regole, esclusioni, impostazioni, «Aggiorna ora». */
	public const MODIFICA = 'mentora_remote_zones_edit_rules';

	/**
	 * Aggancia il filtro.
	 *
	 * @return void
	 */
	public static function ganci() {
		add_filter( 'user_has_cap', array( __CLASS__, 'concedi' ) );
	}

	/**
	 * Concede le due capacita a chi amministra il negozio.
	 *
	 * **Non si scrivono nei ruoli con `add_cap()`**, e non e una scorciatoia:
	 * i ruoli stanno in `wp_user_roles`, che e un'opzione di WordPress e non
	 * nostra. Non potremmo cancellarla alla disinstallazione, solo
	 * correggerla, e un `remove_cap()` dimenticato lascerebbe un residuo che
	 * il nostro test non vede nemmeno — cerca le righe `mrz_`. Concedere qui
	 * non scrive niente, quindi non c'e niente da togliere.
	 *
	 * E tiene aperta la porta a chi la usava ieri: un negozio che aggiorna
	 * copiando i file, senza far partire l'hook di attivazione, non perde il
	 * pannello.
	 *
	 * @param array<string,bool> $caps Le capacita dell'utente.
	 * @return array<string,bool>
	 */
	public static function concedi( $caps ) {
		if ( empty( $caps['manage_woocommerce'] ) ) {
			return $caps;
		}

		// Si concede, non si impone: una capacita gia decisa — vera o falsa —
		// resta come l'ha messa chi l'ha messa. E cosi che la demo puo dare
		// il pannello a un ruolo ridotto, e che un'agenzia puo togliere.
		foreach ( array( self::GESTISCI, self::MODIFICA ) as $cap ) {
			if ( ! isset( $caps[ $cap ] ) ) {
				$caps[ $cap ] = true;
			}
		}

		return $caps;
	}
}
