<?php
/**
 * Armazenamento: diretórios, configuração da camada antecipada, limpeza e estatísticas.
 *
 * @package NIBWOZ\Cache
 */

namespace NIBWOZ\Cache;

defined( 'ABSPATH' ) || exit;

final class Store {

	/**
	 * Sistema de arquivos direto do WordPress. O cache grava no disco do próprio servidor, sem credenciais.
	 */
	public static function fs(): \WP_Filesystem_Direct {
		static $fs = null;
		if ( null === $fs ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
			require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
			$fs = new \WP_Filesystem_Direct( null );
		}
		return $fs;
	}

	public const STATS_OPTION = 'nwzc_stats';
	public const STATE_OPTION = 'nwzc_state';
	private const MARKER      = '.nwzc-owned';

	private static ?Engine $engine = null;

	public static function root(): string {
		return WP_CONTENT_DIR . '/cache/nibwoz-cache';
	}

	public static function runtime_dir(): string {
		return self::root() . '/runtime';
	}

	public static function config_file(): string {
		return self::runtime_dir() . '/config.json';
	}

	public static function assets_dir(): string {
		return self::root() . '/assets';
	}

	public static function assets_url(): string {
		return content_url( 'cache/nibwoz-cache/assets' );
	}

	public static function dir_mode(): int {
		return defined( 'FS_CHMOD_DIR' ) ? (int) FS_CHMOD_DIR : ( ( fileperms( WP_CONTENT_DIR ) & 0777 ) | 0755 );
	}

	public static function file_mode(): int {
		return defined( 'FS_CHMOD_FILE' ) ? (int) FS_CHMOD_FILE : ( ( fileperms( ABSPATH . 'index.php' ) & 0777 ) | 0644 );
	}

	public static function site_host(): string {
		$parts = wp_parse_url( home_url() );
		$host  = strtolower( (string) ( $parts['host'] ?? '' ) );
		if ( isset( $parts['port'] ) ) {
			$default = 'https' === ( $parts['scheme'] ?? 'http' ) ? 443 : 80;
			if ( (int) $parts['port'] !== $default ) {
				$host .= ':' . (int) $parts['port'];
			}
		}
		return $host;
	}

	/**
	 * Configuração lida pela camada antecipada.
	 */
	public static function runtime_config(): array {
		$settings = Settings::all();
		return array(
			'version'   => NWZC_VERSION,
			'enabled'   => (bool) $settings['cache_enabled'],
			'host'      => self::site_host(),
			'root'      => self::root(),
			'ttl'       => (int) $settings['ttl_hours'] * HOUR_IN_SECONDS,
			// phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- chave de configuração do cache, não é consulta WP_Query.
			'exclude'   => array_values( array_merge( $settings['exclude_paths'], self::integration_exclusions() ) ),
			'cookies'   => array_values( array_unique( array_merge( $settings['exclude_cookies'], self::custom_auth_cookies() ) ) ),
			'rest'      => rest_get_url_prefix(),
			'dir_mode'  => self::dir_mode(),
			'file_mode' => self::file_mode(),
		);
	}

	/**
	 * Caminhos de carrinho, checkout e conta de lojas conhecidas, mais o filtro público.
	 */
	public static function integration_exclusions(): array {
		$paths = array();
		if ( function_exists( 'wc_get_page_id' ) ) {
			foreach ( array( 'cart', 'checkout', 'myaccount' ) as $page ) {
				$id = (int) wc_get_page_id( $page );
				if ( $id > 0 ) {
					$path = wp_parse_url( (string) get_permalink( $id ), PHP_URL_PATH );
					if ( is_string( $path ) && '' !== $path && '/' !== $path ) {
						$paths[] = $path;
					}
				}
			}
		}
		/**
		 * Filtra caminhos excluídos do cache (prefixos começando com "/", "*" como curinga).
		 *
		 * @param string[] $paths Caminhos.
		 */
		$paths = (array) apply_filters( 'nwzc_excluded_paths', $paths );
		return array_values( array_filter( array_map( 'strval', $paths ), array( Settings::class, 'valid_path_pattern' ) ) );
	}

	/**
	 * Nomes de cookies de login redefinidos no wp-config.php (fora do prefixo wordpress_).
	 */
	public static function custom_auth_cookies(): array {
		$out = array();
		foreach ( array( 'LOGGED_IN_COOKIE', 'AUTH_COOKIE', 'SECURE_AUTH_COOKIE', 'PASS_COOKIE' ) as $constant ) {
			if ( defined( $constant ) ) {
				$name = (string) constant( $constant );
				if ( '' !== $name && ! str_starts_with( $name, 'wordpress_' ) ) {
					$out[] = $name;
				}
			}
		}
		return $out;
	}

	public static function engine(): Engine {
		if ( null === self::$engine ) {
			self::$engine = new Engine( self::runtime_config() );
		}
		return self::$engine;
	}

	public static function reset_engine(): void {
		self::$engine = null;
	}

	/**
	 * Cria a estrutura de pastas com proteções. Retorna mensagem de erro ou null.
	 */
	public static function prepare(): ?string {
		$root = self::root();
		if ( ! wp_mkdir_p( $root ) ) {
			return __( 'The cache folder in wp-content/cache could not be created.', 'nibwoz-cache' );
		}
		if ( ! wp_is_writable( $root ) ) {
			return __( 'The cache folder exists but is not writable by PHP.', 'nibwoz-cache' );
		}
		$deny = "# NIBWOZ Cache\n<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n";
		self::protect( $root, null );
		self::protect( self::runtime_dir(), $deny );
		self::protect( $root . '/pages', $deny );
		self::protect( $root . '/trash', $deny );
		self::protect( $root . '/critical', $deny );
		self::protect( self::assets_dir(), null );
		if ( ! is_file( $root . '/' . self::MARKER ) ) {
			self::write_file( $root . '/' . self::MARKER, "NIBWOZ Cache\n" );
		}
		return null;
	}

	private static function protect( string $dir, ?string $htaccess ): void {
		wp_mkdir_p( $dir );
		if ( ! is_file( $dir . '/index.php' ) ) {
			self::write_file( $dir . '/index.php', "<?php\n// Silence is golden.\n" );
		}
		if ( null !== $htaccess && ! is_file( $dir . '/.htaccess' ) ) {
			self::write_file( $dir . '/.htaccess', $htaccess );
		}
	}

	/**
	 * Gravação atômica de arquivo auxiliar dentro da pasta do plugin.
	 */
	public static function write_file( string $path, string $content ): bool {
		if ( ! str_starts_with( wp_normalize_path( $path ), wp_normalize_path( self::root() ) . '/' ) ) {
			return false;
		}
		$temp = dirname( $path ) . '/.tmp-' . bin2hex( random_bytes( 8 ) );
		if ( false === @file_put_contents( $temp, $content, LOCK_EX ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			return false;
		}
		self::fs()->chmod( $temp, self::file_mode() );
		if ( ! @rename( $temp, $path ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions.rename_rename -- substituição atômica; WP_Filesystem::move() apaga o destino antes de mover.
			wp_delete_file( $temp );
			return false;
		}
		return true;
	}

	public static function write_runtime_config(): bool {
		self::reset_engine();
		if ( null !== self::prepare() ) {
			return false;
		}
		$json = wp_json_encode( self::runtime_config(), JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT );
		return is_string( $json ) && self::write_file( self::config_file(), $json );
	}

	public static function runtime_config_current(): bool {
		$stored = Engine::load_config( self::config_file() );
		return null !== $stored && $stored == self::runtime_config(); // phpcs:ignore Universal.Operators.StrictComparisons -- comparação de arrays com ordem de chaves livre.
	}

	/**
	 * Diretório de uma URL do próprio site, ou null.
	 */
	public static function dir_for_url( string $url ): ?string {
		$parts = wp_parse_url( $url );
		if ( empty( $parts['host'] ) ) {
			return null;
		}
		$host = strtolower( $parts['host'] ) . ( isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '' );
		if ( $host !== self::site_host() && strtolower( $parts['host'] ) !== self::site_host() ) {
			return null;
		}
		return self::engine()->dir_for( self::site_host(), 'https' === ( $parts['scheme'] ?? '' ) ? 'https' : 'http', $parts['path'] ?? '/' );
	}

	/**
	 * Remove a página exata nos dois protocolos.
	 */
	public static function purge_url( string $url ): int {
		$count = 0;
		foreach ( array( 'http', 'https' ) as $scheme ) {
			$dir = self::dir_for_url( set_url_scheme( $url, $scheme ) );
			if ( null !== $dir ) {
				$count += self::engine()->purge_dir_pages( $dir );
			}
		}
		return $count;
	}

	/**
	 * Remove a URL e tudo abaixo dela, nos dois protocolos.
	 */
	public static function purge_prefix( string $url ): bool {
		$moved = false;
		foreach ( array( 'http', 'https' ) as $scheme ) {
			$dir = self::dir_for_url( set_url_scheme( $url, $scheme ) );
			if ( null === $dir ) {
				continue;
			}
			if ( is_dir( $dir ) ) {
				$moved = self::engine()->move_to_trash( $dir ) || $moved;
			} else {
				self::engine()->mark_purged( $dir );
			}
		}
		return $moved;
	}

	/**
	 * Limpeza global instantânea: renomeia a pasta de páginas.
	 */
	public static function purge_all( string $reason ): bool {
		$ok = true;
		self::engine()->mark_purged( self::engine()->pages_root() );
		foreach ( glob( self::engine()->pages_root() . '/*', GLOB_ONLYDIR ) ?: array() as $host_dir ) {
			$ok = self::engine()->move_to_trash( $host_dir ) && $ok;
		}
		self::prepare();
		$state                 = self::state();
		$state['last_purge']   = array(
			'time'   => time(),
			'reason' => sanitize_text_field( $reason ),
			'ok'     => $ok,
		);
		self::save_state( $state );
		delete_option( self::STATS_OPTION );
		if ( ! wp_next_scheduled( 'nwzc_maintenance_now' ) ) {
			wp_schedule_single_event( time() + 30, 'nwzc_maintenance_now' );
		}
		do_action( 'nwzc_purged_all', $reason );
		return $ok;
	}

	public static function purged_since( string $dir, float $since ): bool {
		return self::engine()->purged_since( $dir, $since );
	}

	/**
	 * Recusa novas gravações quando a última medição já passou do limite.
	 */
	public static function storage_full(): bool {
		$stats = self::stats();
		$full  = null !== $stats && (int) $stats['bytes'] >= (int) Settings::get( 'max_storage_mb' ) * MB_IN_BYTES;
		if ( $full && ! wp_next_scheduled( 'nwzc_maintenance_now' ) ) {
			wp_schedule_single_event( time() + 30, 'nwzc_maintenance_now' );
		}
		return $full;
	}

	public static function state(): array {
		$state = get_option( self::STATE_OPTION, array() );
		return is_array( $state ) ? $state : array();
	}

	public static function save_state( array $state ): void {
		update_option( self::STATE_OPTION, $state, false );
	}

	/** Pasta dos derivados. Os nomes são o hash do conteúdo de origem, então sobrevivem às limpezas. */
	public const ASSETS_GENERATION = 'v2';
	private const ASSET_MAX_AGE    = 30 * DAY_IN_SECONDS;

	/**
	 * Manutenção em lotes: lixeira, páginas expiradas, derivados antigos e estatísticas.
	 */
	public static function maintenance( float $budget = 8.0 ): array {
		$deadline = microtime( true ) + $budget;
		$engine   = self::engine();
		$report   = array(
			'trash_done' => true,
			'expired'    => 0,
			'scan_done'  => true,
		);
		foreach ( glob( $engine->trash_root() . '/*', GLOB_ONLYDIR ) ?: array() as $dir ) {
			if ( ! $engine->delete_tree( $dir, $deadline ) || microtime( true ) > $deadline ) {
				$report['trash_done'] = false;
				break;
			}
		}
		self::clean_old_assets( $deadline );
		if ( microtime( true ) < $deadline ) {
			$scan                = self::scan( $deadline );
			$report['expired']   = $scan['expired'];
			$report['scan_done'] = $scan['complete'];
		}
		return $report;
	}

	/**
	 * Varre as páginas: remove expiradas, aplica o limite de armazenamento e calcula estatísticas.
	 */
	public static function scan( float $deadline ): array {
		$engine = self::engine();
		$pages  = $engine->pages_root();
		$stats  = array(
			'files'        => 0,
			'bytes'        => 0,
			'samples'      => 0,
			'bytes_before' => 0,
			'bytes_after'  => 0,
			'gen_ms_total' => 0,
			'gen_samples'  => 0,
			'expired'      => 0,
			'complete'     => true,
			'computed_at'  => time(),
		);
		$entries = array();
		if ( is_dir( $pages ) ) {
			$iterator = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $pages, \FilesystemIterator::SKIP_DOTS ) );
			foreach ( $iterator as $item ) {
				if ( microtime( true ) > $deadline ) {
					$stats['complete'] = false;
					break;
				}
				$name = $item->getFilename();
				if ( str_starts_with( $name, '.tmp-' ) && $item->getMTime() < time() - 600 ) {
					wp_delete_file( $item->getPathname() ); // temporário abandonado.
					continue;
				}
				if ( Engine::PURGE_MARKER === $name && $item->getMTime() < time() - HOUR_IN_SECONDS ) {
					wp_delete_file( $item->getPathname() ); // marcador antigo.
					continue;
				}
				if ( Engine::FILE_SLASH !== $name && Engine::FILE_NO_SLASH !== $name ) {
					continue;
				}
				$info = $engine->read_meta( $item->getPathname(), true );
				if ( null === $info || (int) $info['meta']['exp'] <= time() ) {
					wp_delete_file( $item->getPathname() );
					++$stats['expired'];
					continue;
				}
				$meta  = $info['meta'];
				$size  = (int) $item->getSize();
				++$stats['files'];
				$stats['bytes'] += $size;
				$entries[]       = array( $item->getPathname(), (int) $meta['t'], $size );
				if ( isset( $meta['m']['before'], $meta['m']['after'] ) && $meta['m']['before'] > $meta['m']['after'] ) {
					++$stats['samples'];
					$stats['bytes_before'] += (int) $meta['m']['before'];
					$stats['bytes_after']  += (int) $meta['m']['after'];
				}
				if ( isset( $meta['m']['gen'] ) ) {
					++$stats['gen_samples'];
					$stats['gen_ms_total'] += (int) $meta['m']['gen'];
				}
			}
		}
		$limit = (int) Settings::get( 'max_storage_mb' ) * MB_IN_BYTES;
		if ( $stats['complete'] && $stats['bytes'] > $limit ) {
			usort( $entries, static fn( $a, $b ) => $a[1] <=> $b[1] );
			foreach ( $entries as $entry ) {
				if ( $stats['bytes'] <= $limit * 0.9 || microtime( true ) > $deadline ) {
					break;
				}
				wp_delete_file( $entry[0] );
				if ( ! file_exists( $entry[0] ) ) {
					$stats['bytes'] -= $entry[2];
					--$stats['files'];
				}
			}
		}
		update_option( self::STATS_OPTION, $stats, false );
		return $stats;
	}

	/**
	 * Derivados sem uso há 30 dias saem; páginas vivem no máximo 7 dias e
	 * renovam a data dos derivados que usam, então nenhum referenciado é apagado.
	 * Pastas e1, e2... da 1.0.0 são removidas.
	 */
	private static function clean_old_assets( float $deadline ): void {
		foreach ( glob( self::assets_dir() . '/e*', GLOB_ONLYDIR ) ?: array() as $legacy ) {
			if ( filemtime( $legacy ) < time() - 7 * DAY_IN_SECONDS ) {
				self::delete_asset_tree( $legacy, $deadline );
			}
		}
		foreach ( glob( self::assets_dir() . '/' . self::ASSETS_GENERATION . '/*' ) ?: array() as $file ) {
			if ( microtime( true ) > $deadline ) {
				return;
			}
			$name = basename( $file );
			$old  = str_ends_with( $name, '.lock' ) ? time() - HOUR_IN_SECONDS : time() - self::ASSET_MAX_AGE;
			if ( 1 === preg_match( '/^[a-f0-9]{40}\.(?:css|js)(?:\.lock)?$/', $name ) && filemtime( $file ) < $old ) {
				wp_delete_file( $file );
			}
		}
	}

	public static function delete_asset_tree( string $dir, float $deadline ): void {
		if ( ! str_starts_with( wp_normalize_path( $dir ), wp_normalize_path( self::assets_dir() ) . '/' ) || ! is_dir( $dir ) ) {
			return;
		}
		$iterator = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ), \RecursiveIteratorIterator::CHILD_FIRST );
		foreach ( $iterator as $item ) {
			if ( microtime( true ) > $deadline ) {
				return;
			}
			if ( $item->isDir() ) {
				self::fs()->rmdir( $item->getPathname() );
			} elseif ( 1 === preg_match( '/^(?:[a-f0-9]{40}\.(?:css|js)(?:\.lock)?|\.tmp-[a-f0-9]{16}|index\.php)$/', $item->getFilename() ) ) {
				wp_delete_file( $item->getPathname() );
			}
		}
		self::fs()->rmdir( $dir );
	}

	public static function stats(): ?array {
		$stats = get_option( self::STATS_OPTION );
		return is_array( $stats ) ? $stats : null;
	}

	/**
	 * Remove toda a pasta do plugin (desinstalação). Só apaga arquivos com nomes do plugin.
	 */
	public static function remove_everything( float $deadline ): bool {
		$root = self::root();
		if ( ! is_file( $root . '/' . self::MARKER ) ) {
			return true;
		}
		$engine = new Engine( array( 'root' => $root ) );
		foreach ( array( '/pages', '/trash' ) as $sub ) {
			$engine->delete_tree( $root . $sub, $deadline );
		}
		self::delete_asset_tree_root( $deadline );
		foreach ( array( '/runtime', '/critical', '/pages', '/trash', '' ) as $sub ) {
			$dir = $root . $sub;
			foreach ( glob( $dir . '/{,.}*', GLOB_BRACE ) ?: array() as $file ) {
				$name = basename( $file );
				if ( is_file( $file ) && 1 === preg_match( '/^(?:index\.php|\.htaccess|\.purged|config\.json|\.nwzc-owned|home\.json|wp-config\.[0-9]{14}-[a-f0-9]{8}\.bak\.php|\.tmp-[a-f0-9]{16})$/', $name ) ) {
					wp_delete_file( $file );
				}
			}
			self::fs()->rmdir( $dir );
		}
		return ! is_dir( $root );
	}

	private static function delete_asset_tree_root( float $deadline ): void {
		foreach ( array_merge( glob( self::assets_dir() . '/e*', GLOB_ONLYDIR ) ?: array(), array( self::assets_dir() . '/' . self::ASSETS_GENERATION ) ) as $dir ) {
			self::delete_asset_tree( $dir, $deadline );
		}
		wp_delete_file( self::assets_dir() . '/index.php' );
		self::fs()->rmdir( self::assets_dir() );
	}
}
