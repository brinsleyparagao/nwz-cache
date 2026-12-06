<?php
/**
 * Instalação, atualização e remoção segura do advanced-cache.php.
 *
 * @package NIBWOZ\Cache
 */

namespace NIBWOZ\Cache;

defined( 'ABSPATH' ) || exit;

final class DropIn {

	public const MARKER = 'NIBWOZ-CACHE-DROPIN';

	public static function path(): string {
		return WP_CONTENT_DIR . '/advanced-cache.php';
	}

	/**
	 * Conteúdo esperado do drop-in para esta versão e caminho do plugin.
	 */
	public static function contents(): string {
		$engine = var_export( wp_normalize_path( NWZC_DIR . 'includes/Engine.php' ), true ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- gera literal PHP seguro.
		$config = var_export( wp_normalize_path( Store::config_file() ), true ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export
		$version = NWZC_VERSION;
		$lines = array(
			'<?php',
			'/**',
			' * NIBWOZ Cache — entrega antecipada de páginas.',
			' * Arquivo gerado pelo plugin NIBWOZ Cache. Removido automaticamente na desativação.',
			' * Marcador: NIBWOZ-CACHE-DROPIN version=' . $version,
			' */',
			'',
			"defined( 'ABSPATH' ) || exit;",
			'',
			"if ( ! defined( 'NWZC_DROPIN_LOADED' ) ) {",
			"\tdefine( 'NWZC_DROPIN_LOADED', '" . $version . "' );",
			"\t\$nwzc_engine = " . $engine . ';',
			"\tif ( is_file( \$nwzc_engine ) ) {",
			"\t\trequire_once \$nwzc_engine;",
			"\t\tif ( class_exists( '\\\\NIBWOZ\\\\Cache\\\\Engine', false ) ) {",
			"\t\t\t\\NIBWOZ\\Cache\\Engine::boot( " . $config . ", 'early' );",
			"\t\t}",
			"\t}",
			"\tunset( \$nwzc_engine );",
			'}',
			'',
		);
		return implode( "\n", $lines );
	}

	/**
	 * Estado detalhado do drop-in.
	 *
	 * @return array{exists:bool,owned:bool,version:string,current:bool,readable:bool,writable:bool,loaded:bool,third_party:string}
	 */
	public static function status(): array {
		$path   = self::path();
		$exists = file_exists( $path );
		$out    = array(
			'exists'      => $exists,
			'owned'       => false,
			'version'     => '',
			'current'     => false,
			'readable'    => $exists && is_readable( $path ),
			'writable'    => $exists ? wp_is_writable( $path ) : wp_is_writable( WP_CONTENT_DIR ),
			'loaded'      => defined( 'NWZC_DROPIN_LOADED' ),
			'third_party' => '',
		);
		if ( ! $out['readable'] ) {
			return $out;
		}
		$head = (string) file_get_contents( $path, false, null, 0, 4096 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- leitura local.
		if ( 1 === preg_match( '/' . self::MARKER . ' version=([0-9A-Za-z.\-]+)/', $head, $match ) ) {
			$out['owned']   = true;
			$out['version'] = $match[1];
			$out['current'] = hash_equals( self::contents(), (string) file_get_contents( $path ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		} else {
			$data               = get_file_data( $path, array( 'name' => 'Plugin Name' ) );
			$out['third_party'] = '' !== $data['name'] ? $data['name'] : __( 'unknown source', 'nibwoz-cache' );
		}
		return $out;
	}

	/**
	 * Instala ou atualiza. Nunca sobrescreve arquivo de terceiros.
	 *
	 * @return true|string Mensagem de erro.
	 */
	public static function install() {
		$status = self::status();
		if ( $status['exists'] && ! $status['owned'] ) {
			/* translators: %s: name of the plugin that owns the file. */
			return sprintf( __( 'There is already an advanced-cache.php from another component (%s). It was not changed.', 'nibwoz-cache' ), $status['third_party'] );
		}
		if ( $status['current'] ) {
			return true;
		}
		if ( ! Store::write_runtime_config() ) {
			return __( 'The early delivery configuration could not be written.', 'nibwoz-cache' );
		}
		$path     = self::path();
		$contents = self::contents();
		$temp     = WP_CONTENT_DIR . '/.nwzc-dropin-' . bin2hex( random_bytes( 6 ) ) . '.tmp';
		if ( ! wp_is_writable( WP_CONTENT_DIR ) || false === @file_put_contents( $temp, $contents, LOCK_EX ) ) { // phpcs:ignore PluginCheck.CodeAnalysis.WriteFile.PluginDirectoryWrite,WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			return __( 'The wp-content folder is not writable. Create the file manually or adjust the hosting.', 'nibwoz-cache' );
		}
		Store::fs()->chmod( $temp, Store::file_mode() );
		$check = self::status();
		if ( $check['exists'] && ! $check['owned'] ) {
			wp_delete_file( $temp );
			return __( 'Another component created an advanced-cache.php during installation. Nothing was changed.', 'nibwoz-cache' );
		}
		if ( $check['exists'] ) {
			$placed = @rename( $temp, $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions.rename_rename -- substituição atômica; WP_Filesystem::move() apaga o destino antes de mover.
		} else {
			$placed = @link( $temp, $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- falha se outro componente criar o arquivo neste instante.
			if ( ! $placed && ! file_exists( $path ) ) {
				$placed = @rename( $temp, $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions.rename_rename -- substituição atômica; WP_Filesystem::move() apaga o destino antes de mover.
			}
			wp_delete_file( $temp );
		}
		if ( ! $placed ) {
			wp_delete_file( $temp );
			return __( 'wp-content/advanced-cache.php could not be created (or another component created it at this moment).', 'nibwoz-cache' );
		}
		if ( function_exists( 'opcache_invalidate' ) ) {
			@opcache_invalidate( $path, true ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}
		return self::status()['current'] ? true : __( 'The file was written, but the verified content does not match the expected one.', 'nibwoz-cache' );
	}

	/**
	 * Remove somente o drop-in com o marcador do plugin.
	 */
	public static function remove(): bool {
		$status = self::status();
		if ( ! $status['exists'] ) {
			return true;
		}
		if ( ! $status['owned'] ) {
			return false;
		}
		wp_delete_file( self::path() );
		$ok = ! file_exists( self::path() );
		if ( $ok && function_exists( 'opcache_invalidate' ) ) {
			@opcache_invalidate( self::path(), true ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}
		return $ok;
	}
}
