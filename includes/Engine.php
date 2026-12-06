<?php
/**
 * Motor de cache de páginas sem dependência do WordPress.
 *
 * Usado pelo drop-in advanced-cache.php (antes do WordPress carregar) e pelo
 * plugin. Não chama nenhuma função do WordPress.
 *
 * @package NIBWOZ\Cache
 */

namespace NIBWOZ\Cache;

// phpcs:disable WordPress.WP.AlternativeFunctions -- Esta classe também roda no advanced-cache.php, antes de o WordPress carregar: só há PHP puro (sem WP_Filesystem nem wp_delete_file). As gravações são atômicas (temporário + rename).

defined( 'ABSPATH' ) || exit;

final class Engine {

	public const FORMAT            = 1;
	public const MAX_SEGMENTS      = 32;
	public const MAX_SEGMENT_BYTES = 150;
	public const FILE_SLASH        = 'index.html';
	public const FILE_NO_SLASH     = 'index-ns.html';
	private const MAX_HEADER_LINE  = 16384;

	/** Prefixos de cookies que indicam sessão ou personalização. */
	private const SESSION_COOKIES = array(
		'wordpress_',
		'wp-postpass_',
		'comment_author_',
		'wp_woocommerce_session_',
		'woocommerce_items_in_cart',
		'woocommerce_cart_hash',
		'edd_items_in_cart',
		'wp-resetpass-',
	);

	/** Cookies com prefixo de sessão que não identificam visitante. */
	private const HARMLESS_COOKIES = array( 'wordpress_test_cookie' );

	/** Cabeçalhos repetidos na resposta servida do cache. */
	public const REPLAY_HEADERS = array(
		'link',
		'x-robots-tag',
		'content-language',
		'content-security-policy',
		'x-frame-options',
		'x-content-type-options',
		'referrer-policy',
		'permissions-policy',
		'strict-transport-security',
		'cross-origin-opener-policy',
		'cross-origin-embedder-policy',
		'cross-origin-resource-policy',
	);

	private array $config;

	public function __construct( array $config ) {
		$this->config = $config + array(
			'enabled'   => false,
			'host'      => '',
			'root'      => '',
			'ttl'       => 36000,
			'exclude'   => array(), // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- chave de configuração do cache, não é consulta WP_Query.
			'cookies'   => array(),
			'rest'      => 'wp-json',
			'dir_mode'  => 0755,
			'file_mode' => 0644,
		);
	}

	/**
	 * Lê a configuração JSON gravada pelo plugin.
	 */
	public static function load_config( string $file ): ?array {
		if ( ! is_file( $file ) || ! is_readable( $file ) ) {
			return null;
		}
		$raw = file_get_contents( $file, false, null, 0, 262144 );
		if ( false === $raw ) {
			return null;
		}
		$config = json_decode( $raw, true );
		if ( ! is_array( $config ) || empty( $config['root'] ) || empty( $config['host'] ) ) {
			return null;
		}
		return $config;
	}

	/**
	 * Ponto de entrada da entrega antecipada. Em qualquer dúvida, retorna e o
	 * WordPress segue normalmente.
	 */
	public static function boot( string $config_file, string $layer ): void {
		$config = self::load_config( $config_file );
		if ( null === $config || empty( $config['enabled'] ) ) {
			return;
		}
		$engine = new self( $config );
		$target = $engine->request_target( $_SERVER, $_COOKIE );
		if ( ! $target['ok'] ) {
			return;
		}
		$engine->serve( $target['file'], $layer, 'HEAD' === ( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- comparação estrita com literal.
	}

	public function config( string $key ) {
		return $this->config[ $key ] ?? null;
	}

	public function pages_root(): string {
		return rtrim( $this->config['root'], '/\\' ) . '/pages';
	}

	public function trash_root(): string {
		return rtrim( $this->config['root'], '/\\' ) . '/trash';
	}

	/**
	 * Decide se a requisição pode usar o cache e calcula o arquivo.
	 *
	 * @return array{ok:bool,reason:string,file?:string,dir?:string}
	 */
	public function request_target( array $server, array $cookies ): array {
		$method = strtoupper( (string) ( $server['REQUEST_METHOD'] ?? '' ) );
		if ( 'GET' !== $method && 'HEAD' !== $method ) {
			return self::no( 'method' );
		}
		if ( ! empty( $server['HTTP_AUTHORIZATION'] ) || ! empty( $server['REDIRECT_HTTP_AUTHORIZATION'] ) || isset( $server['PHP_AUTH_USER'] ) ) {
			return self::no( 'http-auth' );
		}
		$uri = (string) ( $server['REQUEST_URI'] ?? '' );
		if ( '' === $uri || '/' !== $uri[0] ) {
			return self::no( 'uri' );
		}
		$hash = strpos( $uri, '#' );
		if ( false !== $hash ) {
			$uri = substr( $uri, 0, $hash );
		}
		$query_at = strpos( $uri, '?' );
		$path     = false === $query_at ? $uri : substr( $uri, 0, $query_at );
		if ( false !== $query_at && '' !== substr( $uri, $query_at + 1 ) ) {
			return self::no( 'query-string' );
		}
		$cookie = $this->session_cookie( $cookies );
		if ( null !== $cookie ) {
			return self::no( 'cookie' );
		}
		$host = strtolower( (string) ( $server['HTTP_HOST'] ?? '' ) );
		if ( '' === $host || $host !== strtolower( (string) $this->config['host'] ) ) {
			return self::no( 'host' );
		}
		$excluded = $this->excluded_path( $path );
		if ( null !== $excluded ) {
			return self::no( $excluded );
		}
		$dir = $this->dir_for( $host, self::is_https( $server ) ? 'https' : 'http', $path );
		if ( null === $dir ) {
			return self::no( 'path' );
		}
		$file = $dir . '/' . ( str_ends_with( $path, '/' ) ? self::FILE_SLASH : self::FILE_NO_SLASH );
		return array(
			'ok'     => true,
			'reason' => '',
			'file'   => $file,
			'dir'    => $dir,
		);
	}

	private static function no( string $reason ): array {
		return array(
			'ok'     => false,
			'reason' => $reason,
		);
	}

	public static function is_https( array $server ): bool {
		if ( isset( $server['HTTPS'] ) ) {
			$https = strtolower( (string) $server['HTTPS'] );
			if ( 'on' === $https || '1' === $https ) {
				return true;
			}
		}
		return isset( $server['SERVER_PORT'] ) && '443' === (string) $server['SERVER_PORT'];
	}

	private function session_cookie( array $cookies ): ?string {
		$prefixes = array_merge( self::SESSION_COOKIES, array_values( (array) $this->config['cookies'] ) );
		foreach ( array_keys( $cookies ) as $name ) {
			$name = (string) $name;
			if ( in_array( $name, self::HARMLESS_COOKIES, true ) ) {
				continue;
			}
			foreach ( $prefixes as $prefix ) {
				if ( '' !== $prefix && str_starts_with( $name, (string) $prefix ) ) {
					return $name;
				}
			}
		}
		return null;
	}

	/**
	 * Retorna o motivo da exclusão ou null.
	 */
	public function excluded_path( string $path ): ?string {
		$lower = strtolower( rawurldecode( $path ) );
		if ( str_contains( $lower, '/wp-admin' ) || str_contains( $lower, '.php' ) ) {
			return 'system-path';
		}
		$rest = '/' . trim( (string) $this->config['rest'], '/' ) . '/';
		if ( '//' !== $rest && ( str_starts_with( $lower . '/', $rest ) || str_contains( $lower, $rest ) ) ) {
			return 'rest';
		}
		$decoded = strtolower( rawurldecode( $path ) );
		foreach ( (array) $this->config['exclude'] as $pattern ) {
			if ( self::pattern_matches( strtolower( rawurldecode( (string) $pattern ) ), $decoded ) ) {
				return 'excluded';
			}
		}
		return null;
	}

	/**
	 * Padrão começa com "/". Sem "*", compara prefixo; com "*", o asterisco
	 * representa qualquer sequência e o padrão precisa casar com o caminho todo.
	 */
	public static function pattern_matches( string $pattern, string $path ): bool {
		if ( '' === $pattern || '/' !== $pattern[0] ) {
			return false;
		}
		if ( ! str_contains( $pattern, '*' ) ) {
			return str_starts_with( $path, $pattern );
		}
		$regex = '#^' . str_replace( '\*', '.*', preg_quote( $pattern, '#' ) ) . '$#';
		return 1 === preg_match( $regex, $path );
	}

	/**
	 * Converte host, protocolo e caminho em diretório seguro dentro do cache.
	 */
	public function dir_for( string $host, string $scheme, string $path ): ?string {
		if ( 1 !== preg_match( '/^[a-z0-9.-]+(?::[0-9]{1,5})?$/', $host ) || ! in_array( $scheme, array( 'http', 'https' ), true ) ) {
			return null;
		}
		$segments = self::segments( $path );
		if ( null === $segments ) {
			return null;
		}
		$dir = $this->pages_root() . '/' . str_replace( ':', '_', $host ) . '/' . $scheme;
		foreach ( $segments as $segment ) {
			$dir .= '/' . $segment;
		}
		return $dir;
	}

	/**
	 * Normaliza o caminho em segmentos seguros para nomes de pasta.
	 *
	 * @return string[]|null
	 */
	public static function segments( string $path ): ?array {
		if ( '' === $path || '/' !== $path[0] || str_contains( $path, '\\' ) ) {
			return null;
		}
		$trimmed = substr( $path, 1 );
		if ( str_ends_with( $trimmed, '/' ) ) {
			$trimmed = substr( $trimmed, 0, -1 );
		}
		if ( '' === $trimmed ) {
			return array();
		}
		$parts = explode( '/', $trimmed );
		if ( count( $parts ) > self::MAX_SEGMENTS ) {
			return null;
		}
		$out = array();
		foreach ( $parts as $part ) {
			if ( '' === $part ) {
				return null;
			}
			$decoded = rawurldecode( $part );
			if ( '' === $decoded || '.' === $decoded[0] || str_contains( $decoded, '/' ) || str_contains( $decoded, '\\' ) || str_contains( $decoded, "\0" ) ) {
				return null;
			}
			if ( 1 !== preg_match( '//u', $decoded ) || 1 === preg_match( '/[\x00-\x1F\x7F]/', $decoded ) ) {
				return null;
			}
			$encoded = rawurlencode( $decoded );
			if ( strlen( $encoded ) > self::MAX_SEGMENT_BYTES ) {
				return null;
			}
			$out[] = $encoded;
		}
		return $out;
	}

	/**
	 * Lê e valida o cabeçalho de um arquivo de página.
	 *
	 * @return array{meta:array,offset:int}|null
	 */
	public function read_meta( string $file, bool $allow_expired = false ): ?array {
		$handle = @fopen( $file, 'rb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- ausência de arquivo é caso normal.
		if ( false === $handle ) {
			return null;
		}
		$result = $this->meta_from_handle( $handle, $allow_expired );
		fclose( $handle );
		return $result;
	}

	/**
	 * @param resource $handle
	 */
	private function meta_from_handle( $handle, bool $allow_expired ): ?array {
		$line = fgets( $handle, self::MAX_HEADER_LINE );
		if ( false === $line || ! str_ends_with( $line, "\n" ) ) {
			return null;
		}
		$meta = json_decode( $line, true );
		if ( ! is_array( $meta ) || self::FORMAT !== ( $meta['v'] ?? null ) || ! isset( $meta['exp'], $meta['len'], $meta['type'] ) ) {
			return null;
		}
		if ( ! $allow_expired && (int) $meta['exp'] <= time() ) {
			return null;
		}
		$stat = fstat( $handle );
		if ( false === $stat || (int) $stat['size'] - strlen( $line ) !== (int) $meta['len'] ) {
			return null;
		}
		if ( 1 !== preg_match( '#^text/html(?:;\s*charset=[A-Za-z0-9._-]+)?$#', (string) $meta['type'] ) ) {
			return null;
		}
		return array(
			'meta'   => $meta,
			'offset' => strlen( $line ),
		);
	}

	/**
	 * Envia o arquivo e encerra. Retorna false se não puder servir.
	 */
	public function serve( string $file, string $layer, bool $head_only = false ): bool {
		$handle = @fopen( $file, 'rb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- MISS é caso normal.
		if ( false === $handle ) {
			return false;
		}
		$info = $this->meta_from_handle( $handle, false );
		if ( null === $info || headers_sent() ) {
			fclose( $handle );
			return false;
		}
		$meta = $info['meta'];
		header( 'Content-Type: ' . $meta['type'] );
		foreach ( (array) ( $meta['h'] ?? array() ) as $header ) {
			if ( is_array( $header ) && 2 === count( $header ) && self::safe_header( (string) $header[0], (string) $header[1] ) ) {
				header( $header[0] . ': ' . $header[1], false );
			}
		}
		header( 'Last-Modified: ' . gmdate( 'D, d M Y H:i:s', (int) $meta['t'] ) . ' GMT' );
		header( 'Cache-Control: no-cache' );
		header( 'X-NWZ-Cache: HIT; layer=' . ( 'early' === $layer ? 'early' : 'plugin' ) );
		header( 'Content-Length: ' . (int) $meta['len'] );
		if ( ! $head_only ) {
			fpassthru( $handle );
		}
		fclose( $handle );
		exit;
	}

	public static function safe_header( string $name, string $value ): bool {
		return in_array( strtolower( $name ), self::REPLAY_HEADERS, true )
			&& 1 !== preg_match( '/[\r\n\0]/', $name . $value )
			&& strlen( $value ) < 8192;
	}

	/**
	 * Grava a página de forma atômica.
	 */
	public function store( string $file, string $html, array $meta ): bool {
		$dir = dirname( $file );
		if ( ! $this->inside_root( $dir ) || ! $this->ensure_dir( $dir ) ) {
			return false;
		}
		$meta = array(
			'v'    => self::FORMAT,
			't'    => time(),
			'exp'  => time() + max( 60, (int) $this->config['ttl'] ),
			'len'  => strlen( $html ),
		) + $meta;
		$line = json_encode( $meta, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		if ( false === $line || strlen( $line ) >= self::MAX_HEADER_LINE - 1 || str_contains( $line, "\n" ) ) {
			return false;
		}
		$temp   = $dir . '/.tmp-' . bin2hex( random_bytes( 8 ) );
		$handle = @fopen( $temp, 'xb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- falha é tratada.
		if ( false === $handle ) {
			return false;
		}
		$ok = false !== fwrite( $handle, $line . "\n" ) && false !== fwrite( $handle, $html ) && fflush( $handle );
		fclose( $handle );
		if ( $ok ) {
			@chmod( $temp, (int) $this->config['file_mode'] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			$ok = @rename( $temp, $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}
		if ( ! $ok ) {
			@unlink( $temp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}
		return $ok;
	}

	public function inside_root( string $path ): bool {
		$root = rtrim( str_replace( '\\', '/', (string) $this->config['root'] ), '/' ) . '/';
		$path = str_replace( '\\', '/', $path );
		return str_starts_with( $path . '/', $root ) && ! str_contains( $path, '/../' ) && ! str_ends_with( $path, '/..' );
	}

	public function ensure_dir( string $dir ): bool {
		if ( is_dir( $dir ) ) {
			return true;
		}
		$mode = (int) $this->config['dir_mode'];
		$ok   = @mkdir( $dir, $mode, true ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- corrida entre processos é tratada abaixo.
		return $ok || is_dir( $dir );
	}

	/**
	 * Remove a página exata nas duas variantes de barra final.
	 */
	public function purge_dir_pages( string $dir ): int {
		if ( ! $this->inside_root( $dir ) ) {
			return 0;
		}
		$this->mark_purged( $dir );
		$count = 0;
		foreach ( array( self::FILE_SLASH, self::FILE_NO_SLASH ) as $name ) {
			if ( is_file( $dir . '/' . $name ) && @unlink( $dir . '/' . $name ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
				++$count;
			}
		}
		return $count;
	}

	/**
	 * Move uma pasta inteira para a lixeira. A remoção física acontece em lotes.
	 */
	public function move_to_trash( string $dir ): bool {
		if ( ! is_dir( $dir ) || ! $this->inside_root( $dir ) || ! $this->ensure_dir( $this->trash_root() ) ) {
			return false;
		}
		$target = $this->trash_root() . '/' . gmdate( 'YmdHis' ) . '-' . bin2hex( random_bytes( 6 ) );
		$moved  = @rename( $dir, $target ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( $moved ) {
			$this->mark_purged( $dir );
		}
		return $moved;
	}

	/**
	 * Apaga arquivos do próprio plugin em lotes, respeitando um prazo.
	 *
	 * @return bool true quando terminou tudo.
	 */
	public function delete_tree( string $dir, float $deadline ): bool {
		if ( ! is_dir( $dir ) || ! $this->inside_root( $dir ) ) {
			return true;
		}
		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ( $iterator as $item ) {
			if ( microtime( true ) > $deadline ) {
				return false;
			}
			$path = $item->getPathname();
			if ( $item->isDir() && ! $item->isLink() ) {
				@rmdir( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- só remove se vazia.
			} elseif ( self::owned_file( $item->getFilename() ) ) {
				@unlink( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			}
		}
		@rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- arquivos de terceiros impedem a remoção e são preservados.
		return true;
	}

	public const PURGE_MARKER = '.purged';

	public static function owned_file( string $name ): bool {
		return self::FILE_SLASH === $name || self::FILE_NO_SLASH === $name || self::PURGE_MARKER === $name || str_starts_with( $name, '.tmp-' );
	}

	/**
	 * Registra o instante de uma limpeza na pasta (lido por gerações em andamento).
	 */
	public function mark_purged( string $dir ): void {
		if ( $this->inside_root( $dir ) && $this->ensure_dir( $dir ) ) {
			@file_put_contents( $dir . '/' . self::PURGE_MARKER, sprintf( '%.6F', microtime( true ) ), LOCK_EX ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}
	}

	/**
	 * Indica se a pasta ou alguma pasta acima dela foi limpa depois do instante informado.
	 */
	public function purged_since( string $dir, float $since ): bool {
		$stop = rtrim( str_replace( '\\', '/', $this->pages_root() ), '/' );
		$dir  = rtrim( str_replace( '\\', '/', $dir ), '/' );
		for ( $depth = 0; $depth <= self::MAX_SEGMENTS + 3 && strlen( $dir ) >= strlen( $stop ); $depth++ ) {
			$marker = $dir . '/' . self::PURGE_MARKER;
			if ( is_file( $marker ) && (float) file_get_contents( $marker ) >= $since ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
				return true;
			}
			if ( $dir === $stop ) {
				break;
			}
			$dir = dirname( $dir );
		}
		return false;
	}
}
