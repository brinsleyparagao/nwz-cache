<?php
/**
 * Arquivos derivados de CSS e JavaScript locais.
 *
 * @package NIBWOZ\Cache
 */

namespace NIBWOZ\Cache;

defined( 'ABSPATH' ) || exit;

final class Assets {

	private const MAX_SOURCE_BYTES = 2 * MB_IN_BYTES;

	private static ?array $roots = null;

	/**
	 * Converte URL do próprio site em caminho de arquivo local, ou null.
	 */
	public static function local_file( string $url, string $extension ): ?string {
		$url = html_entity_decode( trim( $url ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		if ( '' === $url ) {
			return null;
		}
		if ( str_starts_with( $url, '//' ) ) {
			$url = 'https:' . $url;
		}
		$parts = wp_parse_url( $url );
		if ( false === $parts || empty( $parts['path'] ) ) {
			return null;
		}
		if ( isset( $parts['host'] ) ) {
			$host  = strtolower( $parts['host'] ) . ( isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '' );
			$hosts = array( Store::site_host(), strtolower( (string) wp_parse_url( site_url(), PHP_URL_HOST ) ) );
			if ( ! in_array( $host, $hosts, true ) && ! in_array( strtolower( $parts['host'] ), $hosts, true ) ) {
				return null;
			}
		} elseif ( '/' !== $parts['path'][0] ) {
			return null;
		}
		$path = rawurldecode( $parts['path'] );
		if ( strtolower( pathinfo( $path, PATHINFO_EXTENSION ) ) !== $extension || str_contains( $path, "\0" ) ) {
			return null;
		}
		foreach ( self::roots() as $prefix => $dir ) {
			if ( str_starts_with( $path, $prefix ) ) {
				$candidate = realpath( $dir . substr( $path, strlen( $prefix ) ) );
				if ( false === $candidate || ! is_file( $candidate ) || filesize( $candidate ) > self::MAX_SOURCE_BYTES ) {
					return null;
				}
				$candidate = wp_normalize_path( $candidate );
				$allowed   = array( wp_normalize_path( (string) realpath( ABSPATH ) ) . '/', wp_normalize_path( (string) realpath( WP_CONTENT_DIR ) ) . '/' );
				$cache     = wp_normalize_path( (string) realpath( Store::root() ) ) . '/';
				if ( str_starts_with( $candidate, $cache ) ) {
					return null;
				}
				foreach ( $allowed as $root ) {
					if ( str_starts_with( $candidate, $root ) ) {
						return $candidate;
					}
				}
				return null;
			}
		}
		return null;
	}

	/**
	 * Prefixos de caminho de URL e diretórios correspondentes, do mais específico ao geral.
	 */
	private static function roots(): array {
		if ( null === self::$roots ) {
			$map = array(
				(string) wp_parse_url( content_url( '/' ), PHP_URL_PATH )  => WP_CONTENT_DIR . '/',
				(string) wp_parse_url( includes_url( '/' ), PHP_URL_PATH ) => ABSPATH . WPINC . '/',
				(string) wp_parse_url( site_url( '/' ), PHP_URL_PATH )     => ABSPATH,
			);
			uksort( $map, static fn( $a, $b ) => strlen( $b ) <=> strlen( $a ) );
			self::$roots = $map;
		}
		return self::$roots;
	}

	/**
	 * URL pública (caminho a partir da raiz) de um arquivo local.
	 */
	public static function public_path( string $file ): string {
		$file = wp_normalize_path( $file );
		foreach ( self::roots() as $prefix => $dir ) {
			$dir = wp_normalize_path( (string) realpath( $dir ) ) . '/';
			if ( str_starts_with( $file, $dir ) ) {
				return $prefix . implode( '/', array_map( 'rawurlencode', explode( '/', substr( $file, strlen( $dir ) ) ) ) );
			}
		}
		return '';
	}

	/**
	 * Gera (ou reaproveita) o derivado e retorna sua URL.
	 *
	 * @param string[] $files Arquivos na ordem original.
	 */
	public static function build( array $files, string $kind, bool $minify ): ?string {
		$signature = array( NWZC_VERSION, $kind, $minify ? 'm' : '-' );
		foreach ( $files as $file ) {
			$signature[] = $file . '|' . filemtime( $file ) . '|' . filesize( $file );
		}
		$hash = sha1( implode( "\n", $signature ) );
		$dir  = Store::assets_dir() . '/' . Store::ASSETS_GENERATION;
		$path = $dir . '/' . $hash . '.' . $kind;
		$url  = Store::assets_url() . '/' . Store::ASSETS_GENERATION . '/' . $hash . '.' . $kind;
		if ( is_file( $path ) ) {
			if ( filemtime( $path ) < time() - DAY_IN_SECONDS ) {
				Store::fs()->touch( $path ); // marca uso recente para a limpeza por idade.
			}
			return $url;
		}
		if ( ! wp_mkdir_p( $dir ) ) {
			return null;
		}
		$lock = $path . '.lock';
		$hold = @fopen( $lock, 'x' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- trava entre processos.
		if ( false === $hold ) {
			if ( is_file( $lock ) && filemtime( $lock ) < time() - 60 ) {
				wp_delete_file( $lock ); // trava abandonada.
			}
			return null;
		}
		fclose( $hold ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- trava entre processos (criação exclusiva com fopen 'x').
		try {
			return self::generate( $files, $kind, $minify, $dir, $path, $url );
		} finally {
			wp_delete_file( $lock );
		}
	}

	/**
	 * Lê, reescreve e minifica as origens e grava o derivado.
	 *
	 * @param string[] $files Arquivos na ordem original.
	 */
	private static function generate( array $files, string $kind, bool $minify, string $dir, string $path, string $url ): ?string {
		$parts = array();
		foreach ( $files as $file ) {
			$source = file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- arquivo local validado.
			if ( false === $source ) {
				return null;
			}
			$source = preg_replace( '/^\xEF\xBB\xBF/', '', $source );
			if ( 'css' === $kind ) {
				$source = self::rebase_css( (string) $source, self::public_path( $file ) );
				if ( count( $files ) > 1 ) {
					$source = (string) preg_replace( '/^\s*@charset\s+[^;]+;/i', '', $source );
				}
				$min = $minify ? Minify::css( $source ) : null;
			} else {
				$min = $minify ? Minify::js( (string) $source ) : null;
			}
			$parts[] = $min ?? $source;
		}
		$content = 'css' === $kind ? implode( "\n", $parts ) : implode( "\n;\n", $parts );
		if ( ! is_file( $dir . '/index.php' ) ) {
			Store::write_file( $dir . '/index.php', "<?php\n// Silence is golden.\n" );
		}
		return Store::write_file( $path, $content ) ? $url : null;
	}

	/**
	 * Reescreve url() e @import relativos como caminhos a partir da raiz do site.
	 */
	public static function rebase_css( string $css, string $public_path ): string {
		$base = substr( $public_path, 0, (int) strrpos( $public_path, '/' ) + 1 );
		$css  = (string) preg_replace_callback(
			'/url\(\s*(?:"([^"]*)"|\'([^\']*)\'|([^)\'"\s]*))\s*\)/i',
			static function ( $m ) use ( $base ) {
				$resolved = self::resolve( (string) ( $m[1] ?? $m[2] ?? $m[3] ?? '' ), $base );
				return null === $resolved ? $m[0] : 'url("' . str_replace( array( '\\', '"' ), array( '\\\\', '\\"' ), $resolved ) . '")';
			},
			$css,
			-1,
			$count,
			PREG_UNMATCHED_AS_NULL
		);
		return (string) preg_replace_callback(
			'/@import\s+(["\'])([^"\']+)\1/i',
			static function ( $m ) use ( $base ) {
				$resolved = self::resolve( $m[2], $base );
				return null === $resolved ? $m[0] : '@import "' . $resolved . '"';
			},
			$css
		);
	}

	/**
	 * Resolve uma referência relativa contra o diretório base. Null = manter.
	 */
	public static function resolve( string $reference, string $base ): ?string {
		$reference = trim( $reference );
		if ( '' === $reference || 1 === preg_match( '#^(?:[a-z][a-z0-9+.-]*:|/|\#)#i', $reference ) ) {
			return null;
		}
		$suffix = '';
		$cut    = strcspn( $reference, '?#' );
		if ( $cut < strlen( $reference ) ) {
			$suffix    = substr( $reference, $cut );
			$reference = substr( $reference, 0, $cut );
		}
		$segments = explode( '/', trim( $base, '/' ) );
		if ( array( '' ) === $segments ) {
			$segments = array();
		}
		foreach ( explode( '/', $reference ) as $part ) {
			if ( '..' === $part ) {
				array_pop( $segments );
			} elseif ( '.' !== $part && '' !== $part ) {
				$segments[] = $part;
			}
		}
		$trailing = str_ends_with( $reference, '/' ) ? '/' : '';
		return '/' . implode( '/', $segments ) . $trailing . $suffix;
	}

	/**
	 * Indica se o CSS tem @import fora de comentários e strings (impede concatenação).
	 */
	public static function has_import( string $file ): bool {
		$css = (string) file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$css = (string) preg_replace( '#/\*.*?\*/#s', '', $css );
		return 1 === preg_match( '/@import\b/i', $css );
	}
}
