<?php
/**
 * Diagnóstico do ambiente, da entrega antecipada e de configurações Redis.
 *
 * @package NIBWOZ\Cache
 */

namespace NIBWOZ\Cache;

defined( 'ABSPATH' ) || exit;

final class Diagnostics {

	/** Constantes Redis reconhecidas e se o valor deve ficar oculto. */
	public const REDIS_CONSTANTS = array(
		'WP_REDIS_HOST'           => false,
		'WP_REDIS_PORT'           => false,
		'WP_REDIS_PATH'           => false,
		'WP_REDIS_SCHEME'         => false,
		'WP_REDIS_DATABASE'       => false,
		'WP_REDIS_PREFIX'         => false,
		'WP_CACHE_KEY_SALT'       => false,
		'WP_REDIS_USERNAME'       => true,
		'WP_REDIS_PASSWORD'       => true,
		'WP_REDIS_TIMEOUT'        => false,
		'WP_REDIS_READ_TIMEOUT'   => false,
		'WP_REDIS_MAXTTL'         => false,
		'WP_REDIS_CLIENT'         => false,
		'WP_REDIS_DISABLED'       => false,
		'WP_REDIS_SERVERS'        => true,
		'WP_REDIS_CLUSTER'        => true,
		'WP_REDIS_SENTINEL'       => false,
		'WP_REDIS_IGNORED_GROUPS' => false,
		'WP_REDIS_CONFIG'         => true,
	);

	private const OTHER_CACHE_PLUGINS = array(
		'wp-rocket/wp-rocket.php'                   => 'WP Rocket',
		'w3-total-cache/w3-total-cache.php'         => 'W3 Total Cache',
		'litespeed-cache/litespeed-cache.php'       => 'LiteSpeed Cache',
		'wp-super-cache/wp-cache.php'               => 'WP Super Cache',
		'wp-fastest-cache/wpFastestCache.php'       => 'WP Fastest Cache',
		'autoptimize/autoptimize.php'               => 'Autoptimize',
		'sg-cachepress/sg-cachepress.php'           => 'SiteGround Speed Optimizer',
		'breeze/breeze.php'                         => 'Breeze',
		'cache-enabler/cache-enabler.php'           => 'Cache Enabler',
		'hummingbird-performance/wp-hummingbird.php' => 'Hummingbird',
		'wp-optimize/wp-optimize.php'               => 'WP-Optimize',
		'perfmatters/perfmatters.php'               => 'Perfmatters',
		'flying-press/flying-press.php'             => 'FlyingPress',
		'nitropack/main.php'                        => 'NitroPack',
	);

	/**
	 * Cinco estados separados da entrega antecipada.
	 */
	public static function delivery(): array {
		$dropin  = DropIn::status();
		$config  = WpConfig::diagnose();
		$enabled = (bool) Settings::get( 'cache_enabled' );
		$active  = $enabled && $dropin['owned'] && $dropin['current'] && true === $config['loaded'] && $dropin['loaded'] && Store::runtime_config_current();
		return array(
			'configured' => $enabled,
			'installed'  => $dropin['owned'],
			'updated'    => $dropin['owned'] && $dropin['current'],
			'requires'   => true === $config['loaded'] && 'true' === $config['state'],
			'active'     => $active,
			'layer'      => $enabled ? ( $active ? 'early' : 'plugin' ) : 'off',
			'dropin'     => $dropin,
			'wp_cache'   => $config,
			'runtime'    => Store::runtime_config_current(),
		);
	}

	public static function environment(): array {
		global $wp_version;
		$root     = Store::root();
		$writable = is_dir( $root ) ? wp_is_writable( $root ) : wp_is_writable( WP_CONTENT_DIR );
		$active   = (array) get_option( 'active_plugins', array() );
		$others   = array();
		foreach ( self::OTHER_CACHE_PLUGINS as $file => $name ) {
			if ( in_array( $file, $active, true ) ) {
				$others[] = $name;
			}
		}
		$proxy = array();
		foreach ( array( 'HTTP_CF_RAY' => 'Cloudflare', 'HTTP_X_FORWARDED_FOR' => 'X-Forwarded-For', 'HTTP_X_FORWARDED_PROTO' => 'X-Forwarded-Proto', 'HTTP_VIA' => 'Via', 'HTTP_X_SUCURI_CLIENTIP' => 'Sucuri', 'HTTP_CDN_LOOP' => 'CDN-Loop' ) as $key => $label ) {
			if ( isset( $_SERVER[ $key ] ) ) {
				$proxy[] = $label;
			}
		}
		$cron_disabled = defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON;
		return array(
			'php'           => PHP_VERSION,
			'wp'            => $wp_version,
			'server'        => isset( $_SERVER['SERVER_SOFTWARE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) ) : '',
			'sapi'          => PHP_SAPI,
			'memory'        => (string) ini_get( 'memory_limit' ),
			'max_time'      => (int) ini_get( 'max_execution_time' ),
			'cache_dir'     => $root,
			'writable'      => $writable,
			'content_write' => wp_is_writable( WP_CONTENT_DIR ),
			'others'        => $others,
			'proxy'         => $proxy,
			'cron_disabled' => $cron_disabled,
			'alt_cron'      => defined( 'ALTERNATE_WP_CRON' ) && ALTERNATE_WP_CRON,
			'maintenance'   => (int) wp_next_scheduled( 'nwzc_maintenance' ),
			'opcache'       => function_exists( 'opcache_get_status' ) && (bool) ini_get( 'opcache.enable' ),
			'https'         => is_ssl(),
		);
	}

	/**
	 * Condições de cache de objetos. Não testa conexão.
	 */
	public static function redis(): array {
		$constants = array();
		$sources   = self::config_constants();
		foreach ( self::REDIS_CONSTANTS as $name => $secret ) {
			if ( ! defined( $name ) ) {
				continue;
			}
			$value = constant( $name );
			if ( $secret ) {
				$display = ( '' === $value || null === $value || array() === $value ) ? __( 'empty', 'nibwoz-cache' ) : __( 'set (hidden)', 'nibwoz-cache' );
			} elseif ( is_bool( $value ) ) {
				$display = $value ? 'true' : 'false';
			} elseif ( is_scalar( $value ) ) {
				$display = (string) $value;
			} else {
				$display = __( 'structured value', 'nibwoz-cache' );
			}
			$constants[ $name ] = array(
				'value'  => $display,
				'source' => isset( $sources[ $name ] ) ? 'wp-config.php' : __( 'another file or environment', 'nibwoz-cache' ),
			);
		}
		$dropin = WP_CONTENT_DIR . '/object-cache.php';
		$name   = '';
		if ( is_readable( $dropin ) ) {
			$data = get_file_data( $dropin, array( 'name' => 'Plugin Name', 'version' => 'Version' ) );
			$name = trim( $data['name'] . ' ' . $data['version'] );
		}
		return array(
			'extension'  => extension_loaded( 'redis' ),
			'ext_ver'    => extension_loaded( 'redis' ) ? (string) phpversion( 'redis' ) : '',
			'dropin'     => file_exists( $dropin ),
			'dropin_by'  => $name,
			'persistent' => (bool) wp_using_ext_object_cache(),
			'constants'  => $constants,
		);
	}

	/**
	 * Nomes de constantes definidas literalmente no wp-config.php (somente nomes).
	 */
	private static function config_constants(): array {
		$path = WpConfig::locate();
		if ( null === $path || ! is_readable( $path ) ) {
			return array();
		}
		$out    = array();
		$source = (string) file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- leitura sem execução.
		foreach ( array_keys( self::REDIS_CONSTANTS ) as $name ) {
			if ( WpConfig::analyze_source( $source, $name )['count'] > 0 ) {
				$out[ $name ] = true;
			}
		}
		return $out;
	}

	/**
	 * Teste explícito: abre conexão e envia PING. Informa somente o que foi comprovado.
	 *
	 * @return array{ok:bool,message:string}
	 */
	public static function redis_ping(): array {
		if ( ! class_exists( '\Redis' ) ) {
			return array( 'ok' => false, 'message' => __( 'The PHP Redis extension is not loaded; the test was not run.', 'nibwoz-cache' ) );
		}
		$path = defined( 'WP_REDIS_PATH' ) ? (string) WP_REDIS_PATH : '';
		$host = defined( 'WP_REDIS_HOST' ) ? (string) WP_REDIS_HOST : '127.0.0.1';
		$port = defined( 'WP_REDIS_PORT' ) ? (int) WP_REDIS_PORT : 6379;
		if ( defined( 'WP_REDIS_SCHEME' ) && 'unix' === WP_REDIS_SCHEME && '' !== $path ) {
			$host = $path;
			$port = 0;
		}
		if ( 1 !== preg_match( '/^[A-Za-z0-9._:\/-]{1,255}$/', $host ) ) {
			return array( 'ok' => false, 'message' => __( 'Invalid Redis host; the test was not run.', 'nibwoz-cache' ) );
		}
		$target = $port > 0 ? $host . ':' . $port : $host;
		try {
			$redis = new \Redis();
			if ( ! @$redis->connect( $host, $port, 1.0, null, 0, 1.0 ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors -- falha é informada abaixo.
				/* translators: %s: target host and port. */
				return array( 'ok' => false, 'message' => sprintf( __( 'No connection to %s within 1 second.', 'nibwoz-cache' ), $target ) );
			}
			if ( defined( 'WP_REDIS_PASSWORD' ) && '' !== WP_REDIS_PASSWORD && null !== WP_REDIS_PASSWORD ) {
				$auth = defined( 'WP_REDIS_USERNAME' ) && '' !== WP_REDIS_USERNAME ? array( WP_REDIS_USERNAME, WP_REDIS_PASSWORD ) : WP_REDIS_PASSWORD;
				if ( ! $redis->auth( $auth ) ) {
					$redis->close();
					/* translators: %s: target host and port. */
					return array( 'ok' => false, 'message' => sprintf( __( 'Connection opened with %s, but authentication was refused.', 'nibwoz-cache' ), $target ) );
				}
			}
			$pong = $redis->ping();
			$redis->close();
		} catch ( \Throwable $error ) {
			/* translators: %s: target host and port. */
			return array( 'ok' => false, 'message' => sprintf( __( 'Error talking to %s.', 'nibwoz-cache' ), $target ) . ' ' . sanitize_text_field( substr( $error->getMessage(), 0, 120 ) ) );
		}
		$ok = true === $pong || ( is_string( $pong ) && str_contains( strtoupper( $pong ), 'PONG' ) );
		return array(
			'ok'      => $ok,
			'message' => $ok
				/* translators: %s: target host and port. */
				? sprintf( __( 'Confirmed: %s accepted the connection and answered PING. This does not prove that WordPress uses this server as an object cache.', 'nibwoz-cache' ), $target )
				/* translators: %s: target host and port. */
				: sprintf( __( 'Connection opened with %s, but PING did not get the expected answer.', 'nibwoz-cache' ), $target ),
		);
	}

	public static function redis_example(): string {
		return "define( 'WP_REDIS_HOST', '127.0.0.1' );\n"
			. "define( 'WP_REDIS_PORT', 6379 );\n"
			. "define( 'WP_REDIS_DATABASE', 0 );\n"
			. "define( 'WP_REDIS_PREFIX', 'seu_site_' );\n"
			. "define( 'WP_REDIS_PASSWORD', 'SUA_SENHA_AQUI' );\n"
			. "define( 'WP_REDIS_TIMEOUT', 1 );\n"
			. "define( 'WP_REDIS_READ_TIMEOUT', 1 );";
	}
}
