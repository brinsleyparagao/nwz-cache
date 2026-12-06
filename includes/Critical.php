<?php
/**
 * CSS crítico da página inicial: geração por análise de seletores usados e aplicação.
 *
 * @package NIBWOZ\Cache
 */

namespace NIBWOZ\Cache;

defined( 'ABSPATH' ) || exit;

final class Critical {

	public const STATE_OPTION = 'nwzc_critical';
	private const TOKEN       = 'nwzc_critical_token';

	private static ?array $data = null;
	private static array $elements = array();
	private static array $index    = array();

	public static function file(): string {
		return Store::root() . '/critical/home.json';
	}

	public static function state(): array {
		$state = get_option( self::STATE_OPTION, array() );
		return is_array( $state ) ? $state + array( 'status' => 'none' ) : array( 'status' => 'none' );
	}

	private static function save_state( array $state ): void {
		update_option( self::STATE_OPTION, $state, false );
	}

	public static function is_generation_request(): bool {
		if ( ! isset( $_GET['nwzc_critical'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- token próprio de uso único.
			return false;
		}
		$token = get_transient( self::TOKEN );
		return is_string( $token ) && hash_equals( $token, sanitize_text_field( wp_unslash( $_GET['nwzc_critical'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	}

	/**
	 * Gera o CSS crítico. Executado por ação explícita do administrador.
	 *
	 * @return array{ok:bool,message:string}
	 */
	public static function generate(): array {
		$started = microtime( true );
		$token   = wp_generate_password( 24, false );
		set_transient( self::TOKEN, $token, 120 );
		$response = wp_remote_get(
			add_query_arg( 'nwzc_critical', $token, home_url( '/' ) ),
			array(
				'timeout'     => 20,
				'redirection' => 0,
				// O corpo vira CSS publicado na página inicial: o certificado é sempre conferido (F1, CWE-295).
				'sslverify'   => (bool) apply_filters( 'nwzc_critical_sslverify', true ),
				'headers'     => array( 'Accept' => 'text/html' ),
				'cookies'     => array(),
			)
		);
		delete_transient( self::TOKEN );
		if ( is_wp_error( $response ) ) {
			$error = $response->get_error_message();
			if ( false !== stripos( $error, 'ssl' ) || false !== stripos( $error, 'certificate' ) ) {
				/* translators: %s: error message. */
				return self::fail( sprintf( __( 'The home page HTTPS certificate could not be validated, so nothing was generated: %s', 'nibwoz-cache' ), $error ) );
			}
			return self::fail( sprintf( /* translators: %s: error message. */ __( 'The home page did not respond: %s', 'nibwoz-cache' ), $error ) );
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$html = (string) wp_remote_retrieve_body( $response );
		if ( 200 !== $code || false === stripos( $html, '<html' ) ) {
			/* translators: %d: HTTP status code. */
			return self::fail( sprintf( __( 'The home page answered HTTP %d without usable HTML.', 'nibwoz-cache' ), $code ) );
		}
		$links = self::stylesheet_links( Html::tokenize( $html ) );
		if ( empty( $links['local'] ) ) {
			return self::fail( __( 'No local stylesheet was found on the home page.', 'nibwoz-cache' ) );
		}
		self::index_dom( $html );
		$css       = '';
		$source    = 0;
		$signature = array();
		$analyzed  = array();
		foreach ( $links['local'] as $link ) {
			if ( microtime( true ) - $started > 25 ) {
				return self::fail( __( 'Time limit reached during the analysis.', 'nibwoz-cache' ) );
			}
			$raw = (string) file_get_contents( $link['file'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- arquivo local validado.
			$source += strlen( $raw );
			if ( Assets::has_import( $link['file'] ) ) {
				$links['skipped'][] = $link['href'];
				continue;
			}
			$sheet = self::filter_css( Assets::rebase_css( $raw, Assets::public_path( $link['file'] ) ) );
			if ( null === $sheet ) {
				$links['skipped'][] = $link['href'];
				continue;
			}
			$media = self::safe_media( $link['media'] );
			if ( null === $media ) {
				$links['skipped'][] = $link['href'];
				continue;
			}
			if ( '' !== trim( $sheet ) ) {
				$css .= 'all' === $media ? $sheet : '@media ' . $media . '{' . $sheet . '}';
			}
			$analyzed[]  = $link['href'];
			$signature[] = array( $link['file'], filemtime( $link['file'] ), filesize( $link['file'] ) );
		}
		$css = Minify::css( $css ) ?? $css;
		$max = (int) Settings::get( 'critical_max_kb' ) * KB_IN_BYTES;
		if ( strlen( $css ) > $max ) {
			/* translators: 1: generated size, 2: limit. */
			return self::fail( sprintf( __( 'The result (%1$s) exceeded the configured limit (%2$s). Nothing was applied.', 'nibwoz-cache' ), size_format( strlen( $css ), 1 ), size_format( $max ) ) );
		}
		if ( empty( $analyzed ) ) {
			return self::fail( __( 'No stylesheet could be handled safely.', 'nibwoz-cache' ) );
		}
		$data = array(
			'css'       => $css,
			'analyzed'  => $analyzed,
			'links'     => self::link_set( array_column( $links['local'], 'href' ) ),
			'signature' => $signature,
		);
		Store::prepare();
		if ( ! Store::write_file( self::file(), (string) wp_json_encode( $data ) ) ) {
			return self::fail( __( 'The result could not be written to the cache folder.', 'nibwoz-cache' ) );
		}
		self::$data = null;
		self::save_state(
			array(
				'status'    => 'ok',
				'message'   => '',
				'time'      => time(),
				'bytes'     => strlen( $css ),
				'source'    => $source,
				'analyzed'  => count( $analyzed ),
				'external'  => $links['external'],
				'skipped'   => $links['skipped'],
				'duration'  => round( microtime( true ) - $started, 2 ),
			)
		);
		Store::purge_url( home_url( '/' ) );
		/* translators: 1: size, 2: number of stylesheets. */
		return array( 'ok' => true, 'message' => sprintf( __( 'Critical CSS generated: %1$s from %2$d stylesheet(s).', 'nibwoz-cache' ), size_format( strlen( $css ), 1 ), count( $analyzed ) ) );
	}

	private static function fail( string $message ): array {
		$state            = self::state();
		$state['status']  = file_exists( self::file() ) ? ( $state['status'] ?? 'none' ) : 'error';
		$state['message'] = $message;
		$state['failed']  = time();
		self::save_state( $state );
		return array(
			'ok'      => false,
			'message' => $message,
		);
	}

	public static function remove(): void {
		if ( file_exists( self::file() ) ) {
			wp_delete_file( self::file() );
		}
		self::$data = null;
		delete_option( self::STATE_OPTION );
		Store::purge_url( home_url( '/' ) );
	}

	/**
	 * Folhas da página: locais (analisáveis) e externas (nunca adiadas).
	 */
	public static function stylesheet_links( array $tokens ): array {
		$out      = array(
			'local'    => array(),
			'external' => array(),
			'skipped'  => array(),
		);
		$noscript = 0;
		foreach ( $tokens as $token ) {
			if ( 'tag' === $token['t'] && 'noscript' === $token['name'] ) {
				$noscript += $token['close'] ? -1 : 1;
				continue;
			}
			if ( $noscript > 0 || 'tag' !== $token['t'] || 'link' !== $token['name'] || $token['close'] ) {
				continue;
			}
			$attrs = Html::attributes( $token['v'] );
			$rel   = preg_split( '/\s+/', strtolower( (string) ( $attrs['rel'] ?? '' ) ) );
			if ( ! in_array( 'stylesheet', $rel, true ) || empty( $attrs['href'] ) ) {
				continue;
			}
			$file = Assets::local_file( (string) $attrs['href'], 'css' );
			if ( null === $file || in_array( 'alternate', $rel, true ) || isset( $attrs['integrity'] ) ) {
				$out['external'][] = (string) $attrs['href'];
				continue;
			}
			$out['local'][] = array(
				'href'  => (string) $attrs['href'],
				'file'  => $file,
				'media' => (string) ( $attrs['media'] ?? 'all' ),
			);
		}
		return $out;
	}

	/**
	 * Normaliza o atributo media para uso dentro de @media. Recusa qualquer sintaxe CSS além de uma consulta de mídia.
	 *
	 * @return string|null 'all', a consulta normalizada ou null quando inválida.
	 */
	public static function safe_media( string $media ): ?string {
		$media = strtolower( trim( preg_replace( '/\s+/', ' ', $media ) ?? '' ) );
		if ( '' === $media || 'all' === $media ) {
			return 'all';
		}
		if ( strlen( $media ) > 200 || ! preg_match( '/^[a-z0-9 (),:.\-\/]+$/', $media ) ) {
			return null;
		}
		$depth = 0;
		foreach ( str_split( $media ) as $char ) {
			$depth += '(' === $char ? 1 : ( ')' === $char ? -1 : 0 );
			if ( $depth < 0 ) {
				return null;
			}
		}
		return 0 === $depth ? $media : null;
	}

	private static function link_set( array $hrefs ): array {
		$hrefs = array_values( array_unique( $hrefs ) );
		sort( $hrefs );
		return $hrefs;
	}

	/**
	 * Resultado válido para o HTML atual, ou motivo de invalidez.
	 *
	 * @return array{data:?array,reason:string}
	 */
	public static function validate( array $tokens ): array {
		if ( null === self::$data ) {
			$raw        = is_file( self::file() ) ? file_get_contents( self::file() ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			$decoded    = false === $raw ? null : json_decode( $raw, true );
			self::$data = is_array( $decoded ) && isset( $decoded['css'], $decoded['signature'], $decoded['links'] ) ? $decoded : array();
		}
		if ( empty( self::$data ) ) {
			return array( 'data' => null, 'reason' => 'missing' );
		}
		foreach ( self::$data['signature'] as $entry ) {
			if ( ! is_file( $entry[0] ) || filemtime( $entry[0] ) !== $entry[1] || filesize( $entry[0] ) !== $entry[2] ) {
				return array( 'data' => null, 'reason' => 'stale-file' );
			}
		}
		$current = self::link_set( array_column( self::stylesheet_links( $tokens )['local'], 'href' ) );
		if ( $current !== self::$data['links'] ) {
			return array( 'data' => null, 'reason' => 'stale-links' );
		}
		return array( 'data' => self::$data, 'reason' => '' );
	}

	/**
	 * Insere o CSS crítico e adia as folhas analisadas.
	 */
	public static function apply( array $tokens ): array {
		$check = self::validate( $tokens );
		$state = self::state();
		if ( null === $check['data'] ) {
			if ( 'missing' !== $check['reason'] && 'stale' !== $state['status'] ) {
				$state['status']  = 'stale';
				$state['message'] = 'stale-file' === $check['reason'] ? __( 'An analyzed stylesheet changed after generation.', 'nibwoz-cache' ) : __( 'The set of home page stylesheets changed after generation.', 'nibwoz-cache' );
				self::save_state( $state );
			}
			return $tokens;
		}
		$analyzed = array_fill_keys( $check['data']['analyzed'], true );
		$noscript = 0;
		$head     = null;
		$charset  = null;
		$out      = array();
		foreach ( $tokens as $token ) {
			$out[] = $token;
			if ( 'tag' !== $token['t'] ) {
				continue;
			}
			if ( 'noscript' === $token['name'] ) {
				$noscript += $token['close'] ? -1 : 1;
				continue;
			}
			if ( 'head' === $token['name'] && ! $token['close'] && null === $head ) {
				$head = count( $out ) - 1;
			}
			if ( 'meta' === $token['name'] && null === $charset && null !== $head && 1 === preg_match( '/\scharset\s*=/i', $token['v'] ) ) {
				$charset = count( $out ) - 1;
			}
			if ( $noscript > 0 || 'link' !== $token['name'] || $token['close'] ) {
				continue;
			}
			$attrs = Html::attributes( $token['v'] );
			if ( ! isset( $attrs['href'] ) || ! isset( $analyzed[ $attrs['href'] ] ) ) {
				continue;
			}
			$attrs['data-nwzc-media'] = (string) ( $attrs['media'] ?? 'all' );
			$attrs['media']           = 'print';
			$attrs['onload']          = "this.media=this.getAttribute('data-nwzc-media');this.onload=null";
			$out[ count( $out ) - 1 ]['v'] = Html::build_tag( 'link', $attrs );
			array_push(
				$out,
				array( 't' => 'tag', 'v' => '<noscript>', 'name' => 'noscript', 'close' => false ),
				$token,
				array( 't' => 'tag', 'v' => '</noscript>', 'name' => 'noscript', 'close' => true )
			);
		}
		$anchor = $charset ?? $head;
		if ( null === $anchor ) {
			return $tokens;
		}
		$css    = str_replace( '</', '<\/', (string) $check['data']['css'] );
		$loader = Html::build_tag(
			'script',
			array(
				'src'   => NWZC_URL . 'assets/critical.js?ver=' . NWZC_VERSION,
				'defer' => null,
				'id'    => 'nwzc-critical-js',
			)
		);
		array_splice(
			$out,
			$anchor + 1,
			0,
			array(
				array( 't' => 'tag', 'v' => '<style id="nwzc-critical-css">', 'name' => 'style', 'close' => false ),
				array( 't' => 'raw', 'v' => $css, 'name' => 'style' ),
				array( 't' => 'tag', 'v' => '</style>', 'name' => 'style', 'close' => true ),
				array( 't' => 'tag', 'v' => $loader, 'name' => 'script', 'close' => false ),
				array( 't' => 'raw', 'v' => '', 'name' => 'script' ),
				array( 't' => 'tag', 'v' => '</script>', 'name' => 'script', 'close' => true ),
			)
		);
		$tokens = $out;
		if ( 'ok' !== $state['status'] ) {
			$state['status']  = 'ok';
			$state['message'] = '';
			self::save_state( $state );
		}
		return $tokens;
	}

	/**
	 * Índice de elementos presentes: tag, id, classes e nomes de atributos.
	 */
	public static function index_dom( string $html ): void {
		self::$elements = array();
		self::$index    = array();
		$tokens         = Html::tokenize( $html );
		foreach ( $tokens as $token ) {
			if ( 'tag' !== $token['t'] || $token['close'] ) {
				continue;
			}
			$attrs   = Html::attributes( $token['v'] );
			$classes = preg_split( '/\s+/', trim( (string) ( $attrs['class'] ?? '' ) ), -1, PREG_SPLIT_NO_EMPTY );
			$element = array(
				'tag'     => $token['name'],
				'id'      => isset( $attrs['id'] ) ? (string) $attrs['id'] : '',
				'classes' => array_fill_keys( $classes, true ),
				'attrs'   => array_fill_keys( array_keys( $attrs ), true ),
			);
			$key              = count( self::$elements );
			self::$elements[] = $element;
			self::$index[ 'tag:' . $element['tag'] ][] = $key;
			if ( '' !== $element['id'] ) {
				self::$index[ 'id:' . $element['id'] ][] = $key;
			}
			foreach ( $classes as $class ) {
				self::$index[ 'class:' . $class ][] = $key;
			}
		}
	}

	/**
	 * Filtra uma folha mantendo regras que podem casar com o DOM indexado.
	 */
	public static function filter_css( string $css ): ?string {
		$css   = (string) preg_replace( '#/\*.*?\*/#s', '', $css );
		$items = self::parse_block( $css, 0, strlen( $css ) );
		return null === $items ? null : self::render( $items );
	}

	/**
	 * Analisa regras de um trecho. Retorna null para CSS malformado.
	 */
	private static function parse_block( string $css, int $start, int $end ): ?array {
		$items = array();
		$pos   = $start;
		while ( $pos < $end ) {
			$stop = self::find_any( $css, $pos, $end, '{;}' );
			if ( null === $stop ) {
				$rest = trim( substr( $css, $pos, $end - $pos ) );
				if ( '' !== $rest ) {
					return null;
				}
				break;
			}
			$prelude = trim( substr( $css, $pos, $stop - $pos ) );
			$char    = $css[ $stop ];
			if ( '}' === $char ) {
				return null;
			}
			if ( ';' === $char ) {
				if ( '' !== $prelude ) {
					$items[] = array( 'statement', $prelude );
				}
				$pos = $stop + 1;
				continue;
			}
			$close = self::matching_brace( $css, $stop, $end );
			if ( null === $close ) {
				return null;
			}
			$body = substr( $css, $stop + 1, $close - $stop - 1 );
			if ( str_starts_with( $prelude, '@' ) ) {
				$name = strtolower( (string) preg_replace( '/^@(-[a-z]+-)?([a-z-]+).*$/is', '$2', $prelude ) );
				if ( in_array( $name, array( 'media', 'supports', 'layer', 'container', 'scope', 'starting-style' ), true ) ) {
					$inner = self::parse_block( $css, $stop + 1, $close );
					if ( null === $inner ) {
						return null;
					}
					$items[] = array( 'group', $prelude, $inner );
				} elseif ( 'page' !== $name ) {
					$items[] = array( 'raw', $prelude, $body );
				}
			} else {
				$items[] = array( 'rule', $prelude, $body );
			}
			$pos = $close + 1;
		}
		return $items;
	}

	private static function render( array $items ): string {
		$out = '';
		foreach ( $items as $item ) {
			switch ( $item[0] ) {
				case 'statement':
					if ( ! preg_match( '/^@(import|charset)\b/i', $item[1] ) ) {
						$out .= $item[1] . ';';
					}
					break;
				case 'raw':
					if ( ! self::heavy_font_face( $item[1], $item[2] ) ) {
						$out .= $item[1] . '{' . $item[2] . '}';
					}
					break;
				case 'group':
					$inner = self::render( $item[2] );
					if ( '' !== $inner ) {
						$out .= $item[1] . '{' . $inner . '}';
					}
					break;
				case 'rule':
					if ( self::selector_list_matches( $item[1] ) ) {
						$out .= $item[1] . '{' . $item[2] . '}';
					}
					break;
			}
		}
		return $out;
	}

	/**
	 * Fonte embutida em base64 acima de 4 KB fica fora do CSS crítico; ela chega com a folha completa.
	 */
	private static function heavy_font_face( string $prelude, string $body ): bool {
		return 0 === stripos( ltrim( $prelude ), '@font-face' ) && strlen( $body ) > 4096 && false !== stripos( $body, 'data:' );
	}

	/**
	 * Próxima ocorrência de um dos caracteres fora de strings e parênteses.
	 */
	private static function find_any( string $css, int $pos, int $end, string $chars ): ?int {
		$depth = 0;
		for ( $i = $pos; $i < $end; $i++ ) {
			$c = $css[ $i ];
			if ( '"' === $c || "'" === $c ) {
				$close = self::string_close( $css, $i, $end );
				if ( null === $close ) {
					return null;
				}
				$i = $close;
				continue;
			}
			if ( '\\' === $c ) {
				++$i;
				continue;
			}
			if ( '(' === $c ) {
				++$depth;
			} elseif ( ')' === $c ) {
				$depth = max( 0, $depth - 1 );
			} elseif ( 0 === $depth && str_contains( $chars, $c ) ) {
				return $i;
			}
		}
		return null;
	}

	private static function string_close( string $css, int $start, int $end ): ?int {
		$quote = $css[ $start ];
		for ( $i = $start + 1; $i < $end; $i++ ) {
			if ( '\\' === $css[ $i ] ) {
				++$i;
			} elseif ( $css[ $i ] === $quote ) {
				return $i;
			}
		}
		return null;
	}

	private static function matching_brace( string $css, int $open, int $end ): ?int {
		$depth = 0;
		for ( $i = $open; $i < $end; $i++ ) {
			$c = $css[ $i ];
			if ( '"' === $c || "'" === $c ) {
				$close = self::string_close( $css, $i, $end );
				if ( null === $close ) {
					return null;
				}
				$i = $close;
			} elseif ( '\\' === $c ) {
				++$i;
			} elseif ( '{' === $c ) {
				++$depth;
			} elseif ( '}' === $c ) {
				--$depth;
				if ( 0 === $depth ) {
					return $i;
				}
			}
		}
		return null;
	}

	/**
	 * Uma lista casa se qualquer seletor puder casar.
	 */
	public static function selector_list_matches( string $list ): bool {
		foreach ( self::split_top( $list, ',' ) as $selector ) {
			if ( self::selector_matches( trim( $selector ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Remove pseudo-classes e pseudo-elementos e exige que cada parte composta
	 * exista em algum elemento. Relações entre as partes não são verificadas
	 * (mantém mais regras do que o estritamente necessário).
	 */
	public static function selector_matches( string $selector ): bool {
		if ( '' === $selector ) {
			return false;
		}
		$plain = self::strip_pseudo( $selector );
		foreach ( preg_split( '/\s*[>+~]\s*|\s+/', trim( $plain ), -1, PREG_SPLIT_NO_EMPTY ) as $compound ) {
			if ( ! self::compound_matches( $compound ) ) {
				return false;
			}
		}
		return true;
	}

	private static function strip_pseudo( string $selector ): string {
		$out    = '';
		$length = strlen( $selector );
		for ( $i = 0; $i < $length; $i++ ) {
			$c = $selector[ $i ];
			if ( '\\' === $c ) {
				$out .= $c . ( $selector[ $i + 1 ] ?? '' );
				++$i;
				continue;
			}
			if ( '[' === $c ) {
				$close = strpos( $selector, ']', $i );
				$close = false === $close ? $length - 1 : $close;
				$out  .= substr( $selector, $i, $close - $i + 1 );
				$i     = $close;
				continue;
			}
			if ( ':' === $c ) {
				$j = $i + 1;
				if ( ':' === ( $selector[ $j ] ?? '' ) ) {
					++$j;
				}
				while ( $j < $length && 1 === preg_match( '/[A-Za-z0-9_-]/', $selector[ $j ] ) ) {
					++$j;
				}
				if ( '(' === ( $selector[ $j ] ?? '' ) ) {
					$depth = 0;
					for ( ; $j < $length; $j++ ) {
						if ( '(' === $selector[ $j ] ) {
							++$depth;
						} elseif ( ')' === $selector[ $j ] ) {
							--$depth;
							if ( 0 === $depth ) {
								++$j;
								break;
							}
						}
					}
				}
				$i = $j - 1;
				continue;
			}
			$out .= $c;
		}
		return $out;
	}

	private static function compound_matches( string $compound ): bool {
		$compound = (string) preg_replace( '/\[[^\]]*\]/', ' $0 ', $compound );
		$tag      = '';
		$id       = '';
		$classes  = array();
		$attrs    = array();
		if ( preg_match( '/^(?:[A-Za-z0-9_-]*\|)?([A-Za-z][A-Za-z0-9-]*|\*)/', trim( $compound ), $m ) ) {
			$tag = '*' === $m[1] ? '' : strtolower( $m[1] );
		}
		if ( preg_match_all( '/\[\s*([^\s~|^$*=\]]+)/', $compound, $am ) ) {
			$attrs = array_map( 'strtolower', $am[1] );
		}
		$names = (string) preg_replace( '/\[[^\]]*\]/', '', $compound );
		if ( preg_match_all( '/([.#])((?:\\\\[0-9a-fA-F]{1,6}\s?|\\\\.|[A-Za-z0-9_\-\x80-\xFF])+)/', $names, $nm, PREG_SET_ORDER ) ) {
			foreach ( $nm as $match ) {
				$name = self::unescape( $match[2] );
				if ( '#' === $match[1] ) {
					$id = $name;
				} else {
					$classes[] = $name;
				}
			}
		}
		if ( in_array( $tag, array( 'html', 'body', 'head' ), true ) && '' === $id && empty( $classes ) && empty( $attrs ) ) {
			return true;
		}
		if ( '' !== $id ) {
			$candidates = self::$index[ 'id:' . $id ] ?? array();
		} elseif ( ! empty( $classes ) ) {
			$candidates = self::$index[ 'class:' . $classes[0] ] ?? array();
		} elseif ( '' !== $tag ) {
			$candidates = self::$index[ 'tag:' . $tag ] ?? array();
		} elseif ( ! empty( $attrs ) ) {
			$candidates = array_keys( self::$elements );
		} else {
			return true;
		}
		foreach ( $candidates as $key ) {
			$element = self::$elements[ $key ];
			if ( '' !== $tag && $element['tag'] !== $tag ) {
				continue;
			}
			foreach ( $classes as $class ) {
				if ( ! isset( $element['classes'][ $class ] ) ) {
					continue 2;
				}
			}
			foreach ( $attrs as $attr ) {
				if ( ! isset( $element['attrs'][ $attr ] ) ) {
					continue 2;
				}
			}
			return true;
		}
		return false;
	}

	private static function unescape( string $name ): string {
		return (string) preg_replace_callback(
			'/\\\\(?:([0-9a-fA-F]{1,6})\s?|(.))/su',
			static fn( $m ) => isset( $m[2] ) && '' !== $m[2] ? $m[2] : html_entity_decode( '&#x' . $m[1] . ';', ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
			$name
		);
	}

	/**
	 * Divide por um separador fora de parênteses, colchetes e strings.
	 *
	 * @return string[]
	 */
	public static function split_top( string $text, string $separator ): array {
		$parts = array();
		$depth = 0;
		$buf   = '';
		$quote = '';
		$len   = strlen( $text );
		for ( $i = 0; $i < $len; $i++ ) {
			$c = $text[ $i ];
			if ( '' !== $quote ) {
				$buf .= $c;
				if ( '\\' === $c ) {
					$buf .= $text[ ++$i ] ?? '';
				} elseif ( $c === $quote ) {
					$quote = '';
				}
				continue;
			}
			if ( '"' === $c || "'" === $c ) {
				$quote = $c;
			} elseif ( '(' === $c || '[' === $c ) {
				++$depth;
			} elseif ( ')' === $c || ']' === $c ) {
				--$depth;
			} elseif ( $c === $separator && 0 === $depth ) {
				$parts[] = $buf;
				$buf     = '';
				continue;
			}
			$buf .= $c;
		}
		$parts[] = $buf;
		return $parts;
	}
}
