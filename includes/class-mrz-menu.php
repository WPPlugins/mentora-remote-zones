<?php
/**
 * Il menu «Mentora», condiviso da tutti i plugin della linea.
 *
 * **Questa e la ricetta, ed e fatta per essere copiata.** Quello che cambia
 * da un plugin all'altro sono tre cose sole: lo slug della pagina, la
 * capacita, e il titolo della voce. Tutto il resto vale uguale per Booking,
 * Table, Accessibility e Maps.
 *
 * **Perche esiste.** Il pannello stava sotto il menu di WooCommerce, e un
 * sottomenu di un padre che l'utente non vede **sparisce**: per arrivarci
 * servivano `view_admin_dashboard` e `edit_others_shop_orders`, e il secondo
 * non e lettura ma **modifica** — apre e cambia gli ordini di tutti i clienti
 * del negozio. Dare quello a chi deve solo scegliere le isole col supplemento
 * non e un accesso «che tocca quel plugin e nient'altro».
 *
 * @package Mentora\RemoteZones
 */

namespace Mentora\RemoteZones;

defined( 'ABSPATH' ) || exit;

/**
 * Il menu di primo livello condiviso, e la scorciatoia in wp-admin.
 */
class Menu {

	/** Lo slug del menu padre. Uguale in tutti i plugin Mentora. */
	public const PADRE = 'mentora';

	/** Dove si raccolgono le voci dichiarate dai plugin. */
	public const REGISTRO = 'mentora_menu_voci';

	/**
	 * Le capacita con cui questo plugin fa entrare in wp-admin.
	 *
	 * @var string[]
	 */
	private static $capacita = array();

	/**
	 * Aggancia la ricetta.
	 *
	 * @param string ...$capacita Le capacita che danno accesso ai pannelli di questo plugin.
	 * @return void
	 */
	public static function ganci( ...$capacita ) {
		self::$capacita = $capacita;

		// **Priorita 9, e non 10.** Tutte le dichiarazioni dei plugin stanno a
		// priorita 5: cosi chi costruisce vede l'elenco completo senza che i
		// plugin debbano sapere l'uno dell'altro. A 10 restano le voci che
		// ogni plugin aggiunge altrove, come la scorciatoia sotto WooCommerce.
		add_action( 'admin_menu', array( __CLASS__, 'costruisci' ), 9 );

		// WooCommerce chiude wp-admin a chi non ha `edit_posts`,
		// `manage_woocommerce` o `view_admin_dashboard`, e rimbalza su
		// `/my-account/`. Questo e il loro gancio pubblico e documentato: chi
		// puo aprire un nostro pannello entra. Se un giorno cambia nome torna
		// il rimbalzo, non un errore fatale — ed e per questo che si usa
		// questo e non una pezza nel loro codice.
		add_filter( 'woocommerce_prevent_admin_access', array( __CLASS__, 'lascia_entrare' ) );
	}

	/**
	 * Dichiara una voce. La chiama ogni plugin su `admin_menu` priorita 5.
	 *
	 * @param array $voce pagina, cap, titolo, render.
	 * @return void
	 */
	public static function dichiara( array $voce ) {
		$GLOBALS[ self::REGISTRO ][] = $voce;
	}

	/**
	 * Costruisce il padre e tutti i figli dichiarati.
	 *
	 * **La capacita del padre e una proprieta dell'utente, non del plugin**:
	 * e quella del primo pannello Mentora che l'utente corrente puo davvero
	 * aprire. Se non ne puo aprire nessuno, il menu **non si registra**.
	 *
	 * E cosi che si esce dalla trappola senza inventare nomi nuovi: `read` ce
	 * l'hanno tutti e mostrerebbe «Mentora» a ogni iscritto; la capacita di
	 * un plugin solo farebbe sparire il menu a chi su quel sito ne ha un
	 * altro; e una capacita nuova finirebbe **nei ruoli dentro il database
	 * dei clienti**, cioe in una migrazione il giorno che si cambia idea.
	 *
	 * @return void
	 */
	public static function costruisci() {
		// L'ha gia costruito un altro plugin Mentora: `admin_page_hooks` e il
		// registro di WordPress dei menu di primo livello.
		if ( isset( $GLOBALS['admin_page_hooks'][ self::PADRE ] ) ) {
			return;
		}

		$voci = (array) ( $GLOBALS[ self::REGISTRO ] ?? array() );
		$cap  = '';

		foreach ( $voci as $voce ) {
			if ( current_user_can( $voce['cap'] ) ) {
				$cap = $voce['cap'];
				break;
			}
		}

		if ( '' === $cap ) {
			return;
		}

		add_menu_page(
			'Mentora',
			'Mentora',
			$cap,
			self::PADRE,
			'__return_null',
			'dashicons-screenoptions',
			56
		);

		foreach ( $voci as $voce ) {
			add_submenu_page(
				self::PADRE,
				$voce['titolo'],
				$voce['titolo'],
				$voce['cap'],
				$voce['pagina'],
				$voce['render']
			);
		}

		// WordPress aggiunge da solo un primo sottomenu che punta al padre, e
		// il padre non disegna niente: senza questa riga la prima voce di
		// «Mentora» sarebbe una pagina vuota.
		remove_submenu_page( self::PADRE, self::PADRE );
	}

	/**
	 * Chi puo aprire un nostro pannello entra in wp-admin.
	 *
	 * **Non si legge il registro qui dentro**, e il motivo e l'ordine:
	 * `woocommerce_prevent_admin_access` scatta su `admin_init`, che gira
	 * **prima** di `admin_menu`. A quel punto il registro e ancora vuoto, e
	 * un controllo fatto li direbbe sempre di no. Per questo le capacita
	 * arrivano da `ganci()`, al caricamento del plugin.
	 *
	 * @param bool $vieta Quello che ha deciso WooCommerce.
	 * @return bool
	 */
	public static function lascia_entrare( $vieta ) {
		if ( ! $vieta ) {
			return $vieta;
		}

		foreach ( self::$capacita as $cap ) {
			if ( current_user_can( $cap ) ) {
				return false;
			}
		}

		return $vieta;
	}
}
