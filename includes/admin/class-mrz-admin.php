<?php
/**
 * Pannello di amministrazione.
 *
 * Aspetto: skill mentora-plugin-ui (neumorfo). I token stanno in
 * assets/admin.css e non vanno duplicati qui.
 *
 * @package Mentora\RemoteZones
 */

namespace Mentora\RemoteZones\Admin;

use Mentora\RemoteZones\Caps;
use Mentora\RemoteZones\Menu;
use Mentora\RemoteZones\Importer;
use Mentora\RemoteZones\License;
use Mentora\RemoteZones\Matcher;
use Mentora\RemoteZones\Repository;
use Mentora\RemoteZones\Upsell;
use Mentora\RemoteZones\Client;
use Mentora\RemoteZones\Override;
use Mentora\RemoteZones\Sync;
use Mentora\RemoteZones\Verdict;

defined( 'ABSPATH' ) || exit;

/**
 * Il pannello: pagina, salvataggi e messaggi.
 */
class Admin {

	// **Pubblica**: la dichiara anche `Menu`, che registra la pagina sotto il
	// menu «Mentora». Lo slug non cambia, ed e voluto: le pagine dell'SDK di
	// Freemius prendono il nome dalla nostra, e cambiarlo le sposterebbe.
	public const PAGE   = 'mrzones-settings';
	private const NONCE = 'mrzones_save_settings';

	/**
	 * Le letture dal database.
	 *
	 * @var Repository
	 */
	private $repo;

	/**
	 * Prepara l'accesso ai dati.
	 */
	public function __construct() {
		$this->repo = new Repository();
	}

	/**
	 * Aggancia gli hook.
	 *
	 * @return void
	 */
	public function boot() {
		// Priorita 5: si **dichiara** soltanto. Il menu lo costruisce `Menu` a
		// priorita 9, quando tutte le dichiarazioni sono arrivate.
		add_action( 'admin_menu', array( $this, 'dichiara_voce' ), 5 );
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
		add_action( 'admin_post_mrzones_save', array( $this, 'handle_save' ) );
		add_action( 'admin_post_mrzones_retry_download', array( $this, 'handle_retry' ) );
		add_action( 'admin_post_mrzones_save_dati', array( $this, 'handle_save_dati' ) );
		add_action( 'admin_post_mrzones_import_csv', array( $this, 'handle_import_csv' ) );
		add_action( 'admin_post_mrzones_export_csv', array( $this, 'handle_export_csv' ) );
		add_action( 'admin_post_mrzones_esclusioni', array( $this, 'handle_esclusioni' ) );
		add_action( 'wp_ajax_mrzones_lookup', array( $this, 'ajax_lookup' ) );
		add_action( 'admin_notices', array( $this, 'upsell_notice' ) );
	}

	/**
	 * L'invito alla Pro, nella schermata degli ordini.
	 *
	 * Li e dove ha senso: il merchant sta guardando proprio gli ordini di cui
	 * parla la frase. Nel nostro pannello compare lo stesso avviso, perche
	 * chi apre le impostazioni del plugin sta cercando esattamente questo.
	 *
	 * Niente se il numero e zero: un invito che non si appoggia a un fatto e
	 * un banner, e i banner si imparano a non leggere.
	 *
	 * @return void
	 */
	public function upsell_notice() {
		$schermo = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$id      = $schermo ? (string) $schermo->id : '';

		// HPOS e tabella classica hanno due id diversi.
		if ( 'woocommerce_page_wc-orders' !== $id && 'edit-shop_order' !== $id ) {
			return;
		}

		$messaggio = Upsell::message();

		if ( '' === $messaggio ) {
			return;
		}

		printf(
			'<div class="notice notice-info"><p>%s</p></div>',
			esc_html( $messaggio )
		);
	}

	/**
	 * Un download fallito, detto a chi vende scarpe.
	 *
	 * Finora il pannello mostrava il testo grezzo di WordPress. Per un
	 * problema di certificato il merchant leggeva «SSL certificate problem:
	 * unable to get local issuer certificate»: non gli dice cosa fare, e
	 * sembra colpa sua. Vale per qualunque causa, non solo per il
	 * certificato — un proxy aziendale, un CA bundle vecchio dell'hosting,
	 * la data di sistema sbagliata finiscono tutte li.
	 *
	 * Il testo tecnico non si butta: resta sotto, richiudibile, per chi deve
	 * aprire una segnalazione.
	 *
	 * @param array $status Esito salvato dall'importer.
	 * @return string Frase da mostrare.
	 */
	public static function spiega_errore( array $status ) {
		$codice = (string) ( $status['code'] ?? '' );
		$grezzo = (string) ( $status['message'] ?? '' );

		if ( 'mrz_no_base_country' === $codice ) {
			return __( 'WooCommerce does not know which country your shop is in yet. Set it in WooCommerce settings, then download again.', 'mentora-remote-zones' );
		}

		if ( 0 === strpos( $codice, 'mrz_http_' ) ) {
			return __( 'Our server answered with an error. It is on our side, not yours: try again in a few minutes.', 'mentora-remote-zones' );
		}

		if ( 'mrz_bad_json' === $codice ) {
			return __( 'The answer from our server could not be read. Try again in a few minutes.', 'mentora-remote-zones' );
		}

		// Un errore di rete di WordPress: dentro ci sono SSL, DNS, timeout.
		if ( false !== stripos( $grezzo, 'ssl' ) || false !== stripos( $grezzo, 'certificate' ) ) {
			return __( 'Your server could not open a secure connection to ours. It usually means an out-of-date certificate store on your hosting, or a company proxy in the way: your hosting support will know. The data can also be imported from a CSV file.', 'mentora-remote-zones' );
		}

		return __( 'We could not reach our server from your site. It may be a temporary network problem, or your hosting blocking outgoing connections: try again, and if it keeps failing ask your hosting support.', 'mentora-remote-zones' );
	}

	/**
	 * Lo stato della licenza, detto a chi vende scarpe.
	 *
	 * **La frase la compone il pannello, non la classe**, ed e la lezione di
	 * STEP-21: `Verdict` non conosce il dominio di testo e non puo chiamare
	 * `__()`, quindi restituisce un **codice** e qui si traduce. Una frase
	 * italiana che venisse da dentro una classe pura non sarebbe traducibile
	 * da nessuno.
	 *
	 * La cosa che va detta in tutti i casi, e che si ripete di proposito:
	 * **non e stato cancellato niente**. Un merchant che legge «licenza
	 * scaduta» pensa prima di tutto di aver perso i dati, e il reclamo arriva
	 * prima della domanda.
	 *
	 * @return array{tono:string,testo:string,giorni:int}|null Null se non c'e niente da dire.
	 */
	public static function spiega_licenza() {
		if ( ! class_exists( '\\Mentora\\RemoteZones\\Verdict' ) ) {
			return null;
		}

		$stato = Verdict::stato();

		if ( '' === (string) $stato['chiave'] ) {
			return array(
				'tono'   => 'avviso',
				'testo'  => __( 'No licence has been activated on this site yet. Everything you already have keeps working, but no new data will arrive until you activate it.', 'mentora-remote-zones' ),
				'giorni' => 0,
			);
		}

		switch ( (string) $stato['stato'] ) {
			case 'active':
				return null;

			case 'unreachable':
				$giorni = Verdict::tregua_rimasta();

				// Fuori tregua non si dice «ancora N giorni»: si dice che e
				// finita. Zero giorni e lo stesso caso di una scadenza.
				if ( $giorni > 0 ) {
					return array(
						'tono'   => 'avviso',
						'testo'  => sprintf(
							/* translators: %d: number of days the plugin keeps working while the licence server cannot be reached. */
							_n(
								'We could not reach the licence server. Everything keeps working normally for %d more day while we keep trying.',
								'We could not reach the licence server. Everything keeps working normally for %d more days while we keep trying.',
								$giorni,
								'mentora-remote-zones'
							),
							$giorni
						),
						'giorni' => $giorni,
					);
				}

				return array(
					'tono'   => 'errore',
					'testo'  => __( 'The licence server has not answered for two weeks, so new data is on hold. Nothing has been removed: the zones you already have keep working, and the cart is unaffected.', 'mentora-remote-zones' ),
					'giorni' => 0,
				);

			case 'expired':
				return array(
					'tono'   => 'errore',
					'testo'  => __( 'Your licence has expired. The zones you already have keep working and nothing has been removed, but no new data will arrive until it is renewed.', 'mentora-remote-zones' ),
					'giorni' => 0,
				);

			case 'invalid':
				return array(
					'tono'   => 'errore',
					'testo'  => __( 'This licence was not recognised. The zones you already have keep working and nothing has been removed, but no new data will arrive until it is sorted out.', 'mentora-remote-zones' ),
					'giorni' => 0,
				);
		}

		return null;
	}

	/**
	 * Quale scheda aprire.
	 *
	 * La decide il server e non JavaScript: chi arriva da un filtro deve
	 * trovarsi gia sulla scheda giusta, anche se lo script non parte.
	 *
	 * @return string
	 */
	private function tab_attiva() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the nonce is verified by check_admin_referer() before this point
		$richiesta = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '';

		return in_array( $richiesta, array( 'fasce', 'zone', 'prova' ), true ) ? $richiesta : 'fasce';
	}

	/**
	 * Cosa fa scattare una regola, detto in italiano.
	 *
	 * Il motore ha otto modi di riconoscere una destinazione e nessuno di
	 * questi e un nome: sono valori di confronto. La tabella deve dire al
	 * merchant **perche** quella riga esiste, se no e un elenco di codici.
	 *
	 * Per `postcode_regex` non c'e niente da mostrare — un'espressione
	 * regolare non si spiega a chi vende scarpe — e si ripiega sul nome
	 * leggibile, che per quelle righe e scritto apposta («Canada rurale»).
	 *
	 * @param array $rule Riga della tabella regole.
	 * @return array testo, e se e un CAP vero o una spiegazione.
	 */
	public static function descrivi_match( array $rule ) {
		$tipo = (string) ( $rule['match_type'] ?? '' );

		switch ( $tipo ) {
			case 'postcode':
				return array( (string) $rule['postcode_norm'], true );

			case 'postcode_city':
				return array( (string) $rule['postcode_norm'], true );

			case 'postcode_range':
				return array(
					sprintf( '%s–%s', (string) $rule['postcode_from'], (string) $rule['postcode_to'] ),
					true,
				);

			case 'postcode_prefix':
				return array(
					sprintf(
						/* translators: %s: the first characters of a postcode. */
						__( 'starts with %s', 'mentora-remote-zones' ),
						(string) $rule['postcode_prefix']
					),
					false,
				);

			case 'region':
				return array(
					sprintf(
						/* translators: %s: state or region code. */
						__( 'region %s', 'mentora-remote-zones' ),
						(string) $rule['region_code']
					),
					false,
				);

			case 'country':
				return array( __( 'the whole country', 'mentora-remote-zones' ), false );

			case 'city':
				return array( __( 'by locality name', 'mentora-remote-zones' ), false );
		}

		return array( __( 'rural postcodes', 'mentora-remote-zones' ), false );
	}

	/**
	 * I filtri della scheda zone, letti dall'URL.
	 *
	 * Stanno nell'URL e non in una chiamata AJAX di proposito: cosi la
	 * schermata filtrata si puo mettere fra i preferiti, si torna indietro
	 * col tasto del browser, e funziona anche senza JavaScript.
	 *
	 * @return array
	 */
	private function zone_args() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- the nonce is verified by check_admin_referer() before this point
		return array(
			'country'   => isset( $_GET['zc'] ) ? strtoupper( substr( sanitize_text_field( wp_unslash( $_GET['zc'] ) ), 0, 2 ) ) : '',
			'search'    => isset( $_GET['zq'] ) ? sanitize_text_field( wp_unslash( $_GET['zq'] ) ) : '',
			'to_verify' => ! empty( $_GET['zv'] ),
			'page'      => isset( $_GET['zp'] ) ? max( 1, (int) $_GET['zp'] ) : 1,
		);
		// phpcs:enable
	}

	/**
	 * Voce di menu sotto WooCommerce.
	 *
	 * @return void
	 */
	public function dichiara_voce() {
		Menu::dichiara(
			array(
				'pagina' => self::PAGE,
				'cap'    => Caps::GESTISCI,
				'titolo' => __( 'Remote zones', 'mentora-remote-zones' ),
				'render' => array( $this, 'render' ),
			)
		);
	}

	/**
	 * La scorciatoia sotto WooCommerce: **stesso slug**, non una seconda pagina.
	 *
	 * Un indirizzo solo e due porte. Chi amministra il negozio lo trova dove
	 * se lo aspetta in un'estensione di WooCommerce; chi ha solo la nostra
	 * capacita passa dal menu «Mentora».
	 *
	 * @return void
	 */
	public function menu() {
		add_submenu_page(
			'woocommerce',
			__( 'Remote zones', 'mentora-remote-zones' ),
			__( 'Remote zones', 'mentora-remote-zones' ),
			Caps::GESTISCI,
			self::PAGE,
			array( $this, 'render' )
		);
	}

	/**
	 * Versione da mettere in coda all'URL di un file statico.
	 *
	 * In sviluppo e la data di modifica del file, non MRZONES_VERSION: con la
	 * versione del plugin l'URL non cambia mai, quindi il browser continua a
	 * servire il CSS vecchio e si modifica un colore senza vederne l'effetto.
	 * Succede davvero: durante STEP-04 un cambio di contrasto sembrava
	 * applicato guardando lo screenshot, mentre il browser aveva ancora il
	 * foglio di prima. In produzione resta MRZONES_VERSION, che e quello che si
	 * vuole per la cache dei visitatori.
	 *
	 * @param string $relativo Percorso del file dentro il plugin.
	 * @return string
	 */
	private static function asset_version( $relativo ) {
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			$file = MRZONES_PATH . $relativo;

			if ( file_exists( $file ) ) {
				return (string) filemtime( $file );
			}
		}

		return MRZONES_VERSION;
	}

	/**
	 * CSS e JS, solo sulla nostra pagina.
	 *
	 * @param string $hook Hook della schermata.
	 * @return void
	 */
	public function assets( $hook ) {
		// **`strpos` e non `===`, e non e una sciatteria.** Le schermate che
		// l'SDK di Freemius aggiunge prendono il nome dalla nostra: da
		// `mrzones-settings` nasce `mrz-settings-account`, che e la pagina della
		// licenza. Con un confronto esatto il foglio di stile non si
		// caricherebbe li, e quella pagina la vede **solo chi ha pagato** —
		// quindi il difetto non si vedrebbe mai in sviluppo, dove l'SDK non
		// c'e. Chi passa di qui a «sistemare» questa riga la rompe.
		if ( false === strpos( (string) $hook, self::PAGE ) ) {
			return;
		}

		wp_enqueue_style( 'mrzones-admin', MRZONES_URL . 'assets/admin.css', array(), self::asset_version( 'assets/admin.css' ) );
		wp_enqueue_script( 'mrzones-admin', MRZONES_URL . 'assets/admin.js', array(), self::asset_version( 'assets/admin.js' ), true );

		wp_localize_script(
			'mrzones-admin',
			'mrzonesAdmin',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'mrzones_lookup' ),
				'strings' => array(
					'noMatch'  => __( 'No remote zone', 'mentora-remote-zones' ),
					'ordinary' => __( 'Standard delivery', 'mentora-remote-zones' ),
					'error'    => __( 'Check failed. Please try again.', 'mentora-remote-zones' ),
					'tier'     => __( 'Tier', 'mentora-remote-zones' ),
					'disabled' => __( 'tier disabled', 'mentora-remote-zones' ),
				),
			)
		);
	}

	/**
	 * Disegna la pagina.
	 *
	 * @return void
	 */
	public function render() {

		if ( ! current_user_can( Caps::GESTISCI ) ) {
			// **403, non il 500 che `wp_die()` da di suo.** Un rifiuto di
			// permesso che risponde «errore del server» finisce fra i guasti
			// nei log dell'hosting, e chi li guarda cerca un difetto che non
			// c'e. Misurato il 3/11: erano 500 tutte e nove le porte.
			wp_die( esc_html__( 'You do not have permission to view this page.', 'mentora-remote-zones' ), '', array( 'response' => 403 ) );
		}

		$context = array(
			'tiers'               => $this->repo->tiers(),
			'stats'               => $this->repo->stats(),
			'is_pro'              => License::is_pro(),
			'base'                => License::base_country(),
			'status'              => get_option( Importer::STATUS_OPTION, array() ),
			'upsell'              => Upsell::message(),
			'zone'                => $this->repo->zones( $this->zone_args() ),
			'filtri'              => $this->zone_args(),
			'paesi'               => $this->repo->zone_countries(),
			'dataset'             => $this->repo->dataset_status(),
			'vettori_sovrapposti' => $this->repo->vettori_sovrapposti(),
			'orfane'              => Override::orfane(),
			'escluse'             => Override::quante(),
			'tab'                 => $this->tab_attiva(),
			// La copertura la disegna il pezzo Pro, che e anche l'unico che sa
			// se il merchant ha chiesto di restare in casa: qui non si chiede piu
			// niente al piano. Nel gratuito al suo posto resta una frase.
			'import'              => $this->esito_import(),
			'auto'                => Client::auto_consentito(),
			'licenza'             => self::spiega_licenza(),
			// Nel pacchetto gratuito la sincronizzazione non esiste proprio,
			// quindi non si chiede a una classe che non c'e: le due chiavi
			// restano, vuote, perche la vista non deve sapere chi manca.
			'changelog'           => class_exists( Sync::class ) ? Sync::changelog() : array(),
			'prossima'            => class_exists( Sync::class ) ? Sync::prossima() : 0,
			'page'                => self::PAGE,
			'nonce'               => self::NONCE,
			'currency'            => get_woocommerce_currency_symbol(),
		);

		include MRZONES_PATH . 'includes/admin/views/settings.php';
	}

	/**
	 * Salvataggio delle fasce.
	 *
	 * @return void
	 */
	public function handle_save() {
		if ( ! current_user_can( Caps::MODIFICA ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'mentora-remote-zones' ), '', array( 'response' => 403 ) );
		}

		check_admin_referer( self::NONCE );

		// `map_deep()` ripulisce **ogni foglia** dell'array, che qui e annidato
		// due volte: `tier[3][amount]`. Prima c'era un `phpcs:ignore` e la
		// pulizia arrivava piu avanti, un campo per volta — bastava, ma chi
		// rivede legge la riga d'ingresso, non le venti righe dopo. Togliere
		// la causa vale piu di qualunque giustificazione.
		$posted = isset( $_POST['tier'] ) ? map_deep( wp_unslash( $_POST['tier'] ), 'sanitize_text_field' ) : array();

		foreach ( (array) $posted as $tier => $values ) {
			$tier = (int) $tier;

			if ( $tier < 1 || $tier > 3 ) {
				continue;
			}

			$this->repo->save_tier(
				$tier,
				array(
					'is_enabled'     => empty( $values['is_enabled'] ) ? 0 : 1,
					'fee_type'       => in_array( $values['fee_type'] ?? '', array( 'fixed', 'per_kg', 'percent', 'fixed_plus_kg' ), true ) ? $values['fee_type'] : 'fixed',
					'amount'         => $this->to_decimal( $values['amount'] ?? 0 ),
					'amount_per_kg'  => $this->to_decimal( $values['amount_per_kg'] ?? 0 ),
					'percent'        => $this->to_decimal( $values['percent'] ?? 0 ),
					'free_over'      => '' === trim( (string) ( $values['free_over'] ?? '' ) ) ? null : $this->to_decimal( $values['free_over'] ),
					'block_checkout' => empty( $values['block_checkout'] ) ? 0 : 1,
					'is_taxable'     => empty( $values['is_taxable'] ) ? 0 : 1,
				)
			);
		}

		$this->repo->flush_cache();

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'  => self::PAGE,
					'saved' => 1,
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/** Dove si parcheggia l'esito di un import, fra il POST e la pagina dopo. */
	private const ESITO_IMPORT = 'mrzones_esito_import_';

	/**
	 * Salva le esclusioni della pagina, e le azioni in blocco.
	 *
	 * Le caselle arrivano solo per le righe **visibili**: la tabella e
	 * paginata, e se decidessimo guardando le sole spuntate toglieremmo le
	 * esclusioni di tutte le altre pagine a ogni salvataggio. Per questo
	 * viaggia anche l'elenco delle chiavi presenti: si decide su quelle, e il
	 * resto non si tocca.
	 *
	 * @return void
	 */
	public function handle_esclusioni() {
		if ( ! current_user_can( Caps::MODIFICA ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'mentora-remote-zones' ), '', array( 'response' => 403 ) );
		}

		check_admin_referer( 'mrzones_esclusioni' );

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- the nonce is verified by check_admin_referer() before this point
		$azione = isset( $_POST['azione'] ) ? sanitize_key( wp_unslash( $_POST['azione'] ) ) : 'pagina';

		if ( 'svuota' === $azione ) {
			// Non e Pro: togliere esclusioni morte e pulizia della roba del
			// merchant, non una funzione da vendere.
			foreach ( Override::orfane() as $o ) {
				Override::togli( $o['match_key'] );
			}
		} else {
			// Sono id di regole, cioe interi: si sanificano **qui**, al confine,
			// e non tre righe sotto dove per caso passano da un cast. Chi
			// legge il ciclo non deve ricostruire da solo che cosa e gia
			// pulito e cosa no.
			$presenti = isset( $_POST['presenti'] ) ? array_map( 'absint', (array) wp_unslash( $_POST['presenti'] ) ) : array();
			$spuntate = isset( $_POST['escludi'] ) ? array_map( 'absint', (array) wp_unslash( $_POST['escludi'] ) ) : array();
			$spuntate = array_flip( $spuntate );

			foreach ( $presenti as $id ) {
				$regola = $this->repo->rule( (int) $id );

				if ( ! $regola ) {
					continue;
				}

				if ( isset( $spuntate[ (int) $id ] ) ) {
					Override::aggiungi( $regola );
				} else {
					Override::togli( Override::chiave( $regola ) );
				}
			}
		}
		// phpcs:enable

		$this->repo->flush_cache();

		wp_safe_redirect( $this->torna_alle_zone() );
		exit;
	}

	/**
	 * L'URL della scheda zone, coi filtri che c'erano.
	 *
	 * @return string
	 */
	private function torna_alle_zone() {
		$qs = array(
			'page' => self::PAGE,
			'tab'  => 'zone',
		);

		$filtri = $this->zone_args();

		if ( '' !== $filtri['country'] ) {
			$qs['zc'] = $filtri['country'];
		}
		if ( '' !== $filtri['search'] ) {
			$qs['zq'] = $filtri['search'];
		}
		if ( $filtri['to_verify'] ) {
			$qs['zv'] = 1;
		}
		if ( $filtri['page'] > 1 ) {
			$qs['zp'] = $filtri['page'];
		}

		return add_query_arg( $qs, admin_url( 'admin.php' ) );
	}

	/**
	 * Carica un CSV di regole del merchant.
	 *
	 * Il file **non** viene spostato da nessuna parte: si legge dove PHP l'ha
	 * messo e poi sparisce da solo. Un CSV caricato da un utente non deve mai
	 * finire dentro `uploads/`, dove sarebbe raggiungibile da fuori.
	 *
	 * @return void
	 */
	public function handle_import_csv() {
		if ( ! current_user_can( Caps::MODIFICA ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'mentora-remote-zones' ), '', array( 'response' => 403 ) );
		}

		check_admin_referer( 'mrzones_import_csv' );

		$torna = add_query_arg(
			array(
				'page' => self::PAGE,
				'tab'  => 'zone',
			),
			admin_url( 'admin.php' )
		);

		// Dell'array di `$_FILES` si prendono **i tre campi che servono**, gia
		// ripuliti, invece dell'array intero con un `phpcs:disable` sopra: il
		// resto (`type`, `size`) non lo guardiamo, e `type` in particolare lo
		// dichiara il browser e non vuol dire niente.
		$file = array(
			'error'    => isset( $_FILES['mrz_csv']['error'] ) ? (int) $_FILES['mrz_csv']['error'] : UPLOAD_ERR_NO_FILE,
			'tmp_name' => isset( $_FILES['mrz_csv']['tmp_name'] ) ? sanitize_text_field( wp_unslash( $_FILES['mrz_csv']['tmp_name'] ) ) : '',
			'name'     => isset( $_FILES['mrz_csv']['name'] ) ? sanitize_file_name( wp_unslash( $_FILES['mrz_csv']['name'] ) ) : '',
		);

		if ( UPLOAD_ERR_OK !== $file['error'] || '' === $file['tmp_name'] ) {
			$this->ricorda_esito( array( 'errore' => __( 'No file arrived, or it was too large for this server.', 'mentora-remote-zones' ) ) );
			wp_safe_redirect( $torna );
			exit;
		}

		$percorso = (string) $file['tmp_name'];

		// Deve essere davvero un file appena caricato da PHP, non un percorso
		// qualunque arrivato nel POST.
		if ( ! is_uploaded_file( $percorso ) ) {
			$this->ricorda_esito( array( 'errore' => __( 'That upload did not look genuine.', 'mentora-remote-zones' ) ) );
			wp_safe_redirect( $torna );
			exit;
		}

		$nome       = $file['name'];
		$estensione = strtolower( (string) pathinfo( $nome, PATHINFO_EXTENSION ) );

		if ( ! in_array( $estensione, array( 'csv', 'txt' ), true ) ) {
			$this->ricorda_esito( array( 'errore' => __( 'Only .csv files, please.', 'mentora-remote-zones' ) ) );
			wp_safe_redirect( $torna );
			exit;
		}

		$scarti = array();
		$esito  = ( new Importer() )->import_csv( $percorso, $scarti );

		if ( is_wp_error( $esito ) ) {
			$this->ricorda_esito( array( 'errore' => $esito->get_error_message() ) );
			wp_safe_redirect( $torna );
			exit;
		}

		$esito['scarti']   = array_slice( $scarti, 0, 50 );
		$esito['scartate'] = count( $scarti );
		$esito['nome']     = $nome;

		$this->ricorda_esito( $esito );
		wp_safe_redirect( $torna );
		exit;
	}

	/**
	 * Manda giu un CSV delle regole.
	 *
	 * @return void
	 */
	public function handle_export_csv() {
		if ( ! current_user_can( Caps::GESTISCI ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'mentora-remote-zones' ), '', array( 'response' => 403 ) );
		}

		check_admin_referer( 'mrzones_export_csv' );

		// Le regole del merchant sono sue: escono sempre e intere, perche
		// fargliele pagare per riaverle sarebbe tenergli in ostaggio la sua
		// roba.
		$regole = $this->repo->rules_for_export();
		$nome   = sprintf( 'mentora-remote-zones-mie-regole-%s.csv', gmdate( 'Y-m-d' ) );

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=' . $nome );

		// phpcs:ignore WordPress.Security.EscapeOutput -- CSV download, not HTML: the header is text/csv and escaping here would corrupt the file
		echo \Mentora\RemoteZones\Csv::write( $regole );
		exit;
	}

	/**
	 * Parcheggia l'esito di un import per la pagina successiva.
	 *
	 * Per utente e non globale: due amministratori che caricano un file nello
	 * stesso momento non devono vedere l'esito dell'altro.
	 *
	 * @param array $esito Cosa e successo.
	 * @return void
	 */
	private function ricorda_esito( array $esito ) {
		set_transient( self::ESITO_IMPORT . get_current_user_id(), $esito, 2 * MINUTE_IN_SECONDS );
	}

	/**
	 * Riprende l'esito e lo cancella: si mostra una volta sola.
	 *
	 * @return array
	 */
	private function esito_import() {
		$chiave = self::ESITO_IMPORT . get_current_user_id();
		$esito  = get_transient( $chiave );

		if ( ! is_array( $esito ) ) {
			return array();
		}

		delete_transient( $chiave );

		return $esito;
	}

	/**
	 * Salva copertura e aggiornamento automatico.
	 *
	 * Sta in un form suo e non in quello delle fasce: sono due cose diverse
	 * — questa dice **dove** e **quando** il plugin lavora, quello dice
	 * quanto costa — e un unico pulsante «Salva» per entrambe farebbe
	 * credere che siano la stessa impostazione.
	 *
	 * @return void
	 */
	public function handle_save_dati() {
		if ( ! current_user_can( Caps::MODIFICA ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'mentora-remote-zones' ), '', array( 'response' => 403 ) );
		}

		check_admin_referer( 'mrzones_save_dati' );

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- the nonce is verified by check_admin_referer() before this point
		// La copertura la salva chi la disegna: il campo arriva solo dal pezzo
		// di pannello che sta fuori da questo pacchetto, e qui non c'e un ramo
		// che la rifiuti — non c'e proprio.
		do_action( 'mrzones_salva_copertura' );

		update_option( Client::OPZIONE_AUTO, empty( $_POST['auto'] ) ? 0 : 1, false );
		// phpcs:enable

		$this->repo->flush_cache();

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'  => self::PAGE,
					'saved' => 1,
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Nuovo tentativo di download del paese base.
	 *
	 * @return void
	 */
	public function handle_retry() {
		if ( ! current_user_can( Caps::MODIFICA ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'mentora-remote-zones' ), '', array( 'response' => 403 ) );
		}

		check_admin_referer( 'mrzones_retry' );

		/*
		  * **Qui si scarica il paese base, e basta**: e l'unica cosa che questo
		  * gestore fa, ed e quella che il pulsante «Aggiorna ora» chiede.
		 *
		 * Esplicito: l'ha chiesto il merchant, quindi vale anche con le
		 * chiamate automatiche spente.
		 */
		( new Importer() )->install_base_country( true, false );

		/*
		 * **Il risultato non viaggia nell'indirizzo, e prima lo faceva per
		 * finta.** Qui si redirigeva con `downloaded=1` o `failed=1`, e quei
		 * due parametri **non li leggeva nessuno** — in `settings.php` l'unico
		 * flag letto e `saved`. Erano un messaggio che sembrava esserci, ed e
		 * il motivo per cui `#314` l'ho prima raccontato come «il pannello
		 * dice che e andata bene» invece che come quello che e: silenzio.
		 *
		 * A dirlo e chi ha fatto il lavoro: `install_base_country()` scrive
		 * `mrzones_install_status`, quindi un fallimento accende il blocco
		 * d'avviso con il motivo e una riuscita mette la data accanto a
		 * «Downloaded»; il giro Pro lascia la sua riga nel changelog. Per
		 * questo l'esito di qui sopra non si guarda: e gia scritto dove il
		 * pannello lo va a prendere.
		 */
		wp_safe_redirect(
			add_query_arg(
				array(
					'page' => self::PAGE,
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Perche una riga del CSV e stata scartata, detto a chi vende scarpe.
	 *
	 * `Rule` restituisce un **codice**, non una frase: e una classe pura, non
	 * conosce WordPress e non puo chiamare `__()`. La frase sta qui, dove le
	 * stringhe sono inglesi e tradotte come tutte le altre.
	 *
	 * E i nomi dei campi che il merchant legge non sono quelli delle colonne:
	 * `city_norm` qui dentro si chiama «city». Prima il pannello diceva
	 * «postcode_city richiede la localita» quando mancava la **citta**, e chi
	 * leggeva andava a cercare la colonna sbagliata.
	 *
	 * @param array $errore Codice piu parametri, da `Rule::sanitize()`.
	 * @return string
	 */
	public static function spiega_scarto( $errore ) {
		$errore = (array) $errore;
		$codice = (string) ( $errore['codice'] ?? '' );

		$campi = array(
			'postcode_norm'   => __( 'postcode', 'mentora-remote-zones' ),
			'city_norm'       => __( 'city', 'mentora-remote-zones' ),
			'postcode_prefix' => __( 'postcode prefix', 'mentora-remote-zones' ),
			'postcode_regex'  => __( 'regular expression', 'mentora-remote-zones' ),
			'region_code'     => __( 'region', 'mentora-remote-zones' ),
		);

		switch ( $codice ) {
			case 'paese':
				$valore = (string) ( $errore['valore'] ?? '' );
				return sprintf(
					/* translators: %s: the country code found in the file, or "(empty)". */
					__( 'Invalid country code: %s', 'mentora-remote-zones' ),
					'' === $valore ? __( '(empty)', 'mentora-remote-zones' ) : $valore
				);

			case 'match_type':
				return sprintf(
					/* translators: %s: the match type found in the file. */
					__( 'Unknown match type: %s', 'mentora-remote-zones' ),
					(string) ( $errore['valore'] ?? '' )
				);

			case 'regex_lunga':
				return sprintf(
					/* translators: %d: maximum number of characters allowed. */
					__( 'The regular expression is longer than %d characters.', 'mentora-remote-zones' ),
					(int) ( $errore['limite'] ?? 0 )
				);

			case 'regex_rotta':
				return __( 'The regular expression does not compile.', 'mentora-remote-zones' );

			case 'campo_mancante':
				$campo = (string) ( $errore['campo'] ?? '' );
				return sprintf(
					/* translators: 1: match type, for example postcode_range. 2: field name, for example "postcode". */
					__( '%1$s needs a %2$s.', 'mentora-remote-zones' ),
					(string) ( $errore['match_type'] ?? '' ),
					$campi[ $campo ] ?? $campo
				);

			case 'citta_mancante':
				// Il perche conta: senza citta la riga diventa un postcode
				// secco e prende anche i comuni di terraferma che condividono
				// il CAP. E il caso di 98050, che e Stromboli e anche Patti.
				return __( 'postcode_city needs a city: without one it would also match every other town sharing that postcode.', 'mentora-remote-zones' );

			case 'intervallo_monco':
				return __( 'postcode_range needs both ends.', 'mentora-remote-zones' );

			case 'intervallo_storto':
				return sprintf(
					/* translators: 1: lower end of the range. 2: upper end. */
					__( 'The range %1$s-%2$s cannot be compared: no postcode would ever fall inside it.', 'mentora-remote-zones' ),
					(string) ( $errore['da'] ?? '' ),
					(string) ( $errore['a'] ?? '' )
				);
		}

		return __( 'The row could not be read.', 'mentora-remote-zones' );
	}

	/**
	 * Una sincronizzazione raccontata in una riga.
	 *
	 * La frase la compone il plugin e non il server. Il payload porta un
	 * `summary_it`, ma e italiano e generato offline: stamparlo qui vorrebbe
	 * dire una frase italiana dentro un pannello inglese, che nessun
	 * traduttore potrebbe sistemare. I numeri invece si traducono.
	 *
	 * @param array $voce Voce del changelog.
	 * @return string
	 */
	public static function racconta_sync( array $voce ) {
		if ( 'saltata' === ( $voce['esito'] ?? '' ) ) {
			switch ( (string) ( $voce['motivo'] ?? '' ) ) {
				case 'auto_spento':
					return __( 'Skipped: automatic updates are off.', 'mentora-remote-zones' );

				case 'licenza_expired':
					return __( 'Skipped: the licence has expired. Nothing was removed.', 'mentora-remote-zones' );

				case 'licenza_invalid':
					return __( 'Skipped: the licence was not recognised. Nothing was removed.', 'mentora-remote-zones' );

				case 'licenza_assente':
				case 'licenza_none':
					return __( 'Skipped: no licence is active on this site.', 'mentora-remote-zones' );

				/*
				 * ⚠️ Questo caso mancava, e la riga finiva nel ramo di
				 * riserva: il changelog avrebbe detto «la sincronizzazione
				 * automatica e della Pro» a un negozio che **ce l'ha**, la
				 * Pro, e il cui unico problema e che il nostro server non
				 * risponde da due settimane. Trovato misurando gli otto
				 * casi, non scrivendo il codice.
				 */
				case 'licenza_unreachable':
					return __( 'Skipped: the licence server has not answered for two weeks. Nothing was removed.', 'mentora-remote-zones' );

				default:
					return __( 'Skipped: automatic updates are part of Pro.', 'mentora-remote-zones' );
			}
		}

		$dataset = (array) ( $voce['dataset'] ?? array() );

		if ( empty( $dataset ) ) {
			return __( 'Nothing to update.', 'mentora-remote-zones' );
		}

		// I conti li fa Sync, che e pura e provata: qui si scrive la frase.
		// Senza quel pezzo non c'e nessun changelog da raccontare, e questa
		// funzione non viene chiamata: la guardia e li perche una vista
		// cambia prima del codice che la serve.
		if ( ! class_exists( Sync::class ) ) {
			return '';
		}

		$conti   = Sync::totali( $voce );
		$added   = $conti['added'];
		$updated = $conti['updated'];
		$removed = $conti['removed'];
		$errori  = $conti['errori'];

		$pezzi = array();

		if ( $added > 0 ) {
			/* translators: %d: number of zones added. */
			$pezzi[] = sprintf( _n( '%d zone added', '%d zones added', $added, 'mentora-remote-zones' ), $added );
		}

		if ( $updated > 0 ) {
			/* translators: %d: number of zones changed. */
			$pezzi[] = sprintf( _n( '%d zone changed', '%d zones changed', $updated, 'mentora-remote-zones' ), $updated );
		}

		if ( $removed > 0 ) {
			/* translators: %d: number of zones removed. */
			$pezzi[] = sprintf( _n( '%d zone removed', '%d zones removed', $removed, 'mentora-remote-zones' ), $removed );
		}

		if ( $errori > 0 ) {
			/* translators: %d: number of datasets that could not be updated. */
			$pezzi[] = sprintf( _n( '%d dataset could not be updated', '%d datasets could not be updated', $errori, 'mentora-remote-zones' ), $errori );
		}

		return empty( $pezzi )
			? __( 'Checked: nothing had changed.', 'mentora-remote-zones' )
			: implode( ', ', $pezzi ) . '.';
	}

	/**
	 * Verifica di un indirizzo dalla pagina admin.
	 *
	 * @return void
	 */
	public function ajax_lookup() {
		check_ajax_referer( 'mrzones_lookup', 'nonce' );

		if ( ! current_user_can( Caps::GESTISCI ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'mentora-remote-zones' ) ), 403 );
		}

		$country  = strtoupper( substr( sanitize_text_field( wp_unslash( $_POST['country'] ?? '' ) ), 0, 2 ) );
		$postcode = sanitize_text_field( wp_unslash( $_POST['postcode'] ?? '' ) );
		$city     = sanitize_text_field( wp_unslash( $_POST['city'] ?? '' ) );

		if ( ! preg_match( '/^[A-Z]{2}$/', $country ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid country.', 'mentora-remote-zones' ) ), 400 );
		}

		// Le candidate per questo indirizzo: la prova in pannello deve passare
		// dalla stessa strada del carrello, se no misura un'altra cosa.
		$rules = $this->repo->rules_for_address( $country, $postcode, $city );

		if ( empty( $rules ) ) {
			wp_send_json_success(
				array(
					'matched' => false,
					'reason'  => 'no_rules',
				)
			);
		}

		$matcher = new Matcher( $rules, $this->repo->aliases_for_country( $country ), License::base_country() );
		$rule    = $matcher->match(
			array(
				'country'  => $country,
				'postcode' => $postcode,
				'city'     => $city,
			)
		);

		if ( null === $rule ) {
			wp_send_json_success( array( 'matched' => false ) );
		}

		$tier = $this->repo->tier( (int) $rule['tier'] );

		wp_send_json_success(
			array(
				'matched'    => true,
				'tier'       => (int) $rule['tier'],
				'enabled'    => $tier ? (bool) $tier['is_enabled'] : false,
				'locality'   => $rule['locality'],
				'zone_type'  => $rule['zone_type'],
				'matched_on' => $rule['matched_on'],
				'dataset'    => $rule['dataset_slug'] ?? '',
				'amount'     => $tier ? wc_price( (float) $tier['amount'] ) : '',
			)
		);
	}

	/**
	 * Converte un importo scritto all'italiana in decimale.
	 *
	 * @param mixed $value Valore dal form.
	 * @return float
	 */
	private function to_decimal( $value ) {
		$value = str_replace( array( ' ', '.' ), array( '', '' ), (string) $value );
		$value = str_replace( ',', '.', $value );

		return round( (float) $value, 2 );
	}
}
