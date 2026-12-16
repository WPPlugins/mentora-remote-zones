<?php
/**
 * Disinstallazione — **solo nel pacchetto gratuito**.
 *
 * Questo file non esiste nel Pro, e non e una svista: Freemius rifiuta un
 * pacchetto che lo contiene, perche `uninstall_plugin()` nel nucleo di
 * WordPress, quando lo trova, lo include e **torna** — dopo aver tolto
 * dall'opzione `uninstall_plugins` il gancio che l'SDK aveva registrato. Con
 * questo file al suo posto, la pulizia di Freemius non girerebbe mai. Nel Pro
 * la stessa chiamata arriva dal gancio `after_uninstall`, in
 * `includes/freemius.php`.
 *
 * Qui invece ci vuole: wordpress.org non ha nessun SDK che registri niente, e
 * `uninstall.php` e la forma che si aspetta.
 *
 * Tolto dal Pro da `tools/build-packages.php`, che tiene l'elenco dei file
 * solo-gratuito in un posto solo.
 *
 * @package Mentora\RemoteZones
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

require_once __DIR__ . '/includes/class-mrz-uninstall.php';

\Mentora\RemoteZones\Uninstall::pulisci();
