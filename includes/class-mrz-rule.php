<?php
/**
 * Validazione e normalizzazione di una singola regola.
 *
 * Classe pura, come Normalizer e Matcher: i dati arrivano da fuori
 * (server, CSV del merchant, generatore dei dataset) e nessuno di quei
 * percorsi deve avere una propria copia delle regole di validazione.
 * Importer la usa dentro WordPress, tools/build-datasets.php da CLI:
 * se divergessero, il JSON generato passerebbe i controlli del tool e
 * verrebbe scartato in silenzio all'import.
 *
 * @package Mentora\RemoteZones
 */

namespace Mentora\RemoteZones;

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/class-mrz-normalizer.php';
require_once __DIR__ . '/class-mrz-matcher.php';

/**
 * Dice se una regola e valida, e perche no.
 */
class Rule {

	/** Quanto regge la colonna `notes`: oltre, la riga non entrerebbe affatto. */
	public const NOTE_MAX = 255;

	/**
	 * Campi ammessi in una regola, con il valore di partenza.
	 *
	 * L'ordine conta: Importer calcola l'hash sul JSON della regola, e
	 * cambiare l'ordine cambierebbe tutti gli hash gia in tabella.
	 */
	public const FIELDS = array(
		'country'         => '',
		'match_type'      => '',
		'postcode_norm'   => null,
		'postcode_from'   => null,
		'postcode_to'     => null,
		'postcode_prefix' => null,
		'postcode_regex'  => null,
		'city_norm'       => null,
		'region_code'     => null,
		'locality'        => '',
		'admin_code'      => null,
		'zone_type'       => 'rural_remote',
		'tier'            => 2,
		'priority'        => 0,
		'confidence'      => 'verified',
		'notes'           => null,
	);

	/** Lunghezza massima di un pattern: gira a ogni calcolo del carrello. */
	private const REGEX_MAX_LENGTH = 128;

	/**
	 * Campo che ogni match_type deve avere valorizzato per avere senso.
	 * Chi non e in elenco (country) non ha campi obbligatori oltre al paese.
	 */
	private const REQUIRED = array(
		'postcode'        => 'postcode_norm',
		'postcode_city'   => 'postcode_norm',
		'postcode_prefix' => 'postcode_prefix',
		'postcode_regex'  => 'postcode_regex',
		'city'            => 'city_norm',
		'region'          => 'region_code',
	);

	/**
	 * I motivi per cui una regola viene scartata.
	 *
	 * Sono **codici, non frasi**. La frase che legge il merchant la compone
	 * il pannello con i suoi `__()`, perche le stringhe visibili del plugin
	 * sono in inglese e tradotte — e questa classe non puo chiamare `__()`:
	 * non conosce WordPress, ed e per questo che i test girano col solo PHP
	 * e che il generatore puo riusarla.
	 *
	 * Prima qui c'erano frasi italiane, che finivano in pagina dentro un
	 * pannello inglese e che nessun traduttore poteva sistemare.
	 *
	 * @var array<string,array<int,string>> codice => parametri che lo accompagnano
	 */
	public const SCARTI = array(
		'paese'             => array( 'valore' ),
		'match_type'        => array( 'valore' ),
		'regex_lunga'       => array( 'limite' ),
		'regex_rotta'       => array(),
		'campo_mancante'    => array( 'match_type', 'campo' ),
		'citta_mancante'    => array(),
		'intervallo_monco'  => array(),
		'intervallo_storto' => array( 'da', 'a' ),
	);

	/**
	 * Normalizza e valida una regola in arrivo.
	 *
	 * Accetta sia i nomi del protocollo (`postcode`, `city`) sia quelli
	 * delle colonne (`postcode_norm`, `city_norm`): il server manda i
	 * primi, un reimport dal database i secondi.
	 *
	 * @param array      $raw   Regola grezza.
	 * @param array|null $error Motivo dello scarto come codice piu parametri
	 *                          (vedi `SCARTI`), valorizzato se si torna null.
	 * @return array|null Regola pronta per il database, null se da scartare.
	 */
	public static function sanitize( array $raw, &$error = null ) {
		$error = null;
		$rule  = array();

		foreach ( self::FIELDS as $field => $default ) {
			$rule[ $field ] = array_key_exists( $field, $raw ) ? $raw[ $field ] : $default;
		}

		// Due lettere esatte, senza troncare: tagliare a due un codice alpha-3
		// lo trasformerebbe in un altro paese valido e sbagliato (AUT, Austria,
		// diventerebbe AU, Australia; CHN diventerebbe CH, Svizzera) e le regole
		// finirebbero sotto il paese sbagliato senza che nulla lo segnali.
		$rule['country']    = strtoupper( trim( (string) $rule['country'] ) );
		$rule['match_type'] = (string) $rule['match_type'];

		if ( ! preg_match( '/^[A-Z]{2}$/', $rule['country'] ) ) {
			$error = array(
				'codice' => 'paese',
				'valore' => $rule['country'],
			);
			return null;
		}

		if ( ! in_array( $rule['match_type'], Matcher::ORDER, true ) ) {
			$error = array(
				'codice' => 'match_type',
				'valore' => $rule['match_type'],
			);
			return null;
		}

		$rule['tier']     = max( 1, min( 3, (int) $rule['tier'] ) );
		$rule['priority'] = (int) $rule['priority'];

		$rule['postcode_norm']   = self::norm_pc( $raw['postcode'] ?? $rule['postcode_norm'], $rule['country'] );
		$rule['postcode_from']   = self::norm_pc( $rule['postcode_from'], $rule['country'] );
		$rule['postcode_to']     = self::norm_pc( $rule['postcode_to'], $rule['country'] );
		$rule['postcode_prefix'] = null === $rule['postcode_prefix'] ? null : strtoupper( (string) preg_replace( '/[^A-Z0-9]/i', '', (string) $rule['postcode_prefix'] ) );
		$rule['city_norm']       = isset( $raw['city'] ) ? Normalizer::city( $raw['city'] ) : ( null === $rule['city_norm'] ? null : Normalizer::city( $rule['city_norm'] ) );
		$rule['region_code']     = null === $rule['region_code'] ? null : strtoupper( self::text( $rule['region_code'] ) );
		$rule['locality']        = self::text( $rule['locality'] );
		$rule['admin_code']      = null === $rule['admin_code'] ? null : self::text( $rule['admin_code'] );
		$rule['zone_type']       = self::key( $rule['zone_type'] );
		$rule['confidence']      = in_array( $rule['confidence'], array( 'verified', 'to_verify' ), true ) ? $rule['confidence'] : 'verified';
		$rule['notes']           = null === $rule['notes'] ? null : self::nota( $rule['notes'] );

		if ( '' === $rule['zone_type'] ) {
			$rule['zone_type'] = self::FIELDS['zone_type'];
		}

		// Il regex gira a ogni calcolo del carrello: si accetta solo se compila.
		if ( null !== $rule['postcode_regex'] && '' !== $rule['postcode_regex'] ) {
			$pattern = (string) $rule['postcode_regex'];

			if ( strlen( $pattern ) > self::REGEX_MAX_LENGTH ) {
				$error = array(
					'codice' => 'regex_lunga',
					'limite' => self::REGEX_MAX_LENGTH,
				);
				return null;
			}

			// phpcs:ignore WordPress.PHP.NoSilencedErrors -- testing a merchant-supplied pattern: a broken regex must return false, not emit a warning
			if ( false === @preg_match( '/' . str_replace( '/', '\/', $pattern ) . '/', '' ) ) {
				$error = array( 'codice' => 'regex_rotta' );
				return null;
			}

			$rule['postcode_regex'] = $pattern;
		} else {
			$rule['postcode_regex'] = null;
		}

		if ( isset( self::REQUIRED[ $rule['match_type'] ] ) && empty( $rule[ self::REQUIRED[ $rule['match_type'] ] ] ) ) {
			$error = array(
				'codice'     => 'campo_mancante',
				'match_type' => $rule['match_type'],
				'campo'      => self::REQUIRED[ $rule['match_type'] ],
			);
			return null;
		}

		// Senza localita un postcode_city diventa un postcode: sovrapprezzerebbe
		// anche i comuni di terraferma che condividono il CAP.
		if ( 'postcode_city' === $rule['match_type'] && empty( $rule['city_norm'] ) ) {
			$error = array( 'codice' => 'citta_mancante' );
			return null;
		}

		if ( 'postcode_range' === $rule['match_type'] ) {
			if ( empty( $rule['postcode_from'] ) || empty( $rule['postcode_to'] ) ) {
				$error = array( 'codice' => 'intervallo_monco' );
				return null;
			}

			if ( ! self::range_is_sane( $rule['postcode_from'], $rule['postcode_to'] ) ) {
				$error = array(
					'codice' => 'intervallo_storto',
					'da'     => $rule['postcode_from'],
					'a'      => $rule['postcode_to'],
				);
				return null;
			}
		}

		return $rule;
	}

	/**
	 * Un intervallo che il Matcher non puo confrontare e una regola morta.
	 *
	 * Se l'area non coincide (PA60-IV78) o se gli estremi sono invertiti
	 * (57039-57030) nessun CAP ci cadra mai dentro: meglio scartarla
	 * all'ingresso che tenerla in tabella e non capire perche non scatta.
	 *
	 * @param string $from Estremo inferiore gia normalizzato.
	 * @param string $to   Estremo superiore gia normalizzato.
	 * @return bool
	 */
	public static function range_is_sane( $from, $to ) {
		$f = Normalizer::split( $from );
		$t = Normalizer::split( $to );

		if ( null === $f || null === $t ) {
			return false;
		}

		if ( $f['area'] !== $t['area'] ) {
			return false;
		}

		// Intervallo numerico: il Matcher confronta solo CAP della stessa
		// lunghezza, quindi estremi di lunghezza diversa non matchano nulla.
		if ( '' === $f['area'] && strlen( $from ) !== strlen( $to ) ) {
			return false;
		}

		return $f['number'] <= $t['number'];
	}

	/**
	 * Normalizza un codice postale, lasciando passare il null.
	 *
	 * @param mixed  $value   Valore.
	 * @param string $country Paese.
	 * @return string|null
	 */
	private static function norm_pc( $value, $country ) {
		if ( null === $value || '' === $value ) {
			return null;
		}

		$norm = Normalizer::postcode( (string) $value, $country );

		return '' === $norm ? null : $norm;
	}

	/**
	 * Una nota, tagliata a quello che la colonna regge.
	 *
	 * `notes` e `varchar(255)`, e una nota piu lunga faceva **sparire la
	 * regola**: l'inserimento falliva e non lo diceva nessuno, ne il
	 * generatore ne l'importatore, che conta solo cio che e entrato. Misurato
	 * il 5/11 rimettendo Malta — il dataset aveva quindici regole e il sito
	 * ne riceveva quattordici.
	 *
	 * Si taglia invece di scartare perche **la nota e un commento e la regola
	 * e il dato**: perdere il dato per salvare il commento e al contrario.
	 *
	 * ⚠️ `mb_substr`, non `substr`: tagliare a meta un carattere accentato
	 * produce UTF-8 invalido, e MySQL rifiuterebbe di nuovo — con lo stesso
	 * silenzio di prima.
	 *
	 * @param string $value La nota come arriva.
	 * @return string
	 */
	private static function nota( $value ) {
		$testo = self::text( $value );

		if ( function_exists( 'mb_substr' ) ) {
			return mb_substr( $testo, 0, self::NOTE_MAX );
		}

		// Senza mbstring si taglia su un confine di carattere, non sui byte.
		return (string) preg_replace( '/^(.{0,' . self::NOTE_MAX . '}).*$/su', '$1', $testo );
	}

	/**
	 * Come sanitize_text_field quando WordPress c'e, equivalente minimo da CLI.
	 *
	 * @param mixed $value Valore.
	 * @return string
	 */
	private static function text( $value ) {
		if ( function_exists( 'sanitize_text_field' ) ) {
			return sanitize_text_field( (string) $value );
		}

		// `wp_strip_all_tags()` e la funzione giusta, e qui non esiste: siamo
		// nel ramo che gira **senza** WordPress, quello che permette al
		// generatore di riusare questa validazione invece di riscriverla.
		$clean = strip_tags( (string) $value ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- pure class, no WordPress loaded: wp_strip_all_tags() is not available here
		$clean = preg_replace( '/[\r\n\t]+/', ' ', $clean );
		$clean = preg_replace( '/\s{2,}/', ' ', (string) $clean );

		return trim( (string) $clean );
	}

	/**
	 * Come sanitize_key quando WordPress c'e, equivalente minimo da CLI.
	 *
	 * @param mixed $value Valore.
	 * @return string
	 */
	private static function key( $value ) {
		if ( function_exists( 'sanitize_key' ) ) {
			return sanitize_key( (string) $value );
		}

		return (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) );
	}

	/**
	 * Gli estremi di un intervallo nella forma su cui il confronto e vero.
	 *
	 * `Matcher::in_range()` **non confronta stringhe**: spezza il CAP in area
	 * alfabetica e numero con `Normalizer::split()`, pretende che le aree
	 * coincidano e confronta i **numeri**. Un `BETWEEN` testuale direbbe che
	 * `IV5` sta fuori da `IV1-IV39`, perche `'IV5' > 'IV39'` in ordine
	 * alfabetico — cioe perderebbe una regola buona **in silenzio**.
	 *
	 * Quindi la riga si porta dietro le colonne su cui quel confronto si puo
	 * fare in SQL, calcolate con **la stessa** `Normalizer::split()` che usa
	 * il motore: un criterio riscritto a mano e la trappola gia pagata dal
	 * generatore con `Rule::range_is_sane`.
	 *
	 * Vale solo per `postcode_range`: le altre regole larghe restano in cache,
	 * e il perche sta in `Repository::regole_larghe()`. STEP-26.
	 *
	 * ⚠️ **Non la chiama `sanitize()`, e non e una svista**: l'hash di una
	 * regola e il `sha1` di tutta la riga che `sanitize()` restituisce, quindi
	 * mettere questi campi li dentro cambierebbe l'hash di **ogni** regola.
	 * La chiama l'importer **dopo** l'hash. Qui sta perche e pura — e cosi i
	 * suoi casi di prova girano col solo PHP, come quelli del motore.
	 *
	 * @param array $rule Riga gia normalizzata da `Rule::sanitize()`.
	 * @return array Le tre chiavi, nulle dove non si applicano.
	 */
	public static function estremi_numerici( array $rule ) {
		$vuoti = array(
			'pc_area'     => null,
			'pc_from_num' => null,
			'pc_to_num'   => null,
		);

		if ( 'postcode_range' !== ( $rule['match_type'] ?? '' ) ) {
			return $vuoti;
		}

		$da = Normalizer::split( (string) ( $rule['postcode_from'] ?? '' ) );
		$a  = Normalizer::split( (string) ( $rule['postcode_to'] ?? '' ) );

		// Un intervallo le cui due estremita non si spezzano, o che hanno aree
		// diverse, non e confrontabile nemmeno dal motore: si lascia senza
		// colonne, e la query lo caricera sempre invece di perderlo.
		if ( null === $da || null === $a || $da['area'] !== $a['area'] ) {
			return $vuoti;
		}

		return array(
			'pc_area'     => $da['area'],
			'pc_from_num' => (int) $da['number'],
			'pc_to_num'   => (int) $a['number'],
		);
	}
}
