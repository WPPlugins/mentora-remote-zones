<?php
/**
 * Client HTTP verso il server Mentora.
 *
 * Qui dentro sta solo la rotta **pubblica**, `/public/structural/{CC}.json`:
 * il dataset del paese base, senza licenza, quella che usa anche la versione
 * gratuita. E un file sul disco, non una rotta: `public/` e il confine fra
 * cio che Apache serve da solo e cio che passa da PHP.
 *
 * Le rotte autenticate — `/manifest` e `/datasets/*` — stanno in
 * `Client_Pro`, in un file che il pacchetto gratuito non contiene affatto
 * (STEP-12). `request()` e `license_key()` sono `protected` per questo.
 *
 * Nessun errore di rete deve mai bloccare il checkout o l'attivazione.
 *
 * @package Mentora\RemoteZones
 */

namespace Mentora\RemoteZones;

defined( 'ABSPATH' ) || exit;

/**
 * Parla col server Mentora sulla rotta pubblica.
 */
class Client {

	/** Base dell'API. Sovrascrivibile in sviluppo con il filtro mrzones_api_base. */
	private const API_BASE = 'https://www.mentoralabs.it/remote-zones/v1';

	/**
	 * Base delle due rotte dietro licenza: **un'altra**, e non per gusto.
	 *
	 * Sotto `/remote-zones/v1/` il PHP **non viene chiamato affatto**, e la
	 * causa e una riga nostra: `RewriteEngine Off` nell'`.htaccess` di quella
	 * cartella, messa l'1/11 per impedire che un indirizzo sbagliato accendesse
	 * PHP (80.057 byte di pagina 404 invece di 236). Misurato in produzione da
	 * `sito · Code` il 7/11: li un indirizzo inesistente da il **404 di
	 * Apache**, 235 byte, zero riferimenti al tema — mentre un 404 di WordPress
	 * sullo stesso sito pesa 80.423 byte. E le riscritture di un `.htaccess`
	 * padre **non entrano** in una cartella che ha le proprie spente, quindi
	 * nemmeno una regola in radice basterebbe.
	 *
	 * Tenere la porta li dentro vorrebbe dire **togliere quella riga**, in una
	 * radice condivisa fra due progetti, per ottenere che un indirizzo accenda
	 * PHP: l'esatto contrario di quello che la riga protegge. Sotto `/wp-json/`
	 * invece il PHP arriva gia oggi, e non serve nessuna regola Apache nuova.
	 *
	 * Il **suffisso resta identico** — `/manifest` e `/datasets/{slug}` — cosi
	 * il contratto e uno solo: cambia la base, non le rotte.
	 */
	private const PORTA_BASE = 'https://www.mentoralabs.it/wp-json/remote-zones/v1';

	/** Secondi di attesa massima. */
	private const TIMEOUT = 15;

	/**
	 * Il tetto a `Retry-After`, cioe il passo della sincronizzazione
	 * automatica: oltre, un'attesa registrata non direbbe piu niente.
	 */
	private const ATTESA_MAX = 604800;

	/** Il plugin puo contattare il server da solo? */
	public const OPZIONE_AUTO = 'mrzones_chiamate_automatiche';

	/**
	 * Come ci presentiamo, e **senza dire chi e il negozio**.
	 *
	 * Niente versione e niente indirizzo del sito: il predefinito di
	 * WordPress porta tutt'e due, e sulla rotta pubblica non servono a
	 * nessuno — quei file li serve Apache. Alla porta il sito si identifica
	 * con le sue intestazioni, dove la cosa e voluta e dichiarata.
	 */
	private const USER_AGENT = 'Mentora Remote Zones';

	/**
	 * Il plugin puo chiamare il server **di sua iniziativa**?
	 *
	 * Spenta, il plugin non contatta piu nessuno da solo: ne all'attivazione,
	 * ne al cambio di paese base, ne con la sincronizzazione settimanale
	 * quando ci sara. Il pulsante «Aggiorna ora» continua a funzionare,
	 * perche li a chiedere e il merchant.
	 *
	 * Non e solo una preferenza: e la leva che wordpress.org si aspetta
	 * accanto alla dichiarazione del servizio esterno. Un negozio deve poter
	 * dire «non contattare piu nessuno» e vedere che succede davvero.
	 *
	 * ⚠️ **E nasce spenta, dal 27/11** (`remote-zones#333`, rilievo sulla
	 * Guideline 7). Prima il valore predefinito era `true`, cioe un plugin
	 * appena attivato contattava il nostro server **senza che nessuno lo
	 * avesse chiesto**: la revisione di wordpress.org lo ha nominato parola
	 * per parola. Spenta, questo interruttore **e** il consenso, e finche
	 * resta giu l'unico modo di farci arrivare una richiesta e che il
	 * merchant prema «Aggiorna ora» — che e un consenso anche lui, solo
	 * detto una volta sola invece che in piedi.
	 *
	 * 🔴 Questo supera la decisione di prodotto del 28/10 («la free scarica
	 * all'attivazione»), che resta scritta col suo perche: la sua premessa
	 * era che quel download non costasse niente a nessuno.
	 *
	 * ⚠️ **Nel pacchetto gratuito nasce spenta, nel Pro nasce accesa**
	 * (domanda 26, 28/11). Il valore predefinito passa da
	 * `mrzones_consenso_predefinito`: nel gratuito quel filtro **non lo
	 * aggancia nessuno**, perche chi lo aggancia sta in un file che quel
	 * pacchetto non contiene; nel Pro risponde `true`, perche quel pacchetto
	 * si scarica da noi dopo averlo comprato e installarlo e gia una
	 * richiesta rivolta a noi. L'interruttore resta identico, e spegnerlo fa
	 * la stessa cosa in tutti e due.
	 *
	 * ⚠️ **Il default lo consuma `get_option()`, e lo consuma una volta
	 * sola.** Appena l'opzione esiste — cioe appena il merchant salva il
	 * pannello, anche solo per cambiare una fascia — vince quello che c'e
	 * scritto dentro. E la ragione per cui chi aggancia il filtro risponde un
	 * valore **fisso** e non guarda uno stato che cambia nel tempo: un Pro
	 * installato senza licenza che salva una volta scriverebbe `0`, e il
	 * giorno in cui incolla la chiave il consenso resterebbe giu **per
	 * sempre**, senza che niente lo dica.
	 *
	 * @return bool
	 */
	public static function auto_consentito() {
		$predefinito = (bool) apply_filters( 'mrzones_consenso_predefinito', false );

		return (bool) get_option( self::OPZIONE_AUTO, $predefinito );
	}

	/**
	 * Dataset strutturale di un paese (rotta pubblica, anche in free).
	 *
	 * @param string $country Codice ISO.
	 * @param bool   $fresco  Scavalca la cache: l'ha chiesto il merchant.
	 * @return array|\WP_Error
	 */
	public function structural( $country, $fresco = false ) {
		$country = strtoupper( (string) $country );

		if ( ! preg_match( '/^[A-Z]{2}$/', $country ) ) {
			return new \WP_Error( 'mrz_bad_country', __( 'Invalid country code.', 'mentora-remote-zones' ) );
		}

		// `.json` nel percorso, non per bellezza: cosi la rotta e **un file
		// vero** e Apache la serve da solo. Nessun rewrite, nessun PHP, niente
		// che si possa rompere sulla rotta che prende tutto il traffico della
		// versione gratuita. Su un hosting condiviso e la cosa piu robusta che
		// possiamo fare.
		return $this->request( '/public/structural/' . $country . '.json', false, $fresco );
	}

	/**
	 * Il catalogo pubblico: cosa c'e su quel server e a che versione.
	 *
	 * Elenca **solo** i dataset che chiunque puo gia scaricare, cioe gli
	 * strutturali per paese. Il catalogo completo, coi dataset dei vettori,
	 * sta dietro il controllo di licenza e lo legge `Client_Pro` quando
	 * STEP-24 lo mettera in piedi: i nomi e il numero di righe di quei dataset
	 * sono l'inventario di quello che vendiamo (domanda 21).
	 *
	 * @param bool $fresco Scavalca la cache: l'ha chiesto il merchant.
	 * @return array|\WP_Error
	 */
	public function manifest( $fresco = false ) {
		return $this->request( '/public/manifest.json', false, $fresco );
	}

	/**
	 * L'indice dei delta di un dataset: cosa c'e adesso, e da dove si puo
	 * arrivarci con una differenza.
	 *
	 * E la risposta a «e cambiato qualcosa?» che costa poche centinaia di
	 * byte invece del dataset intero — il `304` del contratto, fatto con un
	 * file invece che con un server. Chi ha gia il `current_checksum` non
	 * scarica niente.
	 *
	 * @param string $slug   Slug del dataset.
	 * @param bool   $fresco Scavalca la cache: l'ha chiesto il merchant.
	 * @return array|\WP_Error
	 */
	public function delta_index( $slug, $fresco = false ) {
		$slug = $this->slug_valido( $slug );

		if ( '' === $slug ) {
			return new \WP_Error( 'mrz_bad_slug', __( 'Invalid dataset name.', 'mentora-remote-zones' ) );
		}

		return $this->request( '/public/deltas/' . $slug . '/index.json', false, $fresco );
	}

	/**
	 * Un delta, preso per nome dall'indice.
	 *
	 * Il nome arriva dall'indice e non si costruisce qui: i delta esistono fra
	 * le versioni che esistono, e indovinarne il nome vorrebbe dire chiedere
	 * al server file che non ci sono. Si valida comunque, perche un nome che
	 * arriva dalla rete e un nome che non abbiamo scritto noi: `..` dentro un
	 * percorso uscirebbe dalla cartella.
	 *
	 * Qui non c'e nessun `$fresco`, e non e una dimenticanza: il nome di un
	 * delta contiene **entrambe** le versioni, quindi sotto quel nome il
	 * contenuto non cambia mai e non c'e niente da scavalcare. Se un giorno ne
	 * rigenerassimo uno a nome invariato, la copia vecchia non si
	 * applicherebbe e si ripiegherebbe sul file intero, che il parametro ce
	 * l'ha: il caso si ripara da solo.
	 *
	 * @param string $slug Slug del dataset.
	 * @param string $file Nome del file, dall'indice.
	 * @return array|\WP_Error
	 */
	public function delta( $slug, $file ) {
		$slug = $this->slug_valido( $slug );
		$file = (string) $file;

		if ( '' === $slug || ! preg_match( '/^[0-9][0-9.]*-[0-9][0-9.]*\.json$/', $file ) ) {
			return new \WP_Error( 'mrz_bad_delta', __( 'Invalid update name.', 'mentora-remote-zones' ) );
		}

		return $this->request( '/public/deltas/' . $slug . '/' . $file, false );
	}

	/**
	 * Lo slug, se e uno slug.
	 *
	 * `protected` e non `private` perche la usa anche `Client_Pro`, che
	 * estende questa classe: privata, la sottoclasse non la vede e il
	 * **codice compila lo stesso** — scoppia a runtime, alla prima
	 * sincronizzazione di un negozio che ha pagato. Trovato il 7/11
	 * scrivendo STEP-24, prima di misurarlo.
	 *
	 * @param string $slug Slug da controllare.
	 * @return string Lo slug, o stringa vuota.
	 */
	protected function slug_valido( $slug ) {
		$slug = strtolower( (string) $slug );

		return preg_match( '/^[a-z0-9][a-z0-9-]*$/', $slug ) ? $slug : '';
	}

	/**
	 * Esegue la chiamata.
	 *
	 * @param string $path         Percorso relativo.
	 * @param bool   $needs_license La rotta richiede la licenza.
	 * @param bool   $fresco        L'ha chiesto il merchant: si scavalca la cache.
	 * @return array|\WP_Error
	 */
	protected function request( $path, $needs_license, $fresco = false ) {
		// Due basi, perche sono due cose diverse: i file li serve Apache, la
		// porta e un PHP dentro WordPress. Il filtro della porta e separato
		// anche in sviluppo, cosi si puo puntare la porta finta senza spostare
		// il server dei dataset.
		$base = $needs_license
			? apply_filters( 'mrzones_porta_base', self::PORTA_BASE )
			: apply_filters( 'mrzones_api_base', self::API_BASE );

		// I `.json` escono con `Cache-Control: public, max-age=3600`, e davanti
		// puo esserci anche la cache del bordo, il cui tempo si **somma** al
		// nostro perche non manda l'header `Age`. Vuol dire che un file
		// corretto sul server puo restare sbagliato per i client per ore.
		//
		// Quando a chiedere e il merchant — ha premuto «Aggiorna ora» proprio
		// perche qualcosa non torna — quel ritardo e esattamente cio che non
		// deve succedere: un parametro che cambia rende la richiesta nuova per
		// ogni cache di mezzo. Sui file statici la query non cambia cosa
		// risponde Apache, solo a chi la chiede — e lo scavalco vale solo per i
		// file il cui **nome resta mentre il contenuto cambia**: il dataset di un
		// paese, il catalogo, l'indice dei delta.
		//
		// Le chiamate automatiche no: li la cache e un risparmio e un dataset
		// vecchio di un'ora non fa male a nessuno, le isole non si spostano.
		if ( $fresco ) {
			$path = add_query_arg( 'fresh', time(), $path );
		}

		$headers = array( 'Accept' => 'application/json' );

		if ( $needs_license ) {
			/*
			 * **Chi siamo lo diciamo solo alla porta** (27/11,
			 * `remote-zones#333`). Queste due righe stavano fuori dall'`if` e
			 * partivano su **ogni** richiesta, quindi anche sulla rotta
			 * pubblica del gratuito — che e un file statico servito da
			 * Apache, dove nessun codice nostro le legge: finivano solo nei
			 * log del server, e nella mail della revisione come «sends the
			 * site URL and plugin version to Mentora».
			 *
			 * 🔴 La regola giusta c'era gia dal 7/11 — «sulla rotta pubblica
			 * non va nessuna delle due intestazioni della chiave, perche quei
			 * file passano da cache che non sono nostre» — e l'avevamo
			 * applicata **alla chiave soltanto**, lasciando l'indirizzo del
			 * sito nelle due righe accanto. Un caso di prova sorvegliava la
			 * chiave e non loro: adesso sorveglia tutte e quattro.
			 *
			 * Alla porta servono: identifica il sito che chiede, ed e una
			 * rotta che non passa da nessuna cache.
			 */
			$headers['X-MRZ-Site']           = home_url( '/' );
			$headers['X-MRZ-Plugin-Version'] = MRZONES_VERSION;

			$key = $this->license_key();

			if ( '' === $key ) {
				return new \WP_Error( 'mrz_license_missing', __( 'Pro license not active on this site.', 'mentora-remote-zones' ) );
			}

			$headers['Authorization'] = 'Bearer ' . $key;

			// La stessa chiave anche in un'intestazione nostra, ed e una rete
			// non un ripiego: su Apache con PHP in FPM `Authorization` puo non
			// arrivare a PHP — serve `CGIPassAuth` o una riga che la ricopi in
			// una variabile — e il giorno in cui non arriva il negozio vede
			// `401` su una licenza buona. Deciso con `sito · Code` il 7/11:
			// la porta accetta tutte e due, e `Authorization` resta la prima.
			$headers['X-MRZ-License'] = $key;
		}

		$response = wp_remote_get(
			$base . $path,
			array(
				'timeout' => self::TIMEOUT,
				'headers' => $headers,
				/*
				 * **Il nome del negozio esce anche di qui, e non l'avevamo
				 * visto** (27/11, misurato). Tolte le due intestazioni,
				 * l'indirizzo del sito partiva lo stesso: lo mette WordPress
				 * nel suo `user-agent` predefinito, che e
				 * `WordPress/<versione>; <home_url>`. Misurato sul filtro
				 * `http_request_args`, cioe sull'array che va al trasporto e
				 * non su una stringa riscritta a mano: su questo sito diceva
				 * `WordPress/7.1.3; http://localhost:8150`.
				 *
				 * Senza questa riga, «sulla rotta pubblica non parte niente
				 * che identifichi il negozio» sarebbe l'ennesima promessa
				 * scritta e mai misurata — e stavolta starebbe nel
				 * `readme.txt`, cioe nel file che legge un revisore.
				 *
				 * ⓘ Resta l'indirizzo IP del server, che parte con qualunque
				 * richiesta HTTP e non e nostro da togliere: il readme lo
				 * dice invece di far finta.
				 */
				'user-agent' => self::USER_AGENT,
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );

		if ( 304 === $code ) {
			return array( 'not_modified' => true );
		}

		if ( $code < 200 || $code >= 300 ) {
			return $this->errore_della_porta( $code, $response );
		}

		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( ! is_array( $body ) ) {
			return new \WP_Error( 'mrz_bad_json', __( 'Could not read the server response.', 'mentora-remote-zones' ) );
		}

		return $body;
	}

	/**
	 * Chiave di licenza, quando l'SDK e presente.
	 *
	 * @return string
	 */
	protected function license_key() {
		if ( function_exists( 'mrzones_fs' ) ) {
			$license = mrzones_fs()->_get_license();

			if ( $license && ! empty( $license->secret_key ) ) {
				return (string) $license->secret_key;
			}
		}

		return (string) apply_filters( 'mrzones_license_key', '' );
	}

	/**
	 * Un «no» della porta, col codice che ha mandato il server.
	 *
	 * **Perche l'HTTP da solo non basta.** Un `403` dice «no» e non dice
	 * quale no: una licenza scaduta, una revocata e una che ha finito i siti
	 * sono tre fatti diversi, e al negoziante servono tre frasi diverse —
	 * rinnova, questa chiave non e piu buona, disattiva un altro sito. Fino
	 * al 7/11 qui tornava `mrz_http_403` e il pannello scriveva «errore
	 * (403)»: il contratto di `docs/02-api-contract.md` §9 dichiarava i tre
	 * codici **e il codice non li leggeva**. E la stessa forma di difetto
	 * della colonna «Fonte» del 5/11, una promessa scritta e mai misurata.
	 *
	 * **Il codice del server non diventa mai un codice nostro cosi com'e.**
	 * Arriva dalla rete: si accetta solo se e uno di quelli che conosciamo, se
	 * no si ripiega sull'HTTP. Un server che inventa un codice non deve poter
	 * inventare un ramo del nostro comportamento.
	 *
	 * **E la sua frase non si mostra.** E testo non tradotto, scritto per noi
	 * e non per chi vende scarpe: la frase la componiamo qui, la sua resta nel
	 * dato dell'errore per il `<details>` tecnico. Stessa regola del
	 * `summary_it` dei delta.
	 *
	 * `protected` come `slug_valido()`, e per lo stesso motivo misurato il
	 * 7/11: `Client_Pro` eredita questa classe, e una privata che una
	 * sottoclasse chiama **compila** e scoppia alla prima richiesta vera.
	 * Qui oggi la chiama solo `request()`, che sta in casa — ma il costo di
	 * non rimettere quella trappola e zero.
	 *
	 * @param int   $code     Codice HTTP.
	 * @param array $response Risposta di `wp_remote_get()`.
	 * @return \WP_Error
	 */
	protected function errore_della_porta( $code, $response ) {
		$corpo = json_decode( wp_remote_retrieve_body( $response ), true );
		$detto = is_array( $corpo ) && isset( $corpo['code'] ) ? (string) $corpo['code'] : '';
		$suo   = is_array( $corpo ) && isset( $corpo['message'] ) ? (string) $corpo['message'] : '';

		$dato = array(
			'http'        => $code,
			'server'      => $suo,
			'retry_after' => $this->fra_quanto( $code, $response ),
		);

		$frasi = array(
			'license_missing'    => __( 'The server did not receive a license key for this site.', 'mentora-remote-zones' ),
			'license_invalid'    => __( 'The server did not recognize this license key.', 'mentora-remote-zones' ),
			'license_expired'    => __( 'The license has expired: no new data arrives, and the rules already installed keep working.', 'mentora-remote-zones' ),
			'site_limit_reached' => __( 'This license has no activation left: deactivate another site, or move to a larger plan.', 'mentora-remote-zones' ),
			'rate_limited'       => __( 'The server asked to wait before the next request.', 'mentora-remote-zones' ),
		);

		if ( isset( $frasi[ $detto ] ) ) {
			return new \WP_Error( 'mrz_' . $detto, $frasi[ $detto ], $dato );
		}

		return new \WP_Error(
			'mrz_http_' . $code,
			sprintf(
				/* translators: %d: HTTP status code. */
				__( 'The server responded with an error (%d).', 'mentora-remote-zones' ),
				$code
			),
			$dato
		);
	}

	/**
	 * I secondi che il server chiede di aspettare, quando li chiede.
	 *
	 * **Si legge solo la forma in secondi.** L'HTTP ammette anche una data,
	 * ma la porta e nostra e il contratto dice secondi: interpretare una data
	 * arrivata per sbaglio vorrebbe dire indovinare il fuso di qualcun altro,
	 * e sbagliarlo di un'ora in silenzio.
	 *
	 * **E si taglia a una settimana**, che e il passo della sincronizzazione
	 * automatica: un `Retry-After` di tre mesi scritto in pannello sarebbe una
	 * frase che non vuol dire niente per nessuno.
	 *
	 * ⚠️ Qui si **registra** l'attesa, non si programma niente. La prossima
	 * chiamata di nostra iniziativa e fra una settimana, quindi qualunque
	 * attesa piu corta e gia rispettata dal solo fatto che non riproviamo
	 * subito; l'unico che puo ripremere e il merchant, ed e una sua scelta.
	 *
	 * @param int   $code     Codice HTTP.
	 * @param array $response Risposta di `wp_remote_get()`.
	 * @return int Secondi, 0 se non c'e o non si legge.
	 */
	protected function fra_quanto( $code, $response ) {
		if ( 429 !== (int) $code ) {
			return 0;
		}

		$detto = wp_remote_retrieve_header( $response, 'retry-after' );

		// ⚠️ `wp_remote_retrieve_header()` torna un **array** quando
		// l'intestazione arriva due volte, e un server dietro a un proxy che
		// ne aggiunge una copia e un caso normale. Castare un array a stringa
		// da `"Array"` e un avviso di PHP nel registro del negozio: si prende
		// la prima, che e quella che conta.
		if ( is_array( $detto ) ) {
			$detto = reset( $detto );
		}

		$detto = trim( (string) $detto );

		if ( '' === $detto || ! ctype_digit( $detto ) ) {
			return 0;
		}

		return min( (int) $detto, self::ATTESA_MAX );
	}
}
