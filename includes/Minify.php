<?php
/**
 * Minificação conservadora de HTML, CSS e JavaScript.
 *
 * Cada minificador é um analisador de estados: strings, comentários,
 * expressões regulares e templates são reconhecidos antes de qualquer
 * alteração. Diante de estrutura inesperada, devolve null e o original é
 * mantido.
 *
 * @package NIBWOZ\Cache
 */

namespace NIBWOZ\Cache;

defined( 'ABSPATH' ) || exit;

final class Minify {

	private const PRESERVE_BLOCKS = array( 'pre', 'textarea', 'template', 'code', 'plaintext', 'xmp', 'listing' );

	/**
	 * Minifica HTML sobre a lista de tokens. Reduz espaços a um caractere e
	 * opcionalmente remove comentários comuns.
	 */
	public static function html( array $tokens, bool $remove_comments ): array {
		$preserve = 0;
		foreach ( $tokens as $index => $token ) {
			if ( 'tag' === $token['t'] && in_array( $token['name'], self::PRESERVE_BLOCKS, true ) ) {
				if ( $token['close'] ) {
					$preserve = max( 0, $preserve - 1 );
				} elseif ( ! str_ends_with( $token['v'], '/>' ) ) {
					++$preserve;
				}
				continue;
			}
			if ( $preserve > 0 ) {
				continue;
			}
			if ( 'text' === $token['t'] ) {
				$tokens[ $index ]['v'] = self::collapse_whitespace( $token['v'] );
			} elseif ( 'comment' === $token['t'] && $remove_comments && self::removable_comment( $token['v'] ) ) {
				$tokens[ $index ]['v'] = '';
			}
		}
		return $tokens;
	}

	/**
	 * Uma sequência de espaços vira um único caractere: quebra de linha se
	 * havia uma, senão espaço. Nunca remove o espaço por completo.
	 */
	public static function collapse_whitespace( string $text ): string {
		return (string) preg_replace_callback(
			'/[ \t\r\n\f]{2,}/',
			static fn( $m ) => str_contains( $m[0], "\n" ) ? "\n" : ' ',
			$text
		);
	}

	/**
	 * Comentários com função reconhecida são mantidos.
	 */
	public static function removable_comment( string $comment ): bool {
		$body = trim( substr( $comment, 4, -3 ) );
		if ( '' === $body ) {
			return true;
		}
		foreach ( array( '[if', '<![endif]', '[endif]', '!', 'noindex', '/noindex', 'googleoff', 'googleon', 'esi', 'nwzc-keep', 'ko ', '/ko' ) as $prefix ) {
			if ( str_starts_with( strtolower( $body ), $prefix ) ) {
				return false;
			}
		}
		/**
		 * Permite preservar comentários específicos.
		 *
		 * @param bool   $remove  Remover o comentário.
		 * @param string $comment Comentário completo.
		 */
		return (bool) apply_filters( 'nwzc_remove_html_comment', true, $comment );
	}

	/**
	 * Minifica CSS. Retorna null se encontrar string ou comentário sem fim.
	 */
	public static function css( string $css ): ?string {
		$out    = '';
		$length = strlen( $css );
		$i      = 0;
		$space  = false;
		while ( $i < $length ) {
			$char = $css[ $i ];
			if ( '/' === $char && '*' === ( $css[ $i + 1 ] ?? '' ) ) {
				$end = strpos( $css, '*/', $i + 2 );
				if ( false === $end ) {
					return null;
				}
				if ( '!' === ( $css[ $i + 2 ] ?? '' ) ) {
					$out .= substr( $css, $i, $end + 2 - $i );
				} else {
					$space = true;
				}
				$i = $end + 2;
				continue;
			}
			if ( '"' === $char || "'" === $char ) {
				$end = self::string_end( $css, $i, $char, false );
				if ( null === $end ) {
					return null;
				}
				$out  .= self::pending_space( $out, $space, $char );
				$out  .= substr( $css, $i, $end - $i );
				$space = false;
				$i     = $end;
				continue;
			}
			if ( ctype_space( $char ) ) {
				$space = true;
				++$i;
				continue;
			}
			if ( ( 'u' === $char || 'U' === $char ) && 1 === preg_match( '/\Gurl\(\s*(?![\'"])/i', $css, $m, 0, $i ) ) {
				$close = strpos( $css, ')', $i );
				if ( false === $close ) {
					return null;
				}
				$out  .= self::pending_space( $out, $space, 'u' );
				$out  .= 'url(' . trim( substr( $css, $i + 4, $close - $i - 4 ) ) . ')';
				$space = false;
				$i     = $close + 1;
				continue;
			}
			$out  .= self::pending_space( $out, $space, $char );
			$space = false;
			if ( '}' === $char ) {
				$out = rtrim( $out );
				if ( str_ends_with( $out, ';' ) ) {
					$out = substr( $out, 0, -1 );
				}
			}
			$out .= $char;
			++$i;
		}
		return trim( $out );
	}

	/**
	 * Espaço entre tokens CSS só some ao lado de { } ; , : > e (.
	 * "+", "-", "~" e "*" mantêm o espaço (calc() e combinadores).
	 */
	private static function pending_space( string $out, bool $space, string $next ): string {
		if ( ! $space || '' === $out ) {
			return '';
		}
		$prev = substr( $out, -1 );
		return str_contains( '{};,>:', $prev ) || str_contains( '{};,>!)', $next ) ? '' : ' ';
	}

	/**
	 * Fim de string (posição após a aspa de fechamento) ou null.
	 */
	private static function string_end( string $source, int $start, string $quote, bool $allow_newline ): ?int {
		$length = strlen( $source );
		for ( $j = $start + 1; $j < $length; $j++ ) {
			$char = $source[ $j ];
			if ( '\\' === $char ) {
				++$j;
				continue;
			}
			if ( $char === $quote ) {
				return $j + 1;
			}
			if ( "\n" === $char && ! $allow_newline ) {
				return null;
			}
		}
		return null;
	}

	/**
	 * Minifica JavaScript removendo comentários e espaços sem tocar em
	 * quebras de linha. Retorna null se a análise ficar inconsistente.
	 */
	public static function js( string $js ): ?string {
		$out      = '';
		$length   = strlen( $js );
		$i        = 0;
		$space    = false;
		$newline  = false;
		$stack    = array();
		$template = array();
		while ( $i < $length ) {
			$char = $js[ $i ];
			$next = $js[ $i + 1 ] ?? '';
			if ( '/' === $char && '/' === $next ) {
				$end = strpos( $js, "\n", $i );
				$i   = false === $end ? $length : $end;
				continue;
			}
			if ( '/' === $char && '*' === $next ) {
				$end = strpos( $js, '*/', $i + 2 );
				if ( false === $end ) {
					return null;
				}
				$body = substr( $js, $i, $end + 2 - $i );
				if ( '!' === ( $js[ $i + 2 ] ?? '' ) || str_contains( $body, '@license' ) || str_contains( $body, '@preserve' ) ) {
					$out .= self::js_separator( $out, $space, $newline, '/' ) . $body;
					$space = $newline = false;
				} elseif ( str_contains( $body, "\n" ) ) {
					$newline = true;
				} else {
					$space = true;
				}
				$i = $end + 2;
				continue;
			}
			if ( "\n" === $char || "\r" === $char || "\u{2028}" === substr( $js, $i, 3 ) ) {
				$newline = true;
				$i      += "\u{2028}" === substr( $js, $i, 3 ) ? 3 : 1;
				continue;
			}
			if ( ' ' === $char || "\t" === $char || "\f" === $char || "\v" === $char || "\xC2\xA0" === substr( $js, $i, 2 ) ) {
				$space = true;
				$i    += "\xC2" === $char ? 2 : 1;
				continue;
			}
			if ( '"' === $char || "'" === $char ) {
				$end = self::string_end( $js, $i, $char, false );
				if ( null === $end ) {
					return null;
				}
				$out    .= self::js_separator( $out, $space, $newline, $char ) . substr( $js, $i, $end - $i );
				$space   = $newline = false;
				$i       = $end;
				continue;
			}
			if ( '`' === $char || ( '}' === $char && ! empty( $template ) && end( $template ) === count( $stack ) ) ) {
				if ( '}' === $char ) {
					array_pop( $template );
				}
				$end = self::template_end( $js, $i + 1 );
				if ( null === $end ) {
					return null;
				}
				$out .= ( '`' === $char ? self::js_separator( $out, $space, $newline, $char ) : '' ) . substr( $js, $i, $end[0] - $i );
				$space = $newline = false;
				$i     = $end[0];
				if ( $end[1] ) {
					$template[] = count( $stack );
				}
				continue;
			}
			if ( '/' === $char && self::regex_allowed( $out ) ) {
				$end = self::regex_end( $js, $i );
				if ( null === $end ) {
					return null;
				}
				$out    .= self::js_separator( $out, $space, $newline, $char ) . substr( $js, $i, $end - $i );
				$space   = $newline = false;
				$i       = $end;
				continue;
			}
			if ( '(' === $char || '[' === $char || '{' === $char ) {
				$stack[] = $char;
			} elseif ( ')' === $char || ']' === $char || '}' === $char ) {
				$open = array_pop( $stack );
				if ( null === $open || array( '(' => ')', '[' => ']', '{' => '}' )[ $open ] !== $char ) {
					return null;
				}
			}
			$out    .= self::js_separator( $out, $space, $newline, $char ) . $char;
			$space   = $newline = false;
			++$i;
		}
		if ( ! empty( $stack ) || ! empty( $template ) ) {
			return null;
		}
		return trim( $out );
	}

	/**
	 * Separador entre dois trechos: quebra de linha preservada; espaço só
	 * quando os dois lados poderiam se fundir num único token.
	 */
	private static function js_separator( string $out, bool $space, bool $newline, string $next ): string {
		if ( '' === $out ) {
			return '';
		}
		if ( $newline ) {
			return "\n";
		}
		if ( ! $space ) {
			return '';
		}
		$prev = substr( $out, -1 );
		$safe = '{}()[];,:=<>!?&|^~*%';
		if ( str_contains( $safe, $prev ) || str_contains( $safe, $next ) ) {
			if ( ( '<' === $prev && '!' === $next ) || ( '-' === $prev && '>' === $next ) ) {
				return ' ';
			}
			return '';
		}
		return ' ';
	}

	/**
	 * Uma barra inicia expressão regular quando não pode ser divisão.
	 */
	private static function regex_allowed( string $out ): bool {
		$trimmed = rtrim( $out );
		if ( '' === $trimmed ) {
			return true;
		}
		$last = substr( $trimmed, -1 );
		if ( str_contains( '(,=:[!&|?{};+-*%<>~^', $last ) ) {
			return true;
		}
		if ( preg_match( '/(?:^|[^A-Za-z0-9_$.])(return|typeof|case|do|else|in|of|new|delete|void|throw|instanceof|yield|await)$/', $trimmed ) ) {
			return true;
		}
		return false;
	}

	private static function regex_end( string $js, int $start ): ?int {
		$length = strlen( $js );
		$class  = false;
		for ( $j = $start + 1; $j < $length; $j++ ) {
			$char = $js[ $j ];
			if ( "\n" === $char || "\r" === $char ) {
				return null;
			}
			if ( '\\' === $char ) {
				++$j;
				continue;
			}
			if ( '[' === $char ) {
				$class = true;
			} elseif ( ']' === $char ) {
				$class = false;
			} elseif ( '/' === $char && ! $class ) {
				++$j;
				while ( $j < $length && 1 === preg_match( '/[A-Za-z]/', $js[ $j ] ) ) {
					++$j;
				}
				return $j;
			}
		}
		return null;
	}

	/**
	 * Lê o template até a crase final ou até "${".
	 *
	 * @return array{0:int,1:bool}|null Posição e se parou numa interpolação.
	 */
	private static function template_end( string $js, int $pos ): ?array {
		$length = strlen( $js );
		for ( $j = $pos; $j < $length; $j++ ) {
			$char = $js[ $j ];
			if ( '\\' === $char ) {
				++$j;
				continue;
			}
			if ( '`' === $char ) {
				return array( $j + 1, false );
			}
			if ( '$' === $char && '{' === ( $js[ $j + 1 ] ?? '' ) ) {
				return array( $j + 2, true );
			}
		}
		return null;
	}
}
