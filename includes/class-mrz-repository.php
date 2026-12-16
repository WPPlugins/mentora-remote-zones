<?php
/**
 * Accesso alle regole e alle fasce.
 *
 * Il filtro paese sta nella query SQL e non in PHP: su un dataset
 * mondiale la differenza e fra qualche centinaio di righe e decine di
 * migliaia caricate a ogni calcolo del carrello.
 *
 * @package Mentora\RemoteZones
 */

namespace Mentora\RemoteZones;

defined( 'ABSPATH' ) || exit;

/**
 * Tutte le letture dal database, in un posto solo.
 */
class Repository {

	/** Durata della cache delle regole di un paese. */
	private const CACHE_TTL = DAY_IN_SECONDS;

	/**
	 * Il principio delle chiavi della cache delle regole.
	 *
	 * Sta qui e non dentro le funzioni perche lo usano in due: chi scrive la
	 * chiave e **la scopa che la cerca**. Scritto due volte si scolla, e si e
	 * gia scollato: vedi il commento in `flush_cache()`.
	 */
	private const PREFISSO_CACHE = 'mrzones_rules_';

	/** L'`origin` delle regole scritte dal merchant: le sue, non nostre. */
	/*
	 * ⚠️ `protected` e non `private`, perche una sottoclasse la legge. Una
	 * costante privata ereditata e un errore fatale a tempo di esecuzione che
	 * il lint non vede: successo il 7/11 con `Client::slug_valido()`.
	 */
	public const ORIGINE_MERCHANT = 'manual';

	/**
	 * Il pezzo di SQL che riconosce una zona esclusa dal merchant.
	 *
	 * Due casi in uno: la singola zona, agganciata alla chiave stabile, e il
	 * **paese intero**, che e una riga sola con `match_type = country`. Il
	 * secondo non e la somma delle zone di quel paese: vale anche per quelle
	 * che arriveranno domani con un aggiornamento, ed e proprio il caso in
	 * cui il merchant si fiderebbe.
	 *
	 * @return string
	 */
	private function esclusa_sql() {
		$over = Install::table( 'overrides' );

		return sprintf(
			'EXISTS ( SELECT 1 FROM %s o WHERE o.match_key = %s'
			. " OR ( o.match_type = 'country' AND o.country = r.country ) )",
			$over,
			Override::sql_chiave( 'r' )
		);
	}

	/**
	 * Le regole che possono riguardare **questo** indirizzo, filtrate per piano.
	 *
	 * Fuori dal perimetro del piano non si carica niente e il plugin resta
	 * zitto: niente sovrapprezzo e nemmeno blocco. Un negozio in free che
	 * spedisce in Russia spedisce — semplicemente il sovrapprezzo non viene
	 * calcolato. Decisione del 29/10/2026, domanda 11 in docs/03-domande.md.
	 *
	 * Fino al 10/11 qui si caricavano **tutte** le regole del paese. Con un
	 * dataset di vettore da 26.000 CAP quella lista non sta in nessuna cache
	 * — misurata: 15,56 MB contro il tetto di 1 MB di memcached, che rifiuta
	 * **senza dire niente** — e sarebbe uscita da MySQL a ogni calcolo del
	 * carrello. Adesso sono due insiemi: le larghe, poche e in cache, e
	 * quelle del CAP, lette dall'indice. `remote-zones#85`.
	 *
	 * @param string $country  Codice ISO.
	 * @param string $postcode CAP dell'indirizzo, anche non normalizzato.
	 * @param string $city     Citta dell'indirizzo, anche non normalizzata.
	 * @return array
	 */
	public function rules_for_address( $country, $postcode = '', $city = '' ) {
		$country = strtoupper( (string) $country );

		if ( '' === $country ) {
			return array();
		}

		$cap   = Normalizer::postcode( (string) $postcode, $country );
		$citta = Normalizer::city( (string) $city );

		return array_merge(
			$this->regole_larghe( $country ),
			$this->regole_di_intervallo( $country, $cap ),
			$this->regole_di_citta( $country, $citta ),
			$this->regole_del_cap( $country, $cap )
		);
	}

	/**
	 * Le regole del paese che **non** si scelgono dal CAP esatto.
	 *
	 * Sono poche e stabili, quindi si caricano tutte e si tengono in cache
	 * come si faceva prima: misurate il 10/11 sui due seed, il paese piu
	 * carico e il Regno Unito con **23**, e in tutto il mondo sono 350.
	 *
	 * 🔴 **Quel giorno e arrivato, ed e STEP-26.** DHL porta **12.505**
	 * intervalli per il solo Giappone (misurato il 13/11 sul file vero), cioe
	 * 544 volte il limite di allora: gli `postcode_range` sono usciti di qui
	 * e se li prende `regole_di_intervallo()`, che chiede al database le
	 * candidate dell'indirizzo invece di caricare il paese.
	 *
	 * ✅ **E quel giorno e arrivato il 15/11, con UPS internazionale**: le
	 * regole di sola citta della Nigeria sono passate da 1.494 a **2.606**,
	 * cioe **1,76 MB** serializzate, sopra il tetto. Adesso se le prende
	 * `regole_di_citta()`, e qui restano solo `country`, `region`,
	 * `postcode_prefix` e `postcode_regex`.
	 *
	 * 🎯 **Da allora questo insieme non dipende piu dal volume dei vettori**:
	 * i vettori portano CAP, intervalli e citta, che adesso si chiedono tutti
	 * per candidate. Quello che si carica tutto e legato alla forma del seed
	 * **strutturale** — 180 regole in tutto il mondo, misurate il 15/11 — che
	 * cresce di qualche riga all'anno. Il limite non si sposta piu in avanti:
	 * ha smesso di esistere.
	 *
	 * @param string $country Codice ISO, gia maiuscolo.
	 * @return array
	 */
	private function regole_larghe( $country ) {

		// Il perimetro del piano governa i **dati di Mentora**, non quelli del
		// merchant: una regola che si e scritto lui vale ovunque, anche in
		// free. Prima il filtro cadeva prima di guardare da dove veniva la
		// regola, quindi una riga scritta a mano per la Francia spariva senza
		// un errore — mentre la tabella free/Pro le promette in tutte e due le
		// versioni. Domanda 14 del 29/10.
		// Nessun limite: nel pacchetto gratuito il perimetro non esiste, e la
		// riga che lo mette **non viene distribuita**.
		$coperto = true;

		// La chiave porta lo stato del perimetro: cosi cambiare piano non fa
		// leggere la lista dell'altro.
		$key    = self::PREFISSO_CACHE . strtolower( $country ) . ( $coperto ? '' : '_m' );
		$cached = get_transient( $key );

		if ( is_array( $cached ) ) {
			return $cached;
		}

		global $wpdb;

		$rules_table = Install::table( 'rules' );
		$sets_table  = Install::table( 'datasets' );

		$filtro = $coperto ? '' : ' AND d.origin = %s';
		$args   = $coperto ? array( $country ) : array( $country, self::ORIGINE_MERCHANT );

		// Le zone che il merchant ha escluso non si caricano affatto: cosi il
		// motore non le vede, e tutti i consumatori — carrello, blocco, prova
		// indirizzo — si comportano allo stesso modo senza doverselo ricordare.
		$esclusa = $this->esclusa_sql();

		// `{$filtro}` e `{$esclusa}` sono frammenti di SQL composti qui sopra
		// da stringhe scritte in questo file: il primo e una di due costanti,
		// il secondo esce da `esclusa_sql()`, che mette insieme nomi di colonna
		// e un `%s`. Niente di quello che ci sta dentro arriva da fuori, ed e
		// per questo che l'eccezione nomina **una** regola invece di spegnere
		// tutta `WordPress.DB`: se un domani uno dei due portasse un valore,
		// un'altra regola lo direbbe.
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the interpolated part is a table name or a placeholder list built in code, never from input
		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own table; WordPress has no API for it, and hot reads are cached in a transient
			$wpdb->prepare(
				"SELECT r.*, d.slug AS dataset_slug
				 FROM %i r
				 INNER JOIN %i d ON d.id = r.dataset_id
				 WHERE r.country = %s AND d.is_enabled = 1{$filtro}
				   AND r.match_type NOT IN ( 'postcode', 'postcode_city', 'postcode_range', 'city' )
				   AND NOT {$esclusa}",
				array_merge( array( $rules_table, $sets_table ), $args )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$rows = is_array( $rows ) ? $rows : array();

		set_transient( $key, $rows, self::CACHE_TTL );

		return $rows;
	}

	/**
	 * Gli intervalli che possono contenere **questo** CAP.
	 *
	 * Fino a STEP-26 stavano con le altre regole larghe, caricate tutte e
	 * tenute in un transient. Funzionava finche erano 157 in tutto il mondo;
	 * DHL ne porta **12.505 per il solo Giappone**, cioe un transient che
	 * torna sopra il tetto di 1 MB che memcached applica **senza dire
	 * niente** — il difetto di `remote-zones#85`, che non era la lentezza ma
	 * il silenzio.
	 *
	 * 🔴 **Il filtro e un soprainsieme, e deve restarlo.** Chi decide e
	 * `Matcher::in_range()`, che non confronta stringhe: spezza il CAP in
	 * area e numero e confronta i **numeri**. Qui si ripete solo la parte che
	 * l'indice sa fare — stessa area, numero fra gli estremi — e la regola
	 * della lunghezza uguale per i CAP numerici la applica il motore dopo.
	 * Se questa query stringesse **piu** di `in_range()`, perderebbe regole
	 * buone senza che nessuno veda un errore.
	 *
	 * ⚠️ **`pc_area IS NULL` fa passare la riga, e non e una svista**: sono le
	 * regole importate prima che le colonne esistessero, o quelle i cui
	 * estremi non si spezzano. Finche non le riscrive un import, si caricano
	 * tutte come prima — piu lente, mai perse. E l'unica forma in cui
	 * aggiungere colonne a un sito gia installato non puo togliere un
	 * sovrapprezzo che oggi si applica.
	 *
	 * Non si mettono in cache, per la stessa ragione di `regole_del_cap()`.
	 *
	 * @param string $country Codice ISO, gia maiuscolo.
	 * @param string $cap     CAP gia normalizzato.
	 * @return array
	 */
	private function regole_di_intervallo( $country, $cap ) {
		global $wpdb;

		// Nessun limite: nel pacchetto gratuito il perimetro non esiste, e la
		// riga che lo mette **non viene distribuita**.
		$coperto = true;
		$pezzi   = '' === $cap ? null : Normalizer::split( $cap );

		$rules_table = Install::table( 'rules' );
		$sets_table  = Install::table( 'datasets' );
		$esclusa     = $this->esclusa_sql();

		$filtro = $coperto ? '' : ' AND d.origin = %s';
		$args   = $coperto ? array( $country ) : array( $country, self::ORIGINE_MERCHANT );

		// Senza un CAP che si spezzi non si puo restringere niente: si
		// caricano tutti gli intervalli del paese, cioe esattamente quello
		// che si faceva prima. Meglio lento che incompleto.
		if ( null === $pezzi ) {
			$stretta = '';
		} else {
			$stretta = ' AND ( r.pc_area IS NULL'
				. ' OR ( r.pc_area = %s AND %d >= r.pc_from_num AND %d <= r.pc_to_num ) )';
			$args[]  = (string) $pezzi['area'];
			$args[]  = (int) $pezzi['number'];
			$args[]  = (int) $pezzi['number'];
		}

		// 🔴 **`STRAIGHT_JOIN`, e il motivo e misurato** (15/11,
		// `remote-zones#189`). Senza, MySQL parte da `datasets` — dieci
		// righe, sembra il tavolo piccolo — e poi legge le regole con
		// l'indice `dataset_hash`, cioe per `dataset_id`, che del paese e
		// dell'intervallo non sa niente: ventunmila righe per dataset. Su
		// un negozio con dentro i cinque vettori, un indirizzo americano
		// costava **220 ms a ogni calcolo del carrello**, cioe a ogni
		// cambio di indirizzo nel checkout a blocchi. Con la parola:
		// **20 ms**. Giappone da 27 a 9, Italia da 13 a 1,4.
		//
		// ⚠️ Non si tocca: e l'unica delle quattro query delle candidate che
		// ne ha bisogno, perche e l'unica senza un'uguaglianza selettiva —
		// le altre tre restringono su `postcode_norm` o `city_norm` e stanno
		// sotto il millisecondo anche con l'ordine sbagliato. Qui il
		// restringimento e un intervallo, e il pianificatore non lo vede.
		//
		// ⓘ E le altre tre strade sono state misurate e **non servono**:
		// `ANALYZE TABLE` non sposta niente (211 ms dopo), `FORCE INDEX
		// (lookup_range_num)` arriva solo a 52, e spezzare l'`OR` in due
		// query resta a 318 — perche il costo non e la disgiunzione, e
		// l'ordine, e anche il ramo `pc_area IS NULL` lo paga.
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the interpolated part is a table name or a placeholder list built in code, never from input
		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own table; WordPress has no API for it, and a per-postcode cache would grow with the shop's customers
			$wpdb->prepare(
				"SELECT STRAIGHT_JOIN r.*, d.slug AS dataset_slug
				 FROM %i r
				 INNER JOIN %i d ON d.id = r.dataset_id
				 WHERE r.country = %s AND d.is_enabled = 1{$filtro}
				   AND r.match_type = 'postcode_range'
				   AND NOT {$esclusa}{$stretta}",
				array_merge( array( $rules_table, $sets_table ), $args )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Le regole che nominano **questa** citta.
	 *
	 * Fino al 15/11 stavano con le altre regole larghe, caricate tutte. Con
	 * UPS internazionale la Nigeria ne ha **2.606** — 1,76 MB serializzate,
	 * sopra il tetto di 1 MB che memcached applica **senza dire niente**, cioe
	 * il difetto di `remote-zones#85` tornato dall'altra porta.
	 *
	 * ⚠️ **Senza citta si torna un insieme vuoto, e non e una rinuncia**:
	 * `Matcher::rule_applies()` per il tipo `city` comincia con
	 * `'' !== $city`, quindi senza citta nessuna regola `city` puo scattare.
	 * Non caricarle e **esatto**, non prudente.
	 *
	 * 🔴 **E si chiede il nome scritto E quello risolto dagli alias.** Il
	 * motore risolve l'alias **prima** di confrontare — `INISHMORE` diventa
	 * `INIS MOR` — quindi un filtro sul solo nome scritto perderebbe la regola
	 * di chi scrive la grafia alternativa, **in silenzio**. Due valori invece
	 * di uno non costano niente e non possono perdere niente, nemmeno se la
	 * mappa cambiasse fra le due letture.
	 *
	 * @param string $country Codice ISO, gia maiuscolo.
	 * @param string $citta   Citta gia normalizzata.
	 * @return array
	 */
	private function regole_di_citta( $country, $citta ) {
		if ( '' === $citta ) {
			return array();
		}

		global $wpdb;

		// Nessun limite: nel pacchetto gratuito il perimetro non esiste, e la
		// riga che lo mette **non viene distribuita**.
		$coperto = true;
		$alias   = $this->aliases_for_country( $country );
		$nomi    = array( $citta );

		if ( isset( $alias[ $citta ] ) && $alias[ $citta ] !== $citta ) {
			$nomi[] = (string) $alias[ $citta ];
		}

		$rules_table = Install::table( 'rules' );
		$sets_table  = Install::table( 'datasets' );
		$esclusa     = $this->esclusa_sql();

		$filtro = $coperto ? '' : ' AND d.origin = %s';
		$args   = $coperto ? array( $country ) : array( $country, self::ORIGINE_MERCHANT );
		$args   = array_merge( $args, $nomi );
		$posti  = implode( ', ', array_fill( 0, count( $nomi ), '%s' ) );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the interpolated part is a table name or a placeholder list built in code, never from input
		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own table; WordPress has no API for it, and a per-city cache would grow with the shop's customers
			$wpdb->prepare(
				"SELECT r.*, d.slug AS dataset_slug
				 FROM %i r
				 INNER JOIN %i d ON d.id = r.dataset_id
				 WHERE r.country = %s AND d.is_enabled = 1{$filtro}
				   AND r.match_type = 'city'
				   AND r.city_norm IN ( {$posti} )
				   AND NOT {$esclusa}",
				array_merge( array( $rules_table, $sets_table ), $args )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Le regole che nominano **questo** CAP, lette dall'indice.
	 *
	 * ⚠️ **Non si mettono in cache, ed e voluto.** Sono una lettura su
	 * `lookup_exact (country, postcode_norm, match_type)`, cioe un indice che
	 * lo schema ha dallo STEP-01: costa quanto leggere il transient, e una
	 * cache per CAP creerebbe una riga in `wp_options` per ogni indirizzo mai
	 * visto da quel negozio. Una cache che cresce col numero dei clienti non
	 * e una cache: e una perdita.
	 *
	 * **Perche questa funzione esiste.** Fino al 10/11 il carrello caricava
	 * **tutte** le regole del paese e le teneva in un transient. Con i 25.966
	 * CAP di FedEx quel transient misura **16,84 MB** — 16,8 volte il tetto
	 * di 1 MB che memcached applica **senza dire niente**: non si sarebbe
	 * scritto mai, e 26.000 righe sarebbero uscite da MySQL a ogni calcolo
	 * del carrello, senza un errore da nessuna parte. `remote-zones#85`.
	 *
	 * Il `Matcher` non sa niente di tutto questo e continua a ricevere un
	 * insieme di regole e a decidere lui: e una classe pura con i suoi casi
	 * di prova addosso, e il modo di non romperla e non toccarla.
	 *
	 * @param string $country Codice ISO, gia maiuscolo.
	 * @param string $cap     CAP gia normalizzato.
	 * @return array
	 */
	private function regole_del_cap( $country, $cap ) {
		if ( '' === $cap ) {
			return array();
		}

		// Nessun limite: nel pacchetto gratuito il perimetro non esiste, e la
		// riga che lo mette **non viene distribuita**.
		$coperto = true;

		global $wpdb;

		$rules_table = Install::table( 'rules' );
		$sets_table  = Install::table( 'datasets' );

		$filtro = $coperto ? '' : ' AND d.origin = %s';
		$args   = $coperto ? array( $country, $cap ) : array( $country, $cap, self::ORIGINE_MERCHANT );

		$esclusa = $this->esclusa_sql();

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the interpolated part is a table name or a placeholder list built in code, never from input
		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own table; WordPress has no API for it, and this is a single indexed read, deliberately not cached
			$wpdb->prepare(
				"SELECT r.*, d.slug AS dataset_slug
				 FROM %i r
				 INNER JOIN %i d ON d.id = r.dataset_id
				 WHERE r.country = %s AND r.postcode_norm = %s AND d.is_enabled = 1{$filtro}
				   AND r.match_type IN ( 'postcode', 'postcode_city' )
				   AND NOT {$esclusa}",
				array_merge( array( $rules_table, $sets_table ), $args )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Una regola, dal suo id.
	 *
	 * Serve a chi deve calcolare la chiave di un'esclusione: si rilegge la
	 * riga dal database invece di fidarsi di quello che arriva nel POST.
	 *
	 * @param int $id Id della regola.
	 * @return array|null
	 */
	public function rule( $id ) {
		global $wpdb;

		$row = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own table; WordPress has no API for it, and hot reads are cached in a transient
			$wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', Install::table( 'rules' ), (int) $id ),
			ARRAY_A
		);

		return $row ? $row : null;
	}

	/**
	 * Alias localita di un paese: ALIAS => CITTA canonica.
	 *
	 * @param string $country Codice ISO.
	 * @return array
	 */
	public function aliases_for_country( $country ) {
		global $wpdb;

		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own table; WordPress has no API for it, and hot reads are cached in a transient
			$wpdb->prepare(
				'SELECT alias_norm, city_norm FROM %i WHERE country = %s',
				Install::table( 'city_aliases' ),
				strtoupper( (string) $country )
			),
			ARRAY_A
		);

		$map = array();
		foreach ( (array) $rows as $row ) {
			$map[ $row['alias_norm'] ] = $row['city_norm'];
		}

		return $map;
	}

	/**
	 * Una fascia.
	 *
	 * @param int $tier Numero fascia.
	 * @return array|null
	 */
	public function tier( $tier ) {
		global $wpdb;

		$row = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own table; WordPress has no API for it, and hot reads are cached in a transient
			$wpdb->prepare( 'SELECT * FROM %i WHERE tier = %d', Install::table( 'tiers' ), (int) $tier ),
			ARRAY_A
		);

		return $row ? $row : null;
	}

	/**
	 * Tutte le fasce, ordinate.
	 *
	 * @return array
	 */
	public function tiers() {
		global $wpdb;

		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own table; WordPress has no API for it, and hot reads are cached in a transient
			$wpdb->prepare( 'SELECT * FROM %i ORDER BY tier ASC', Install::table( 'tiers' ) ),
			ARRAY_A
		);

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Salva una fascia.
	 *
	 * @param int   $tier Numero fascia.
	 * @param array $data Campi da aggiornare.
	 * @return void
	 */
	public function save_tier( $tier, array $data ) {
		global $wpdb;

		$wpdb->update( Install::table( 'tiers' ), $data, array( 'tier' => (int) $tier ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own table; WordPress has no API for it, and hot reads are cached in a transient
	}

	/**
	 * Il pezzo di WHERE che tiene dentro solo cio che il piano riconosce.
	 *
	 * Serve a tutte le query della scheda «Zone riconosciute»: il pannello
	 * deve raccontare **quello che il plugin fara**, non quello che e in
	 * tabella. Prima `stats()` contava le righe e basta, e con due paesi
	 * dentro diceva «65 regole, 2 paesi» mentre il motore ne caricava 58 e
	 * zero del secondo. Un numero che non corrisponde a niente e peggio di
	 * nessun numero.
	 *
	 * ⚠️ **Le condizioni stanno tutte su `r`: la JOIN con i dataset non c'e
	 * piu** (17/11, `remote-zones#221`). Il perimetro diceva
	 * `d.is_enabled = 1`, quindi ogni query della scheda univa le due tabelle
	 * — e MySQL partiva da `datasets`, dieci righe che sembrano il tavolo
	 * piccolo, per poi leggere le regole per `dataset_hash`, **21.140 per
	 * dataset**. Misurato sul sito con 190.711 regole: la pagina da 50 righe
	 * **923 ms**, i paesi **184**, il conto delle righe da riscontrare
	 * **121**. Con gli id al posto della JOIN: **203**, **23**, **38**.
	 * 🎯 E la terza volta in due giorni, dopo `remote-zones#189` (il carrello)
	 * e `remote-zones#188` (l'avviso dei vettori). Si riconosce sempre dalla
	 * **prima riga** dell'`EXPLAIN`, che dice da dove si parte, e mai dalla
	 * colonna `key`, che dice soltanto come si legge il tavolo in cui sei gia
	 * entrato.
	 *
	 * @param array $vals Valori per prepare(), riempiti per riferimento.
	 * @return string Condizioni, gia unite con AND.
	 */
	private function perimetro_where( array &$vals ) {
		$accesi = $this->dataset_accesi();

		// Nessun dataset acceso: nessuna regola riconosciuta. Prima lo diceva
		// la INNER JOIN tornando a mani vuote, adesso lo dice questa riga — e
		// serve davvero, perche `IN ()` non e SQL valido.
		if ( array() === $accesi ) {
			return '1 = 0';
		}

		$where = array( 'r.dataset_id IN (' . $this->segnaposti( array_keys( $accesi ), $vals ) . ')' );

		// Il perimetro, dove esiste: la riga non viaggia nel pacchetto
		// gratuito, e li quello che resta e «tutti i dataset accesi».

		return implode( ' AND ', $where );
	}

	/**
	 * Un elenco di segnaposto, con i valori messi in fila nello stesso ordine.
	 *
	 * ⚠️ **L'ordine e tutto.** `prepare()` sostituisce i segnaposto uno dopo
	 * l'altro, quindi riempire `$vals` in un ordine diverso da quello in cui i
	 * pezzi finiscono nella query mette i valori nelle caselle sbagliate — e
	 * non da errore: da un risultato sbagliato. Si chiama questa funzione
	 * mentre si compone il pezzo di SQL, mai prima e mai dopo.
	 *
	 * @param array  $elenco Valori.
	 * @param array  $vals   Da riempire, per riferimento.
	 * @param string $tipo   Segnaposto da usare: `%d` o `%s`.
	 * @return string I segnaposto separati da virgola.
	 */
	public function segnaposti( array $elenco, array &$vals, $tipo = '%d' ) {
		foreach ( $elenco as $valore ) {
			$vals[] = '%d' === $tipo ? (int) $valore : (string) $valore;
		}

		return implode( ', ', array_fill( 0, count( $elenco ), $tipo ) );
	}

	/**
	 * I dataset accesi, per id: slug, etichetta e origine.
	 *
	 * Dieci righe su un negozio Pro con tutti i vettori, una in gratuito. Le
	 * legge chi prima faceva una JOIN su centonovantamila regole per sapere
	 * **tre stringhe**.
	 *
	 * ⓘ Non si tiene da parte di proposito: la chiamano tre metodi nello
	 * stesso caricamento di pagina e costa 0,1 ms l'una. Una memoria qui
	 * dentro sarebbe uno stato che puo invecchiare dentro la richiesta — e
	 * questo progetto ha gia pagato abbastanza cache che dicevano il falso in
	 * silenzio.
	 *
	 * @return array<int, array<string, string>> id => slug, label, origin.
	 */
	private function dataset_accesi() {
		$righe = (array) $this->query(
			'SELECT id, slug, label, origin FROM ' . Install::table( 'datasets' ) . ' WHERE is_enabled = 1',
			array()
		);

		$per_id = array();

		foreach ( $righe as $riga ) {
			$per_id[ (int) $riga['id'] ] = array(
				'slug'   => (string) $riga['slug'],
				'label'  => (string) $riga['label'],
				'origin' => (string) $riga['origin'],
			);
		}

		return $per_id;
	}

	/**
	 * Esegue una query che potrebbe non avere segnaposto.
	 *
	 * `prepare()` protesta se la chiami senza valori, e in Pro senza filtri
	 * non ce n'e nemmeno uno.
	 *
	 * @param string $sql    Query.
	 * @param array  $vals   Valori.
	 * @param string $metodo Metodo di $wpdb da usare.
	 * @return mixed
	 */
	protected function query( $sql, array $vals, $metodo = 'get_results' ) {
		global $wpdb;

		// Senza valori non c'e niente da preparare: `$sql` arriva gia composto
		// dai metodi qui sotto, con i nomi di tabella messi da `Install::table()`
		// e **ogni** valore gia ridotto a `%s`/`%d` in `$vals`. La riga sopra
		// e l'unico punto in cui il testo entra nel database, quindi e l'unico
		// in cui metterlo a posto serva davvero: chi aggiunge una query qui
		// dentro deve passare da `$vals`, non concatenare.
		$finale = $vals ? $wpdb->prepare( $sql, $vals ) : $sql; // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the query text is assembled from literals and %i/%s placeholders, never from input

		if ( 'get_results' === $metodo ) {
			return $wpdb->get_results( $finale, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the query text is assembled from literals and %i/%s placeholders, never from input
		}

		return $wpdb->$metodo( $finale ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the query text is assembled from literals and %i/%s placeholders, never from input
	}

	/**
	 * Le zone che il piano attuale riconosce, per la scheda in admin.
	 *
	 * @param array $args country, search, to_verify, page, per_page.
	 * @return array rows, total, page, per_page, pages.
	 */
	public function zones( array $args = array() ) {
		$args = wp_parse_args(
			$args,
			array(
				'country'   => '',
				'search'    => '',
				'to_verify' => false,
				'page'      => 1,
				'per_page'  => 50,
			)
		);

		global $wpdb;

		$rules = Install::table( 'rules' );

		$vals  = array();
		$where = $this->perimetro_where( $vals );

		if ( '' !== (string) $args['country'] ) {
			$where .= ' AND r.country = %s';
			$vals[] = strtoupper( (string) $args['country'] );
		}

		if ( $args['to_verify'] ) {
			$where .= " AND r.confidence = 'to_verify'";
		}

		$cerca = trim( (string) $args['search'] );

		if ( '' !== $cerca ) {
			// Si cerca sia nel nome leggibile sia nei valori di confronto: chi
			// cerca «stromboli» e chi cerca «98050» vogliono la stessa riga.
			$like   = '%' . $wpdb->esc_like( $cerca ) . '%';
			$where .= ' AND ( r.locality LIKE %s OR r.city_norm LIKE %s OR r.postcode_norm LIKE %s OR r.postcode_from LIKE %s OR r.postcode_prefix LIKE %s )';
			$vals   = array_merge( $vals, array_fill( 0, 5, $like ) );
		}

		$da = "FROM {$rules} r WHERE {$where}";

		$total = (int) $this->query( "SELECT COUNT(*) {$da}", $vals, 'get_var' );

		$per    = max( 1, min( 200, (int) $args['per_page'] ) );
		$pagine = max( 1, (int) ceil( $total / $per ) );
		$pagina = min( $pagine, max( 1, (int) $args['page'] ) );

		// Le escluse **si vedono**, segnate: nasconderle vorrebbe dire che non
		// si possono piu rimettere dentro. E la chiave viaggia con la riga,
		// perche e quella che serve al pulsante per toglierle.
		$esclusa = $this->esclusa_sql();
		$chiave  = Override::sql_chiave( 'r' );

		$rows = $this->query(
			"SELECT r.*, {$esclusa} AS esclusa, {$chiave} AS match_key
			 {$da}
			 ORDER BY r.country ASC, r.locality ASC, r.id ASC
			 LIMIT %d OFFSET %d",
			array_merge( $vals, array( $per, ( $pagina - 1 ) * $per ) )
		);

		$rows = is_array( $rows ) ? $rows : array();

		// Le tre colonne del dataset arrivano da una query di dieci righe,
		// non da una JOIN su centonovantamila. Costava **923 ms** a ogni
		// apertura del pannello, e il colpevole era l `ORDER BY`: unendo le
		// due tabelle MySQL ordinava tutte le righe unite per poi prenderne
		// cinquanta. Senza la JOIN la stessa pagina costa **203 ms**, e le
		// etichette si attaccano qui, dove costano una scansione di dieci
		// voci in memoria (17/11, `remote-zones#221`).
		$accesi = $this->dataset_accesi();
		$vuoto  = array(
			'slug'   => '',
			'label'  => '',
			'origin' => '',
		);

		foreach ( $rows as $i => $riga ) {
			$id   = isset( $riga['dataset_id'] ) ? (int) $riga['dataset_id'] : 0;
			$dato = isset( $accesi[ $id ] ) ? $accesi[ $id ] : $vuoto;

			$rows[ $i ]['dataset_slug']   = $dato['slug'];
			$rows[ $i ]['dataset_label']  = $dato['label'];
			$rows[ $i ]['dataset_origin'] = $dato['origin'];
		}

		return array(
			'rows'     => $rows,
			'total'    => $total,
			'page'     => $pagina,
			'per_page' => $per,
			'pages'    => $pagine,
		);
	}

	/**
	 * I paesi presenti nel perimetro, con quante zone ciascuno.
	 *
	 * @return array CODICE => quante.
	 */
	public function zone_countries() {
		$rules = Install::table( 'rules' );

		$vals  = array();
		$where = $this->perimetro_where( $vals );

		$rows = $this->query(
			"SELECT r.country, COUNT(*) AS quante
			 FROM {$rules} r
			 WHERE {$where}
			 GROUP BY r.country ORDER BY r.country ASC",
			$vals
		);

		$mappa = array();

		foreach ( (array) $rows as $riga ) {
			$mappa[ (string) $riga['country'] ] = (int) $riga['quante'];
		}

		return $mappa;
	}

	/**
	 * Conteggi per la testata del pannello.
	 *
	 * Tutti **dentro il perimetro**, tranne `fuori`, che esiste apposta per
	 * dire la verita quando in tabella c'e roba che il piano non usa: capita
	 * a chi scende da Pro a free, e senza quel numero sembrerebbe che i dati
	 * siano spariti.
	 *
	 * @return array
	 */
	public function stats() {
		$rules = Install::table( 'rules' );

		$vals  = array();
		$where = $this->perimetro_where( $vals );
		$da    = "FROM {$rules} r WHERE {$where}";

		$zone       = (int) $this->query( "SELECT COUNT(*) {$da}", $vals, 'get_var' );
		$to_verify  = (int) $this->query( "SELECT COUNT(*) {$da} AND r.confidence = 'to_verify'", $vals, 'get_var' );
		$in_tabella = (int) $this->query( "SELECT COUNT(*) FROM {$rules}", array(), 'get_var' );

		return array(
			'zones'     => $zone,
			'to_verify' => $to_verify,
			'fuori'     => max( 0, $in_tabella - $zone ),
		);
	}

	/**
	  * Le regole che il negoziante si e scritto, pronte per un CSV.
	  *
	  * Escono tutte, di qualunque paese: sono sue, e un export che gliene
	  * restituisse una parte gli darebbe un file da cui non si torna
	  * indietro.
	 *
	 * @return array
	 */
	public function rules_for_export() {
		$rules = Install::table( 'rules' );
		$sets  = Install::table( 'datasets' );

		$where = 'd.is_enabled = 1 AND d.origin = %s';
		$vals  = array( self::ORIGINE_MERCHANT );

		$rows = $this->query(
			"SELECT r.* FROM {$rules} r INNER JOIN {$sets} d ON d.id = r.dataset_id
			 WHERE {$where}
			 ORDER BY r.country ASC, r.locality ASC, r.id ASC",
			$vals
		);

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Da dove arrivano i dati e di quando sono, in forma breve.
	 *
	 * Breve di proposito: in free i dataset sono uno, in Pro sono 151, e
	 * elencarli tutti riempiva mezza schermata di righe identiche. Dato che
	 * vengono generati insieme hanno la stessa versione, quindi la cosa utile
	 * da dire e **quanti** e **di quando**. L'etichetta per esteso resta solo
	 * quando ce n'e uno: li il nome vale piu del numero.
	 *
	 * @return array
	 */
	public function dataset_status() {
		$sets = Install::table( 'datasets' );

		$rows = $this->query(
			"SELECT label, version, origin, rules_count
			 FROM {$sets} WHERE is_enabled = 1 ORDER BY origin ASC, id ASC",
			array()
		);

		$versioni  = array();
		$etichetta = '';
		$quanti    = 0;
		$miei      = 0;

		foreach ( (array) $rows as $riga ) {
			if ( self::ORIGINE_MERCHANT === $riga['origin'] ) {
				$miei += (int) $riga['rules_count'];
				continue;
			}

			++$quanti;
			$etichetta                    = (string) $riga['label'];
			$versioni[ $riga['version'] ] = true;
		}

		return array(
			'quanti'    => $quanti,
			// Vuota quando le versioni non coincidono: meglio non dire niente
			// che dire quella di uno solo come se valesse per tutti.
			'versione'  => 1 === count( $versioni ) ? (string) key( $versioni ) : '',
			'etichetta' => 1 === $quanti ? $etichetta : '',
			'miei'      => $miei,
		);
	}

	/**
	 * I paesi coperti da piu di un dataset **di vettore**, tutti accesi.
	 *
	 * Non e una curiosita: due vettori sullo stesso paese non dicono la stessa
	 * cosa. Misurato il 10/11 fra FedEx e UPS negli Stati Uniti — 25.777 CAP
	 * in comune, di cui **103 con fascia diversa**. Con tutti e due accesi
	 * vince la fascia piu alta (`Matcher::outranks()`), che e deterministico e
	 * dichiarato, ma non e detto sia quello che vuole chi spedisce con **un**
	 * vettore solo: paga l'opinione dell'altro.
	 *
	 * Il pannello lo **dice** e non lo decide (decisione di Emanuele, 10/11).
	 *
	 * ⚠️ E non dice «spegni l'altro», perche dal pannello **non si puo**:
	 * `is_enabled` sui dataset esiste in tabella ma lo muove solo la
	 * riconciliazione del catalogo. La prima versione di questo commento
	 * diceva «spegnere un dataset si poteva gia», e era falso: corretto il
	 * 12/11. Mandare qualcuno a premere un pulsante che non esiste e la
	 * promessa a vuoto della colonna «Fonte» del 5/11.
	 *
	 * **I paesi si chiedono alle regole, non alla colonna `country` del
	 * dataset** (17/11, `remote-zones#188`). Quella colonna la scrive
	 * `Sync::riconcilia_catalogo()` solo se il dataset copre **un** paese, e
	 * con la Fase 6 tre dataset di vettore su quattro sono multipaese: questa
	 * funzione filtrava `country <> ''` e quindi vedeva **un** paese dove ce
	 * n'erano **76**. E nell'unico che vedeva — gli Stati Uniti — nominava due
	 * vettori su tre, perche `carrier-dhl-world` copre 161 paesi e ha
	 * `country = null`: non era «l'avviso non scatta dove dovrebbe», era
	 * «l'avviso dice il falso anche dove scatta».
	 * 🎯 Il limite stava scritto qui dal 12/11, ma su `carrier-poste-it`, **un
	 * caso solo**, e si leggeva come una stranezza. Tre giorni dopo era il
	 * caso normale: un limite si dichiara **con la condizione che lo tiene
	 * raro**, cosi chi legge sa cosa guardare perche smetta di esserlo.
	 *
	 * ⚠️ **Due query e non una `JOIN`.** La JOIN costa **189,4 ms** contro
	 * 52,5, e il perche sta nella prima riga del suo `EXPLAIN`: si parte da
	 * `datasets`, cinque righe, che sembrano il tavolo piccolo, e poi le regole
	 * si leggono per `dataset_hash`, ventunmila per dataset. E la trappola di
	 * `remote-zones#189`, dove la colonna `key` diceva il vero e mandava
	 * comunque a correggere la cosa sbagliata.
	 *
	 * ⚠️ **Niente indice, ed e misurato** (17/11, sito con 190.711 regole). Un
	 * `KEY (dataset_id, country)` porta la query a **1,6 ms** con `Using index
	 * for group-by`, 266 righe lette invece di 190.263 — ma lo paga **ogni
	 * import di ogni negozio** per un avviso. Il precedente opposto e giusto
	 * per la stessa ragione: `lookup_range_num` (13/11) serve una query del
	 * **carrello**, questa sta in una pagina che paga gia 3.627 ms
	 * (`remote-zones#221`), di cui 52 sono l'1,5%.
	 * ⓘ Il costo cresce col numero di **regole**, non di paesi: mezzo milione
	 * di regole sarebbero circa 150 ms, e il posto dove accorgersene e questo
	 * conto — non un errore, che non arrivera.
	 *
	 * ⚠️ Si guarda la colonna `carrier`, che e il campo che **decide**, non il
	 * prefisso dello slug, che e solo quello che gli somiglia — e la stessa
	 * ragione per cui le righe dei vettori si riconoscono da `scope` e non dal
	 * testo di una nota.
	 *
	 * @return array<string, array<int, string>> Paese -> etichette dei dataset,
	 *                                           ordinate.
	 */
	public function vettori_sovrapposti() {
		$sets  = Install::table( 'datasets' );
		$rules = Install::table( 'rules' );

		$vettori = $this->query(
			"SELECT id, label FROM {$sets}
			 WHERE is_enabled = 1 AND carrier IS NOT NULL AND carrier <> ''",
			array()
		);

		$etichette = array();

		foreach ( (array) $vettori as $riga ) {
			$etichette[ (int) $riga['id'] ] = (string) $riga['label'];
		}

		// Senza nessun vettore acceso non c'e niente da confrontare — e
		// `IN ()` non e SQL valido, quindi la domanda non si pone nemmeno.
		if ( array() === $etichette ) {
			return array();
		}

		$ids       = array_keys( $etichette );
		$segnaposti = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );

		$coppie = $this->query(
			"SELECT dataset_id, country FROM {$rules}
			 WHERE dataset_id IN ({$segnaposti})
			 GROUP BY dataset_id, country",
			$ids
		);

		$per_paese = array();

		foreach ( (array) $coppie as $riga ) {
			$paese = strtoupper( (string) $riga['country'] );
			$id    = (int) $riga['dataset_id'];

			if ( '' === $paese || ! isset( $etichette[ $id ] ) ) {
				continue;
			}

			$per_paese[ $paese ][] = $etichette[ $id ];
		}

		$sovrapposti = array();

		foreach ( $per_paese as $paese => $nomi ) {
			if ( count( $nomi ) < 2 ) {
				continue;
			}

			// Ordinate, perche il pannello raggruppa i paesi che hanno **gli
			// stessi** vettori: con due ordini diversi la stessa coppia
			// comparirebbe due volte, e l'avviso tornerebbe a essere un muro.
			sort( $nomi );

			$sovrapposti[ $paese ] = $nomi;
		}

		ksort( $sovrapposti );

		return $sovrapposti;
	}

	/**
	 * I dataset che questo sito conosce, per slug.
	 *
	 * Serve alla riconciliazione del catalogo (STEP-24), che deve sapere
	 * cosa c'e gia **senza** guardare la copertura: la copertura decide cosa
	 * si sincronizza, non cosa esiste.
	 *
	 * @return array slug => array( 'id' => int, 'is_enabled' => int )
	 */
	/**
	 * Abbiamo almeno una regola per questo paese?
	 *
	  * **Una domanda sui dati** (27/11, `remote-zones#333`). Si chiede alla
	  * tabella: per quel paese c'e qualcosa o no? Se non c'e niente, il
	  * negozio ha spedito la dove noi non sappiamo dirgli niente, ed e un
	  * fatto che vale la pena raccontargli.
	  *
	  * ⓘ Su un sito Pro con i 151 dataset la risposta e quasi sempre «si»,
	  * quindi l'invito si spegne **da solo**. Le regole scritte a mano
	  * contano: se il merchant ha gia coperto la Francia da se, non c
	  * 'e niente da vendergli.
	 *
	 * @param string $country Codice ISO a due lettere.
	 * @return bool
	 */
	public function ha_regole_per( $country ) {
		$country = strtoupper( (string) $country );

		if ( '' === $country ) {
			return false;
		}

		// `LIMIT 1` sull'indice `lookup_exact`, che comincia proprio per
		// `country`: si ferma alla prima riga invece di contarle tutte.
		$trovata = $this->query(
			'SELECT 1 FROM ' . Install::table( 'rules' ) . ' WHERE country = %s LIMIT 1',
			array( $country ),
			'get_var'
		);

		return null !== $trovata;
	}

	public function dataset_per_slug() {
		$righe = (array) $this->query(
			'SELECT id, slug, is_enabled FROM ' . Install::table( 'datasets' ),
			array()
		);

		$per_slug = array();

		foreach ( $righe as $riga ) {
			$per_slug[ (string) $riga['slug'] ] = array(
				'id'         => (int) $riga['id'],
				'is_enabled' => (int) $riga['is_enabled'],
			);
		}

		return $per_slug;
	}

	/**
	 * Spegne i dataset che il catalogo non elenca piu.
	 *
	 * **Spegne, non cancella**, e la differenza non e prudenza: le regole di
	 * un dataset stanno in `wp_mrzones_rules` e le toglie l'import idempotente,
	 * non questa riga. Cancellando il dataset resterebbero **orfane**, cioe
	 * un sovrapprezzo che continua ad applicarsi al carrello senza che
	 * nessuno sappia piu da dove viene.
	 *
	 * Non tocca i dataset `manual`: quelli sono del merchant, e il nostro
	 * catalogo non ha voce in capitolo.
	 *
	 * @param array $slug_del_catalogo Gli slug che il catalogo elenca.
	 * @return array Gli slug spenti adesso.
	 */
	public function spegni_dataset_fuori_catalogo( array $slug_del_catalogo ) {
		global $wpdb;

		$tabella = Install::table( 'datasets' );
		$where   = "origin IN ( 'builtin', 'sync' ) AND is_enabled = 1";
		$vals    = array();

		if ( $slug_del_catalogo ) {
			$where .= ' AND slug NOT IN ( ' . implode( ',', array_fill( 0, count( $slug_del_catalogo ), '%s' ) ) . ' )';
			$vals   = $slug_del_catalogo;
		}

		$da_spegnere = (array) $this->query(
			"SELECT id, slug FROM {$tabella} WHERE {$where}",
			$vals
		);

		foreach ( $da_spegnere as $riga ) {
			$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own table; WordPress has no API for it, and hot reads are cached in a transient
				$tabella,
				array( 'is_enabled' => 0 ),
				array( 'id' => (int) $riga['id'] )
			);
		}

		return array_map(
			static function ( $riga ) {
				return (string) $riga['slug'];
			},
			$da_spegnere
		);
	}

	/**
	 * I dataset che la sincronizzazione deve tenere aggiornati.
	 *
	 * Sono i nostri — `builtin` e `sync` — e mai quelli del merchant: le sue
	 * regole non le ha scritte il server, e un aggiornamento che gliele
	 * sostituisse sarebbe il contrario di quello che gli abbiamo promesso.
	 *
	 * Il filtro del perimetro qui e per paese del **dataset**, non delle sue
	 * regole: un dataset e di un paese solo, e chiedere al server
	 * l'aggiornamento di un paese che il piano non copre vorrebbe dire
	 * scaricare dati che poi il motore non guarda.
	 *
	 * @return array<int,array{slug:string,country:string,checksum:string,version:string}>
	 */
	public function dataset_sincronizzabili() {
		$sets    = Install::table( 'datasets' );
		$vals  = array( 'builtin', 'sync' );
		$where = 'is_enabled = 1 AND origin IN ( %s, %s )';

		// Come sopra: nel gratuito questa riga non c'e, e non c'e nessun
		// paese da escludere. ⓘ Qui il Pro puo anche dire «nessun paese», e
		// allora non c'e niente da sincronizzare.

		return (array) $this->query(
			// ⚠️ `origin` e `requires_plan` servono a chi riceve, e fino al
			// 24/11 non c erano: `Importer::sync_dataset()` decide da
			// `requires_plan` se un dataset va chiesto alla **porta** invece
			// che alla rotta pubblica, e senza quella colonna il bivio non
			// scattava mai — ogni vettore tornava `mrz_http_404`. E
			// `sync_full()` legge `origin` e trovava sempre il valore
			// predefinito. La colonna c era in tabella: non la portava la query.
			"SELECT id, slug, country, version, checksum, origin, requires_plan FROM {$sets} WHERE {$where} ORDER BY slug ASC",
			$vals
		);
	}

	/**
	 * Svuota la cache delle regole.
	 *
	 * @param string $country Codice paese, oppure vuoto per tutti.
	 * @return void
	 */
	public function flush_cache( $country = '' ) {
		global $wpdb;

		if ( '' !== $country ) {
			// Due chiavi per paese: dentro e fuori dal perimetro. Per ognuna
			// si tolgono anche le due righe a mano, perche `delete_transient()`
			// lascia indietro la scadenza quando il valore e gia scaduto —
			// vedi il commento piu sotto.
			foreach ( array( '', '_m' ) as $suffisso ) {
				$nome = self::PREFISSO_CACHE . strtolower( $country ) . $suffisso;
				delete_transient( $nome );
				delete_option( '_transient_' . $nome );
				delete_option( '_transient_timeout_' . $nome );
			}
			return;
		}

		// Un transient sta in **due** righe: `_transient_X` col valore e
		// `_transient_timeout_X` con la scadenza. Cercare solo la prima lascia
		// indietro la seconda, e si vede solo guardando la tabella — il
		// plugin continua a funzionare benissimo con delle sveglie orfane in
		// `wp_options`. Misurato l'1/11: cinque righe `_transient_timeout_`
		// contro un solo valore.
		//
		// Si cerca per **prefisso del nome del transient**, non per schema di
		// chiave: quattro di quelle cinque righe finivano in `_ns`, suffisso
		// di una funzione ritirata il 29/10 (947aeac). Nessuna chiave di oggi
		// le nomina piu, quindi una scopa che conosce solo le chiavi di oggi
		// non le prenderebbe mai.
		// ⚠️ Il prefisso viene da `self::PREFISSO_CACHE`, **non** riscritto a
		// mano. Scritto due volte si e gia scollato una volta: il 9/11 questa
		// riga diceva ancora `_transient_mrz_rules_` mentre le chiavi erano
		// gia `mrzones_rules_`, perche il rinominare dell'8/11 cercava
		// `\bmrz_rules_` e dentro `_transient_mrz_rules_` quel confine non
		// c'e — `_` e un carattere di parola. Risultato: **nessuna scopa
		// senza paese ha funzionato per un giorno**, e un negozio che
		// importava dati nuovi restava alle regole vecchie fino a
		// ventiquattro ore. Nessun errore, nessun avviso.
		$valori   = $wpdb->esc_like( '_transient_' . self::PREFISSO_CACHE ) . '%';
		$scadenze = $wpdb->esc_like( '_transient_timeout_' . self::PREFISSO_CACHE ) . '%';

		$keys = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own table; WordPress has no API for it, and hot reads are cached in a transient
			$wpdb->prepare(
				"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the interpolated part is a table name or a placeholder list built in code, never from input
				$valori,
				$scadenze
			)
		);

		foreach ( (array) $keys as $key ) {
			// **`delete_transient()` da solo non basta**, e il motivo sta nel
			// sorgente di WordPress: cancella la riga della scadenza *solo se*
			// e riuscita a cancellare quella del valore
			// (`wp-includes/option.php`). Una sveglia rimasta sola e quindi
			// irraggiungibile da li, ed e esattamente il caso di queste —
			// sopravvivevano a ogni scopa dal 29 ottobre.
			//
			// Quindi si tolgono tutte e due le cose: la **riga**, qualunque
			// delle due sia, e il transient, che toglie anche la copia nella
			// cache degli oggetti, dove una query non arriva.
			delete_option( (string) $key );
			delete_transient( preg_replace( '/^_transient_(timeout_)?/', '', (string) $key ) );
		}
	}
}
