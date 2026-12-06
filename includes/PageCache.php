<?php
/**
 * Captura da resposta HTML, elegibilidade final e gravação.
 *
 * @package NIBWOZ\Cache
 */

namespace NIBWOZ\Cache;

defined( 'ABSPATH' ) || exit;

final class PageCache {

	private static ?array $target   = null;
	private static bool $streamed   = false;
	private static bool $buffering  = false;
	private static string $decision = '';

	public static function register(): void {
		add_action( 'template_redirect', array( self::class, 'start' ), -PHP_INT_MAX );
	}

	/**
	 * Camada PHP: serve do cache logo que o plugin carrega, quando o drop-in não atuou.
	 */
	public static function serve_from_plugin(): void {
		if ( defined( 'NWZC_DROPIN_LOADED' ) || ! Settings::get( 'cache_enabled' ) || ( defined( 'WP_CLI' ) && WP_CLI ) || PHP_SAPI === 'cli' ) {
			return;
		}
		$config = Engine::load_config( Store::config_file() );
		if ( null === $config || empty( $config['enabled'] ) ) {
			return;
		}
		$engine = new Engine( $config );
		$target = $engine->request_target( $_SERVER, $_COOKIE );
		if ( $target['ok'] ) {
			$engine->serve( $target['file'], 'plugin', 'HEAD' === ( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- comparação estrita com literal.
		}
	}

	public static function start(): void {
		if ( is_admin() || wp_doing_ajax() || wp_doing_cron() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || is_customize_preview() || is_user_logged_in() ) {
			return;
		}
		$target       = Store::engine()->request_target( $_SERVER, $_COOKIE );
		self::$target = $target;
		$cacheable    = $target['ok'] && Settings::get( 'cache_enabled' );
		if ( ! $cacheable ) {
			self::$decision = 'BYPASS; reason=' . $target['reason'];
		}
		if ( ! $cacheable && ! Optimizer::enabled() ) {
			if ( Settings::get( 'cache_enabled' ) ) {
				header( 'X-NWZ-Cache: ' . self::$decision );
			}
			return;
		}
		self::$buffering = true;
		ob_start( array( self::class, 'finish' ) );
	}

	/**
	 * Callback do buffer. Recebe o documento inteiro em PHP_OUTPUT_HANDLER_FINAL.
	 */
	public static function finish( string $buffer, int $phase ): string {
		if ( ! ( $phase & PHP_OUTPUT_HANDLER_FINAL ) ) {
			self::$streamed = true;
			return $buffer;
		}
		if ( self::$streamed || ! self::$buffering || '' === $buffer ) {
			return $buffer;
		}
		self::$buffering = false;
		$reason          = self::final_reason( $buffer );
		if ( null !== $reason ) {
			self::header( 'BYPASS; reason=' . $reason );
			return $buffer;
		}
		$before    = strlen( $buffer );
		$optimized = Optimizer::process( $buffer );
		$html      = $optimized['html'];
		$target    = self::$target;
		if ( ! $target['ok'] || ! Settings::get( 'cache_enabled' ) ) {
			self::header( '' !== self::$decision ? self::$decision : 'BYPASS' );
			return $html;
		}
		if ( strlen( $html ) > (int) Settings::get( 'max_page_kb' ) * KB_IN_BYTES ) {
			self::header( 'BYPASS; reason=size' );
			return $html;
		}
		$meta = array(
			'type' => self::content_type(),
			'h'    => self::replay_headers(),
		);
		if ( Settings::get( 'metrics_enabled' ) ) {
			$meta['m'] = array(
				'gen'    => (int) round( ( microtime( true ) - ( $GLOBALS['timestart'] ?? microtime( true ) ) ) * 1000 ),
				'before' => $before,
				'after'  => strlen( $html ),
			);
		}
		$started = (float) ( $GLOBALS['timestart'] ?? microtime( true ) );
		if ( Store::purged_since( $target['dir'], $started ) ) {
			self::header( 'MISS; stored=0; reason=purged-during-generation' );
			return $html;
		}
		if ( Store::storage_full() ) {
			self::header( 'MISS; stored=0; reason=storage-full' );
			return $html;
		}
		$stored = Store::engine()->store( $target['file'], $html, $meta );
		self::header( $stored ? 'MISS; stored=1' : 'MISS; stored=0' );
		return $html;
	}

	private static function header( string $value ): void {
		if ( ! headers_sent() ) {
			header( 'X-NWZ-Cache: ' . $value );
		}
	}

	/**
	 * Motivo para não armazenar, ou null quando a resposta é comprovadamente pública.
	 */
	public static function final_reason( string $buffer ): ?string {
		if ( 200 !== http_response_code() ) {
			return 'status';
		}
		if ( headers_sent() ) {
			return 'headers-sent';
		}
		$error = error_get_last();
		if ( null !== $error && in_array( $error['type'], array( E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR ), true ) ) {
			return 'php-error';
		}
		foreach ( headers_list() as $line ) {
			[ $name, $value ] = array_map( 'trim', explode( ':', $line, 2 ) + array( '', '' ) );
			$name             = strtolower( $name );
			if ( 'set-cookie' === $name ) {
				return 'set-cookie';
			}
			if ( 'cache-control' === $name && 1 === preg_match( '/\b(no-store|private|no-cache)\b/i', $value ) ) {
				return 'cache-control';
			}
			if ( 'content-type' === $name && ! str_starts_with( strtolower( $value ), 'text/html' ) ) {
				return 'content-type';
			}
			if ( 'content-security-policy' === $name && false !== stripos( $value, "'nonce-" ) ) {
				return 'csp-nonce';
			}
			if ( 'vary' === $name && '' !== trim( (string) preg_replace( '/\s*accept-encoding\s*,?/i', '', $value ), ' ,' ) ) {
				return 'vary';
			}
			if ( 'x-nwz-cache-control' === $name && 'no-store' === strtolower( $value ) ) {
				return 'flag-header';
			}
		}
		if ( defined( 'DONOTCACHEPAGE' ) && DONOTCACHEPAGE ) {
			return 'donotcachepage';
		}
		if ( is_user_logged_in() ) {
			return 'logged-in';
		}
		if ( 1 === preg_match( '/<[a-z][^>]*\snonce\s*=|<meta[^>]+content-security-policy[^>]+nonce-/i', $buffer ) ) {
			return 'csp-nonce';
		}
		if ( is_preview() || is_customize_preview() ) {
			return 'preview';
		}
		if ( is_singular() && post_password_required() ) {
			return 'password';
		}
		if ( is_404() || is_search() || is_feed() || is_trackback() || is_robots() || is_favicon() ) {
			return 'page-type';
		}
		if ( ( function_exists( 'is_cart' ) && is_cart() ) || ( function_exists( 'is_checkout' ) && is_checkout() ) || ( function_exists( 'is_account_page' ) && is_account_page() ) ) {
			return 'shop-session';
		}
		$canonical = self::canonical_reason();
		if ( null !== $canonical ) {
			return $canonical;
		}
		if ( ! preg_match( '#</html\s*>\s*$#i', substr( $buffer, -512 ) ) ) {
			return 'incomplete-html';
		}
		/**
		 * Permite que integrações recusem o armazenamento da página atual.
		 *
		 * @param bool   $cacheable Se a página pode ser armazenada.
		 * @param string $buffer    HTML final.
		 */
		if ( ! apply_filters( 'nwzc_is_cacheable', true, $buffer ) ) {
			return 'filter';
		}
		return null;
	}

	/**
	 * Só o endereço canônico é armazenado. O WordPress atende variantes do
	 * mesmo conteúdo (maiúsculas, acentos que o slug remove, /embed/), mas a
	 * invalidação só conhece o endereço canônico. Página de tipo sem endereço
	 * canônico conhecido não é armazenada.
	 */
	public static function canonical_reason(): ?string {
		$uri  = (string) ( $_SERVER['REQUEST_URI'] ?? '' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- só comparado.
		$path = rawurldecode( (string) wp_parse_url( $uri, PHP_URL_PATH ) );
		/**
		 * Permite armazenar caminhos com letras maiúsculas (sites cujos endereços canônicos as usam).
		 *
		 * @param bool $allow Permitir.
		 */
		if ( 1 === preg_match( '/[A-Z]/', $path ) && ! apply_filters( 'nwzc_allow_uppercase_paths', false ) ) {
			return 'non-canonical';
		}
		$canonical = self::canonical_url();
		if ( null === $canonical ) {
			return 'unknown-canonical';
		}
		$expected = rawurldecode( (string) wp_parse_url( $canonical, PHP_URL_PATH ) );
		return untrailingslashit( '' === $expected ? '/' : $expected ) === untrailingslashit( $path ) ? null : 'non-canonical';
	}

	/**
	 * Endereço canônico da consulta atual, incluindo a paginação.
	 */
	public static function canonical_url(): ?string {
		$url = null;
		if ( is_singular() ) {
			$url = wp_get_canonical_url();
			return is_string( $url ) && '' !== $url ? self::filter_canonical( $url ) : self::filter_canonical( null );
		}
		if ( is_front_page() ) {
			$url = home_url( '/' );
		} elseif ( is_home() ) {
			$page = (int) get_option( 'page_for_posts' );
			$url  = $page > 0 ? get_permalink( $page ) : home_url( '/' );
		} elseif ( is_category() || is_tag() || is_tax() ) {
			$term = get_queried_object();
			$link = $term instanceof \WP_Term ? get_term_link( $term ) : null;
			$url  = is_string( $link ) ? $link : null;
		} elseif ( is_author() ) {
			$url = get_author_posts_url( (int) get_queried_object_id() );
		} elseif ( is_post_type_archive() ) {
			$type = get_query_var( 'post_type' );
			$link = get_post_type_archive_link( is_array( $type ) ? (string) reset( $type ) : (string) $type );
			$url  = is_string( $link ) ? $link : null;
		} elseif ( is_day() ) {
			$url = get_day_link( (int) get_query_var( 'year' ), (int) get_query_var( 'monthnum' ), (int) get_query_var( 'day' ) );
		} elseif ( is_month() ) {
			$url = get_month_link( (int) get_query_var( 'year' ), (int) get_query_var( 'monthnum' ) );
		} elseif ( is_year() ) {
			$url = get_year_link( (int) get_query_var( 'year' ) );
		}
		$paged = (int) get_query_var( 'paged' );
		if ( is_string( $url ) && $paged > 1 ) {
			global $wp_rewrite;
			$url = user_trailingslashit( trailingslashit( $url ) . $wp_rewrite->pagination_base . '/' . $paged, 'paged' );
		}
		return self::filter_canonical( is_string( $url ) && '' !== $url ? $url : null );
	}

	private static function filter_canonical( ?string $url ): ?string {
		/**
		 * Endereço canônico da página atual. Integrações com rotas próprias
		 * podem informá-lo para permitir o armazenamento; null impede.
		 *
		 * @param string|null $url Endereço canônico ou null.
		 */
		$url = apply_filters( 'nwzc_canonical_url', $url );
		return is_string( $url ) && '' !== $url ? $url : null;
	}

	private static function content_type(): string {
		foreach ( headers_list() as $line ) {
			if ( 0 === stripos( $line, 'content-type:' ) ) {
				$value = trim( substr( $line, 13 ) );
				if ( 1 === preg_match( '#^text/html(?:;\s*charset=[A-Za-z0-9._-]+)?$#i', $value ) ) {
					return strtolower( substr( $value, 0, 9 ) ) . substr( $value, 9 );
				}
			}
		}
		return 'text/html; charset=' . get_option( 'blog_charset', 'UTF-8' );
	}

	private static function replay_headers(): array {
		$out = array();
		foreach ( headers_list() as $line ) {
			[ $name, $value ] = array_map( 'trim', explode( ':', $line, 2 ) + array( '', '' ) );
			if ( Engine::safe_header( $name, $value ) ) {
				$out[] = array( $name, $value );
			}
		}
		return $out;
	}
}
