<?php
/**
 * Desinstalação: remove somente recursos do NIBWOZ Cache.
 *
 * Sempre: drop-in próprio, linha WP_CACHE gerenciada (se nenhum outro drop-in
 * depender dela), tarefas agendadas e arquivos derivados. Configurações e a
 * tabela da fila somente com a preferência de exclusão ligada.
 *
 * @package NIBWOZ\Cache
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

if ( version_compare( PHP_VERSION, '8.3', '<' ) ) {
	return;
}

define( 'NWZC_VERSION', 'uninstall' );
define( 'NWZC_FILE', __DIR__ . '/nibwoz-cache.php' );
define( 'NWZC_DIR', __DIR__ . '/' );
define( 'NWZC_URL', plugin_dir_url( __FILE__ ) );

foreach ( array( 'Engine', 'Settings', 'Store', 'DropIn', 'WpConfig', 'Preload', 'Critical' ) as $nwzc_class ) {
	require_once __DIR__ . '/includes/' . $nwzc_class . '.php';
}

$nwzc_settings = get_option( 'nwzc_settings', array() );
$nwzc_delete   = is_array( $nwzc_settings ) && ! empty( $nwzc_settings['delete_on_uninstall'] );

foreach ( array( 'nwzc_maintenance', 'nwzc_maintenance_now', 'nwzc_preload_tick', 'nwzc_preload_daily' ) as $nwzc_hook ) {
	wp_clear_scheduled_hook( $nwzc_hook );
}

\NIBWOZ\Cache\DropIn::remove();
if ( ! file_exists( WP_CONTENT_DIR . '/advanced-cache.php' ) ) {
	\NIBWOZ\Cache\WpConfig::remove_managed_line();
	\NIBWOZ\Cache\WpConfig::restore_original();
}
delete_option( 'nwzc_wp_cache_original' );
\NIBWOZ\Cache\Store::remove_everything( microtime( true ) + 20 );

delete_option( 'nwzc_stats' );
delete_option( 'nwzc_preload_lock' );
delete_transient( 'nwzc_critical_token' );

if ( $nwzc_delete ) {
	foreach ( array( 'nwzc_settings', 'nwzc_state', 'nwzc_preload', 'nwzc_critical', 'nwzc_db_version' ) as $nwzc_option ) {
		delete_option( $nwzc_option );
	}
	\NIBWOZ\Cache\Preload::drop_table();
}
