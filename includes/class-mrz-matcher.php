<?php
/**
 * Motore di matching.
 *
 * Classe pura: riceve un elenco di regole gia filtrate per paese e
 * restituisce quella che vince. Nessuna query, nessun hook, nessun
 * global: cosi i casi di test girano da CLI senza WordPress.
 *
 * @package Mentora\RemoteZones
 */

namespace Mentora\RemoteZones;

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/class-mrz-normalizer.php';

/**
 * Decide quale regola vince su un indirizzo.
 */
class Matcher {

	/**
	 * Ordine di valutazione, dal piu specifico al piu generico.
	 * Il primo tipo che risponde chiude la ricerca: una regola di paese
	 * non deve mai battere una regola di CAP dello stesso paese.
	 */
	public const ORDER = array(
		'postcode_city',
		'postcode',
		'postcode_range',
		'postcode_prefix',
		'postcode_regex',
		'city',
		'region',
		'country',
	);

	/**
	 * Regole del paese corrente.
	 *
	 * @var array
	 */
	private $rules;

	/**
	 * Mappa alias localita: ALIAS => CITTA canonica.
	 *
	 * @var array
	 */
	private $aliases;

	/**
	 * Paese del negozio, per non bloccargli le spedizioni interne.
	 *
	 * @var string
	 */
	private $base_country;

	/**
	 * Prende tutto quello che gli serve da fuori, e niente da WordPress.
	 *
	 * @param array  $rules        Regole gia filtrate per paese (vedi Repository).
	 * @param array  $aliases      Alias localita, chiavi gia normalizzate.
	 * @param string $base_country Paese del negozio. Passato da fuori perche
	 *                             questa classe non deve conoscere WordPress.
	 */
	public function __construct( array $rules, array $aliases = array(), $base_country = '' ) {
		$this->rules        = $rules;
		$this->aliases      = $aliases;
		$this->base_country = strtoupper( (string) $base_country );
	}

	/**
	 * Trova la zona remota per un indirizzo.
	 *
	 * @param array $address country, postcode, city, state (facoltativo).
	 * @return array|null Regola vincente arricchita con 'matched_on', oppure null.
	 */
	public function match( array $address ) {
		$country = strtoupper( (string) ( $address['country'] ?? '' ) );
		if ( '' === $country ) {
			return null;
		}

		$postcode = Normalizer::postcode( $address['postcode'] ?? '', $country );
		$city     = Normalizer::city( $address['city'] ?? '' );
		$state    = strtoupper( (string) ( $address['state'] ?? '' ) );

		if ( isset( $this->aliases[ $city ] ) ) {
			$city = $this->aliases[ $city ];
		}

		foreach ( self::ORDER as $type ) {
			$winner = null;

			foreach ( $this->rules as $rule ) {
				if ( strtoupper( (string) $rule['country'] ) !== $country ) {
					continue;
				}
				if ( (string) $rule['match_type'] !== $type ) {
					continue;
				}
				if ( $this->non_servita_in_casa( $rule, $country ) ) {
					continue;
				}
				if ( ! $this->rule_applies( $rule, $type, $postcode, $city, $state ) ) {
					continue;
				}

				// A parita di specificita vince la fascia piu alta, poi la priorita.
				if ( null === $winner || $this->outranks( $rule, $winner ) ) {
					$winner = $rule;
				}
			}

			if ( null !== $winner ) {
				$winner['matched_on'] = $type;
				return $winner;
			}
		}

		return null;
	}

	/**
	 * Una regola «qui non si spedisce» che cadrebbe sul negozio stesso.
	 *
	 * Nel seed quindici paesi hanno una riga `country` con
	 * `zone_type = restricted`: Russia, Siria, Iran, Cuba, Antartide… Quella
	 * riga vuol dire «da fuori non si spedisce verso la Russia», non «chi sta
	 * a Mosca non puo spedire a Mosca». Senza questo controllo un negozio con
	 * sede in uno di quei paesi si bloccherebbe le spedizioni interne — e in
	 * free sarebbe l'unico effetto che il plugin avrebbe mai, visto che il
	 * perimetro e il solo paese base. Domanda 13 del 29/10.
	 *
	 * **Solo `country`.** Le regole piu fini restano valide anche in casa: il
	 * Monte Athos e un intervallo di CAP e blocca anche un negozio greco,
	 * perche li davvero non si consegna.
	 *
	 * @param array  $rule    Regola in esame.
	 * @param string $country Paese della destinazione.
	 * @return bool
	 */
	private function non_servita_in_casa( array $rule, $country ) {
		return '' !== $this->base_country
			&& $this->base_country === $country
			&& 'country' === (string) $rule['match_type']
			&& 'restricted' === (string) ( $rule['zone_type'] ?? '' );
	}

	/**
	 * Verifica una singola regola.
	 *
	 * @param array  $rule     Regola.
	 * @param string $type     Tipo in esame.
	 * @param string $postcode Codice normalizzato.
	 * @param string $city     Localita normalizzata.
	 * @param string $state    Codice regione.
	 * @return bool
	 */
	private function rule_applies( array $rule, $type, $postcode, $city, $state ) {
		switch ( $type ) {
			case 'postcode_city':
				return '' !== $postcode
					&& '' !== $city
					&& (string) $rule['postcode_norm'] === $postcode
					&& (string) $rule['city_norm'] === $city;

			case 'postcode':
				return '' !== $postcode && (string) $rule['postcode_norm'] === $postcode;

			case 'postcode_range':
				return '' !== $postcode && self::in_range(
					$postcode,
					(string) $rule['postcode_from'],
					(string) $rule['postcode_to']
				);

			case 'postcode_prefix':
				$prefix = (string) $rule['postcode_prefix'];
				return '' !== $prefix && 0 === strpos( $postcode, $prefix );

			case 'postcode_regex':
				$pattern = (string) $rule['postcode_regex'];
				if ( '' === $pattern ) {
					return false;
				}
				// Delimitatori aggiunti qui: il pattern salvato non li contiene mai.
				return 1 === preg_match( '/' . str_replace( '/', '\/', $pattern ) . '/', $postcode );

			case 'city':
				return '' !== $city && (string) $rule['city_norm'] === $city;

			case 'region':
				return '' !== $state && strtoupper( (string) $rule['region_code'] ) === $state;

			case 'country':
				return true;
		}

		return false;
	}

	/**
	 * A parita di tipo, quale regola vince.
	 *
	 * @param array $candidate Regola in esame.
	 * @param array $current   Regola attualmente in testa.
	 * @return bool
	 */
	private function outranks( array $candidate, array $current ) {
		$a = (int) $candidate['tier'];
		$b = (int) $current['tier'];

		if ( $a !== $b ) {
			return $a > $b;
		}

		return (int) ( $candidate['priority'] ?? 0 ) > (int) ( $current['priority'] ?? 0 );
	}

	/**
	 * Confronto di intervallo, numerico o alfanumerico.
	 *
	 * I CAP tutti numerici si confrontano come interi, cosi 07024 sta fra
	 * 07000 e 07999. Quelli con lettere (PA20-PA49) si spezzano in area e
	 * numero: l'area deve coincidere, il numero deve stare nell'intervallo.
	 * Questo impedisce che PA6 finisca dentro PA60-PA78.
	 *
	 * @param string $postcode Codice normalizzato.
	 * @param string $from     Estremo inferiore.
	 * @param string $to       Estremo superiore.
	 * @return bool
	 */
	public static function in_range( $postcode, $from, $to ) {
		$x = Normalizer::split( $postcode );
		$f = Normalizer::split( $from );
		$t = Normalizer::split( $to );

		if ( null === $x || null === $f || null === $t ) {
			return false;
		}

		if ( $x['area'] !== $f['area'] || $f['area'] !== $t['area'] ) {
			return false;
		}

		// Un CAP numerico piu corto o piu lungo dell'intervallo non e confrontabile.
		if ( '' === $f['area'] && strlen( $postcode ) !== strlen( $from ) ) {
			return false;
		}

		return $x['number'] >= $f['number'] && $x['number'] <= $t['number'];
	}
}
