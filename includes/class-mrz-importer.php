<?php
/**
 * Inserimento delle regole nel database.
 *
 * Ogni regola ha un hash: l'inserimento e idempotente, si puo rilanciare
 * quante volte si vuole senza duplicare niente.
 *
 * @package Mentora\RemoteZones
 */

namespace Mentora\RemoteZones;

defined( 'ABSPATH' ) || exit;

/**
 * Porta i dati del server dentro le tabelle.
 */
class Importer {

	/** Opzione che tiene l'esito dell'ultimo download del paese base. */
	public const STATUS_OPTION = 'mrzones_base_country_status';

	/** Il dataset che contiene le regole scritte dal merchant. */
	public const SLUG_MIE_REGOLE = 'mie-regole';

	/**
	 * Il principio dello slug di un dataset strutturale.
	 *
	 * In una costante perche lo scrivono l'import del paese base e lo legge la
	 * riconciliazione del catalogo, per sapere a chi tocca l'etichetta tradotta.
	 * Un principio scritto in due posti si scolla, e in questo progetto si e gia
	 * scollato due volte — `_transient_mrz_rules_` e i sette ganci `admin_post_`.
	 */
	const PREFISSO_STRUTTURALE = 'structural-';

	/**
	 * Il minimo di memoria per scaricare un dataset dietro licenza: 384 MB.
	 *
	 * **Il numero e misurato, e il primo che avevo scritto era sbagliato.**
	 * Avevo messo 256 MB sommando a mente i 132,7 MB del `json_decode` su un
	 * PHP nudo e i 124 di WordPress: due misure prese in posti diversi non si
	 * sommano. Scaricato `carrier-dhl-world` per davvero dentro WordPress —
	 * 88.011 regole, 7,4 secondi — il picco e **282 MB**. Un sito con
	 * esattamente 256 sarebbe andato in fatal error, cioe il cancello avrebbe
	 * lasciato passare l'unico caso per cui esiste.
	 *
	 * I 384 sono i 282 misurati piu il margine per quello che un negozio vero
	 * ha in memoria e questo sito di sviluppo no: gli altri plugin. Non e una
	 * misura, e dichiarato per quello che e.
	 *
	 * ⓘ Si confronta col `memory_limit` **prima** di chiedere alla porta,
	 * perche un `json_decode` che lo sfonda e un fatal error e non un errore
	 * raccontabile: niente `WP_Error`, niente changelog, l'azione settimanale
	 * fallita senza dire perche.
	 */
	const MEMORIA_MINIMA = 402653184;

	/**
	 * L'etichetta di un dataset strutturale, come la legge il negoziante.
	 *
	 * Sta qui, da sola, perche la scrivono **due** strade: l'import del paese
	 * base e la riconciliazione del catalogo, che porta gli altri centocinquanta.
	 * Scritta in due posti direbbe due nomi per la stessa cosa nello stesso
	 * pannello — e il 15/11 ne ha gia detti due, uno inglese e uno italiano.
	 *
	 * ⚠️ Non si legge dal server, nemmeno quando il server la manda: una frase
	 * che arriva da noi non la puo tradurre nessuno, ed e la stessa ragione per
	 * cui il `summary_it` del payload non si mostra in admin. Il generatore la
	 * scrive comunque nei dataset e nel catalogo, in inglese e con queste stesse
	 * parole, per chi guarda quei file senza avere il plugin.
	 *
	 * @param string $country Codice paese a due lettere.
	 * @return string
	 */
	public static function etichetta_strutturale( $country ) {
		return sprintf(
			/* translators: %s: country code. */
			__( 'Islands and territories — %s', 'mentora-remote-zones' ),
			strtoupper( (string) $country )
		);
	}

	/**
	 * Scarica e installa il dataset strutturale del paese base.
	 *
	 * Se la rete non risponde non succede nulla di grave: si registra
	 * l'errore, l'admin mostra l'avviso con il pulsante "Riprova" e il
	 * merchant puo comunque importare un CSV a mano.
	 *
	 * @param bool $replace     Sostituisce le regole builtin gia presenti.
	 * @param bool $automatico  Parte dal plugin (attivazione, cambio paese,
	 *                          sync) e non da un clic del merchant.
	 * @return true|\WP_Error
	 */
	public function install_base_country( $replace = false, $automatico = true ) {
		// Con le chiamate automatiche spente il plugin non contatta nessuno
		// di sua iniziativa. Non si registra come errore in STATUS_OPTION:
		// non e un guasto, e una scelta, e mostrarla come un avviso rosso
		// sarebbe rimproverare il merchant per aver usato un interruttore
		// che gli abbiamo dato noi.
		if ( $automatico && ! Client::auto_consentito() ) {
			return new \WP_Error(
				'mrz_auto_spento',
				__( 'Automatic updates are off: nothing was downloaded.', 'mentora-remote-zones' )
			);
		}

		$country = License::base_country();

		if ( '' === $country ) {
			return $this->fail( new \WP_Error( 'mrz_no_base_country', __( 'The store country is not set in WooCommerce.', 'mentora-remote-zones' ) ) );
		}

		// `$automatico` falso vuol dire che ha premuto il merchant: si scavalca
		// la cache, se no «Aggiorna ora» potrebbe ridargli lo stesso file che
		// lo ha portato a premere.
		$payload = ( new Client() )->structural( $country, ! $automatico );

		if ( is_wp_error( $payload ) ) {
			return $this->fail( $payload );
		}

		$slug = self::PREFISSO_STRUTTURALE . strtolower( $country );

		if ( $replace ) {
			$this->delete_builtin_datasets();
		}

		$dataset_id = $this->upsert_dataset(
			array(
				'slug'          => $slug,
				'label'         => self::etichetta_strutturale( $country ),
				'country'       => $country,
				'version'       => (string) ( $payload['version'] ?? gmdate( 'Y.m.d' ) ),
				'checksum'      => (string) ( $payload['checksum'] ?? '' ),
				'origin'        => 'builtin',
				'requires_plan' => 'free',
			)
		);

		$count = $this->import_rules( $dataset_id, (array) ( $payload['rules'] ?? array() ) );
		$this->import_aliases( (array) ( $payload['aliases'] ?? array() ) );

		( new Repository() )->flush_cache();

		update_option(
			self::STATUS_OPTION,
			array(
				'ok'      => true,
				'country' => $country,
				'rules'   => $count,
				'time'    => time(),
			)
		);

		return true;
	}

	/**
	 * Importa un CSV di regole del merchant.
	 *
	 * **Sostituisce** le sue regole, non le aggiunge. E la scelta coerente con
	 * l'export: si esporta, si modifica nel foglio di calcolo, si ricarica, e
	 * quello che si ricarica e l'elenco completo. Aggiungere invece di
	 * sostituire renderebbe impossibile cancellare una riga sbagliata, perche
	 * non esisterebbe nessun file che dice «questa non c'e piu». In pagina e
	 * scritto, prima di scegliere il file.
	 *
	 * Niente di invalido entra: la validazione resta quella di `Rule`, che e
	 * il collo di bottiglia di tutto. Le righe rifiutate tornano al chiamante
	 * col numero di riga e il motivo, invece di sparire.
	 *
	 * @param string $path   File caricato.
	 * @param array  $scarti Righe rifiutate, per riferimento.
	 * @return array|\WP_Error totali, inseriti, rimosse.
	 */
	public function import_csv( $path, array &$scarti = array() ) {
		$regole = Csv::read( $path, $scarti );

		if ( null === $regole ) {
			return new \WP_Error(
				'mrz_csv_illeggibile',
				__( 'That file could not be read as a CSV.', 'mentora-remote-zones' )
			);
		}

		$dataset_id = $this->upsert_dataset(
			array(
				'slug'          => self::SLUG_MIE_REGOLE,
				'label'         => __( 'My rules', 'mentora-remote-zones' ),
				'country'       => null,
				'version'       => gmdate( 'Y.m.d' ),
				'checksum'      => '',
				'origin'        => 'manual',
				'requires_plan' => 'free',
			)
		);

		// `import_rules()` sa gia quante ne ha inserite e quante tolte, ma le
		// annuncia con un'azione invece di restituirle: la si ascolta qui
		// invece di contarle una seconda volta e rischiare due numeri diversi.
		$esito = array(
			'totali'   => 0,
			'inseriti' => 0,
			'rimosse'  => 0,
		);

		$spia = static function ( $id, $totali, $inseriti, $rimosse ) use ( &$esito, $dataset_id ) {
			if ( (int) $id === (int) $dataset_id ) {
				$esito = array(
					'totali'   => (int) $totali,
					'inseriti' => (int) $inseriti,
					'rimosse'  => (int) $rimosse,
				);
			}
		};

		add_action( 'mrzones_rules_imported', $spia, 10, 4 );
		$this->import_rules( $dataset_id, $regole );
		remove_action( 'mrzones_rules_imported', $spia, 10 );

		( new Repository() )->flush_cache();

		return $esito;
	}

	/**
	 * Registra il fallimento e lo restituisce.
	 *
	 * @param \WP_Error $error Errore.
	 * @return \WP_Error
	 */
	private function fail( \WP_Error $error ) {
		update_option(
			self::STATUS_OPTION,
			array(
				'ok'      => false,
				// Il codice serve all'admin per dire al merchant cosa fare:
				// senza, resterebbe solo il testo tecnico di WordPress.
				'code'    => $error->get_error_code(),
				'message' => $error->get_error_message(),
				'time'    => time(),
			)
		);

		return $error;
	}

	/**
	 * Crea o aggiorna un dataset.
	 *
	 * @param array $data Campi.
	 * @return int ID del dataset.
	 */
	public function upsert_dataset( array $data ) {
		global $wpdb;

		$table = Install::table( 'datasets' );
		$slug  = (string) $data['slug'];

		$existing = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own table; WordPress has no API for it, and hot reads are cached in a transient
			$wpdb->prepare( 'SELECT id FROM %i WHERE slug = %s', $table, $slug )
		);

		$row = wp_parse_args(
			$data,
			array(
				'label'         => $slug,
				'carrier'       => null,
				'country'       => null,
				'version'       => gmdate( 'Y.m.d' ),
				'checksum'      => '',
				'origin'        => 'sync',
				'requires_plan' => 'pro',
				'is_enabled'    => 1,
				'synced_at'     => current_time( 'mysql', true ),
			)
		);

		if ( $existing ) {
			$wpdb->update( $table, $row, array( 'id' => (int) $existing ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own table; WordPress has no API for it, and hot reads are cached in a transient
			return (int) $existing;
		}

		$row['created_at'] = current_time( 'mysql', true );
		$wpdb->insert( $table, $row ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own table; WordPress has no API for it, and hot reads are cached in a transient

		return (int) $wpdb->insert_id;
	}

	/**
	 * Inserisce le regole di un dataset.
	 *
	 * @param int   $dataset_id ID dataset.
	 * @param array $rules      Regole dal server o da CSV.
	 * @return int Numero di regole valide trattate.
	 */
	public function import_rules( $dataset_id, array $rules ) {
		global $wpdb;

		$table      = Install::table( 'rules' );
		$dataset_id = (int) $dataset_id;

		// Gli hash gia in tabella per questo dataset, letti una volta sola.
		// L'hash e l'impronta del contenuto: se c'e gia, la regola e identica
		// e non c'e niente da aggiornare.
		$presenti = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own table; WordPress has no API for it, and hot reads are cached in a transient
			$wpdb->prepare( 'SELECT hash FROM %i WHERE dataset_id = %d', $table, $dataset_id )
		);
		$presenti = array_flip( (array) $presenti );

		$visti    = array();
		$inseriti = 0;

		foreach ( $rules as $raw ) {
			$rule = $this->riga_da_filo( $dataset_id, (array) $raw );

			if ( null === $rule ) {
				continue;
			}

			$visti[ $rule['hash'] ] = true;

			if ( isset( $presenti[ $rule['hash'] ] ) ) {
				continue;
			}

			$wpdb->insert( $table, $rule ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own table; WordPress has no API for it, and hot reads are cached in a transient
			++$inseriti;
		}

		// Le regole che il server non manda piu vanno tolte, altrimenti una
		// localita tolta a monte resterebbe a sovrapprezzare per sempre.
		$rimosse = $this->delete_rules( $dataset_id, array_keys( array_diff_key( $presenti, $visti ) ) );

		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own table; WordPress has no API for it, and hot reads are cached in a transient
			Install::table( 'datasets' ),
			array( 'rules_count' => count( $visti ) ),
			array( 'id' => $dataset_id )
		);

		/**
		 * Quante regole sono state toccate davvero.
		 *
		 * Serve al changelog della sincronizzazione: un import che non cambia
		 * niente deve poterlo dire, invece di annunciare N regole come se
		 * fossero nuove.
		 */
		do_action( 'mrzones_rules_imported', $dataset_id, count( $visti ), $inseriti, $rimosse );

		return count( $visti );
	}

	/**
	 * Porta un dataset alla versione che il server ha adesso.
	 *
	 * Tre strade, in ordine di costo:
	 *
	 * 1. l'indice dice che siamo pari — **179 byte** e finisce qui;
	 * 2. l'indice conosce il nostro checksum — si scarica la differenza;
	 * 3. non lo conosce (sito fermo da piu rilasci, o checksum manomesso) —
	 *    si scarica il file intero, che e la risposta giusta comunque.
	 *
	 * Un delta rifiutato **non e un guasto**: si ripiega sul file intero senza
	 * dirlo a nessuno. Il delta e un risparmio, e un risparmio che non riesce
	 * si rinuncia, non si segnala come errore a chi vende scarpe.
	 *
	 * @param array $dataset Riga da `Repository::dataset_sincronizzabili()`.
	 * @param bool  $fresco  Scavalca la cache: l'ha chiesto il merchant.
	 * @return array|\WP_Error Com'e andata, per il changelog.
	 */
	public function sync_dataset( array $dataset, $fresco = false ) {
		$slug   = (string) ( $dataset['slug'] ?? '' );
		$locale = (string) ( $dataset['checksum'] ?? '' );
		$client = new Client();

		if ( '' === $slug ) {
			return new \WP_Error( 'mrz_sync_senza_slug', __( 'The dataset has no name.', 'mentora-remote-zones' ) );
		}

		/*
		 * **Un dataset dietro licenza prende un'altra strada**, e il contratto
		 * lo dichiarava gia il 7/11 (`docs/02-api-contract.md` §9, punto 4:
		 * «`Client` per i pubblici e `Client_Pro` per i vettori»). Non era mai
		 * stato scritto, e il sintomo era un `mrz_http_404` su ogni vettore: la
		 * rotta pubblica non serve cio che si paga, e non deve.
		 *
		 * ⚠️ E non e «cambiare un client con l'altro». Dietro licenza **i delta
		 * non esistono** — la porta serve `/datasets/{slug}`, cioe il file
		 * intero — e `sync_full()` non si puo riusare, perche chiede un
		 * `country` che un vettore multipaese non ha (`country = null`, 12/11).
		 */
		if ( 'free' !== (string) ( $dataset['requires_plan'] ?? 'free' ) ) {
			return $this->sync_licenza( $dataset, $fresco );
		}

		$indice = $client->delta_index( $slug, $fresco );

		if ( is_wp_error( $indice ) ) {
			return $indice;
		}

		$remoto = (string) ( $indice['current_checksum'] ?? '' );

		if ( '' === $remoto ) {
			return new \WP_Error( 'mrz_sync_indice_illeggibile', __( 'The server did not say which version it has.', 'mentora-remote-zones' ) );
		}

		if ( $remoto === $locale && '' !== $locale ) {
			return array(
				'slug'    => $slug,
				'esito'   => 'invariato',
				'version' => (string) ( $dataset['version'] ?? '' ),
			);
		}

		$voce = isset( $indice['deltas'][ $locale ] ) ? (array) $indice['deltas'][ $locale ] : array();

		if ( ! empty( $voce['file'] ) ) {
			$payload = $client->delta( $slug, (string) $voce['file'] );

			if ( ! is_wp_error( $payload ) ) {
				$esito = $this->apply_delta( $slug, $payload );

				if ( ! is_wp_error( $esito ) ) {
					return array(
						'slug'       => $slug,
						'esito'      => 'delta',
						'version'    => $esito['version'],
						'added'      => $esito['added'],
						'updated'    => $esito['updated'],
						'removed'    => $esito['removed'],
						'summary_it' => $esito['summary_it'],
					);
				}
			}
		}

		return $this->sync_full( $dataset, $fresco );
	}

	/**
	 * Riscarica un dataset per intero, in transazione.
	 *
	 * L'import e gia idempotente, quindi rilanciarlo dopo un'interruzione
	 * rimette le cose a posto da solo. La transazione serve a non lasciare
	 * **nel frattempo** un dataset mezzo vecchio e mezzo nuovo: fra
	 * l'inserimento delle regole nuove e la cancellazione di quelle sparite
	 * c'e un istante in cui ci sono tutte e due, e un carrello calcolato li in
	 * mezzo prenderebbe la prima che trova.
	 *
	 * Senza transazioni si importa lo stesso, e il changelog lo dice: un
	 * dataset che non si aggiorna mai e peggio di un dataset aggiornato senza
	 * rete di sicurezza, visto che la rete la rifa il prossimo import.
	 *
	 * @param array $dataset Riga del dataset.
	 * @param bool  $fresco  Scavalca la cache: l'ha chiesto il merchant.
	 * @return array|\WP_Error
	 */
	/**
	 * Scarica **intero** un dataset che sta dietro la licenza.
	 *
	 * Strada A, decisa da Emanuele il 24/11 su `remote-zones#311`: il file
	 * arriva tutto, e si dichiara un minimo di memoria per la Pro. Le altre
	 * tre — la porta che serve a pezzi, i delta dietro licenza, le due
	 * insieme — costavano lavoro sul server, e quella scelta sta sulla scheda.
	 *
	 * 🔴 **Il cancello della memoria non e prudenza: senza, qui si muore.** Un
	 * `json_decode` che sfonda `memory_limit` e un **fatal error**, non un
	 * `WP_Error`: non torna indietro niente, il changelog resta muto e
	 * l'azione settimanale risulta fallita senza dire perche. Misurato il
	 * 24/11 sui file veri, con `memory_limit = 128M` — il profilo di
	 * `docker/php/hosting-condiviso.ini`:
	 *
	 * | dataset | file | regole | picco |
	 * |---|---|---|---|
	 * | `carrier-fedex-us` | 8,5 MB | 25.966 | 35 MB |
	 * | `carrier-ups-intl` | 21,1 MB | 50.890 | 83 MB |
	 * | `carrier-dhl-world` | 30,6 MB | 88.011 | **non ci sta** |
	 *
	 * E quelli sono picchi di un PHP **nudo**: dentro WordPress il nostro
	 * codice parte quando c'e gia il resto in memoria.
	 *
	 * ⓘ Il cancello guarda il `memory_limit` del sito e non la taglia del
	 * singolo dataset, perche e questo che vuol dire «minimo dichiarato». Il
	 * catalogo saprebbe essere preciso — ogni voce porta `rules_count` — ma
	 * quel numero oggi non entra in tabella, e portarcelo e un cambiamento di
	 * schema per una stima.
	 *
	 * @param array $dataset Riga da `Repository::dataset_sincronizzabili()`.
	 * @param bool  $fresco  Scavalca la cache: l'ha chiesto il merchant.
	 * @return array|\WP_Error
	 */
	private function sync_licenza( array $dataset, $fresco = false ) {
		global $wpdb;

		$slug = (string) $dataset['slug'];

		if ( ! class_exists( __NAMESPACE__ . '\\Client_Pro' ) ) {
			return new \WP_Error(
				'mrz_senza_client_pro',
				__( 'This dataset needs the Pro version.', 'mentora-remote-zones' )
			);
		}

		$bastante = self::memoria_bastante();

		if ( true !== $bastante ) {
			return new \WP_Error(
				'mrz_memoria_insufficiente',
				sprintf(
					/* translators: 1: the site's PHP memory limit, 2: the memory this plugin needs. */
					__( 'Carrier datasets are large and this site allows PHP only %1$s of memory. Ask your host to raise it to at least %2$s: the rules already installed keep working in the meantime.', 'mentora-remote-zones' ),
					$bastante,
					size_format( self::MEMORIA_MINIMA )
				)
			);
		}

		$payload = ( new Client_Pro() )->dataset( $slug, $fresco );

		if ( is_wp_error( $payload ) ) {
			return $payload;
		}

		$transazione = self::transazioni_disponibili();

		if ( $transazione ) {
			$wpdb->query( 'START TRANSACTION' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own table; WordPress has no API for it, and hot reads are cached in a transient
		}

		// ⚠️ `requires_plan` si tiene com'e: `sync_full()` ci scrive `free`
		// perche la i dataset sono pubblici per costruzione, e copiarlo qui
		// farebbe diventare gratuito cio che si paga, in tabella.
		$dataset_id = $this->upsert_dataset(
			array(
				'slug'          => $slug,
				'country'       => $dataset['country'] ?? null,
				'version'       => (string) ( $payload['version'] ?? gmdate( 'Y.m.d' ) ),
				'checksum'      => (string) ( $payload['checksum'] ?? '' ),
				'origin'        => (string) ( $dataset['origin'] ?? 'sync' ),
				'requires_plan' => (string) ( $dataset['requires_plan'] ?? 'pro' ),
			)
		);

		$count = $this->import_rules( $dataset_id, (array) ( $payload['rules'] ?? array() ) );

		$this->import_aliases( (array) ( $payload['aliases'] ?? array() ) );

		if ( $transazione ) {
			$wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own table; WordPress has no API for it, and hot reads are cached in a transient
		}

		return array(
			'slug'        => $slug,
			'esito'       => 'intero',
			'version'     => (string) ( $payload['version'] ?? '' ),
			'regole'      => (int) $count,
			'transazione' => $transazione,
		);
	}

	/**
	 * C'e abbastanza memoria per un dataset dietro licenza?
	 *
	 * @return true|string `true`, oppure il limite del sito in forma leggibile.
	 */
	private static function memoria_bastante() {
		$limite = wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) );

		// `-1` vuol dire «nessun limite», e `0` vuol dire che non si e capito:
		// in tutti e due i casi non si ferma niente. Un cancello che blocca
		// perche non ha saputo leggere un valore e peggio del guaio che evita.
		if ( $limite < 1 || $limite >= self::MEMORIA_MINIMA ) {
			return true;
		}

		return size_format( $limite );
	}

	private function sync_full( array $dataset, $fresco = false ) {
		global $wpdb;

		$slug    = (string) $dataset['slug'];
		$country = strtoupper( (string) ( $dataset['country'] ?? '' ) );

		if ( '' === $country ) {
			return new \WP_Error( 'mrz_sync_senza_paese', __( 'The dataset is not tied to a country.', 'mentora-remote-zones' ) );
		}

		$payload = ( new Client() )->structural( $country, $fresco );

		if ( is_wp_error( $payload ) ) {
			return $payload;
		}

		$transazione = self::transazioni_disponibili();

		if ( $transazione ) {
			$wpdb->query( 'START TRANSACTION' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own table; WordPress has no API for it, and hot reads are cached in a transient
		}

		$dataset_id = $this->upsert_dataset(
			array(
				'slug'          => $slug,
				'country'       => $country,
				'version'       => (string) ( $payload['version'] ?? gmdate( 'Y.m.d' ) ),
				'checksum'      => (string) ( $payload['checksum'] ?? '' ),
				'origin'        => (string) ( $dataset['origin'] ?? 'builtin' ),
				'requires_plan' => 'free',
			)
		);

		// I conteggi veri arrivano dall'azione: `import_rules()` restituisce
		// quante regole ha trattato, non quante ne ha cambiate, e un import
		// che non cambia niente non deve annunciarne 58 come se fossero nuove.
		$mosse = array(
			'inserite' => 0,
			'tolte'    => 0,
		);

		$spia = static function ( $id, $totali, $inseriti, $rimosse ) use ( &$mosse, $dataset_id ) {
			if ( (int) $id === (int) $dataset_id ) {
				$mosse['inserite'] = (int) $inseriti;
				$mosse['tolte']    = (int) $rimosse;
			}
		};

		add_action( 'mrzones_rules_imported', $spia, 10, 4 );
		$count = $this->import_rules( $dataset_id, (array) ( $payload['rules'] ?? array() ) );
		remove_action( 'mrzones_rules_imported', $spia, 10 );

		$this->import_aliases( (array) ( $payload['aliases'] ?? array() ) );

		if ( $transazione ) {
			$wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own table; WordPress has no API for it, and hot reads are cached in a transient
		}

		return array(
			'slug'        => $slug,
			'esito'       => 'intero',
			'version'     => (string) ( $payload['version'] ?? '' ),
			'regole'      => (int) $count,
			'inserite'    => $mosse['inserite'],
			'tolte'       => $mosse['tolte'],
			'transazione' => $transazione,
		);
	}

	/**
	 * Da regola «del filo» a riga di tabella, con il suo hash.
	 *
	 * L'ordine dei campi conta: l'hash e il `sha1` del JSON della riga, quindi
	 * due campi scambiati darebbero un hash diverso per la stessa regola e
	 * l'import non sarebbe piu idempotente. Per questo il calcolo sta **in un
	 * posto solo** e lo chiamano sia l'import intero sia il delta.
	 *
	 * Dentro l'hash c'e anche `dataset_id`, che e l'autoincrement di questo
	 * sito: e la ragione per cui il server non puo calcolare questi hash e per
	 * cui un delta identifica le regole con la chiave di zona. Vedi `Delta`.
	 *
	 * @param int   $dataset_id ID dataset.
	 * @param array $wire       Regola come arriva dal server o dal CSV.
	 * @return array|null Riga pronta per l'insert, o null se la regola non vale.
	 */
	private function riga_da_filo( $dataset_id, array $wire ) {
		$rule = Rule::sanitize( $wire );

		if ( null === $rule ) {
			return null;
		}

		$rule['dataset_id'] = (int) $dataset_id;
		$rule['hash']       = sha1( wp_json_encode( $rule ) );

		// ⚠️ **Dopo l'hash, mai prima.** L'hash e il `sha1` di tutta la riga:
		// calcolando questi tre campi dentro `Rule::sanitize()` cambierebbe
		// l'hash di **ogni** regola, e al primo giro ogni negozio
		// cancellerebbe e reinserirebbe l'intero dataset — 51.786 righe oggi
		// — annunciandole nel changelog come se fossero cambiate. Non sono
		// contenuto: sono un indice del contenuto, e stanno fuori.
		$rule += Rule::estremi_numerici( $rule );

		return $rule;
	}

	/**
	 * Applica un delta a un dataset che il sito ha gia.
	 *
	 * Transazionale per dataset: o passa tutto, o non passa niente. Un delta
	 * applicato a meta e la cosa peggiore che possa succedere a questi dati,
	 * perche nessuno se ne accorge — il dataset ha un numero di regole
	 * plausibile e un checksum che dice di essere aggiornato, e il
	 * sovrapprezzo sbagliato lo scopre un cliente.
	 *
	 * Si rifiuta di partire in tre casi, e ognuno ha la sua via d'uscita, che
	 * e sempre la stessa: scaricare il dataset intero, che e idempotente.
	 *
	 * @param string $slug    Slug del dataset.
	 * @param array  $payload Payload letto dal server.
	 * @return array|\WP_Error Il changelog applicato.
	 */
	public function apply_delta( $slug, array $payload ) {
		global $wpdb;

		$delta = Delta::valida( $payload );

		if ( null === $delta ) {
			return new \WP_Error( 'mrz_delta_illeggibile', __( 'The update could not be read.', 'mentora-remote-zones' ) );
		}

		if ( $delta['slug'] !== (string) $slug ) {
			return new \WP_Error( 'mrz_delta_altro_dataset', __( 'The update belongs to a different dataset.', 'mentora-remote-zones' ) );
		}

		$datasets = Install::table( 'datasets' );

		$riga = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own table; WordPress has no API for it, and hot reads are cached in a transient
			$wpdb->prepare( 'SELECT id, checksum FROM %i WHERE slug = %s', $datasets, $delta['slug'] ),
			ARRAY_A
		);

		// Un delta su un dataset che non abbiamo non e un errore del server:
		// e un sito che parte da zero, e vuole il file intero.
		if ( ! $riga ) {
			return new \WP_Error( 'mrz_delta_senza_base', __( 'This dataset has not been downloaded yet.', 'mentora-remote-zones' ) );
		}

		// Fuori passo: il delta parte da una versione che non e la nostra.
		// Applicarlo comunque vorrebbe dire togliere righe che non abbiamo e
		// tenerne altre che non esistono piu.
		if ( (string) $riga['checksum'] !== $delta['from_checksum'] ) {
			return new \WP_Error( 'mrz_delta_fuori_passo', __( 'This update starts from a different version of the data.', 'mentora-remote-zones' ) );
		}

		if ( ! self::transazioni_disponibili() ) {
			return new \WP_Error( 'mrz_delta_senza_transazioni', __( 'The database cannot apply this update safely.', 'mentora-remote-zones' ) );
		}

		$dataset_id = (int) $riga['id'];
		$regole     = Install::table( 'rules' );

		$wpdb->query( 'START TRANSACTION' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own table; WordPress has no API for it, and hot reads are cached in a transient

		// Le zone da togliere sono due insiemi: quelle rimosse, e quelle che
		// una modifica rimpiazza. Senza il secondo, una zona modificata
		// resterebbe in tabella **due volte** — la riga vecchia ha un hash
		// diverso, quindi l'inserimento non la riconosce — e il motore
		// sceglierebbe la prima che trova.
		$chiavi = $delta['removed'];

		foreach ( $delta['updated'] as $wire ) {
			$chiave = Delta::chiave( (array) $wire );

			if ( '' !== $chiave ) {
				$chiavi[] = $chiave;
			}
		}

		$tolte = $this->delete_by_keys( $dataset_id, array_values( array_unique( $chiavi ) ) );

		if ( is_wp_error( $tolte ) ) {
			$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own table; WordPress has no API for it, and hot reads are cached in a transient
			return $tolte;
		}

		$messe    = 0;
		$scartate = 0;

		foreach ( array_merge( $delta['added'], $delta['updated'] ) as $wire ) {
			$rule = $this->riga_da_filo( $dataset_id, (array) $wire );

			if ( null === $rule ) {
				++$scartate;
				continue;
			}

			if ( false === $wpdb->insert( $regole, $rule ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own table; WordPress has no API for it, and hot reads are cached in a transient
				$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own table; WordPress has no API for it, and hot reads are cached in a transient

				return new \WP_Error(
					'mrz_delta_insert',
					__( 'The update could not be written; nothing was changed.', 'mentora-remote-zones' )
				);
			}

			++$messe;
		}

		// Una regola scartata vuol dire che il server ci ha mandato qualcosa
		// che non sappiamo leggere: il dataset resterebbe incompleto senza che
		// nessuno lo sappia. Meglio tornare al file intero.
		if ( $scartate > 0 ) {
			$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own table; WordPress has no API for it, and hot reads are cached in a transient

			return new \WP_Error(
				'mrz_delta_regole_rifiutate',
				sprintf(
					/* translators: %d: number of rules that could not be read. */
					_n(
						'%d rule in the update could not be read; nothing was changed.',
						'%d rules in the update could not be read; nothing was changed.',
						$scartate,
						'mentora-remote-zones'
					),
					$scartate
				)
			);
		}

		$totale = (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own table; WordPress has no API for it, and hot reads are cached in a transient
			$wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE dataset_id = %d', $regole, $dataset_id )
		);

		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own table; WordPress has no API for it, and hot reads are cached in a transient
			$datasets,
			array(
				'version'     => $delta['version'],
				'checksum'    => $delta['checksum'],
				'rules_count' => $totale,
				'synced_at'   => current_time( 'mysql', true ),
			),
			array( 'id' => $dataset_id )
		);

		$wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own table; WordPress has no API for it, and hot reads are cached in a transient

		$esito = array(
			'slug'        => $delta['slug'],
			'version'     => $delta['version'],
			'added'       => count( $delta['added'] ),
			'updated'     => count( $delta['updated'] ),
			'removed'     => count( $delta['removed'] ),
			'inserite'    => $messe,
			'tolte'       => (int) $tolte,
			'rules_count' => $totale,
			'summary_it'  => (string) ( $delta['changelog']['summary_it'] ?? '' ),
		);

		/**
		 * Un delta e stato applicato.
		 *
		 * Lo ascolta il changelog della sincronizzazione, che arriva in
		 * STEP-19: la frase che legge il merchant la compone il plugin coi
		 * suoi `_n()`, perche le stringhe visibili sono in inglese e tradotte.
		 * Il `summary_it` del payload resta quello che e — italiano, generato
		 * offline — e serve a noi e a un changelog pubblico.
		 */
		do_action( 'mrzones_delta_applied', $dataset_id, $esito );

		return $esito;
	}

	/**
	 * Toglie dal dataset le regole di queste zone.
	 *
	 * La chiave la calcola MySQL con `Override::sql_chiave()`, cioe con la
	 * stessa definizione che usa PHP: e la coppia di definizioni che due test
	 * controllano da STEP-16, e adesso quei test proteggono anche i delta.
	 *
	 * @param int   $dataset_id ID dataset.
	 * @param array $chiavi     Chiavi di zona.
	 * @return int|\WP_Error Quante righe sono state tolte.
	 */
	private function delete_by_keys( $dataset_id, array $chiavi ) {
		global $wpdb;

		if ( empty( $chiavi ) ) {
			return 0;
		}

		$regole = Install::table( 'rules' );
		$chiave = Override::sql_chiave( 'r' );
		$tolte  = 0;

		// A blocchi: un `IN` con migliaia di valori supera max_allowed_packet
		// su piu di un hosting, e lo supera in silenzio restituendo un errore
		// che somiglia a un problema di rete.
		foreach ( array_chunk( $chiavi, 400 ) as $blocco ) {
			$segni = implode( ', ', array_fill( 0, count( $blocco ), '%s' ) );
			$vals  = array_merge( array( (int) $dataset_id ), $blocco );

			$esito = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own table; WordPress has no API for it, and hot reads are cached in a transient
				$wpdb->prepare(
					"DELETE r FROM %i r WHERE r.dataset_id = %d AND {$chiave} IN ( {$segni} )", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the interpolated part is a table name or a placeholder list built in code, never from input
					array_merge( array( $regole ), $vals )
				)
			);

			if ( false === $esito ) {
				return new \WP_Error(
					'mrz_delta_delete',
					__( 'The update could not be applied; nothing was changed.', 'mentora-remote-zones' )
				);
			}

			$tolte += (int) $esito;
		}

		return $tolte;
	}

	/**
	 * Questo database sa fare le transazioni?
	 *
	 * Le tabelle le crea `dbDelta` senza dichiarare l'engine, quindi prendono
	 * quello di default del server: InnoDB da MySQL 5.7, ma su un hosting
	 * vecchio puo ancora essere MyISAM. E il caso che fa male, perche MyISAM
	 * **non da errore** su `START TRANSACTION`: la ignora, e un delta
	 * interrotto a meta resterebbe meta applicato senza un solo avviso.
	 *
	 * @return bool
	 */
	private static function transazioni_disponibili() {
		global $wpdb;

		static $esito = null;

		if ( null !== $esito ) {
			return $esito;
		}

		$engine = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own table; WordPress has no API for it, and hot reads are cached in a transient
			$wpdb->prepare(
				'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s',
				Install::table( 'rules' )
			)
		);

		$esito = 'innodb' === strtolower( (string) $engine );

		return $esito;
	}

	/**
	 * Toglie dal dataset le regole con questi hash.
	 *
	 * @param int   $dataset_id ID dataset.
	 * @param array $hashes     Hash da togliere.
	 * @return int Quante ne sono state tolte.
	 */
	private function delete_rules( $dataset_id, array $hashes ) {
		global $wpdb;

		if ( ! $hashes ) {
			return 0;
		}

		$table = Install::table( 'rules' );
		$tolte = 0;

		// A blocchi: un dataset vettore puo averne migliaia, e una query con
		// migliaia di segnaposto sfonda max_allowed_packet.
		foreach ( array_chunk( $hashes, 200 ) as $blocco ) {
			$segnaposto = implode( ', ', array_fill( 0, count( $blocco ), '%s' ) );
			$argomenti  = array_merge( array( $dataset_id ), $blocco );

			$tolte += (int) $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own table; WordPress has no API for it, and hot reads are cached in a transient
				$wpdb->prepare(
					"DELETE FROM %i WHERE dataset_id = %d AND hash IN ({$segnaposto})", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the interpolated part is a table name or a placeholder list built in code, never from input
					array_merge( array( $table ), $argomenti )
				)
			);
		}

		return $tolte;
	}

	/**
	 * Inserisce gli alias di localita.
	 *
	 * @param array $aliases Elenco di {country, alias, city}.
	 * @return void
	 */
	public function import_aliases( array $aliases ) {
		global $wpdb;

		$table = Install::table( 'city_aliases' );

		foreach ( $aliases as $alias ) {
			$country = strtoupper( substr( (string) ( $alias['country'] ?? '' ), 0, 2 ) );
			$from    = Normalizer::city( $alias['alias'] ?? '' );
			$to      = Normalizer::city( $alias['city'] ?? '' );

			if ( '' === $country || '' === $from || '' === $to ) {
				continue;
			}

			$wpdb->replace( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own table; WordPress has no API for it, and hot reads are cached in a transient
				$table,
				array(
					'country'    => $country,
					'alias_norm' => $from,
					'city_norm'  => $to,
				)
			);
		}
	}

	/**
	 * Toglie i dataset builtin, per rifare il paese base da zero.
	 *
	 * Le regole inserite a mano dal merchant (origin 'manual') non si toccano.
	 *
	 * @return void
	 */
	private function delete_builtin_datasets() {
		global $wpdb;

		$sets  = Install::table( 'datasets' );
		$rules = Install::table( 'rules' );

		$ids = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own table; WordPress has no API for it, and hot reads are cached in a transient
			$wpdb->prepare( 'SELECT id FROM %i WHERE origin = %s', $sets, 'builtin' )
		);

		foreach ( (array) $ids as $id ) {
			$wpdb->delete( $rules, array( 'dataset_id' => (int) $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own table; WordPress has no API for it, and hot reads are cached in a transient
			$wpdb->delete( $sets, array( 'id' => (int) $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own table; WordPress has no API for it, and hot reads are cached in a transient
		}
	}
}
