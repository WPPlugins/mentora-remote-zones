<?php
/**
 * Creazione tabelle e valori iniziali.
 *
 * @package Mentora\RemoteZones
 */

namespace Mentora\RemoteZones;

defined( 'ABSPATH' ) || exit;

/**
 * Tabelle, fasce iniziali e nomi di tabella.
 */
class Install {

	/** Nome dell'opzione che tiene la versione dello schema. */
	public const SCHEMA_OPTION = 'mrzones_schema_version';

	/** Versione dello schema: alzala quando cambi una tabella. */
	public const SCHEMA_VERSION = 1;

	/**
	 * Attivazione.
	 *
	 * **Non contatta nessuno, e non programma nessuno che contatti** (27/11,
	 * `remote-zones#333`, Guideline 7). Fino al 26/11 queste righe
	 * programmavano `mrzones_refresh_base_country` a dieci secondi, cioe uno
	 * scaricamento dal nostro server **senza che nessuno lo avesse chiesto**:
	 * la revisione di wordpress.org lo ha scritto parola per parola.
	 *
	 * Adesso l'attivazione crea le tabelle, mette le fasce e si ferma. Il
	 * negozio parte con **zero regole**, e il pannello gli chiede un clic:
	 * quel clic e il consenso. Non e un ripiego, e la forma che la guideline
	 * prescrive — e un primo scaricamento che fallisce non lascia piu nessuno
	 * a mani vuote, perche dal 24/11 «Aggiorna ora» rimedia davvero
	 * (`remote-zones#314`).
	 *
	 * ⓘ Non si e mai scaricato in modo **sincrono**, e quella ragione vale
	 * ancora: un server lento o irraggiungibile non deve poter bloccare
	 * l'attivazione di un plugin.
	 */
	public static function activate() {
		self::create_tables();
		self::seed_tiers();

		update_option( self::SCHEMA_OPTION, self::SCHEMA_VERSION );

		// `mrz_weekly_sync` era un evento wp_cron programmato **ogni giorno**
		// con un nome che diceva «settimanale» e, soprattutto, senza nessuno
		// che lo ascoltasse: scaffolding della prima ora, scoperto in
		// STEP-19. Si toglie anche dalle installazioni che ce l'hanno gia.
		wp_clear_scheduled_hook( 'mrz_weekly_sync' );

		// Una riattivazione, o un aggiornamento, e l'unico momento in cui
		// conviene passare la scopa sui transient: quelli di uno schema di
		// chiave vecchio non li nomina piu nessuno, e resterebbero in
		// `wp_options` per sempre. Ce n'erano quattro con un suffisso di una
		// funzione ritirata il 29/10, trovati guardando la tabella.
		( new Repository() )->flush_cache();

	}

	/**
	 * Disattivazione: si tolgono gli eventi, i dati restano.
	 */
	public static function deactivate() {
		wp_clear_scheduled_hook( 'mrzones_refresh_base_country' );
		wp_clear_scheduled_hook( 'mrz_weekly_sync' );

		// Un'azione ricorrente che resta in tabella dopo che il plugin non c'e
		// piu da un errore nei log ogni settimana, senza nessuno che sappia
		// di cosa si tratti.
	}

	/**
	 * Nome di default di una fascia, nella lingua del sito.
	 *
	 * @param int $tier 1, 2 o 3.
	 * @return string
	 */
	public static function tier_label( $tier ) {
		switch ( (int) $tier ) {
			case 1:
				return __( 'Light surcharge', 'mentora-remote-zones' );
			case 2:
				return __( 'Standard remote area', 'mentora-remote-zones' );
			case 3:
				return __( 'Hard-to-reach area', 'mentora-remote-zones' );
		}

		/* translators: %d: tier number. */
		return sprintf( __( 'Tier %d', 'mentora-remote-zones' ), (int) $tier );
	}

	/**
	 * Nomi delle tabelle.
	 *
	 * @param string $name Suffisso.
	 * @return string
	 */
	public static function table( $name ) {
		global $wpdb;
		return $wpdb->prefix . 'mrzones_' . $name;
	}

	/**
	 * Crea le tabelle con dbDelta. Lo schema di riferimento e db/schema.sql.
	 *
	 * ⚠️ **`dbDelta()` puo dichiarare di aver creato un indice che non ha
	 * creato** (24/11, `remote-zones#235`, misura originale di `m.chat · Code`).
	 * Quando il **nome** dell'indice e gia occupato da un indice diverso, fa
	 * l'`ADD` senza il `DROP`: l'`ADD` muore con `Duplicate key name`, e il
	 * valore di ritorno **conferma lo stesso**. Su una tabella nuova, o su un
	 * nome mai usato, l'indice nasce giusto — quindi **una prova su un database
	 * pulito non dimostra niente**, e il caso che fa male e l'aggiornamento di
	 * un sito gia in piedi.
	 * ⓘ Qui la trappola oggi **non e armata**: i quattro nomi `UNIQUE` sono nati
	 * cosi e non sono mai cambiati. Misurato il 24/11 su questo sito, che un
	 * `dbDelta` vero l'ha subito (STEP-26 ha aggiunto tre colonne e un indice a
	 * una tabella con 190.711 righe dentro): tutti e quattro risultano `UNIQUE`
	 * in `information_schema`, e righe e distinte coincidono su tutte e quattro.
	 * 🔴 **Si arma il giorno in cui una versione cambia l'unicita o le colonne
	 * di un indice tenendogli il nome.** Quel giorno l'`ALTER` esplicito si
	 * scrive **insieme** al cambiamento, e lo si riscontra chiedendo gli indici
	 * al database — non fidandosi del valore di ritorno.
	 *
	 * ⚠️ E due chiamate si fidano dell'unicita **in silenzio**, cioe senza che
	 * un indice degradato dia errore da nessuna parte:
	 * - `Override::aggiungi()` fa `INSERT IGNORE` e conta su `match_key`: senza
	 *   unicita la stessa esclusione entra due volte, e i conti del pannello
	 *   sbagliano;
	 * - `Importer::import_aliases()` fa `$wpdb->replace()` e conta su
	 *   `alias (country, alias_norm)`: senza unicita il `REPLACE` diventa un
	 *   `INSERT` e la tabella cresce a ogni import.
	 * Le **regole** no: li l'inserimento guarda `false === $wpdb->insert(…)`, e
	 * il vincolo fa da spia — e cosi che il 15/11 `dataset_hash` ha fermato il
	 * primo import di DHL invece di far entrare 8.077 doppioni.
	 * ⓘ `tests/test-schema.php` tiene insieme le due meta: ogni posto che
	 * deduplica in silenzio deve avere la sua `UNIQUE KEY` dichiarata qui.
	 *
	 * ⚠️ E **niente commenti dentro le stringhe `CREATE TABLE`**: `dbDelta`
	 * legge riga per riga e ogni riga che non riconosce la tratta come una
	 * colonna — finisce `ADD COLUMN /*` nel registro, e dall'effetto non si vede
	 * niente. Misurato il 24/11: zero.
	 */
	public static function create_tables() {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset = $wpdb->get_charset_collate();
		$rules   = self::table( 'rules' );
		$sets    = self::table( 'datasets' );
		$alias   = self::table( 'city_aliases' );
		$tiers   = self::table( 'tiers' );
		$log     = self::table( 'log' );
		$over    = self::table( 'overrides' );

		dbDelta(
			"CREATE TABLE {$sets} (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				slug VARCHAR(64) NOT NULL,
				label VARCHAR(128) NOT NULL,
				carrier VARCHAR(32) NULL,
				country CHAR(2) NULL,
				version VARCHAR(32) NOT NULL,
				effective_date DATE NULL,
				source_url VARCHAR(255) NULL,
				rules_count INT UNSIGNED NOT NULL DEFAULT 0,
				checksum CHAR(64) NULL,
				origin VARCHAR(10) NOT NULL DEFAULT 'sync',
				requires_plan VARCHAR(4) NOT NULL DEFAULT 'pro',
				is_enabled TINYINT(1) NOT NULL DEFAULT 1,
				synced_at DATETIME NULL,
				created_at DATETIME NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY slug (slug),
				KEY carrier_country (carrier, country)
			) {$charset};"
		);

		dbDelta(
			"CREATE TABLE {$rules} (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				dataset_id BIGINT UNSIGNED NOT NULL,
				country CHAR(2) NOT NULL,
				match_type VARCHAR(16) NOT NULL,
				postcode_norm VARCHAR(16) NULL,
				postcode_from VARCHAR(16) NULL,
				postcode_to VARCHAR(16) NULL,
				postcode_prefix VARCHAR(8) NULL,
				postcode_regex VARCHAR(128) NULL,
				city_norm VARCHAR(96) NULL,
				region_code VARCHAR(8) NULL,
				locality VARCHAR(96) NULL,
				admin_code VARCHAR(8) NULL,
				zone_type VARCHAR(32) NOT NULL DEFAULT 'rural_remote',
				tier TINYINT UNSIGNED NOT NULL DEFAULT 2,
				priority SMALLINT NOT NULL DEFAULT 0,
				confidence VARCHAR(10) NOT NULL DEFAULT 'verified',
				notes VARCHAR(255) NULL,
				pc_area VARCHAR(8) NULL,
				pc_from_num BIGINT UNSIGNED NULL,
				pc_to_num BIGINT UNSIGNED NULL,
				hash CHAR(40) NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY dataset_hash (dataset_id, hash),
				KEY lookup_exact (country, postcode_norm, match_type),
				KEY lookup_range (country, postcode_from, postcode_to),
				KEY lookup_range_num (country, pc_area, pc_from_num, pc_to_num),
				KEY lookup_prefix (country, postcode_prefix),
				KEY lookup_city (country, city_norm),
				KEY lookup_region (country, region_code)
			) {$charset};"
		);

		dbDelta(
			"CREATE TABLE {$alias} (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				country CHAR(2) NOT NULL,
				alias_norm VARCHAR(96) NOT NULL,
				city_norm VARCHAR(96) NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY alias (country, alias_norm),
				KEY target (country, city_norm)
			) {$charset};"
		);

		dbDelta(
			"CREATE TABLE {$tiers} (
				tier TINYINT UNSIGNED NOT NULL,
				label VARCHAR(64) NOT NULL,
				is_enabled TINYINT(1) NOT NULL DEFAULT 1,
				fee_type VARCHAR(16) NOT NULL DEFAULT 'fixed',
				amount DECIMAL(10,2) NOT NULL DEFAULT 0.00,
				amount_per_kg DECIMAL(10,2) NOT NULL DEFAULT 0.00,
				percent DECIMAL(5,2) NOT NULL DEFAULT 0.00,
				min_fee DECIMAL(10,2) NULL,
				max_fee DECIMAL(10,2) NULL,
				free_over DECIMAL(10,2) NULL,
				is_taxable TINYINT(1) NOT NULL DEFAULT 1,
				tax_class VARCHAR(64) NULL,
				block_checkout TINYINT(1) NOT NULL DEFAULT 0,
				customer_notice TEXT NULL,
				PRIMARY KEY  (tier)
			) {$charset};"
		);

		/*
		 * Le zone che il merchant non vuole, anche se noi diciamo di si.
		 *
		 * `match_key` e la chiave stabile: non l'`id` ne l'`hash` della
		 * regola, che al prossimo aggiornamento vengono sostituiti. E unica
		 * perche escludere due volte la stessa zona non vuol dire niente.
		 */
		dbDelta(
			"CREATE TABLE {$over} (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				country CHAR(2) NOT NULL,
				match_type VARCHAR(24) NOT NULL,
				match_key VARCHAR(255) NOT NULL,
				locality VARCHAR(96) NULL,
				notes VARCHAR(255) NULL,
				created_at DATETIME NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY match_key (match_key),
				KEY country (country)
			) {$charset};"
		);

		dbDelta(
			"CREATE TABLE {$log} (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				order_id BIGINT UNSIGNED NULL,
				country CHAR(2) NOT NULL,
				postcode VARCHAR(16) NULL,
				city VARCHAR(96) NULL,
				rule_id BIGINT UNSIGNED NULL,
				dataset_slug VARCHAR(64) NULL,
				tier TINYINT UNSIGNED NULL,
				fee_applied DECIMAL(10,2) NULL,
				matched_on VARCHAR(32) NULL,
				created_at DATETIME NOT NULL,
				PRIMARY KEY  (id),
				KEY order_id (order_id),
				KEY created_at (created_at)
			) {$charset};"
		);
	}

	/**
	 * Fasce iniziali. Importi a zero: li decide il merchant, non noi.
	 */
	public static function seed_tiers() {
		global $wpdb;

		$table = self::table( 'tiers' );

		// La label resta vuota di proposito: il nome di default si traduce al
		// momento di mostrarlo, con tier_label(). Scriverlo qui lo congelerebbe
		// nella lingua che il sito aveva il giorno dell'attivazione, e un sito
		// che poi passa all'italiano continuerebbe a vedere i nomi in inglese.
		// La colonna resta per quando il merchant potra rinominare le fasce.
		$rows = array(
			array( 1, '', 0 ),
			array( 2, '', 0 ),
			array( 3, '', 0 ),
		);

		foreach ( $rows as $row ) {
			$exists = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own table; WordPress has no API for it, and hot reads are cached in a transient
				$wpdb->prepare( 'SELECT tier FROM %i WHERE tier = %d', $table, $row[0] )
			);
			if ( null !== $exists ) {
				continue;
			}

			// `WordPress.DB` nudo spegneva **tutta** la categoria su questa
			// riga, ed e il posto dove un'iniezione starebbe senza farsi
			// vedere: nominare le due regole vere costa niente.
			$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own table; $wpdb->insert() prepares the values itself
				$table,
				array(
					'tier'           => $row[0],
					'label'          => $row[1],
					'is_enabled'     => 1,
					'fee_type'       => 'fixed',
					'amount'         => 0.00,
					'block_checkout' => $row[2],
				),
				array( '%d', '%s', '%d', '%s', '%f', '%d' )
			);
		}
	}
}
