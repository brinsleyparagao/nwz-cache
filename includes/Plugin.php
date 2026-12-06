<?php
/**
 * Ligação dos componentes e ciclo de vida.
 *
 * @package NIBWOZ\Cache
 */

namespace NIBWOZ\Cache;

defined( 'ABSPATH' ) || exit;

final class Plugin {

	public const MAINTENANCE = 'nwzc_maintenance';

	public static function boot(): void {
		PageCache::serve_from_plugin();
		PageCache::register();
		Invalidator::register();
		Optimizer::register();
		Preload::register();
		add_action( 'init', array( self::class, 'textdomain' ) );
		add_action( self::MAINTENANCE, array( self::class, 'maintenance' ) );
		add_action( 'nwzc_maintenance_now', array( self::class, 'maintenance' ) );
		add_action( 'admin_init', array( self::class, 'sync_runtime' ) );
		add_action( 'update_option_home', array( Store::class, 'write_runtime_config' ) );
		add_action( 'permalink_structure_changed', array( Store::class, 'write_runtime_config' ) );
		if ( is_admin() ) {
			Admin::register();
		}
	}

	public static function textdomain(): void {
		// phpcs:ignore PluginCheck.CodeAnalysis.DiscouragedFunctions.load_plugin_textdomainFound -- the bundled pt_BR translation is used until the translate.wordpress.org language pack is approved.
		load_plugin_textdomain( 'nibwoz-cache', false, dirname( plugin_basename( NWZC_FILE ) ) . '/languages' );
	}

	/**
	 * Mantém a configuração da camada antecipada em dia (exclusões de lojas, prefixo REST, host).
	 */
	public static function sync_runtime(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( ! Store::runtime_config_current() ) {
			Store::write_runtime_config();
		}
		$dropin = DropIn::status();
		if ( $dropin['owned'] && ! $dropin['current'] && ! get_transient( 'nwzc_dropin_retry' ) ) {
			if ( true !== DropIn::install() ) {
				set_transient( 'nwzc_dropin_retry', 1, HOUR_IN_SECONDS );
			}
		}
		if ( get_option( 'nwzc_db_version' ) !== Preload::DB_VERSION ) {
			Preload::install_table();
		}
		if ( ! wp_next_scheduled( self::MAINTENANCE ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', self::MAINTENANCE );
		}
	}

	public static function maintenance(): void {
		if ( ! Store::runtime_config_current() ) {
			Store::write_runtime_config();
		}
		Store::maintenance();
	}

	public static function sync_schedules(): void {
		$wanted = Preload::recurrence();
		$event  = wp_get_scheduled_event( Preload::DAILY );
		if ( null === $wanted ) {
			if ( $event ) {
				wp_clear_scheduled_hook( Preload::DAILY );
			}
			return;
		}
		if ( $event && $event->schedule === $wanted ) {
			return;
		}
		wp_clear_scheduled_hook( Preload::DAILY );
		wp_schedule_event( time() + HOUR_IN_SECONDS, $wanted, Preload::DAILY );
	}

	/**
	 * Ativação leve: configurações, pastas, tabela e limpeza de páginas antigas.
	 */
	public static function activate(): void {
		add_option( Settings::OPTION, Settings::defaults(), '', true );
		Settings::flush();
		$error = Store::prepare();
		Preload::install_table();
		Store::write_runtime_config();
		Store::purge_all( __( 'plugin activation', 'nibwoz-cache' ) );
		if ( ! wp_next_scheduled( self::MAINTENANCE ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', self::MAINTENANCE );
		}
		self::sync_schedules();
		$messages = array( __( 'NIBWOZ Cache activated. Page cache works through the PHP layer; early delivery can be installed in Tools → NWZ Cache → Cache.', 'nibwoz-cache' ) );
		if ( null !== $error ) {
			$messages[] = $error;
		}
		set_transient( 'nwzc_notice_' . get_current_user_id(), array( 'type' => null === $error ? 'success' : 'warning', 'messages' => $messages ), 300 );
	}

	/**
	 * Desativação: tarefas interrompidas, drop-in próprio removido, configurações preservadas.
	 */
	public static function deactivate(): void {
		$state = Preload::state();
		if ( in_array( $state['status'], array( 'discovering', 'running' ), true ) ) {
			Preload::pause();
		}
		foreach ( array( self::MAINTENANCE, 'nwzc_maintenance_now', Preload::TICK, Preload::DAILY ) as $hook ) {
			wp_clear_scheduled_hook( $hook );
		}
		DropIn::remove();
		$config = Engine::load_config( Store::config_file() );
		if ( null !== $config ) {
			$config['enabled'] = false;
			Store::write_file( Store::config_file(), (string) wp_json_encode( $config, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT ) );
		}
	}
}
