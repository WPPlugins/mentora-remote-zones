<?php
/**
 * Plugin Name:       Mentora Remote Zones
 * Plugin URI:        https://www.mentoralabs.it/plugin/remote-zones
 * Description:       Adds a surcharge to deliveries to remote areas: minor islands, high mountains, rural areas and overseas territories.
 * Version:           1.4.3
 * Requires at least: 6.5
 * Requires PHP:      8.2
 * Requires Plugins:  woocommerce
 * WC requires at least: 7.9
 * WC tested up to: 11.2
 * Author:            Mentora Labs
 * Author URI:        https://www.mentoralabs.it
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       mentora-remote-zones
 * Domain Path:       /languages
 *
 * @fs_premium_only /freemius, /mentora-license, /includes/freemius.php
 *
 * @package Mentora\RemoteZones
 */

defined( 'ABSPATH' ) || exit;

define( 'MRZONES_VERSION', '1.4.3' );
define( 'MRZONES_FILE', __FILE__ );
define( 'MRZONES_PATH', plugin_dir_path( __FILE__ ) );
define( 'MRZONES_URL', plugin_dir_url( __FILE__ ) );

/**
 * `Menu` prima di Freemius, e non e un ordine arbitrario.
 *
 * La configurazione dell'SDK, qui sotto, nomina `Menu::PADRE` per dire a
 * quale menu appendersi, e `fs_dynamic_init()` gira al caricamento del file.
 * Caricata dopo, quella costante non esiste ancora e il **Pro va in errore
 * fatale all'attivazione**. Misurato il 4/11 su WordPress pulito, appena i
 * due valori del venditore hanno smesso di essere stringhe vuote: finche lo
 * erano, `freemius.php` tornava indietro prima di arrivarci e il difetto non
 * si vedeva. `Menu` si puo caricare per prima perche non dipende da niente
 * di nostro.
 */
require_once MRZONES_PATH . 'includes/class-mrz-menu.php';

/**
 * Freemius, prima di tutto il resto perche License::is_pro() lo interroga.
 *
 * Il file si ferma da solo finche mancano l'SDK in freemius/ o i due
 * valori del venditore: in quel caso `mrzones_fs()` non esiste e il plugin gira
 * in free. Nessun ramo del plugin deve rompersi per questo — e la stessa
 * situazione di un'installazione gratuita vera.
 */

require_once MRZONES_PATH . 'includes/class-mrz-normalizer.php';
require_once MRZONES_PATH . 'includes/class-mrz-matcher.php';
require_once MRZONES_PATH . 'includes/class-mrz-rule.php';
require_once MRZONES_PATH . 'includes/class-mrz-csv.php';
require_once MRZONES_PATH . 'includes/class-mrz-override.php';
require_once MRZONES_PATH . 'includes/class-mrz-delta.php';
require_once MRZONES_PATH . 'includes/class-mrz-caps.php';
require_once MRZONES_PATH . 'includes/class-mrz-install.php';
require_once MRZONES_PATH . 'includes/class-mrz-license.php';
require_once MRZONES_PATH . 'includes/class-mrz-repository.php';
require_once MRZONES_PATH . 'includes/class-mrz-client.php';
// Le rotte con licenza. Nel pacchetto gratuito quel file non c'e, e **questa
// riga sparisce insieme a lui**: sia Freemius sia tools/build-packages.php
// cancellano le righe che contengono il suffisso. Per questo sta tutta su una
// riga sola — spezzata in tre, togliendone due resterebbe una graffa orfana e
// il plugin non compilerebbe piu.
require_once MRZONES_PATH . 'includes/class-mrz-importer.php';
require_once MRZONES_PATH . 'includes/class-mrz-upsell.php';
require_once MRZONES_PATH . 'includes/class-mrz-fee.php';

if ( is_admin() ) {
	require_once MRZONES_PATH . 'includes/admin/class-mrz-admin.php';
}

use Mentora\RemoteZones\Caps;
use Mentora\RemoteZones\Menu;
use Mentora\RemoteZones\Install;
use Mentora\RemoteZones\Client;
use Mentora\RemoteZones\Fee;
use Mentora\RemoteZones\Sync;
use Mentora\RemoteZones\Admin\Admin;

// Le due capacita nostre si concedono a chi ha `manage_woocommerce`, e non
// si scrivono nei ruoli: vedi il commento in `Caps::concedi()`.
Caps::ganci();

// Il menu «Mentora» condiviso, e il filtro che fa entrare in wp-admin chi puo
// aprire un nostro pannello. La ricetta sta in `includes/class-mrz-menu.php`.
Menu::ganci( Caps::GESTISCI, Caps::MODIFICA );

register_activation_hook( __FILE__, array( Install::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( Install::class, 'deactivate' ) );

/*
 * Le traduzioni non si caricano a mano.
 *
 * Le stringhe sorgente sono in inglese, come vuole wordpress.org: l'italiano
 * e una traduzione come le altre, e sta in `languages/`. Da WordPress 4.6
 * quella cartella viene letta da sola al primo `__()`, quindi
 * `load_plugin_textdomain()` non serve — e Plugin Check la segnala proprio
 * perche chi la chiama di solito non sa che non serve piu.
 *
 * Provato togliendola: il pannello resta in italiano.
 */

/**
 * Dichiarazione di compatibilita HPOS e checkout a blocchi.
 */
add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', MRZONES_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', MRZONES_FILE, true );
		}
	}
);

/**
 * Avvio.
 */
add_action(
	'plugins_loaded',
	static function () {
		// Senza WooCommerce il plugin non aggancia niente: nessun
		// sovrapprezzo, nessun blocco, nessuna chiamata al server. E la cosa
		// giusta — ma fatta in silenzio sembra un guasto, e il pannello non
		// si apre nemmeno, perche sta sotto il menu di WooCommerce e chiede
		// la capacita `manage_woocommerce`, che senza WooCommerce non ha
		// nessuno. Da WordPress 6.5 l'intestazione `Requires Plugins`
		// impedisce proprio l'attivazione — misurato il 4/11: su 6.5
		// l'attivazione viene rifiutata con «requires 1 plugin», su 6.4 il
		// campo non esiste nemmeno e il plugin si attiva a vuoto. Per questo
		// il minimo dichiarato e salito a 6.5. Questo caso resta per chi
		// disattiva WooCommerce **dopo**.
		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action(
				'admin_notices',
				static function () {
					if ( ! current_user_can( 'activate_plugins' ) ) {
						return;
					}

					printf(
						'<div class="notice notice-warning"><p>%s</p></div>',
						esc_html__( 'Mentora Remote Zones is waiting for WooCommerce: while WooCommerce is not active, no surcharge is calculated and no checkout is blocked. Your zones and amounts are untouched.', 'mentora-remote-zones' )
					);
				}
			);

			return;
		}

		( new Fee() )->boot();

		/**
		 * L'interruttore delle chiamate automatiche decide anche se
		 * l'azione settimanale esiste. Si riconcilia qui e non a ogni
		 * richiesta: chiedere ad Action Scheduler «c'e?» costa una query, e
		 * la risposta cambia solo quando cambia l'interruttore.
		 */

		if ( is_admin() ) {
			( new Admin() )->boot();
		}

		/**
		 * Il paese base e cambiato: si riscaricano le regole builtin.
		 * Le regole inserite a mano dal merchant non si toccano mai.
		 */
		add_action(
			'update_option_woocommerce_default_country',
			static function ( $vecchio, $nuovo ) {
				if ( $vecchio === $nuovo ) {
					return;
				}
				wp_schedule_single_event( time() + 5, 'mrzones_refresh_base_country' );
			},
			10,
			2
		);
	}
);

add_action(
	'mrzones_refresh_base_country',
	static function () {
		( new \Mentora\RemoteZones\Importer() )->install_base_country( true );
	}
);
