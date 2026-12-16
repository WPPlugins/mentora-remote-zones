<?php
/**
 * Applicazione del sovrapprezzo in carrello e blocco del checkout.
 *
 * Scelta di prodotto: una riga di costo, non un metodo di spedizione
 * dedicato. Il cliente vede una voce separata e capisce perche paga di
 * piu, e non c'e modo di incassare due volte la stessa cosa.
 *
 * @package Mentora\RemoteZones
 */

namespace Mentora\RemoteZones;

defined( 'ABSPATH' ) || exit;

/**
 * Il sovrapprezzo in carrello, e il blocco in checkout.
 */
class Fee {

	/**
	 * Le letture dal database.
	 *
	 * @var Repository
	 */
	private $repo;

	/**
	 * Esito del matching, calcolato una volta per richiesta.
	 *
	 * @var array|null
	 */
	private $resolved = null;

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
		add_action( 'woocommerce_cart_calculate_fees', array( $this, 'add_fee' ) );
		// L'avviso prima del pagamento, nel checkout classico: regola 7.
		// Va dentro la tabella dei totali, subito sotto il Totale e sopra i
		// pagamenti: e una riga, e `before_payment` stampa fuori dalla tabella.
		add_action( 'woocommerce_review_order_after_order_total', array( $this, 'customer_notice' ) );
		add_action( 'woocommerce_check_cart_items', array( $this, 'block_restricted' ) );
		add_action( 'woocommerce_checkout_create_order', array( $this, 'save_order_meta' ), 10, 2 );
		add_action( 'woocommerce_store_api_checkout_update_order_meta', array( $this, 'save_order_meta_store_api' ) );
	}

	/**
	 * Indirizzo di spedizione corrente.
	 *
	 * @return array
	 */
	private function destination() {
		$customer = WC()->customer;

		if ( ! $customer ) {
			return array();
		}

		return array(
			'country'  => $customer->get_shipping_country(),
			'postcode' => $customer->get_shipping_postcode(),
			'city'     => $customer->get_shipping_city(),
			'state'    => $customer->get_shipping_state(),
		);
	}

	/**
	 * Zona remota per l'indirizzo corrente, con la fascia configurata.
	 *
	 * Il risultato e memorizzato per la durata della richiesta: il
	 * carrello ricalcola piu volte e non ha senso rifare il lavoro.
	 *
	 * @return array|null array{rule:array,tier:array}
	 */
	public function resolve() {
		if ( null !== $this->resolved ) {
			return $this->resolved ? $this->resolved : null;
		}

		$this->resolved = false;

		$address = $this->destination();

		if ( empty( $address['country'] ) ) {
			return null;
		}

		// Le candidate per **questo** indirizzo, non le regole di tutto il
		// paese: con un dataset di vettore da 26.000 CAP la seconda cosa non
		// sta in nessuna cache, e il carrello la pagherebbe a ogni calcolo.
		$rules = $this->repo->rules_for_address( $address['country'], $address['postcode'] ?? '', $address['city'] ?? '' );

		if ( empty( $rules ) ) {
			return null;
		}

		$matcher = new Matcher( $rules, $this->repo->aliases_for_country( $address['country'] ), License::base_country() );
		$rule    = $matcher->match( $address );

		if ( null === $rule ) {
			return null;
		}

		$tier = $this->repo->tier( (int) $rule['tier'] );

		if ( null === $tier || ! (int) $tier['is_enabled'] ) {
			return null;
		}

		$this->resolved = array(
			'rule' => $rule,
			'tier' => $tier,
		);

		return $this->resolved;
	}

	/** Il `zone_type` che vuol dire «qui non si spedisce», non «qui costa di piu». */
	private const NON_SERVITA = 'restricted';

	/**
	 * Questa destinazione si blocca invece di sovrapprezzarla?
	 *
	 * Lo decide la **zona**, non la fascia. `block_checkout` sta sulla fascia,
	 * che dice quanto costa: metterci il blocco li significa bloccare tutto
	 * cio che condivide quella fascia. Nel seed le zone `restricted` e le
	 * isole minori stanno entrambe in fascia 3, quindi accendere il blocco per
	 * la Siria bloccava anche Stromboli — dove si spedisce eccome, costa solo
	 * di piu.
	 *
	 * La bandiera sulla fascia resta, come scelta in piu del merchant: se la
	 * accende, quella fascia si blocca comunque.
	 *
	 * @param array $hit Esito di resolve().
	 * @return bool
	 */
	private function is_blocked( array $hit ) {
		if ( self::NON_SERVITA === (string) $hit['rule']['zone_type'] ) {
			return true;
		}

		return (bool) (int) $hit['tier']['block_checkout'];
	}

	/**
	 * Metodi che sono un ritiro, non una spedizione.
	 *
	 * `local_pickup` e il ritiro classico, `pickup_location` quello del
	 * checkout a blocchi. Un negozio con un metodo suo lo aggiunge col filtro.
	 */
	private const RITIRO = array( 'local_pickup', 'pickup_location' );

	/**
	 * Il cliente ritira invece di farsi spedire?
	 *
	 * Se ritira, l'indirizzo non e una destinazione: non c'e niente da portare
	 * la, e il sovrapprezzo non ha ragione di esistere. E una regola secca
	 * della specifica — «ritiro in negozio, nessun sovrapprezzo, mai» — non una
	 * preferenza del merchant.
	 *
	 * Basta un pacco spedito davvero perche non sia un ritiro: con piu
	 * spedizioni, se anche una sola parte, il sovrapprezzo ci va.
	 *
	 * @return bool
	 */
	private function is_pickup() {
		$cart = WC()->cart;

		// Carrello di soli prodotti scaricabili: non e un ritiro, e un
		// carrello che non spedisce, e li non c'e zona remota che tenga.
		if ( ! $cart || ! $cart->needs_shipping() ) {
			return false;
		}

		$session = WC()->session;
		$scelti  = $session ? (array) $session->get( 'chosen_shipping_methods' ) : array();

		if ( ! $scelti ) {
			return false;
		}

		$ritiro = (array) apply_filters( 'mrzones_pickup_methods', self::RITIRO );

		foreach ( $scelti as $rate ) {
			$metodo = current( explode( ':', (string) $rate ) );

			if ( ! in_array( $metodo, $ritiro, true ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Aggiunge la riga di costo al carrello.
	 *
	 * @return void
	 */
	public function add_fee() {
		if ( is_admin() && ! wp_doing_ajax() ) {
			return;
		}

		$cart = WC()->cart;

		if ( ! $cart ) {
			return;
		}

		// Il ritiro in negozio non prende mai il sovrapprezzo.
		if ( $this->is_pickup() ) {
			return;
		}

		$hit = $this->resolve();

		if ( null === $hit ) {
			return;
		}

		// Le destinazioni non servite non si sovrapprezzano: si bloccano.
		if ( $this->is_blocked( $hit ) ) {
			return;
		}

		$amount = $this->calculate( $hit['tier'], $cart );

		if ( $amount <= 0 ) {
			return;
		}

		// Il nome della fascia salvato in tabella e vuoto di proposito da
		// STEP-05: il default si traduce al momento di mostrarlo. Senza
		// Install::tier_label() qui, una regola senza localita darebbe al
		// cliente «Remote area surcharge ()».
		$zona = $hit['rule']['locality'];

		if ( '' === (string) $zona ) {
			$zona = '' !== (string) $hit['tier']['label']
				? $hit['tier']['label']
				: Install::tier_label( (int) $hit['rule']['tier'] );
		}

		$label = sprintf(
			/* translators: %s: name of the recognised locality or zone. */
			__( 'Remote area surcharge (%s)', 'mentora-remote-zones' ),
			$zona
		);

		$cart->add_fee(
			apply_filters( 'mrzones_fee_label', $label, $hit ),
			$amount,
			(bool) $hit['tier']['is_taxable'],
			$hit['tier']['tax_class'] ? $hit['tier']['tax_class'] : ''
		);
	}

	/**
	 * L'avviso prima del pagamento, col nome della zona riconosciuta.
	 *
	 * Regola non negoziabile 7: il cliente deve sapere perche sta pagando di
	 * piu **prima** di pagare, non dopo. Evita i reclami e i chargeback.
	 *
	 * Gira sul checkout classico, come ultima riga della tabella dei totali:
	 * subito sotto il Totale e subito sopra i metodi di pagamento. Sul
	 * checkout a blocchi il nome della zona e gia nella riga del carrello,
	 * che e la stessa informazione: un avviso a parte li richiederebbe un
	 * blocco JavaScript.
	 *
	 * @return void
	 */
	public function customer_notice() {
		if ( $this->is_pickup() ) {
			return;
		}

		$hit = $this->resolve();

		if ( null === $hit || $this->is_blocked( $hit ) ) {
			return;
		}

		$cart = WC()->cart;

		if ( ! $cart || $this->calculate( $hit['tier'], $cart ) <= 0 ) {
			return;
		}

		$zona = $hit['rule']['locality'];

		if ( '' === (string) $zona ) {
			$zona = Install::tier_label( (int) $hit['rule']['tier'] );
		}

		printf(
			'<tr class="mrz-notice"><td colspan="2"><small>%s</small></td></tr>',
			esc_html(
				sprintf(
					/* translators: %s: name of the recognised locality or zone. */
					__( 'This address is a remote area (%s): a delivery surcharge applies, shown above.', 'mentora-remote-zones' ),
					$zona
				)
			)
		);
	}

	/**
	 * Calcola l'importo di una fascia.
	 *
	 * @param array    $tier Fascia.
	 * @param \WC_Cart $cart Carrello.
	 * @return float
	 */
	private function calculate( array $tier, $cart ) {
		$subtotal = (float) $cart->get_subtotal();

		if ( null !== $tier['free_over'] && '' !== $tier['free_over'] && $subtotal >= (float) $tier['free_over'] ) {
			return 0.0;
		}

		$weight = 0.0;
		foreach ( $cart->get_cart() as $item ) {
			if ( ! empty( $item['data'] ) && $item['data']->get_weight() ) {
				$weight += (float) $item['data']->get_weight() * (int) $item['quantity'];
			}
		}

		switch ( $tier['fee_type'] ) {
			case 'per_kg':
				$amount = (float) $tier['amount_per_kg'] * $weight;
				break;

			case 'fixed_plus_kg':
				$amount = (float) $tier['amount'] + ( (float) $tier['amount_per_kg'] * $weight );
				break;

			case 'percent':
				$amount = $subtotal * ( (float) $tier['percent'] / 100 );
				break;

			case 'fixed':
			default:
				$amount = (float) $tier['amount'];
				break;
		}

		if ( null !== $tier['min_fee'] && '' !== $tier['min_fee'] ) {
			$amount = max( $amount, (float) $tier['min_fee'] );
		}

		if ( null !== $tier['max_fee'] && '' !== $tier['max_fee'] ) {
			$amount = min( $amount, (float) $tier['max_fee'] );
		}

		return round( $amount, wc_get_price_decimals() );
	}

	/**
	 * Blocca il checkout verso destinazioni non servite.
	 *
	 * Incluso anche nella versione free: e sicurezza, non una funzione da
	 * vendere. Meglio non incassare un ordine che non si puo spedire.
	 *
	 * Vale dentro il perimetro del piano, come il sovrapprezzo: in free sul
	 * solo paese base. Una destinazione fuori perimetro non viene bloccata,
	 * perche il plugin non la guarda nemmeno.
	 *
	 * @return void
	 */
	public function block_restricted() {
		$hit = $this->resolve();

		if ( null === $hit || ! $this->is_blocked( $hit ) ) {
			return;
		}

		$notice = $hit['tier']['customer_notice'];

		if ( ! $notice ) {
			$notice = sprintf(
				/* translators: %s: name of the locality or zone. */
				__( 'We cannot ship to %s. Contact us and we will find an alternative.', 'mentora-remote-zones' ),
				$hit['rule']['locality'] ? $hit['rule']['locality'] : __( 'this destination', 'mentora-remote-zones' )
			);
		}

		wc_add_notice( esc_html( $notice ), 'error' );
	}

	/**
	 * Salva l'esito sull'ordine.
	 *
	 * Il tier va congelato qui: i dataset cambiano, e un ordine di sei
	 * mesi fa deve continuare a spiegare perche ha quel sovrapprezzo.
	 *
	 * @param \WC_Order $order Ordine.
	 * @param array     $data  Dati del checkout.
	 * @return void
	 */
	public function save_order_meta( $order, $data = array() ) {
		$hit = $this->resolve();

		if ( null === $hit ) {
			$this->record_unrated( $order );
			return;
		}

		$order->update_meta_data( '_mrz_tier', (int) $hit['rule']['tier'] );
		$order->update_meta_data( '_mrz_zone_type', (string) $hit['rule']['zone_type'] );
		$order->update_meta_data( '_mrz_locality', (string) $hit['rule']['locality'] );
		$order->update_meta_data( '_mrz_matched_on', (string) $hit['rule']['matched_on'] );
		$order->update_meta_data( '_mrz_dataset', (string) ( $hit['rule']['dataset_slug'] ?? '' ) );
	}

	/**
	 * Segna un ordine che il piano attuale non ha potuto valutare.
	 *
	 * Solo quando la destinazione e **fuori dal perimetro**: se il paese e
	 * coperto e non e scattata nessuna regola, vuol dire che quella non e una
	 * zona remota, e non c'e niente da vendere al merchant.
	 *
	  * L'ordine non prende nessuna fascia, qui come altrove: una fascia
	  * che il plugin non ha calcolato non si inventa.
	 *
	 * @param \WC_Order $order Ordine.
	 * @return void
	 */
	private function record_unrated( $order ) {
		$country = strtoupper( (string) ( $this->destination()['country'] ?? '' ) );

		// Non «fuori dal perimetro», ma «non abbiamo niente per quel paese»:
		// il perimetro non sta piu nel pacchetto gratuito, e la domanda si fa
		// ai dati. `remote-zones#333`.
		if ( '' === $country || $this->repo->ha_regole_per( $country ) ) {
			return;
		}

		Upsell::record( $order, $country );
	}

	/**
	 * Variante per il checkout a blocchi.
	 *
	 * @param \WC_Order $order Ordine.
	 * @return void
	 */
	public function save_order_meta_store_api( $order ) {
		$this->save_order_meta( $order );
	}
}
