<?php
/**
 * Tokenizador HTML tolerante usado pelas transformações.
 *
 * Divide o documento em texto, comentários, tags e conteúdo bruto de
 * script/style/textarea/title. Serializar os tokens sem alterações devolve o
 * documento original byte a byte.
 *
 * @package NIBWOZ\Cache
 */

namespace NIBWOZ\Cache;

defined( 'ABSPATH' ) || exit;

final class Html {

	public const RAW_TEXT = array( 'script', 'style', 'textarea', 'title', 'xmp', 'iframe', 'noembed', 'noframes', 'plaintext' );

	/**
	 * @return array<int,array{t:string,v:string,name?:string,close?:bool}>
	 */
	public static function tokenize( string $html ): array {
		$tokens = array();
		$length = strlen( $html );
		$pos    = 0;
		while ( $pos < $length ) {
			$lt = strpos( $html, '<', $pos );
			if ( false === $lt ) {
				$tokens[] = array( 't' => 'text', 'v' => substr( $html, $pos ) );
				break;
			}
			if ( $lt > $pos ) {
				$tokens[] = array( 't' => 'text', 'v' => substr( $html, $pos, $lt - $pos ) );
			}
			$next = $html[ $lt + 1 ] ?? '';
			if ( str_starts_with( substr( $html, $lt, 4 ), '<!--' ) ) {
				$end      = strpos( $html, '-->', $lt + 4 );
				$end      = false === $end ? $length : $end + 3;
				$tokens[] = array( 't' => 'comment', 'v' => substr( $html, $lt, $end - $lt ) );
				$pos      = $end;
				continue;
			}
			if ( '!' === $next || '?' === $next ) {
				$end      = strpos( $html, '>', $lt );
				$end      = false === $end ? $length : $end + 1;
				$tokens[] = array( 't' => 'other', 'v' => substr( $html, $lt, $end - $lt ) );
				$pos      = $end;
				continue;
			}
			$close = '/' === $next;
			$start = $close ? $lt + 2 : $lt + 1;
			if ( ! preg_match( '/\G[A-Za-z][A-Za-z0-9:-]*/', $html, $m, 0, $start ) ) {
				$tokens[] = array( 't' => 'text', 'v' => '<' );
				$pos      = $lt + 1;
				continue;
			}
			$name = strtolower( $m[0] );
			$end  = self::tag_end( $html, $start + strlen( $m[0] ) );
			if ( null === $end ) {
				$tokens[] = array( 't' => 'text', 'v' => substr( $html, $lt ) );
				break;
			}
			$tokens[] = array(
				't'     => 'tag',
				'v'     => substr( $html, $lt, $end - $lt ),
				'name'  => $name,
				'close' => $close,
			);
			$pos = $end;
			if ( ! $close && in_array( $name, self::RAW_TEXT, true ) ) {
				if ( 'plaintext' === $name ) {
					$tokens[] = array( 't' => 'raw', 'v' => substr( $html, $pos ), 'name' => $name );
					break;
				}
				if ( ! preg_match( '#</' . $name . '[\s/>]#i', $html, $cm, PREG_OFFSET_CAPTURE, $pos ) ) {
					$tokens[] = array( 't' => 'raw', 'v' => substr( $html, $pos ), 'name' => $name );
					break;
				}
				$close_at = (int) $cm[0][1];
				$tokens[] = array( 't' => 'raw', 'v' => substr( $html, $pos, $close_at - $pos ), 'name' => $name );
				$pos      = $close_at;
			}
		}
		return $tokens;
	}

	/**
	 * Fim de uma tag, respeitando aspas em valores de atributos.
	 */
	private static function tag_end( string $html, int $pos ): ?int {
		$length    = strlen( $html );
		$after_eq  = false;
		while ( $pos < $length ) {
			$char = $html[ $pos ];
			if ( '>' === $char ) {
				return $pos + 1;
			}
			if ( '=' === $char ) {
				$after_eq = true;
				++$pos;
				continue;
			}
			if ( $after_eq && ( '"' === $char || "'" === $char ) ) {
				$close = strpos( $html, $char, $pos + 1 );
				if ( false === $close ) {
					return null;
				}
				$pos      = $close + 1;
				$after_eq = false;
				continue;
			}
			if ( ! ctype_space( $char ) ) {
				$after_eq = false;
			}
			++$pos;
		}
		return null;
	}

	public static function serialize( array $tokens ): string {
		$out = '';
		foreach ( $tokens as $token ) {
			$out .= $token['v'];
		}
		return $out;
	}

	/**
	 * Atributos de uma tag de abertura. Nomes em minúsculas, valores decodificados.
	 *
	 * @return array<string,string|null>
	 */
	public static function attributes( string $tag ): array {
		$inner = preg_replace( '/^<[A-Za-z][A-Za-z0-9:-]*/', '', $tag );
		$inner = preg_replace( '#/?>$#', '', (string) $inner );
		$attrs = array();
		if ( preg_match_all( '/([^\s"\'>\/=]+)(?:\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+)))?/', (string) $inner, $matches, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL ) ) {
			foreach ( $matches as $match ) {
				$name = strtolower( $match[1] );
				if ( array_key_exists( $name, $attrs ) ) {
					continue;
				}
				$value          = $match[2] ?? $match[3] ?? $match[4] ?? null;
				$attrs[ $name ] = null === $value ? null : html_entity_decode( $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			}
		}
		return $attrs;
	}

	/**
	 * Monta uma tag de abertura a partir de atributos.
	 *
	 * @param array<string,string|null> $attrs
	 */
	public static function build_tag( string $name, array $attrs ): string {
		$out = '<' . $name;
		foreach ( $attrs as $key => $value ) {
			if ( 1 !== preg_match( '/^[a-z_:][a-z0-9_.:-]*$/', (string) $key ) ) {
				continue;
			}
			$out .= null === $value ? ' ' . $key : ' ' . $key . '="' . htmlspecialchars( (string) $value, ENT_QUOTES | ENT_HTML5 | ENT_SUBSTITUTE, 'UTF-8' ) . '"';
		}
		return $out . '>';
	}

	/**
	 * Índice do conteúdo bruto que segue uma tag de abertura, se houver.
	 */
	public static function raw_after( array $tokens, int $index ): ?int {
		return isset( $tokens[ $index + 1 ] ) && 'raw' === $tokens[ $index + 1 ]['t'] ? $index + 1 : null;
	}
}
