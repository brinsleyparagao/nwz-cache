<?php
/**
 * Otimizações de HTML, CSS, JavaScript, preload e lazy loading.
 *
 * Prioridade em configurações conflitantes: exclusão > delay > defer >
 * concatenação > minificação.
 *
 * @package NIBWOZ\Cache
 */

namespace NIBWOZ\Cache;

defined( 'ABSPATH' ) || exit;

final class Optimizer {

	private const CLASSIC_TYPES = array( '', 'text/javascript', 'application/javascript', 'application/ecmascript', 'text/ecmascript' );

	public static function register(): void {
		add_filter( 'wp_preload_resources', array( self::class, 'preload_resources' ) );
		add_filter( 'wp_omit_loading_attr_threshold', array( self::class, 'lazy_threshold' ) );
		add_action( 'wp_enqueue_scripts', array( self::class, 'scripts_strategy' ), PHP_INT_MAX );
		add_filter( 'wp_script_attributes', array( self::class, 'loader_attributes' ) );
	}

	public static function enabled(): bool {
		$s = Settings::all();
		return $s['html_minify'] || $s['html_comments'] || $s['css_minify'] || $s['css_concat'] || $s['js_minify'] || $s['js_concat'] || ! empty( $s['js_delay'] ) || $s['lazy_html'] || $s['critical_enabled'];
	}

	/**
	 * Aplica as transformações ao documento. Visitantes desconectados apenas.
	 *
	 * @return array{html:string,changed:bool}
	 */
	public static function process( string $html ): array {
		if ( ! self::enabled() || is_user_logged_in() || Critical::is_generation_request() || false === stripos( $html, '<html' ) || ! self::fits_in_memory( $html ) ) {
			return array(
				'html'    => $html,
				'changed' => false,
			);
		}
		$s       = Settings::all();
		$tokens  = Html::tokenize( $html );
		$delayed = self::delayed_handles();
		if ( $s['critical_enabled'] && is_front_page() ) {
			$tokens = Critical::apply( $tokens );
		}
		if ( $s['css_minify'] || $s['css_concat'] ) {
			$tokens = self::styles( $tokens, (bool) $s['css_minify'], (bool) $s['css_concat'] );
		}
		if ( $s['js_minify'] || $s['js_concat'] ) {
			$tokens = self::scripts( $tokens, (bool) $s['js_minify'], (bool) $s['js_concat'], self::handle_ids( $delayed ) );
		}
		if ( ! empty( $delayed ) ) {
			$tokens = self::delay( $tokens, self::handle_ids( $delayed ) );
		}
		if ( $s['lazy_html'] ) {
			$tokens = self::lazy( $tokens, (int) $s['lazy_threshold'] > 0 ? (int) $s['lazy_threshold'] : 3 );
		}
		if ( $s['html_minify'] || $s['html_comments'] ) {
			$tokens = $s['html_minify'] ? Minify::html( $tokens, (bool) $s['html_comments'] ) : self::strip_comments( $tokens );
		}
		$out = Html::serialize( $tokens );
		return array(
			'html'    => $out,
			'changed' => $out !== $html,
		);
	}

	/**
	 * A lista de tokens ocupa cerca de 70 vezes o tamanho do HTML. Páginas
	 * acima de 1 MB ou sem folga de memória são entregues sem otimização.
	 */
	public static function fits_in_memory( string $html ): bool {
		$size = strlen( $html );
		if ( $size > MB_IN_BYTES ) {
			return false;
		}
		$limit = wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) );
		return $limit <= 0 || memory_get_usage() + $size * 90 < $limit * 0.85;
	}

	private static function strip_comments( array $tokens ): array {
		$preserve = 0;
		foreach ( $tokens as $i => $token ) {
			if ( 'tag' === $token['t'] && in_array( $token['name'], array( 'pre', 'textarea', 'template' ), true ) ) {
				$preserve += $token['close'] ? -1 : 1;
			} elseif ( 'comment' === $token['t'] && $preserve <= 0 && Minify::removable_comment( $token['v'] ) ) {
				$tokens[ $i ]['v'] = '';
			}
		}
		return $tokens;
	}

	/**
	 * Indica se o token está dentro de <noscript> (contagem incremental).
	 */
	private static function track_noscript( array $token, int &$depth ): void {
		if ( 'tag' === $token['t'] && 'noscript' === $token['name'] ) {
			$depth = max( 0, $depth + ( $token['close'] ? -1 : 1 ) );
		}
	}

	private static function excluded( string $url, ?string $id, array $tokens, string $suffix ): bool {
		foreach ( $tokens as $token ) {
			if ( str_contains( $url, $token ) || ( null !== $id && $id === $token . $suffix ) ) {
				return true;
			}
		}
		return false;
	}

	private static function only_whitespace_between( array $tokens, int $from, int $to ): bool {
		for ( $i = $from + 1; $i < $to; $i++ ) {
			if ( 'text' !== $tokens[ $i ]['t'] || '' !== trim( $tokens[ $i ]['v'] ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Minificação e concatenação de folhas locais.
	 */
	public static function styles( array $tokens, bool $minify, bool $concat ): array {
		$exclude  = (array) Settings::get( 'css_exclude' );
		$entries  = array();
		$noscript = 0;
		foreach ( $tokens as $i => $token ) {
			self::track_noscript( $token, $noscript );
			if ( $noscript > 0 || 'tag' !== $token['t'] || 'link' !== $token['name'] || $token['close'] ) {
				continue;
			}
			$attrs = Html::attributes( $token['v'] );
			$rel   = preg_split( '/\s+/', strtolower( (string) ( $attrs['rel'] ?? '' ) ) );
			if ( ! in_array( 'stylesheet', $rel, true ) || in_array( 'alternate', $rel, true ) || empty( $attrs['href'] ) || isset( $attrs['integrity'] ) || array_key_exists( 'disabled', $attrs ) ) {
				continue;
			}
			if ( self::excluded( (string) $attrs['href'], $attrs['id'] ?? null, $exclude, '-css' ) ) {
				continue;
			}
			$file = Assets::local_file( (string) $attrs['href'], 'css' );
			if ( null === $file ) {
				continue;
			}
			$entries[] = array(
				'i'      => $i,
				'attrs'  => $attrs,
				'file'   => $file,
				'media'  => strtolower( trim( (string) ( $attrs['media'] ?? 'all' ) ) ),
				'group'  => $concat && ! isset( $attrs['title'] ) && ! isset( $attrs['data-nwzc-media'] ) && ! Assets::has_import( $file ),
			);
		}
		$groups = array();
		foreach ( $entries as $entry ) {
			$last = empty( $groups ) ? null : $groups[ count( $groups ) - 1 ];
			$prev = null === $last ? null : $last[ count( $last ) - 1 ];
			if ( null !== $prev && $prev['group'] && $entry['group'] && $prev['media'] === $entry['media'] && self::only_whitespace_between( $tokens, $prev['i'], $entry['i'] ) ) {
				$groups[ count( $groups ) - 1 ][] = $entry;
			} else {
				$groups[] = array( $entry );
			}
		}
		foreach ( $groups as $group ) {
			if ( count( $group ) > 1 ) {
				$url = Assets::build( array_column( $group, 'file' ), 'css', $minify );
				if ( null === $url ) {
					continue;
				}
				$first                       = $group[0];
				$tokens[ $first['i'] ]['v']  = Html::build_tag(
					'link',
					array(
						'rel'   => 'stylesheet',
						'id'    => 'nwzc-css-' . substr( md5( $url ), 0, 8 ),
						'href'  => $url,
						'media' => $first['attrs']['media'] ?? 'all',
					)
				);
				$last_i = $first['i'];
				foreach ( array_slice( $group, 1 ) as $member ) {
					for ( $k = $last_i + 1; $k <= $member['i']; $k++ ) {
						$tokens[ $k ]['v'] = '';
					}
					$last_i = $member['i'];
				}
			} elseif ( $minify ) {
				$entry = $group[0];
				$url   = Assets::build( array( $entry['file'] ), 'css', true );
				if ( null !== $url ) {
					$attrs                       = $entry['attrs'];
					$attrs['href']               = $url;
					$tokens[ $entry['i'] ]['v']  = Html::build_tag( 'link', $attrs );
				}
			}
		}
		return $tokens;
	}

	/**
	 * Minificação e concatenação de scripts clássicos locais.
	 *
	 * @param array<string,string> $delayed_ids Ids de scripts adiados (não transformados aqui).
	 */
	public static function scripts( array $tokens, bool $minify, bool $concat, array $delayed_ids ): array {
		$exclude  = (array) Settings::get( 'js_exclude' );
		$entries  = array();
		$noscript = 0;
		$count    = count( $tokens );
		for ( $i = 0; $i < $count; $i++ ) {
			$token = $tokens[ $i ];
			self::track_noscript( $token, $noscript );
			if ( $noscript > 0 || 'tag' !== $token['t'] || 'script' !== $token['name'] || $token['close'] ) {
				continue;
			}
			$raw   = Html::raw_after( $tokens, $i );
			$close = null === $raw ? null : $raw + 1;
			if ( null === $close || ! isset( $tokens[ $close ] ) || 'tag' !== $tokens[ $close ]['t'] || 'script' !== $tokens[ $close ]['name'] ) {
				continue;
			}
			$attrs = Html::attributes( $token['v'] );
			$type  = strtolower( trim( (string) ( $attrs['type'] ?? '' ) ) );
			if ( empty( $attrs['src'] ) || ! in_array( $type, self::CLASSIC_TYPES, true ) || isset( $attrs['integrity'] ) || array_key_exists( 'nomodule', $attrs ) || '' !== trim( $tokens[ $raw ]['v'] ) ) {
				continue;
			}
			$id = $attrs['id'] ?? null;
			if ( ( null !== $id && isset( $delayed_ids[ $id ] ) ) || 'nwzc-delay-js' === $id || self::excluded( (string) $attrs['src'], $id, $exclude, '-js' ) ) {
				continue;
			}
			$file = Assets::local_file( (string) $attrs['src'], 'js' );
			if ( null === $file ) {
				continue;
			}
			$entries[] = array(
				'i'     => $i,
				'close' => $close,
				'attrs' => $attrs,
				'file'  => $file,
				'group' => $concat && ! array_key_exists( 'async', $attrs ) && ! array_key_exists( 'defer', $attrs ),
			);
		}
		$groups = array();
		foreach ( $entries as $entry ) {
			$last = empty( $groups ) ? null : $groups[ count( $groups ) - 1 ];
			$prev = null === $last ? null : $last[ count( $last ) - 1 ];
			if ( null !== $prev && $prev['group'] && $entry['group'] && self::only_whitespace_between( $tokens, $prev['close'], $entry['i'] ) ) {
				$groups[ count( $groups ) - 1 ][] = $entry;
			} else {
				$groups[] = array( $entry );
			}
		}
		foreach ( $groups as $group ) {
			if ( count( $group ) > 1 ) {
				$url = Assets::build( array_column( $group, 'file' ), 'js', $minify );
				if ( null === $url ) {
					continue;
				}
				$first                      = $group[0];
				$tokens[ $first['i'] ]['v'] = Html::build_tag(
					'script',
					array(
						'src' => $url,
						'id'  => 'nwzc-js-' . substr( md5( $url ), 0, 8 ),
					)
				);
				$last_close = $first['close'];
				foreach ( array_slice( $group, 1 ) as $member ) {
					for ( $k = $last_close + 1; $k <= $member['close']; $k++ ) {
						$tokens[ $k ]['v'] = '';
					}
					$last_close = $member['close'];
				}
			} elseif ( $minify ) {
				$entry = $group[0];
				$url   = Assets::build( array( $entry['file'] ), 'js', true );
				if ( null !== $url ) {
					$attrs                      = $entry['attrs'];
					$attrs['src']               = $url;
					$tokens[ $entry['i'] ]['v'] = Html::build_tag( 'script', $attrs );
				}
			}
		}
		return $tokens;
	}

	/**
	 * Handles a adiar: seleção explícita mais todos os dependentes registrados.
	 *
	 * @return string[]
	 */
	public static function delayed_handles(): array {
		$selected = (array) Settings::get( 'js_delay' );
		if ( empty( $selected ) || ! function_exists( 'wp_scripts' ) ) {
			return array();
		}
		$registered = wp_scripts()->registered;
		$set        = array_fill_keys( array_intersect( $selected, array_keys( $registered ) ), true );
		unset( $set['nwzc-delay'] );
		do {
			$added = false;
			foreach ( $registered as $handle => $script ) {
				if ( isset( $set[ $handle ] ) || 'nwzc-delay' === $handle ) {
					continue;
				}
				foreach ( (array) $script->deps as $dep ) {
					if ( isset( $set[ $dep ] ) ) {
						$set[ $handle ] = true;
						$added          = true;
						break;
					}
				}
			}
		} while ( $added );
		return array_keys( $set );
	}

	/**
	 * Ids que o WordPress gera para um handle e seus scripts inline associados.
	 *
	 * @return array<string,string> id => handle
	 */
	public static function handle_ids( array $handles ): array {
		$ids = array();
		foreach ( $handles as $handle ) {
			foreach ( array( '-js', '-js-extra', '-js-before', '-js-after', '-js-translations' ) as $suffix ) {
				$ids[ $handle . $suffix ] = $handle;
			}
		}
		return $ids;
	}

	/**
	 * Troca o tipo dos scripts adiados; o carregador os executa em ordem depois.
	 */
	public static function delay( array $tokens, array $ids ): array {
		foreach ( $tokens as $i => $token ) {
			if ( 'tag' !== $token['t'] || 'script' !== $token['name'] || $token['close'] ) {
				continue;
			}
			$attrs = Html::attributes( $token['v'] );
			$id    = $attrs['id'] ?? '';
			$type  = strtolower( trim( (string) ( $attrs['type'] ?? '' ) ) );
			if ( ! isset( $ids[ $id ] ) || ! in_array( $type, self::CLASSIC_TYPES, true ) ) {
				continue;
			}
			if ( '' !== $type ) {
				$attrs['data-nwzc-type'] = $type;
			}
			$attrs['type'] = 'text/nwzc-delay';
			if ( isset( $attrs['src'] ) ) {
				$attrs['data-nwzc-src'] = $attrs['src'];
				unset( $attrs['src'] );
			}
			$tokens[ $i ]['v'] = Html::build_tag( 'script', $attrs );
		}
		return $tokens;
	}

	/**
	 * Adiciona loading="lazy" a imagens e iframes sem o atributo, preservando os primeiros.
	 */
	public static function lazy( array $tokens, int $skip ): array {
		$seen     = 0;
		$noscript = 0;
		foreach ( $tokens as $i => $token ) {
			self::track_noscript( $token, $noscript );
			if ( $noscript > 0 || 'tag' !== $token['t'] || $token['close'] || ! in_array( $token['name'], array( 'img', 'iframe' ), true ) ) {
				continue;
			}
			++$seen;
			$attrs = Html::attributes( $token['v'] );
			if ( $seen <= $skip || isset( $attrs['loading'] ) || 'high' === strtolower( (string) ( $attrs['fetchpriority'] ?? '' ) ) ) {
				continue;
			}
			$attrs['loading'] = 'lazy';
			if ( 'img' === $token['name'] && ! isset( $attrs['decoding'] ) ) {
				$attrs['decoding'] = 'async';
			}
			$tokens[ $i ]['v'] = Html::build_tag( $token['name'], $attrs ) ;
			if ( str_ends_with( $token['v'], '/>' ) ) {
				$tokens[ $i ]['v'] = substr( $tokens[ $i ]['v'], 0, -1 ) . ' />';
			}
		}
		return $tokens;
	}

	/**
	 * Preload de fontes e imagens prioritárias pela API nativa.
	 */
	public static function preload_resources( $resources ): array {
		$resources = is_array( $resources ) ? $resources : array();
		if ( is_admin() ) {
			return $resources;
		}
		$known = array_column( $resources, 'href' );
		$types = array(
			'woff2' => 'font/woff2',
			'woff'  => 'font/woff',
			'ttf'   => 'font/ttf',
			'otf'   => 'font/otf',
		);
		foreach ( (array) Settings::get( 'preload_fonts' ) as $url ) {
			if ( in_array( $url, $known, true ) ) {
				continue;
			}
			$ext         = strtolower( pathinfo( (string) wp_parse_url( $url, PHP_URL_PATH ), PATHINFO_EXTENSION ) );
			$resources[] = array(
				'href'        => $url,
				'as'          => 'font',
				'type'        => $types[ $ext ] ?? 'font/woff2',
				'crossorigin' => 'anonymous',
			);
			$known[]     = $url;
		}
		foreach ( (array) Settings::get( 'preload_images' ) as $url ) {
			if ( in_array( $url, $known, true ) ) {
				continue;
			}
			$resources[] = array(
				'href'          => $url,
				'as'            => 'image',
				'fetchpriority' => 'high',
			);
			$known[]     = $url;
		}
		return $resources;
	}

	public static function lazy_threshold( $threshold ): int {
		$custom = (int) Settings::get( 'lazy_threshold' );
		return $custom > 0 ? $custom : (int) $threshold;
	}

	/**
	 * Defer pela API nativa e carregador do delay.
	 */
	public static function scripts_strategy(): void {
		if ( is_user_logged_in() ) {
			return;
		}
		$delayed = self::delayed_handles();
		$scripts = wp_scripts();
		foreach ( (array) Settings::get( 'js_defer' ) as $handle ) {
			if ( 'jquery-core' === $handle && isset( $scripts->registered['jquery-migrate'] ) && ! in_array( 'jquery-core', (array) $scripts->registered['jquery-migrate']->deps, true ) ) {
				continue;
			}
			if ( isset( $scripts->registered[ $handle ] ) && ! in_array( $handle, $delayed, true ) && ! $scripts->get_data( $handle, 'strategy' ) ) {
				wp_script_add_data( $handle, 'strategy', 'defer' );
			}
		}
		if ( ! empty( $delayed ) ) {
			wp_enqueue_script( 'nwzc-delay', NWZC_URL . 'assets/delay.js', array(), NWZC_VERSION, array( 'in_footer' => true ) );
		}
	}

	public static function loader_attributes( $attributes ): array {
		$attributes = is_array( $attributes ) ? $attributes : array();
		if ( isset( $attributes['id'] ) && 'nwzc-delay-js' === $attributes['id'] ) {
			$attributes['data-timeout'] = (string) ( (int) Settings::get( 'js_delay_timeout' ) * 1000 );
		}
		return $attributes;
	}
}
