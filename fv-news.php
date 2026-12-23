<?php
/**
 * Plugin Name: 5V Новини
 * Description: Розділ «Новини електроніки»: статті готуються щодня й кладуться в GitHub (Igor-step-1980/5v-news), плагін сам забирає їх, малює обкладинку через Gemini, додає товари магазину й публікує.
 * Version: 1.1.7
 * Author: 5V
 * Requires PHP: 7.4
 * Text Domain: fv-news
 */

defined( 'ABSPATH' ) || exit;

define( 'FVN_VER', '1.1.7' );
define( 'FVN_DIR', plugin_dir_path( __FILE__ ) );
define( 'FVN_URL', plugin_dir_url( __FILE__ ) );

require_once FVN_DIR . 'includes/class-fvn.php';
require_once FVN_DIR . 'includes/class-fvn-mail.php';
require_once FVN_DIR . 'includes/class-fvn-fixes.php';
add_action( 'plugins_loaded', array( 'FVN_Fixes', 'init' ), 20 );

// Оновлення плагіна з GitHub (Igor-step-1980/5v-news, гілка plugin) — кнопка «Оновити» в «Плагіни».
if ( is_admin() || wp_doing_cron() ) {
	require_once FVN_DIR . 'lib/puc/plugin-update-checker.php';
	$fvn_upd = YahnisElsts\PluginUpdateChecker\v6\PucFactory::buildUpdateChecker( 'https://github.com/Igor-step-1980/5v-news/', __FILE__, 'fv-news' );
	$fvn_upd->setBranch( 'plugin' ); // код плагіна — у гілці plugin; нова версія = новий Version у заголовку
}

add_action( 'plugins_loaded', array( 'FVN', 'init' ) );
register_activation_hook( __FILE__, array( 'FVN', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'FVN', 'deactivate' ) );

// Автооновлення плагіна без кліків (WordPress перевіряє двічі на добу).
add_filter( 'auto_update_plugin', function ( $u, $item ) {
	return ( isset( $item->plugin ) && plugin_basename( __FILE__ ) === $item->plugin ) ? true : $u;
}, 20, 2 );

// Після оновлення версії — скинути кеш сторінок, щоб зміни одразу побачили всі.
add_action( 'init', function () {
	if ( get_option( 'fvn_ver' ) === FVN_VER ) {
		return;
	}
	update_option( 'fvn_ver', FVN_VER, false );
	// Одноразово перечитати статті з GitHub (нові поля) й повторити спробу обкладинок.
	$fvn_items = (array) get_option( 'fvn_items', array() );
	foreach ( $fvn_items as $k => $v ) {
		$fvn_items[ $k ]['sha'] = '';
		$fvn_items[ $k ]['img'] = 0;
	}
	update_option( 'fvn_items', $fvn_items, false );
	if ( function_exists( 'WP_Optimize' ) && method_exists( WP_Optimize(), 'get_page_cache' ) ) {
		WP_Optimize()->get_page_cache()->purge();
	}
	if ( function_exists( 'wp_cache_flush' ) ) {
		wp_cache_flush();
	}
	do_action( 'litespeed_purge_all' );
}, 99 );
