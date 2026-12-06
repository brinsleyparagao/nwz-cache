<?php
/**
 * Configurações: padrões, validação e leitura.
 *
 * @package NIBWOZ\Cache
 */

namespace NIBWOZ\Cache;

defined( 'ABSPATH' ) || exit;

final class Settings {

	public const OPTION = 'nwzc_settings';

	private static ?array $cache = null;

	/**
	 * Esquema único: tipo, padrão e seção de cada opção.
	 */
	public static function schema(): array {
		return array(
			'cache_enabled'        => array( 'bool', true, 'cache' ),
			'ttl_hours'            => array( 'int', 24, 'cache', 1, 168 ),
			'max_storage_mb'       => array( 'int', 1024, 'cache', 10, 20000 ),
			'max_page_kb'          => array( 'int', 4096, 'cache', 64, 20480 ),
			'exclude_paths'        => array( 'paths', array(), 'cache' ),
			'exclude_cookies'      => array( 'tokens', array(), 'cache' ),
			'html_minify'          => array( 'bool', false, 'optimization' ),
			'html_comments'        => array( 'bool', false, 'optimization' ),
			'css_minify'           => array( 'bool', false, 'optimization' ),
			'css_concat'           => array( 'bool', false, 'optimization' ),
			'css_exclude'          => array( 'tokens', array(), 'optimization' ),
			'js_minify'            => array( 'bool', false, 'optimization' ),
			'js_concat'            => array( 'bool', false, 'optimization' ),
			'js_exclude'           => array( 'tokens', array(), 'optimization' ),
			'js_defer'             => array( 'handles', array(), 'optimization' ),
			'js_delay'             => array( 'handles', array(), 'optimization' ),
			'js_delay_timeout'     => array( 'int', 8, 'optimization', 1, 30 ),
			'preload_fonts'        => array( 'urls', array(), 'optimization', 'font' ),
			'preload_images'       => array( 'urls', array(), 'optimization', 'image' ),
			'lazy_threshold'       => array( 'int', 0, 'optimization', 0, 10 ),
			'lazy_html'            => array( 'bool', false, 'optimization' ),
			'critical_enabled'     => array( 'bool', false, 'optimization' ),
			'critical_max_kb'      => array( 'int', 100, 'optimization', 10, 300 ),
			'preload_enabled'      => array( 'bool', false, 'preload' ),
			'preload_sources'      => array( 'urls', array(), 'preload', 'sitemap' ),
			'preload_selected'     => array( 'urls', array(), 'preload', 'sitemap' ),
			'preload_max_urls'     => array( 'int', 2000, 'preload', 10, 20000 ),
			'preload_delay_ms'     => array( 'int', 500, 'preload', 0, 10000 ),
			'preload_concurrency'  => array( 'int', 1, 'preload', 1, 4 ),
			'preload_schedule'     => array( 'enum', 'off', 'preload', array( 'off', '6h', '12h', 'daily', 'weekly' ) ),
			'metrics_enabled'      => array( 'bool', true, 'diagnostics' ),
			'delete_on_uninstall'  => array( 'bool', false, 'uninstall' ),
		);
	}

	public static function defaults(): array {
		$out = array();
		foreach ( self::schema() as $key => $def ) {
			$out[ $key ] = $def[1];
		}
		return $out;
	}

	public static function all(): array {
		if ( null === self::$cache ) {
			$stored = get_option( self::OPTION, array() );
			$stored = is_array( $stored ) ? $stored : array();
			if ( ! empty( $stored ) && ! array_key_exists( 'preload_enabled', $stored ) ) {
				// Instalações anteriores à 1.2.0: a repetição diária ligada era a única forma automática de pré-carregar.
				$stored['preload_enabled'] = 'off' !== ( $stored['preload_schedule'] ?? 'off' );
			}
			self::$cache = array_merge( self::defaults(), array_intersect_key( $stored, self::schema() ) );
		}
		return self::$cache;
	}

	public static function get( string $key ) {
		return self::all()[ $key ] ?? null;
	}

	public static function flush(): void {
		self::$cache = null;
	}

	public static function save( array $values ): bool {
		$merged = array_merge( self::all(), array_intersect_key( $values, self::schema() ) );
		self::$cache = null;
		update_option( self::OPTION, $merged, true );
		self::$cache = null;
		return true;
	}

	public static function reset(): void {
		update_option( self::OPTION, self::defaults(), true );
		self::$cache = null;
	}

	/**
	 * Valida os campos enviados de uma seção. Campos booleanos ausentes valem false.
	 *
	 * @param array $input Valores brutos (já sem barras).
	 * @return array{values:array,errors:string[]}
	 */
	public static function sanitize_section( string $section, array $input ): array {
		$values = array();
		$errors = array();
		foreach ( self::schema() as $key => $def ) {
			if ( $def[2] !== $section ) {
				continue;
			}
			$raw = $input[ $key ] ?? null;
			switch ( $def[0] ) {
				case 'bool':
					$values[ $key ] = ! empty( $raw ) && '0' !== $raw;
					break;
				case 'int':
					$number = is_scalar( $raw ) ? filter_var( $raw, FILTER_VALIDATE_INT ) : false;
					if ( false === $number ) {
						$values[ $key ] = $def[1];
						break;
					}
					$values[ $key ] = max( $def[3], min( $def[4], $number ) );
					break;
				case 'enum':
					$values[ $key ] = in_array( $raw, $def[3], true ) ? $raw : $def[1];
					break;
				case 'paths':
					$values[ $key ] = self::lines( $raw, static fn( $line ) => self::valid_path_pattern( $line ), 100, $errors, /* translators: %s: value entered. */ __( 'Exclusion ignored (must start with /): %s', 'nibwoz-cache' ) );
					break;
				case 'tokens':
					$values[ $key ] = self::lines( $raw, static fn( $line ) => 1 === preg_match( '/^[A-Za-z0-9_.\/:-]{2,200}$/', $line ), 100, $errors, /* translators: %s: value entered. */ __( 'Value ignored (invalid characters): %s', 'nibwoz-cache' ) );
					break;
				case 'handles':
					$values[ $key ] = self::lines( $raw, static fn( $line ) => 1 === preg_match( '/^[A-Za-z0-9_.-]{1,100}$/', $line ), 100, $errors, /* translators: %s: value entered. */ __( 'Invalid handle ignored: %s', 'nibwoz-cache' ) );
					break;
				case 'urls':
					$raw            = is_array( $raw ) ? implode( "\n", array_filter( $raw, 'is_string' ) ) : $raw;
					$limit          = 'sitemap' === $def[3] ? 20 : 5;
					$values[ $key ] = self::lines( $raw, static fn( $line ) => null !== self::valid_url( $line, $def[3] ), $limit, $errors, /* translators: %s: value entered. */ __( 'Address refused: %s', 'nibwoz-cache' ) );
					break;
			}
		}
		return array(
			'values' => $values,
			'errors' => $errors,
		);
	}

	private static function lines( $raw, callable $valid, int $limit, array &$errors, string $message ): array {
		if ( ! is_string( $raw ) ) {
			return array();
		}
		$out = array();
		foreach ( preg_split( '/\R/', $raw ) as $line ) {
			$line = trim( $line );
			if ( '' === $line || in_array( $line, $out, true ) ) {
				continue;
			}
			if ( ! $valid( $line ) ) {
				$errors[] = sprintf( $message, $line );
				continue;
			}
			if ( count( $out ) >= $limit ) {
				/* translators: %d: item limit. */
				$errors[] = sprintf( __( 'Limit of %d items reached; the extra ones were ignored.', 'nibwoz-cache' ), $limit );
				break;
			}
			$out[] = $line;
		}
		return $out;
	}

	public static function valid_path_pattern( string $line ): bool {
		return 1 === preg_match( '#^/[A-Za-z0-9_.~%/*@!$&\'()+,;=:-]{0,300}$#', $line );
	}

	/**
	 * Valida URL de preload ou sitemap. Retorna a URL normalizada ou null.
	 */
	public static function valid_url( string $url, string $kind ): ?string {
		$url = esc_url_raw( $url, array( 'http', 'https' ) );
		if ( '' === $url ) {
			return null;
		}
		$parts = wp_parse_url( $url );
		if ( empty( $parts['host'] ) || empty( $parts['path'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return null;
		}
		$extension = strtolower( pathinfo( $parts['path'], PATHINFO_EXTENSION ) );
		$site_host = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		switch ( $kind ) {
			case 'font':
				return in_array( $extension, array( 'woff2', 'woff', 'ttf', 'otf' ), true ) ? $url : null;
			case 'image':
				return in_array( $extension, array( 'jpg', 'jpeg', 'png', 'webp', 'avif', 'gif', 'svg' ), true ) ? $url : null;
			case 'sitemap':
				return strtolower( $parts['host'] ) === $site_host && 'xml' === $extension ? $url : null;
		}
		return null;
	}
}
