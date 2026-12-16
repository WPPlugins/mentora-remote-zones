<?php
/**
 * Schermata impostazioni.
 *
 * @var array $context Passato da Admin::render().
 * @package Mentora\RemoteZones
 */

defined( 'ABSPATH' ) || exit;

$tiers    = $context['tiers'];
$stats    = $context['stats'];
$is_pro   = $context['is_pro'];
$base     = $context['base'];
$esito    = $context['status'];
$currency = $context['currency'];
?>
<div class="mrz-root">
	<div class="mrz-wrap">

		<header class="mrz-top">
			<div class="mrz-mark" aria-hidden="true">
				<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
					<circle cx="12" cy="10" r="3"></circle>
					<path d="M12 21s7-5.5 7-11a7 7 0 1 0-14 0c0 5.5 7 11 7 11z"></path>
				</svg>
			</div>
			<div class="mrz-titles">
				<h1><?php esc_html_e( 'Remote zones', 'mentora-remote-zones' ); ?></h1>
				<div class="mrz-sub">
					<?php
					printf(
						/* translators: 1: plugin version, 2: store country code. */
						esc_html__( 'Version %1$s · store in %2$s', 'mentora-remote-zones' ),
						esc_html( MRZONES_VERSION ),
						esc_html( $base ? $base : '—' )
					);
					?>
				</div>
			</div>
			<div class="mrz-pill">
				<span class="mrz-led <?php echo $is_pro ? 'on' : ''; ?>" aria-hidden="true"></span>
				<?php echo $is_pro ? esc_html__( 'Pro license active', 'mentora-remote-zones' ) : esc_html__( 'Free version', 'mentora-remote-zones' ); ?>
			</div>
		</header>

		<?php // phpcs:ignore WordPress.Security.NonceVerification -- read-only redirect flag: only its presence is tested, the value is never used and nothing is acted on ?>
		<?php if ( isset( $_GET['saved'] ) ) : ?>
			<div class="mrz-flash"><?php esc_html_e( 'Settings saved.', 'mentora-remote-zones' ); ?></div>
		<?php endif; ?>

		<?php if ( ! empty( $esito ) && empty( $esito['ok'] ) ) : ?>
			<?php /* Il pulsante non sta qui: sta sempre nella scheda dei dati, anche quando va tutto bene. */ ?>
			<div class="mrz-flash mrz-flash-warn">
				<p>
					<strong><?php esc_html_e( 'The remote zones for your country were not downloaded.', 'mentora-remote-zones' ); ?></strong><br>
					<?php echo esc_html( \Mentora\RemoteZones\Admin\Admin::spiega_errore( $esito ) ); ?>
				</p>
				<p><?php esc_html_e( 'The plugin keeps working with the rules it already has, and you can import a CSV by hand.', 'mentora-remote-zones' ); ?></p>
				<?php if ( ! empty( $esito['message'] ) ) : ?>
					<?php /* Il testo tecnico non si butta: serve a chi apre una segnalazione. */ ?>
					<details class="mrz-dettaglio">
						<summary><?php esc_html_e( 'Technical detail', 'mentora-remote-zones' ); ?></summary>
						<code><?php echo esc_html( $esito['message'] ); ?></code>
					</details>
				<?php endif; ?>
			</div>
		<?php endif; ?>

		<?php if ( ! empty( $context['upsell'] ) ) : ?>
			<?php /* Il numero vero del negozio, non un banner: se e zero questo blocco non c'e proprio. */ ?>
			<div class="mrz-flash mrz-flash-pro">
				<p><?php echo esc_html( $context['upsell'] ); ?></p>
			</div>
		<?php endif; ?>

		<?php
		/*
		 * I numeri dicono quello che il plugin **fara**, non quello che e in
		 * tabella: `stats()` passa dal perimetro del piano. Il conteggio dei
		 * paesi non c'e piu — lo diceva gia «NEGOZIO IN IT» due righe sopra, e
		 * in free e sempre 1 — e «da verificare» e diventato un filtro della
		 * tabella invece di un numero arancione che sembrava un guasto.
		 */
		/*
		 * **L'ora di un tentativo non e l'ora di uno scaricamento** (27/11).
		 * `fail()` scrive `time` come lo scrive una riuscita, quindi questa
		 * riga diceva «Downloaded 27 Nov 2026, 21:40» subito dopo un
		 * tentativo **fallito** — e lo diceva accanto a «0 zone» e al blocco
		 * rosso che spiegava il guasto, cioe tre frasi di cui una falsa.
		 *
		 * Non si vedeva prima perche il primo scaricamento avveniva
		 * all'attivazione: adesso che l'attivazione non contatta piu nessuno
		 * (Guideline 7), «non e mai arrivato niente» e lo stato normale di
		 * ogni negozio appena installato, e va detto giusto. Stessa famiglia
		 * di `remote-zones#314`: un esito dichiarato guardando il campo
		 * sbagliato.
		 */
		$ultimo = ! empty( $esito['ok'] ) && isset( $esito['time'] ) ? (int) $esito['time'] : 0;
		?>
		<div class="mrz-stats">
			<div class="mrz-stat">
				<b><?php echo esc_html( number_format_i18n( $stats['zones'] ) ); ?></b>
				<span><?php esc_html_e( 'Zones recognised', 'mentora-remote-zones' ); ?></span>
			</div>
			<div class="mrz-stat">
				<b><?php echo $ultimo ? esc_html( wp_date( 'j M Y', $ultimo ) ) : '—'; ?></b>
				<span><?php esc_html_e( 'Data updated', 'mentora-remote-zones' ); ?></span>
			</div>
			<?php if ( $stats['fuori'] > 0 ) : ?>
				<?php /* Solo se c'e davvero: capita a chi scende da Pro a free, e senza questo sembrerebbe che i dati siano spariti. */ ?>
				<div class="mrz-stat">
					<b><?php echo esc_html( number_format_i18n( $stats['fuori'] ) ); ?></b>
					<span><?php esc_html_e( 'Outside your plan', 'mentora-remote-zones' ); ?></span>
				</div>
			<?php endif; ?>
		</div>

		<?php
		$auto      = $context['auto'];
		?>
		<section class="mrz-card mrz-dati">
			<div class="mrz-dati-griglia">

				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="mrz-dati-form">
					<?php wp_nonce_field( 'mrzones_save_dati' ); ?>
					<input type="hidden" name="action" value="mrzones_save_dati">

					<?php
					/*
					 * «Copertura», non «spedisci solo nella tua nazione»: questo
					 * dice dove il plugin **calcola**, non dove il negozio
					 * spedisce — quello lo fanno le zone di WooCommerce. Un
					 * merchant che lo spegnesse credendo di aprire le spedizioni
					 * al mondo se ne accorgerebbe tardi e male.
					 */
					?>
					<?php
					/*
					  * **La scelta della copertura c'e solo dove c'e qualcosa da
					  * scegliere** (9/11, strada B di `remote-zones#60`). Il pezzo che la
					  * disegna si aggancia a `mrzones_ui_copertura`, e dove non e
					  * installato qui sotto resta una frase.
					 */
					if ( has_action( 'mrzones_ui_copertura' ) ) :
						do_action( 'mrzones_ui_copertura' );
					else :
						?>
						<div class="mrz-field mrz-grow">
							<span class="mrz-etichetta"><?php esc_html_e( 'Coverage', 'mentora-remote-zones' ); ?></span>
							<p class="mrz-hint">
								<?php esc_html_e( 'This plugin uses the zones it has: the dataset it downloads for the shop country, plus any rule you add or import yourself, in any country. Worldwide datasets, carrier lists and the weekly refresh are a service of Mentora Remote Zones Pro, a separate download.', 'mentora-remote-zones' ); ?>
							</p>
						</div>
						<?php
					endif;
					?>

					<?php
					/*
					 * Non e solo una preferenza: e la leva che wordpress.org si
					 * aspetta accanto alla dichiarazione del servizio esterno.
					 * Spenta, il plugin non contatta piu nessuno da solo — e il
					 * pulsante qui accanto continua a funzionare, perche li a
					 * chiedere e il merchant.
					 */
					?>
					<div class="mrz-field">
						<label><?php esc_html_e( 'Automatic updates', 'mentora-remote-zones' ); ?></label>
						<div class="mrz-sw-row">
							<button type="button" class="mrz-sw" role="switch"
								aria-checked="<?php echo $auto ? 'true' : 'false'; ?>"
								data-target="mrz-auto"
								data-label-on="<?php esc_attr_e( 'The plugin may call our server', 'mentora-remote-zones' ); ?>"
								data-label-off="<?php esc_attr_e( 'Never call on its own', 'mentora-remote-zones' ); ?>"
								aria-label="<?php esc_attr_e( 'Let the plugin contact the Mentora server on its own', 'mentora-remote-zones' ); ?>">
								<span class="mrz-knob"></span>
							</button>
							<em data-state-for="mrz-auto"><?php echo $auto ? esc_html__( 'The plugin may call our server', 'mentora-remote-zones' ) : esc_html__( 'Never call on its own', 'mentora-remote-zones' ); ?></em>
						</div>
						<input type="hidden" id="mrz-auto" name="auto" value="<?php echo $auto ? '1' : '0'; ?>">
					</div>

					<button type="submit" class="mrz-btn"><?php esc_html_e( 'Save', 'mentora-remote-zones' ); ?></button>
				</form>

				<?php /* Form a se: «aggiorna» e un'azione, non un'impostazione da salvare. */ ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="mrz-aggiorna">
					<?php wp_nonce_field( 'mrzones_retry' ); ?>
					<input type="hidden" name="action" value="mrzones_retry_download">
					<span class="mrz-quando">
						<?php
						/*
						 * **Prima del primo scaricamento la frase e un'altra,
						 * e anche il pulsante** (27/11, `remote-zones#333`).
						 * Da quando l'attivazione non contatta piu nessuno —
						 * Guideline 7 — questa e la schermata su cui atterra
						 * **ogni** negozio appena installato: «Never
						 * downloaded» accanto a «Update now» gli chiedeva di
						 * aggiornare una cosa che non ha, e non diceva che il
						 * primo passo tocca a lui.
						 */
						echo $ultimo
							/* translators: %s: date of the last download. */
							? esc_html( sprintf( __( 'Downloaded %s', 'mentora-remote-zones' ), wp_date( 'j M Y, H:i', $ultimo ) ) )
							: esc_html__( 'No zones yet: the plugin has not contacted our server.', 'mentora-remote-zones' );
						?>
					</span>
					<button type="submit" class="mrz-btn mrz-btn-primary">
						<?php
						echo $ultimo
							? esc_html__( 'Update now', 'mentora-remote-zones' )
							: esc_html__( 'Download now', 'mentora-remote-zones' );
						?>
					</button>
				</form>
			</div>

			<?php
			/*
			  * **Dove incolla la chiave chi ha comprato dal negozio nostro**
			  * (domanda 27, 29/11).
			  *
			  * Sta **fuori** dal ramo `$is_pro`, ed e il punto: finche la chiave
			  * non c'e il sito **non e** Pro, quindi un campo dentro quel ramo non
			  * si vedrebbe mai — cioe il buco di `remote-zones#394`, dove il ponte
			  * c'era e la strada per arrivarci no.
			  *
			  * Dove il campo non e installato, `has_action()` risponde no e qui
			  * non rende niente.
			 */
			if ( has_action( 'mrzones_ui_licenza' ) ) :
				do_action( 'mrzones_ui_licenza' );
			endif;
			?>

			<?php
			/*
			 * Il racconto dell'ultima sincronizzazione. E la cosa che fa
			 * vedere che l'abbonamento lavora anche quando nessuno guarda:
			 * senza, un aggiornamento automatico e indistinguibile dal nulla.
			 *
			 * In gratuita la sincronizzazione non esiste (domanda 16b) e
			 * questo blocco non compare: ci sarebbe solo da dire che non
			 * succede niente.
			 */
			$changelog = (array) $context['changelog'];
			$ultima    = $changelog ? (array) $changelog[0] : array();
			?>
			<?php if ( $is_pro ) : ?>
				<div class="mrz-sync">
					<?php
					/*
					 * **L'avviso sulla licenza, e perche sta qui e non in cima
					 * a wp-admin.** Il compito dice «avvisare e basta», e il
					 * posto giusto e accanto al racconto delle
					 * sincronizzazioni: e la l'unica cosa che cambia quando
					 * una licenza scade — i dati smettono di arrivare. Un
					 * avviso su tutte le pagine dell'amministrazione dice al
					 * merchant che qualcosa si e rotto, e non si e rotto
					 * niente.
					 *
					 * Il colore e quello dell'avviso che c'era gia: non si
					 * introduce un rosso per l'occasione. La gravita la porta
					 * la frase, che dice **due volte** che non e stato
					 * cancellato niente.
					 */
					$licenza = $context['licenza'];
					?>
					<?php if ( $licenza ) : ?>
						<div class="mrz-flash mrz-flash-warn">
							<p>
								<?php if ( 'errore' === $licenza['tono'] ) : ?>
									<strong><?php esc_html_e( 'New data is on hold.', 'mentora-remote-zones' ); ?></strong><br>
								<?php endif; ?>
								<?php echo esc_html( $licenza['testo'] ); ?>
							</p>
						</div>
					<?php endif; ?>

					<p class="mrz-quando">
						<?php if ( $context['prossima'] ) : ?>
							<?php
							/* translators: %s: date and time of the next automatic update. */
							echo esc_html( sprintf( __( 'Next automatic update %s', 'mentora-remote-zones' ), wp_date( 'j M Y, H:i', (int) $context['prossima'] ) ) );
							?>
						<?php elseif ( ! $auto ) : ?>
							<?php esc_html_e( 'Automatic updates are off.', 'mentora-remote-zones' ); ?>
						<?php else : ?>
							<?php esc_html_e( 'No automatic update scheduled yet.', 'mentora-remote-zones' ); ?>
						<?php endif; ?>
					</p>

					<?php if ( $ultima ) : ?>
						<p class="mrz-sync-ultima">
							<strong><?php echo esc_html( wp_date( 'j M Y, H:i', (int) $ultima['quando'] ) ); ?></strong>
							<?php echo esc_html( \Mentora\RemoteZones\Admin\Admin::racconta_sync( $ultima ) ); ?>
						</p>
					<?php endif; ?>

					<?php if ( count( $changelog ) > 1 ) : ?>
						<details class="mrz-dettaglio">
							<summary><?php esc_html_e( 'Earlier updates', 'mentora-remote-zones' ); ?></summary>
							<ul>
								<?php foreach ( array_slice( $changelog, 1 ) as $voce ) : ?>
									<li>
										<strong><?php echo esc_html( wp_date( 'j M Y, H:i', (int) $voce['quando'] ) ); ?></strong>
										<?php echo esc_html( \Mentora\RemoteZones\Admin\Admin::racconta_sync( (array) $voce ) ); ?>
									</li>
								<?php endforeach; ?>
							</ul>
						</details>
					<?php endif; ?>
				</div>
			<?php endif; ?>

			<?php if ( ! $is_pro ) : ?>
				<p class="mrz-hint">
					<?php
					esc_html_e( 'This version downloads the dataset of the shop country. Rules you add or import yourself work in every country, and nothing here is limited by a licence.', 'mentora-remote-zones' );
					?>
				</p>
			<?php endif; ?>
		</section>

		<?php
		$schede = array(
			'fasce' => __( 'Tiers and prices', 'mentora-remote-zones' ),
			'zone'  => __( 'Zones recognised', 'mentora-remote-zones' ),
			'prova' => __( 'Test an address', 'mentora-remote-zones' ),
		);
		?>
		<div class="mrz-seg" role="tablist" aria-label="<?php esc_attr_e( 'Sections', 'mentora-remote-zones' ); ?>">
			<div class="mrz-thumb" aria-hidden="true"></div>
			<?php foreach ( $schede as $chiave => $titolo ) : ?>
				<?php $attiva = $chiave === $context['tab']; ?>
				<button type="button" role="tab" id="mrz-t-<?php echo esc_attr( $chiave ); ?>" aria-controls="mrz-p-<?php echo esc_attr( $chiave ); ?>" aria-selected="<?php echo $attiva ? 'true' : 'false'; ?>"<?php echo $attiva ? '' : ' tabindex="-1"'; ?>><?php echo esc_html( $titolo ); ?></button>
			<?php endforeach; ?>
		</div>

		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<?php wp_nonce_field( $context['nonce'] ); ?>
			<input type="hidden" name="action" value="mrzones_save">

			<section class="mrz-panel mrz-stack" id="mrz-p-fasce" role="tabpanel" aria-labelledby="mrz-t-fasce" tabindex="0" <?php echo 'fasce' === $context['tab'] ? '' : 'hidden'; ?>>
				<?php foreach ( $tiers as $tier ) : ?>
					<?php
					$n       = (int) $tier['tier'];
					$enabled = (int) $tier['is_enabled'];
					$block   = (int) $tier['block_checkout'];
					?>
					<article class="mrz-card mrz-tier">
						<button type="button" class="mrz-sw" role="switch"
							aria-checked="<?php echo $enabled ? 'true' : 'false'; ?>"
							data-target="tier-<?php echo esc_attr( $n ); ?>-enabled"
							<?php /* translators: %d: tier number, 1 to 3. */ ?>
							aria-label="<?php echo esc_attr( sprintf( __( 'Enable tier %d', 'mentora-remote-zones' ), $n ) ); ?>">
							<span class="mrz-knob"></span>
						</button>
						<input type="hidden" id="tier-<?php echo esc_attr( $n ); ?>-enabled"
							name="tier[<?php echo esc_attr( $n ); ?>][is_enabled]"
							value="<?php echo $enabled ? '1' : '0'; ?>">

						<div class="mrz-tier-main">
							<div class="mrz-tier-head">
								<?php /* translators: %d: tier number, 1 to 3. */ ?>
								<span class="mrz-badge"><?php printf( esc_html__( 'TIER %d', 'mentora-remote-zones' ), (int) $n ); ?></span>
								<h2><?php echo esc_html( '' !== (string) $tier['label'] ? $tier['label'] : \Mentora\RemoteZones\Install::tier_label( $n ) ); ?></h2>
							</div>
						</div>

						<div class="mrz-controls">
							<div class="mrz-field">
								<label for="tier-<?php echo esc_attr( $n ); ?>-type"><?php esc_html_e( 'Type', 'mentora-remote-zones' ); ?></label>
								<div class="mrz-well mrz-well-sel">
									<select id="tier-<?php echo esc_attr( $n ); ?>-type" name="tier[<?php echo esc_attr( $n ); ?>][fee_type]">
										<?php
										$types = array(
											'fixed'   => __( 'Fixed amount', 'mentora-remote-zones' ),
											'fixed_plus_kg' => __( 'Fixed + per kg', 'mentora-remote-zones' ),
											'per_kg'  => __( 'Per kg only', 'mentora-remote-zones' ),
											'percent' => __( 'Percentage', 'mentora-remote-zones' ),
										);
										foreach ( $types as $value => $label ) :
											?>
											<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $tier['fee_type'], $value ); ?>><?php echo esc_html( $label ); ?></option>
										<?php endforeach; ?>
									</select>
								</div>
							</div>

							<div class="mrz-field">
								<label for="tier-<?php echo esc_attr( $n ); ?>-amount"><?php esc_html_e( 'Amount', 'mentora-remote-zones' ); ?></label>
								<div class="mrz-well mrz-well-num">
									<span><?php echo esc_html( $currency ); ?></span>
									<input type="text" inputmode="decimal"
										id="tier-<?php echo esc_attr( $n ); ?>-amount"
										name="tier[<?php echo esc_attr( $n ); ?>][amount]"
										value="<?php echo esc_attr( number_format_i18n( (float) $tier['amount'], 2 ) ); ?>">
								</div>
							</div>

							<div class="mrz-field">
								<label for="tier-<?php echo esc_attr( $n ); ?>-free"><?php esc_html_e( 'Free above', 'mentora-remote-zones' ); ?></label>
								<div class="mrz-well mrz-well-num">
									<span><?php echo esc_html( $currency ); ?></span>
									<input type="text" inputmode="decimal"
										id="tier-<?php echo esc_attr( $n ); ?>-free"
										name="tier[<?php echo esc_attr( $n ); ?>][free_over]"
										value="<?php echo esc_attr( null === $tier['free_over'] ? '' : number_format_i18n( (float) $tier['free_over'], 2 ) ); ?>">
								</div>
							</div>

							<?php if ( 3 === $n ) : ?>
								<?php
								/*
								 * Si chiamava «Destinazioni non servite», e non era
								 * piu vero: da STEP-10 quelle si bloccano da sole,
								 * perche lo decide il `zone_type` e non la fascia.
								 * Questo interruttore blocca **tutta la fascia 3**,
								 * isole minori comprese — ed e una funzione
								 * legittima, basta che l'etichetta lo dica.
								 * Domanda 12.
								 */
								?>
								<div class="mrz-field mrz-grow">
									<label><?php esc_html_e( 'Block this whole tier', 'mentora-remote-zones' ); ?></label>
									<div class="mrz-sw-row">
										<button type="button" class="mrz-sw" role="switch"
											aria-checked="<?php echo $block ? 'true' : 'false'; ?>"
											data-target="tier-3-block"
											data-label-on="<?php esc_attr_e( 'Checkout blocked', 'mentora-remote-zones' ); ?>"
											data-label-off="<?php esc_attr_e( 'Ships normally', 'mentora-remote-zones' ); ?>"
											aria-label="<?php esc_attr_e( 'Block checkout for every destination in this tier', 'mentora-remote-zones' ); ?>">
											<span class="mrz-knob"></span>
										</button>
										<em data-state-for="tier-3-block"><?php echo $block ? esc_html__( 'Checkout blocked', 'mentora-remote-zones' ) : esc_html__( 'Ships normally', 'mentora-remote-zones' ); ?></em>
									</div>
									<p class="mrz-hint"><?php esc_html_e( 'Unserviced destinations already block themselves. This blocks everything in the tier, minor islands included.', 'mentora-remote-zones' ); ?></p>
									<input type="hidden" id="tier-3-block" name="tier[3][block_checkout]" value="<?php echo $block ? '1' : '0'; ?>">
								</div>
							<?php endif; ?>

							<input type="hidden" name="tier[<?php echo esc_attr( $n ); ?>][is_taxable]" value="<?php echo (int) $tier['is_taxable']; ?>">
							<input type="hidden" name="tier[<?php echo esc_attr( $n ); ?>][amount_per_kg]" value="<?php echo esc_attr( (float) $tier['amount_per_kg'] ); ?>">
							<input type="hidden" name="tier[<?php echo esc_attr( $n ); ?>][percent]" value="<?php echo esc_attr( (float) $tier['percent'] ); ?>">
						</div>
					</article>
				<?php endforeach; ?>

				<div class="mrz-actions">
					<button type="submit" class="mrz-btn mrz-btn-primary"><?php esc_html_e( 'Save', 'mentora-remote-zones' ); ?></button>
				</div>
			</section>
		</form>

		<?php
		$zone    = $context['zone'];
		$filtri  = $context['filtri'];
		$paesi   = $context['paesi'];
		$nomi    = WC()->countries->get_countries();
		$base_qs = array(
			'page' => $context['page'],
			'tab'  => 'zone',
		);

		/** Costruisce un URL della scheda tenendo i filtri attivi. */
		$url_zone = static function ( array $cambia ) use ( $base_qs, $filtri ) {
			$qs = $base_qs;

			if ( '' !== $filtri['country'] ) {
				$qs['zc'] = $filtri['country'];
			}
			if ( '' !== $filtri['search'] ) {
				$qs['zq'] = $filtri['search'];
			}
			if ( $filtri['to_verify'] ) {
				$qs['zv'] = 1;
			}

			$qs = array_merge( $qs, $cambia );
			$qs = array_filter(
				$qs,
				static function ( $v ) {
					return '' !== $v && null !== $v;
				}
			);

			return add_query_arg( $qs, admin_url( 'admin.php' ) );
		};
		?>
		<section class="mrz-panel mrz-card" id="mrz-p-zone" role="tabpanel" aria-labelledby="mrz-t-zone" tabindex="0" <?php echo 'zone' === $context['tab'] ? '' : 'hidden'; ?>>
			<h2><?php esc_html_e( 'Zones recognised', 'mentora-remote-zones' ); ?></h2>
			<p class="mrz-hint">
				<?php esc_html_e( 'The destinations this shop will recognise, with the plan you have now. A destination that is not in this list gets no surcharge.', 'mentora-remote-zones' ); ?>
			</p>

			<?php $import = $context['import']; ?>
			<?php if ( $import ) : ?>
				<div class="mrz-flash <?php echo empty( $import['errore'] ) ? '' : 'mrz-flash-warn'; ?>">
					<?php if ( ! empty( $import['errore'] ) ) : ?>
						<p><strong><?php echo esc_html( $import['errore'] ); ?></strong></p>
					<?php else : ?>
						<p>
							<strong>
								<?php
								echo esc_html(
									sprintf(
										/* translators: 1: rules now in place, 2: rules added, 3: rules removed. */
										__( 'Imported: %1$s rules of yours, %2$s added, %3$s removed.', 'mentora-remote-zones' ),
										number_format_i18n( $import['totali'] ),
										number_format_i18n( $import['inseriti'] ),
										number_format_i18n( $import['rimosse'] )
									)
								);
								?>
							</strong>
						</p>

						<?php if ( ! empty( $import['scartate'] ) ) : ?>
							<?php /* Le righe rifiutate si elencano, non si contano e basta: senza il numero di riga il merchant non sa dove guardare. */ ?>
							<p>
								<?php
								echo esc_html(
									sprintf(
										/* translators: %s: how many rows were rejected. */
										_n( '%s row was left out, and nothing invalid went in:', '%s rows were left out, and nothing invalid went in:', $import['scartate'], 'mentora-remote-zones' ),
										number_format_i18n( $import['scartate'] )
									)
								);
								?>
							</p>
							<ul class="mrz-scarti">
								<?php foreach ( (array) $import['scarti'] as $scarto ) : ?>
									<li>
										<b><?php echo esc_html( sprintf( /* translators: %s: line number in the file. */ __( 'line %s', 'mentora-remote-zones' ), number_format_i18n( $scarto['riga'] ) ) ); ?></b>
										<?php if ( '' !== (string) $scarto['contenuto'] ) : ?>
											<span><?php echo esc_html( $scarto['contenuto'] ); ?></span>
										<?php endif; ?>
										<code><?php echo esc_html( \Mentora\RemoteZones\Admin\Admin::spiega_scarto( $scarto['motivo'] ) ); ?></code>
									</li>
								<?php endforeach; ?>
							</ul>
							<?php if ( $import['scartate'] > count( (array) $import['scarti'] ) ) : ?>
								<p class="mrz-hint"><?php esc_html_e( 'Only the first 50 are listed.', 'mentora-remote-zones' ); ?></p>
							<?php endif; ?>
						<?php endif; ?>
					<?php endif; ?>
				</div>
			<?php endif; ?>

			<?php /* I filtri stanno nell'URL: la schermata filtrata si salva fra i preferiti e il tasto «indietro» funziona. */ ?>
			<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>" class="mrz-row mrz-filtri">
				<input type="hidden" name="page" value="<?php echo esc_attr( $context['page'] ); ?>">
				<input type="hidden" name="tab" value="zone">

				<?php if ( count( $paesi ) > 1 ) : ?>
					<div class="mrz-field">
						<label for="mrz-zc"><?php esc_html_e( 'Country', 'mentora-remote-zones' ); ?></label>
						<div class="mrz-well mrz-well-sel">
							<select id="mrz-zc" name="zc">
								<option value=""><?php esc_html_e( 'All', 'mentora-remote-zones' ); ?></option>
								<?php foreach ( $paesi as $codice => $quante ) : ?>
									<option value="<?php echo esc_attr( $codice ); ?>" <?php selected( $codice, $filtri['country'] ); ?>>
										<?php echo esc_html( sprintf( '%s (%s)', $nomi[ $codice ] ?? $codice, number_format_i18n( $quante ) ) ); ?>
									</option>
								<?php endforeach; ?>
							</select>
						</div>
					</div>
				<?php endif; ?>

				<div class="mrz-field mrz-grow">
					<label for="mrz-zq"><?php esc_html_e( 'Search', 'mentora-remote-zones' ); ?></label>
					<div class="mrz-well">
						<input type="search" id="mrz-zq" name="zq" value="<?php echo esc_attr( $filtri['search'] ); ?>" placeholder="<?php esc_attr_e( 'name or postcode', 'mentora-remote-zones' ); ?>">
					</div>
				</div>

				<label class="mrz-check">
					<input type="checkbox" name="zv" value="1" <?php checked( $filtri['to_verify'] ); ?>>
					<span><?php esc_html_e( 'To verify only', 'mentora-remote-zones' ); ?></span>
				</label>

				<button type="submit" class="mrz-btn mrz-btn-primary"><?php esc_html_e( 'Filter', 'mentora-remote-zones' ); ?></button>
			</form>

			<?php if ( ! $zone['rows'] ) : ?>
				<p class="mrz-vuoto">
					<?php
					echo esc_html(
						( '' !== $filtri['search'] || '' !== $filtri['country'] || $filtri['to_verify'] )
							? __( 'No zone matches these filters.', 'mentora-remote-zones' )
							: __( 'No zone installed yet.', 'mentora-remote-zones' )
					);
					?>
				</p>
			<?php else : ?>
				<?php /* Un form solo per tutta la pagina della tabella: le caselle viaggiano insieme, e con loro l'elenco delle righe visibili. */ ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="mrz-form-zone">
				<?php wp_nonce_field( 'mrzones_esclusioni' ); ?>
				<input type="hidden" name="action" value="mrzones_esclusioni">
				<input type="hidden" name="azione" value="pagina">
				<?php
				foreach ( array(
					'zc' => $filtri['country'],
					'zq' => $filtri['search'],
					'zp' => $zone['page'],
				) as $campo => $valore ) :
					?>
					<?php if ( '' !== (string) $valore ) : ?>
						<input type="hidden" name="<?php echo esc_attr( $campo ); ?>" value="<?php echo esc_attr( $valore ); ?>">
					<?php endif; ?>
				<?php endforeach; ?>
				<?php if ( $filtri['to_verify'] ) : ?>
					<input type="hidden" name="zv" value="1">
				<?php endif; ?>

				<div class="mrz-tabella-wrap">
					<table class="mrz-tabella">
						<caption class="screen-reader-text"><?php esc_html_e( 'Zones recognised by this shop', 'mentora-remote-zones' ); ?></caption>
						<thead>
							<tr>
								<th scope="col" class="mrz-c-spunta"><?php esc_html_e( 'Skip', 'mentora-remote-zones' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Country', 'mentora-remote-zones' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Postcode', 'mentora-remote-zones' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Locality', 'mentora-remote-zones' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Tier', 'mentora-remote-zones' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Source', 'mentora-remote-zones' ); ?></th>
							</tr>
						</thead>
						<tbody>
						<?php foreach ( $zone['rows'] as $riga ) : ?>
							<?php list( $match, $e_un_cap ) = \Mentora\RemoteZones\Admin\Admin::descrivi_match( $riga ); ?>
							<?php $esclusa = ! empty( $riga['esclusa'] ); ?>
							<tr class="<?php echo $esclusa ? 'mrz-riga-esclusa' : ''; ?>">
								<td class="mrz-c-spunta">
									<input type="hidden" name="presenti[]" value="<?php echo esc_attr( (int) $riga['id'] ); ?>">
									<input type="checkbox" name="escludi[]" value="<?php echo esc_attr( (int) $riga['id'] ); ?>" <?php checked( $esclusa ); ?>
										aria-label="<?php echo esc_attr( sprintf( /* translators: %s: name of the zone. */ __( 'Ignore %s', 'mentora-remote-zones' ), (string) $riga['locality'] ) ); ?>">
								</td>
								<td class="mrz-c-paese"><?php echo esc_html( $nomi[ $riga['country'] ] ?? $riga['country'] ); ?></td>
								<td class="<?php echo $e_un_cap ? 'mrz-c-cap' : 'mrz-c-cap mrz-c-parola'; ?>"><?php echo esc_html( $match ); ?></td>
								<td>
									<?php echo esc_html( $riga['locality'] ); ?>
									<?php if ( 'to_verify' === $riga['confidence'] ) : ?>
										<span class="mrz-chip" title="<?php esc_attr_e( 'not checked against a source yet', 'mentora-remote-zones' ); ?>"><?php esc_html_e( 'to verify', 'mentora-remote-zones' ); ?></span>
									<?php endif; ?>
								</td>
								<td><span class="mrz-tierchip mrz-t<?php echo (int) $riga['tier']; ?>"><?php echo esc_html( (int) $riga['tier'] ); ?></span></td>
								<td class="mrz-c-fonte">
									<?php if ( 'manual' === $riga['dataset_origin'] ) : ?>
										<span class="mrz-chip mrz-chip-mia"><?php esc_html_e( 'yours', 'mentora-remote-zones' ); ?></span>
									<?php endif; ?>
									<?php echo esc_html( $riga['dataset_label'] ); ?>
									<?php
									/*
									 * La nota della riga, che e il documento da cui viene
									 * davvero. Il readme lo promette dallo STEP-20 — «every
									 * rule carries its own source, which you can read in the
									 * Recognised zones tab» — e fino al 5/11 **non era vero**:
									 * qui c'era il nome del dataset e basta. E la prima
									 * condizione del permesso dell'UPU chiede proprio questo,
									 * l'attribuzione nei crediti dentro il plugin.
									 */
									?>
									<?php if ( '' !== (string) $riga['notes'] ) : ?>
										<span class="mrz-nota" title="<?php echo esc_attr( (string) $riga['notes'] ); ?>"><?php echo esc_html( (string) $riga['notes'] ); ?></span>
									<?php endif; ?>
								</td>
							</tr>
						<?php endforeach; ?>
						</tbody>
					</table>
				</div>

				<div class="mrz-paginazione">
					<button type="submit" class="mrz-btn mrz-btn-primary"><?php esc_html_e( 'Save what to skip', 'mentora-remote-zones' ); ?></button>
					<span>
						<?php
						$da = ( ( $zone['page'] - 1 ) * $zone['per_page'] ) + 1;
						$a  = min( $zone['total'], $zone['page'] * $zone['per_page'] );
						echo esc_html(
							sprintf(
								/* translators: 1: first row shown, 2: last row shown, 3: total rows. */
								__( '%1$s–%2$s of %3$s', 'mentora-remote-zones' ),
								number_format_i18n( $da ),
								number_format_i18n( $a ),
								number_format_i18n( $zone['total'] )
							)
						);
						?>
					</span>
					<?php if ( $zone['pages'] > 1 ) : ?>
						<span class="mrz-pagine">
							<?php if ( $zone['page'] > 1 ) : ?>
								<a class="mrz-btn" href="<?php echo esc_url( $url_zone( array( 'zp' => $zone['page'] - 1 ) ) ); ?>"><?php esc_html_e( 'Previous', 'mentora-remote-zones' ); ?></a>
							<?php endif; ?>
							<?php if ( $zone['page'] < $zone['pages'] ) : ?>
								<a class="mrz-btn" href="<?php echo esc_url( $url_zone( array( 'zp' => $zone['page'] + 1 ) ) ); ?>"><?php esc_html_e( 'Next', 'mentora-remote-zones' ); ?></a>
							<?php endif; ?>
						</span>
					<?php endif; ?>
				</div>
				</form>
			<?php endif; ?>

			<?php $orfane = $context['orfane']; ?>
			<?php if ( $context['escluse'] > 0 || $orfane || $is_pro ) : ?>
				<div class="mrz-esclusioni">
					<h3><?php esc_html_e( 'Zones you skip', 'mentora-remote-zones' ); ?></h3>
					<p class="mrz-hint">
						<?php
						echo esc_html(
							$context['escluse'] > 0
								? sprintf(
									/* translators: %s: how many zones are skipped. */
									_n( '%s zone is skipped: no surcharge, no block.', '%s zones are skipped: no surcharge, no block.', $context['escluse'], 'mentora-remote-zones' ),
									number_format_i18n( $context['escluse'] )
								)
								: __( 'None yet. Tick a zone in the table above if you do not agree with us about it.', 'mentora-remote-zones' )
						);
						?>
					</p>
					<?php
					/*
					 * Detto, perche altrimenti sorprende. Ignorare una zona la
					 * toglie di mezzo, ma non svuota l'indirizzo: se una regola
					 * piu larga lo comprende — la banda di CAP della Sicilia,
					 * per dire — resta quella. Ignorando Stromboli il carrello
					 * passa da 25 a 5 euro, non a zero, ed e giusto cosi: il
					 * merchant ha tolto una zona, non due.
					 */
					?>
					<p class="mrz-hint">
						<?php esc_html_e( 'A skipped zone stops counting, but the address is not emptied: if a wider rule covers it — a postcode band, a whole country — that one still applies. «Test an address» shows what is left.', 'mentora-remote-zones' ); ?>
					</p>

					<?php
					/*
					  * Saltare un paese intero non e la somma delle sue zone: vale anche
					  * per quelle che arriveranno con un aggiornamento. Il comando che lo
					  * fa si aggancia a `mrzones_ui_escludi_paese`, e dove non e
					  * installato questo blocco non rende niente.
					 */
					if ( '' !== $filtri['country'] && has_action( 'mrzones_ui_escludi_paese' ) ) :
						?>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="mrz-row">
							<?php wp_nonce_field( 'mrzones_esclusioni' ); ?>
							<input type="hidden" name="action" value="mrzones_esclusioni">
							<input type="hidden" name="azione" value="paese">
							<input type="hidden" name="paese" value="<?php echo esc_attr( $filtri['country'] ); ?>">
							<input type="hidden" name="zc" value="<?php echo esc_attr( $filtri['country'] ); ?>">
							<?php do_action( 'mrzones_ui_escludi_paese', $filtri['country'], $nomi[ $filtri['country'] ] ?? $filtri['country'] ); ?>
						</form>
						<?php
					endif;
					?>

					<?php if ( $orfane ) : ?>
						<?php /* Un'esclusione che non si aggancia piu non sparisce da sola: il merchant crederebbe di averla ancora. */ ?>
						<div class="mrz-flash mrz-flash-warn">
							<p>
								<strong>
									<?php
									echo esc_html(
										sprintf(
											/* translators: %s: how many orphaned exclusions. */
											_n( '%s exclusion no longer matches any zone.', '%s exclusions no longer match any zone.', count( $orfane ), 'mentora-remote-zones' ),
											number_format_i18n( count( $orfane ) )
										)
									);
									?>
								</strong><br>
								<?php esc_html_e( 'It happens when we change the way a zone is recognised. That zone is getting the surcharge again: check it, then clear these.', 'mentora-remote-zones' ); ?>
							</p>
							<ul class="mrz-scarti">
								<?php foreach ( $orfane as $o ) : ?>
									<li>
										<b><?php echo esc_html( $o['country'] ); ?></b>
										<span><?php echo esc_html( $o['locality'] ? $o['locality'] : $o['match_type'] ); ?></span>
										<code><?php echo esc_html( $o['match_key'] ); ?></code>
									</li>
								<?php endforeach; ?>
							</ul>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
								<?php wp_nonce_field( 'mrzones_esclusioni' ); ?>
								<input type="hidden" name="action" value="mrzones_esclusioni">
								<input type="hidden" name="azione" value="svuota">
								<button type="submit" class="mrz-btn"><?php esc_html_e( 'Clear the orphans', 'mentora-remote-zones' ); ?></button>
							</form>
						</div>
					<?php endif; ?>
				</div>
			<?php endif; ?>

			<?php /* In fondo, dopo l'elenco: prima si guarda cosa c'e, poi lo si cambia. */ ?>
			<div class="mrz-mie-regole">
				<h3><?php esc_html_e( 'Your own rules', 'mentora-remote-zones' ); ?></h3>
				<p class="mrz-hint">
					<?php esc_html_e( 'Rules you write yourself work everywhere, whatever your plan covers. Export them, change them in a spreadsheet, load them back.', 'mentora-remote-zones' ); ?>
				</p>

				<div class="mrz-row">
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" enctype="multipart/form-data" class="mrz-row mrz-carica">
						<?php wp_nonce_field( 'mrzones_import_csv' ); ?>
						<input type="hidden" name="action" value="mrzones_import_csv">
						<div class="mrz-field mrz-grow">
							<label for="mrz-csv"><?php esc_html_e( 'CSV file', 'mentora-remote-zones' ); ?></label>
							<div class="mrz-well">
								<input type="file" id="mrz-csv" name="mrz_csv" accept=".csv,text/csv" required>
							</div>
						</div>
						<button type="submit" class="mrz-btn"><?php esc_html_e( 'Load', 'mentora-remote-zones' ); ?></button>
					</form>

					<span class="mrz-pagine">
						<a class="mrz-btn" href="<?php echo esc_url( wp_nonce_url( add_query_arg( array( 'action' => 'mrzones_export_csv' ), admin_url( 'admin-post.php' ) ), 'mrzones_export_csv' ) ); ?>">
							<?php esc_html_e( 'Export my rules', 'mentora-remote-zones' ); ?>
						</a>
					</span>
				</div>

				<?php /* Detto prima, non dopo: un import che cancella senza preavviso e un danno, non una sorpresa. */ ?>
				<p class="mrz-hint mrz-avviso">
					<?php esc_html_e( 'Loading a file replaces your rules with the ones in it. The Mentora data is never touched.', 'mentora-remote-zones' ); ?>
				</p>
			</div>

			<?php $fonte = $context['dataset']; ?>
			<?php if ( $fonte['quanti'] > 0 || $fonte['miei'] > 0 ) : ?>
				<p class="mrz-provenienza">
					<?php if ( '' !== $fonte['etichetta'] ) : ?>
						<span><?php echo esc_html( $fonte['etichetta'] ); ?></span>
					<?php elseif ( $fonte['quanti'] > 0 ) : ?>
						<span>
							<?php
							echo esc_html(
								sprintf(
									/* translators: %s: how many datasets are installed. */
									_n( '%s Mentora dataset', '%s Mentora datasets', $fonte['quanti'], 'mentora-remote-zones' ),
									number_format_i18n( $fonte['quanti'] )
								)
							);
							?>
						</span>
					<?php endif; ?>

					<?php if ( '' !== $fonte['versione'] ) : ?>
						<span><?php echo esc_html( sprintf( /* translators: %s: dataset version. */ __( 'version %s', 'mentora-remote-zones' ), $fonte['versione'] ) ); ?></span>
					<?php endif; ?>

					<?php if ( $fonte['miei'] > 0 ) : ?>
						<span><?php echo esc_html( sprintf( /* translators: %s: how many rules the merchant wrote. */ _n( '%s rule of yours', '%s rules of yours', $fonte['miei'], 'mentora-remote-zones' ), number_format_i18n( $fonte['miei'] ) ) ); ?></span>
					<?php endif; ?>
				</p>
			<?php endif; ?>

			<?php
			/*
			 * ⚠️ Due vettori sullo stesso paese non dicono la stessa cosa.
			 *
			 * Misurato il 10/11 fra FedEx e UPS negli Stati Uniti: 25.777 CAP
			 * in comune, di cui **103 con fascia diversa**. Con tutti e due
			 * accesi vince la fascia piu alta — deterministico e dichiarato in
			 * `Matcher::outranks()` — ma chi spedisce con **un** vettore solo
			 * paga l'opinione dell'altro, e oggi lo fa senza saperlo.
			 *
			 * Questa frase glielo dice. Non spegne niente e non sceglie per
			 * lui: il dato resta suo (decisione di Emanuele, 10/11).
			 *
			 * ⚠️ E **non** dice «spegni l'altro», perche oggi dal pannello non
			 * si puo: `is_enabled` sui dataset lo muove solo la
			 * riconciliazione del catalogo. Dire a qualcuno di premere un
			 * pulsante che non c'e e la stessa promessa a vuoto della colonna
			 * «Fonte» del 5/11.
			 *
			 * **Si raggruppa per combinazione di vettori, e non per paese**
			 * (17/11, `remote-zones#188`). Fino a oggi si stampava una frase
			 * per paese, e andava bene finche i paesi erano **uno**: adesso che
			 * `vettori_sovrapposti()` li chiede alle regole invece che alla
			 * colonna del dataset sono **76**, e settantasei frasi di fila non
			 * sono un avviso — sono il muro che fa smettere di leggere gli
			 * avvisi. Misurato: quelle 76 stanno in **due** combinazioni,
			 * perche a sovrapporsi sono sempre gli stessi elenchi. I nomi dei
			 * paesi stanno dentro un `<details>`, che e dove questo pannello
			 * tiene gia il dettaglio di un errore: c'e, e non e la prima cosa
			 * che si legge.
			 *
			 * ⓘ E nessun paese e privilegiato, nemmeno quello del negozio: i
			 * dataset di vettore esistono **solo in Pro**, e in Pro il
			 * perimetro e il mondo. Scrivere «compreso il tuo paese»
			 * suggerirebbe che gli altri contano meno, e non e vero.
			 */
			?>
			<?php $sovrapposti = isset( $context['vettori_sovrapposti'] ) ? (array) $context['vettori_sovrapposti'] : array(); ?>
			<?php if ( array() !== $sovrapposti ) : ?>
				<?php
				$nomi_paesi   = function_exists( 'WC' ) && WC()->countries ? WC()->countries->get_countries() : array();
				$combinazioni = array();

				foreach ( $sovrapposti as $paese => $etichette ) {
					$chi = implode( ' + ', $etichette );

					$combinazioni[ $chi ][] = isset( $nomi_paesi[ $paese ] ) ? $nomi_paesi[ $paese ] : $paese;
				}

				ksort( $combinazioni );
				?>
				<div class="mrz-hint mrz-avviso">
					<p>
						<strong><?php esc_html_e( 'More than one carrier covers the same country.', 'mentora-remote-zones' ); ?></strong>
						<?php esc_html_e( 'Carriers do not always agree: where an address is on more than one list, the surcharge follows the most remote tier of those lists.', 'mentora-remote-zones' ); ?>
					</p>
					<?php foreach ( $combinazioni as $chi => $paesi ) : ?>
						<?php sort( $paesi ); ?>
						<details class="mrz-dettaglio">
							<summary>
								<?php
								echo esc_html(
									sprintf(
										/* translators: 1: names of the carrier datasets, joined with a plus sign. 2: how many countries they both cover. */
										_n(
											'%1$s: %2$s country in common.',
											'%1$s: %2$s countries in common.',
											count( $paesi ),
											'mentora-remote-zones'
										),
										$chi,
										number_format_i18n( count( $paesi ) )
									)
								);
								?>
							</summary>
							<p class="mrz-paesi"><?php echo esc_html( implode( ', ', $paesi ) ); ?></p>
						</details>
					<?php endforeach; ?>
				</div>
			<?php endif; ?>

			<?php
			/*
			 * I crediti dei dati, ed e un obbligo scritto, non una cortesia.
			 * L'UPU ci ha concesso i codici di localita di Malta il 5/11/2026 a
			 * tre condizioni, e due di loro vivono qui: la fonte si cita — per
			 * riga, nella colonna «Source» qui sopra — e si dice a chiare
			 * lettere che la **classificazione e nostra**, non fornita ne
			 * avallata da chi pubblica i registri. Vale per tutte le fonti, non
			 * solo per quella maltese, perche e vero di tutte.
			 */
			?>
			<p class="mrz-hint mrz-crediti">
				<?php esc_html_e( 'Each rule carries the register it comes from, in the Source column. Which destinations carry a surcharge, and in which tier, is Mentora\'s own judgement: the postal operators and the Universal Postal Union neither provide nor endorse it.', 'mentora-remote-zones' ); ?>
			</p>
		</section>

		<section class="mrz-panel mrz-card" id="mrz-p-prova" role="tabpanel" aria-labelledby="mrz-t-prova" tabindex="0" <?php echo 'prova' === $context['tab'] ? '' : 'hidden'; ?>>
			<h2><?php esc_html_e( 'Test an address', 'mentora-remote-zones' ); ?></h2>
			<p class="mrz-hint"><?php esc_html_e( 'Runs the matching engine against the installed rules, without touching the cart.', 'mentora-remote-zones' ); ?></p>

			<div class="mrz-row">
				<div class="mrz-field">
					<label for="mrz-country"><?php esc_html_e( 'Country', 'mentora-remote-zones' ); ?></label>
					<div class="mrz-well mrz-well-sel">
						<select id="mrz-country">
							<?php foreach ( WC()->countries->get_countries() as $code => $name ) : ?>
								<option value="<?php echo esc_attr( $code ); ?>" <?php selected( $code, $base ); ?>><?php echo esc_html( $name ); ?></option>
							<?php endforeach; ?>
						</select>
					</div>
				</div>
				<div class="mrz-field">
					<label for="mrz-postcode"><?php esc_html_e( 'Postcode', 'mentora-remote-zones' ); ?></label>
					<div class="mrz-well mrz-well-num"><input type="text" id="mrz-postcode"></div>
				</div>
				<div class="mrz-field mrz-grow">
					<label for="mrz-city"><?php esc_html_e( 'City', 'mentora-remote-zones' ); ?></label>
					<div class="mrz-well"><input type="text" id="mrz-city"></div>
				</div>
				<button type="button" class="mrz-btn mrz-btn-primary" id="mrz-verify"><?php esc_html_e( 'Check', 'mentora-remote-zones' ); ?></button>
			</div>

			<div class="mrz-readout" id="mrz-readout" aria-live="polite" hidden>
				<div class="mrz-verdict">
					<span class="mrz-tierchip" data-field="tier"></span>
					<strong data-field="locality"></strong>
					<span class="mrz-fee" data-field="amount"></span>
				</div>
				<dl class="mrz-kv">
					<dt><?php esc_html_e( 'match', 'mentora-remote-zones' ); ?></dt><dd data-field="matched_on">—</dd>
					<dt><?php esc_html_e( 'zone', 'mentora-remote-zones' ); ?></dt><dd data-field="zone_type">—</dd>
					<dt><?php esc_html_e( 'dataset', 'mentora-remote-zones' ); ?></dt><dd data-field="dataset">—</dd>
				</dl>
			</div>
		</section>

	</div>
</div>
