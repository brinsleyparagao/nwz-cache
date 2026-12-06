<?php
/**
 * Pré-carregamento por sitemap: descoberta, fila persistente e worker em fatias.
 *
 * @package NIBWOZ\Cache
 */

namespace NIBWOZ\Cache;

use WpOrg\Requests\Requests;

defined( 'ABSPATH' ) || exit;

final class Preload {

	public const STATE_OPTION = 'nwzc_preload';
	public const LOCK_OPTION  = 'nwzc_preload_lock';
	public const TICK         = 'nwzc_preload_tick';
	public const DAILY        = 'nwzc_preload_daily'; // Nome mantido por compatibilidade: é o evento da repetição automática.
	public const SIX_HOURS    = 'nwzc_six_hours';

	/** Opção de repetição => recorrência do WP-Cron. */
	public const RECURRENCES = array(
		'6h'     => self::SIX_HOURS,
		'12h'    => 'twicedaily',
		'daily'  => 'daily',
		'weekly' => 'weekly',
	);
	public const DB_VERSION   = '1';
	private const MAX_DOCS    = 50;
	private const MAX_DEPTH   = 3;
	private const MAX_BYTES   = 10 * MB_IN_BYTES;
	private const MAX_TRIES   = 2;
	private const ACTIVE      = array( 'discovering', 'running' );

	public static function register(): void {
		add_action( self::TICK, array( self::class, 'tick' ) );
		add_action( self::DAILY, array( self::class, 'scheduled_start' ) );
		add_filter( 'cron_schedules', array( self::class, 'cron_schedules' ) ); // phpcs:ignore WordPress.WP.CronInterval.CronSchedulesInterval -- intervalo de 6 horas.
		add_action( 'wp_ajax_nopriv_nwzc_preload_kick', array( self::class, 'kick' ) );
		add_action( 'wp_ajax_nwzc_preload_kick', array( self::class, 'kick' ) );
	}

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'nwzc_queue';
	}

	public static function install_table(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset = $wpdb->get_charset_collate();
		$table   = self::table();
		dbDelta(
			"CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			url varchar(2000) NOT NULL,
			url_hash char(40) NOT NULL,
			status varchar(20) NOT NULL DEFAULT 'pending',
			attempts tinyint(3) unsigned NOT NULL DEFAULT 0,
			result varchar(60) NOT NULL DEFAULT '',
			updated_at bigint(20) unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			UNIQUE KEY url_hash (url_hash),
			KEY status (status)
			) {$charset};"
		);
		update_option( 'nwzc_db_version', self::DB_VERSION, false );
	}

	public static function drop_table(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', self::table() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.DirectDatabaseQuery.SchemaChange -- tabela própria do plugin, removida na desinstalação.
	}

	public static function state(): array {
		$state = get_option( self::STATE_OPTION, array() );
		$state = is_array( $state ) ? $state : array();
		return $state + array(
			'status'   => 'idle',
			'counters' => self::empty_counters(),
			'reasons'  => array(),
			'errors'   => array(),
			'docs'     => array(),
			'detected' => array(),
		);
	}

	private static function save( array $state ): void {
		update_option( self::STATE_OPTION, $state, false );
	}

	private static function empty_counters(): array {
		return array(
			'total'     => 0,
			'processed' => 0,
			'warmed'    => 0,
			'cached'    => 0,
			'skipped'   => 0,
			'failed'    => 0,
		);
	}

	/**
	 * Fontes a usar: as configuradas ou as detectadas.
	 */
	/**
	 * Intervalo de 6 horas para a repetição automática.
	 *
	 * @param array $schedules Intervalos registrados.
	 */
	public static function cron_schedules( $schedules ): array {
		$schedules = is_array( $schedules ) ? $schedules : array();
		if ( ! isset( $schedules[ self::SIX_HOURS ] ) ) {
			$schedules[ self::SIX_HOURS ] = array(
				'interval' => 6 * HOUR_IN_SECONDS,
				'display'  => __( 'Every 6 hours', 'nibwoz-cache' ),
			);
		}
		return $schedules;
	}

	/**
	 * Recorrência do WP-Cron desejada agora, ou null quando a repetição não deve existir.
	 */
	public static function recurrence(): ?string {
		$choice = (string) Settings::get( 'preload_schedule' );
		return self::enabled() && isset( self::RECURRENCES[ $choice ] ) ? self::RECURRENCES[ $choice ] : null;
	}

	public static function enabled(): bool {
		return (bool) Settings::get( 'preload_enabled' );
	}

	/**
	 * Fontes da execução: manuais; senão os sitemaps detectados escolhidos; senão todos os detectados.
	 */
	public static function sources(): array {
		$configured = (array) Settings::get( 'preload_sources' );
		if ( ! empty( $configured ) ) {
			return $configured;
		}
		$state    = self::state();
		$detected = ! empty( $state['detected'] ) ? $state['detected'] : self::detect();
		$selected = (array) Settings::get( 'preload_selected' );
		if ( empty( $selected ) ) {
			return $detected;
		}
		return array_values( array_intersect( $detected, $selected ) );
	}

	/**
	 * Detecta sitemaps do próprio site (robots.txt, núcleo, Yoast/Rank Math).
	 */
	public static function detect(): array {
		$found      = array();
		$candidates = array();
		$robots     = self::fetch( home_url( '/robots.txt' ) );
		if ( ! is_wp_error( $robots ) && 200 === $robots['code'] && preg_match_all( '/^\s*sitemap:\s*(\S+)/im', $robots['body'], $m ) ) {
			$candidates = $m[1];
		}
		$candidates = array_merge( $candidates, array( home_url( '/wp-sitemap.xml' ), home_url( '/sitemap_index.xml' ), home_url( '/sitemap.xml' ) ) );
		foreach ( array_unique( $candidates ) as $url ) {
			if ( null === self::own_url( $url ) || count( $found ) >= 5 ) {
				continue;
			}
			$response = self::fetch( $url );
			if ( ! is_wp_error( $response ) && 200 === $response['code'] && 1 === preg_match( '/<(?:[a-z0-9]+:)?(?:sitemapindex|urlset)\b/i', substr( $response['body'], 0, 4096 ) ) ) {
				$found[] = $response['url'];
			}
		}
		$found          = array_values( array_unique( $found ) );
		$state          = self::state();
		$state['detected']    = $found;
		$state['detected_at'] = time();
		self::save( $state );
		return $found;
	}

	/**
	 * Aceita somente URLs http(s) do próprio host, sem credenciais.
	 */
	public static function own_url( string $url ): ?string {
		$parts = wp_parse_url( trim( $url ) );
		if ( empty( $parts['host'] ) || ! in_array( strtolower( $parts['scheme'] ?? '' ), array( 'http', 'https' ), true ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return null;
		}
		$host = strtolower( $parts['host'] ) . ( isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '' );
		if ( $host !== Store::site_host() ) {
			return null;
		}
		return esc_url_raw( trim( $url ), array( 'http', 'https' ) ) ?: null;
	}

	/**
	 * GET com redirecionamentos validados manualmente (mesmo host, até 3).
	 *
	 * @return array{code:int,body:string,url:string,headers:array}|\WP_Error
	 */
	public static function fetch( string $url ) {
		$seen = array();
		for ( $hop = 0; $hop <= 3; $hop++ ) {
			$url = self::own_url( $url );
			if ( null === $url ) {
				return new \WP_Error( 'nwzc_foreign', __( 'Address outside the site refused.', 'nibwoz-cache' ) );
			}
			if ( isset( $seen[ $url ] ) ) {
				return new \WP_Error( 'nwzc_loop', __( 'Redirect loop.', 'nibwoz-cache' ) );
			}
			$seen[ $url ] = true;
			$response     = wp_remote_get(
				$url,
				array(
					'timeout'             => 15,
					'redirection'         => 0,
					'limit_response_size' => self::MAX_BYTES,
					'sslverify'           => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- filtro do núcleo.
					'headers'             => array( 'Accept' => 'application/xml,text/xml,text/plain,text/html' ),
				)
			);
			if ( is_wp_error( $response ) ) {
				return $response;
			}
			$code = (int) wp_remote_retrieve_response_code( $response );
			if ( $code >= 300 && $code < 400 ) {
				$location = (string) wp_remote_retrieve_header( $response, 'location' );
				if ( '' === $location ) {
					return new \WP_Error( 'nwzc_redirect', __( 'Redirect without a destination.', 'nibwoz-cache' ) );
				}
				$url = \WP_Http::make_absolute_url( $location, $url );
				continue;
			}
			return array(
				'code'    => $code,
				'body'    => (string) wp_remote_retrieve_body( $response ),
				'url'     => $url,
				'headers' => wp_remote_retrieve_headers( $response )->getAll(),
			);
		}
		return new \WP_Error( 'nwzc_redirects', __( 'Too many redirects.', 'nibwoz-cache' ) );
	}

	/**
	 * Extrai tipo e endereços de um sitemap. Recusa DTD com entidades.
	 *
	 * @return array{type:string,locs:string[]}|null
	 */
	public static function parse_sitemap( string $xml ): ?array {
		if ( '' === trim( $xml ) || 1 === preg_match( '/<!ENTITY/i', $xml ) ) {
			return null;
		}
		$previous = libxml_use_internal_errors( true );
		$doc      = simplexml_load_string( $xml, 'SimpleXMLElement', LIBXML_NONET | LIBXML_NOCDATA );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		if ( false === $doc ) {
			return null;
		}
		$type = strtolower( $doc->getName() );
		if ( 'sitemapindex' !== $type && 'urlset' !== $type ) {
			return null;
		}
		$locs = array();
		foreach ( (array) $doc->xpath( '/*/*/*[local-name()="loc"]' ) as $loc ) {
			$value = trim( (string) $loc );
			if ( '' !== $value ) {
				$locs[] = $value;
			}
		}
		return array(
			'type' => $type,
			'locs' => $locs,
		);
	}

	/**
	 * @return true|string
	 */
	public static function start( bool $restart = false ) {
		$state = self::state();
		if ( in_array( $state['status'], self::ACTIVE, true ) && ! $restart ) {
			return __( 'Preload is already running.', 'nibwoz-cache' );
		}
		if ( 'paused' === $state['status'] && ! $restart ) {
			return __( 'There is a paused run. Resume, cancel or restart it.', 'nibwoz-cache' );
		}
		if ( ! self::enabled() ) {
			return __( 'Preload is turned off. Turn it on in the Mode section to warm the pages.', 'nibwoz-cache' );
		}
		$sources = self::sources();
		if ( empty( $sources ) ) {
			return empty( Settings::get( 'preload_selected' ) )
				? __( 'No sitemap was found. Enter a source manually.', 'nibwoz-cache' )
				: __( 'The chosen sitemaps were not found now. Detect again and choose another one.', 'nibwoz-cache' );
		}
		$state = self::state();
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', self::table() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- fila própria do plugin, sem cache de objeto.
		$new = array(
			'status'    => 'discovering',
			'run'       => wp_generate_password( 20, false ),
			'started'   => time(),
			'finished'  => 0,
			'docs'      => array_map( static fn( $url ) => array( $url, 0 ), $sources ),
			'docs_seen' => array(),
			'docs_done' => 0,
			'counters'  => self::empty_counters(),
			'reasons'   => array(),
			'errors'    => array(),
			'detected'  => $state['detected'],
			'last'      => $state['last'] ?? null,
		);
		self::save( $new );
		self::schedule( 0 );
		return true;
	}

	public static function scheduled_start(): void {
		if ( null !== self::recurrence() ) {
			self::start();
		}
	}

	/**
	 * @return true|string
	 */
	public static function pause() {
		$state = self::state();
		if ( ! in_array( $state['status'], self::ACTIVE, true ) ) {
			return __( 'There is no active run to pause.', 'nibwoz-cache' );
		}
		$state['resume_to'] = $state['status'];
		$state['status']    = 'paused';
		self::save( $state );
		wp_clear_scheduled_hook( self::TICK );
		return true;
	}

	/**
	 * @return true|string
	 */
	public static function resume() {
		$state = self::state();
		if ( 'paused' !== $state['status'] ) {
			return __( 'There is no paused run.', 'nibwoz-cache' );
		}
		if ( ! self::enabled() ) {
			return __( 'Preload is turned off. Turn it on in the Mode section to warm the pages.', 'nibwoz-cache' );
		}
		$state['status'] = in_array( $state['resume_to'] ?? '', self::ACTIVE, true ) ? $state['resume_to'] : 'running';
		self::save( $state );
		self::schedule( 0 );
		return true;
	}

	/**
	 * @return true|string
	 */
	public static function cancel() {
		$state = self::state();
		if ( ! in_array( $state['status'], array( 'discovering', 'running', 'paused' ), true ) ) {
			return __( 'There is no run to cancel.', 'nibwoz-cache' );
		}
		$state['status']   = 'cancelled';
		$state['finished'] = time();
		self::save( $state );
		wp_clear_scheduled_hook( self::TICK );
		return true;
	}

	/**
	 * Agenda a próxima fatia e tenta dispará-la já por loopback.
	 */
	private static function schedule( int $delay ): void {
		if ( ! wp_next_scheduled( self::TICK ) ) {
			wp_schedule_single_event( time() + max( 0, $delay ) + 60, self::TICK );
		}
		$state = self::state();
		wp_remote_post(
			admin_url( 'admin-ajax.php' ),
			array(
				'timeout'   => 0.01,
				'blocking'  => false,
				'sslverify' => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- filtro do núcleo.
				'body'      => array(
					'action' => 'nwzc_preload_kick',
					'run'    => (string) ( $state['run'] ?? '' ),
				),
			)
		);
	}

	/**
	 * Loopback autenticado pelo identificador aleatório da execução.
	 */
	public static function kick(): void {
		$run   = isset( $_POST['run'] ) ? sanitize_text_field( wp_unslash( $_POST['run'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- autenticado pelo identificador secreto da execução.
		$state = self::state();
		if ( '' === $run || ! isset( $state['run'] ) || ! hash_equals( (string) $state['run'], $run ) ) {
			wp_die( '', '', array( 'response' => 403 ) );
		}
		ignore_user_abort( true );
		self::tick();
		wp_die( '', '', array( 'response' => 200 ) );
	}

	private static function lock(): bool {
		$now = time();
		if ( add_option( self::LOCK_OPTION, $now + 90, '', false ) ) {
			return true;
		}
		$until = (int) get_option( self::LOCK_OPTION );
		if ( $until < $now ) {
			delete_option( self::LOCK_OPTION );
			return add_option( self::LOCK_OPTION, $now + 90, '', false );
		}
		return false;
	}

	private static function unlock(): void {
		delete_option( self::LOCK_OPTION );
	}

	private static function budget(): float {
		$max = (int) ini_get( 'max_execution_time' );
		return (float) ( $max > 0 ? min( 20, max( 5, $max * 0.5 ) ) : 20 );
	}

	/**
	 * Uma fatia de trabalho. Apenas um worker por vez.
	 */
	public static function tick(): void {
		if ( ! self::lock() ) {
			return;
		}
		try {
			$deadline = microtime( true ) + self::budget();
			$state    = self::state();
			if ( ! self::enabled() && in_array( $state['status'], self::ACTIVE, true ) ) {
				$state['status']   = 'cancelled';
				$state['finished'] = time();
				self::save( $state );
				wp_clear_scheduled_hook( self::TICK );
				return;
			}
			if ( 'discovering' === $state['status'] ) {
				$state = self::discover( $state, $deadline );
			}
			if ( 'running' === $state['status'] ) {
				$state = self::work( $state, $deadline );
			}
			$state['last_tick'] = time();
			wp_cache_delete( self::STATE_OPTION, 'options' );
			$fresh = self::state();
			if ( ( $fresh['run'] ?? '' ) !== ( $state['run'] ?? '' ) ) {
				return;
			}
			if ( 'paused' === $fresh['status'] || 'cancelled' === $fresh['status'] ) {
				$fresh['counters'] = $state['counters'];
				$fresh['reasons']  = $state['reasons'];
				$fresh['errors']   = $state['errors'];
				self::save( $fresh );
				return;
			}
			self::save( $state );
		} finally {
			self::unlock();
		}
		if ( in_array( $state['status'], self::ACTIVE, true ) ) {
			self::schedule( 0 );
		}
	}

	private static function discover( array $state, float $deadline ): array {
		global $wpdb;
		$max_urls = (int) Settings::get( 'preload_max_urls' );
		while ( ! empty( $state['docs'] ) && microtime( true ) < $deadline ) {
			[ $url, $depth ] = array_shift( $state['docs'] );
			$key             = sha1( (string) $url );
			if ( isset( $state['docs_seen'][ $key ] ) ) {
				continue;
			}
			$state['docs_seen'][ $key ] = true;
			if ( ++$state['docs_done'] > self::MAX_DOCS ) {
				self::note( $state, (string) $url, __( 'sitemap document limit', 'nibwoz-cache' ) );
				$state['docs'] = array();
				break;
			}
			$response = self::fetch( (string) $url );
			if ( is_wp_error( $response ) || 200 !== $response['code'] ) {
				self::note( $state, (string) $url, is_wp_error( $response ) ? $response->get_error_message() : 'HTTP ' . $response['code'] );
				continue;
			}
			$parsed = self::parse_sitemap( $response['body'] );
			if ( null === $parsed ) {
				self::note( $state, (string) $url, __( 'invalid sitemap or sitemap with XML entities', 'nibwoz-cache' ) );
				continue;
			}
			if ( 'sitemapindex' === $parsed['type'] ) {
				if ( $depth + 1 > self::MAX_DEPTH ) {
					self::note( $state, (string) $url, __( 'maximum index depth', 'nibwoz-cache' ) );
					continue;
				}
				foreach ( $parsed['locs'] as $child ) {
					if ( null !== self::own_url( $child ) ) {
						$state['docs'][] = array( $child, $depth + 1 );
					}
				}
				continue;
			}
			foreach ( $parsed['locs'] as $loc ) {
				if ( (int) $state['counters']['total'] >= $max_urls ) {
					self::note( $state, (string) $url, __( 'URL limit reached', 'nibwoz-cache' ) );
					$state['docs'] = array();
					break;
				}
				$own = self::own_url( $loc );
				if ( null === $own || str_contains( $own, '?' ) ) {
					continue;
				}
				$inserted = $wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (url, url_hash, status, updated_at) VALUES (%s, %s, %s, %d)', self::table(), $own, sha1( $own ), 'pending', time() ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery -- tabela própria.
				if ( $inserted ) {
					++$state['counters']['total'];
				}
			}
		}
		if ( empty( $state['docs'] ) ) {
			$state['status'] = 'running';
			if ( 0 === (int) $state['counters']['total'] ) {
				$state = self::finish( $state );
			}
		}
		return $state;
	}

	private static function work( array $state, float $deadline ): array {
		global $wpdb;
		$concurrency = (int) Settings::get( 'preload_concurrency' );
		$delay       = (int) Settings::get( 'preload_delay_ms' );
		$verify      = apply_filters( 'https_local_ssl_verify', false ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- filtro do núcleo.
		$saved_at = microtime( true );
		while ( microtime( true ) < $deadline ) {
			if ( microtime( true ) - $saved_at >= 3 ) {
				if ( ! self::persist_progress( $state ) ) {
					return $state;
				}
				$saved_at = microtime( true );
			}
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, url, attempts FROM %i WHERE status = 'pending' ORDER BY id ASC LIMIT %d", self::table(), $concurrency ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery
			if ( '' !== $wpdb->last_error ) {
				self::note( $state, '', __( 'queue unavailable in the database', 'nibwoz-cache' ) );
				$state['status']   = 'cancelled';
				$state['finished'] = time();
				return $state;
			}
			if ( empty( $rows ) ) {
				return self::finish( $state );
			}
			$requests = array();
			foreach ( $rows as $row ) {
				$dir  = Store::dir_for_url( $row['url'] );
				$path = (string) wp_parse_url( $row['url'], PHP_URL_PATH );
				$file = null === $dir ? null : $dir . '/' . ( str_ends_with( $path, '/' ) || '' === $path ? Engine::FILE_SLASH : Engine::FILE_NO_SLASH );
				if ( null !== $file && null !== Store::engine()->read_meta( $file ) ) {
					self::mark( $state, $row, 'cached', 'already-cached' );
					continue;
				}
				$requests[ $row['id'] ] = array(
					'url'     => $row['url'],
					'type'    => 'GET',
					'headers' => array( 'Accept' => 'text/html', 'User-Agent' => 'NIBWOZ-Cache-Preload/' . NWZC_VERSION ),
				);
			}
			if ( ! empty( $requests ) ) {
				$responses = Requests::request_multiple(
					$requests,
					array(
						'timeout'          => 15,
						'connect_timeout'  => 10,
						'follow_redirects' => false,
						'verify'           => $verify ? ABSPATH . WPINC . '/certificates/ca-bundle.crt' : false,
					)
				);
				foreach ( $rows as $row ) {
					if ( ! isset( $responses[ $row['id'] ] ) ) {
						continue;
					}
					self::evaluate( $state, $row, $responses[ $row['id'] ] );
				}
			}
			if ( $delay > 0 && microtime( true ) + $delay / 1000 < $deadline ) {
				usleep( $delay * 1000 );
			}
		}
		return $state;
	}

	/**
	 * Grava o progresso no meio da fatia para o monitor. Retorna false se a
	 * execução foi pausada ou cancelada pela interface nesse meio tempo.
	 */
	private static function persist_progress( array $state ): bool {
		wp_cache_delete( self::STATE_OPTION, 'options' );
		$fresh = self::state();
		if ( ! in_array( $fresh['status'], self::ACTIVE, true ) || ( $fresh['run'] ?? '' ) !== ( $state['run'] ?? '' ) ) {
			return false;
		}
		$state['last_tick'] = time();
		self::save( $state );
		return true;
	}

	private static function evaluate( array &$state, array $row, $response ): void {
		if ( $response instanceof \Exception || ! is_object( $response ) || ! isset( $response->status_code ) ) {
			$message = $response instanceof \Exception ? $response->getMessage() : 'sem resposta';
			self::retry_or_fail( $state, $row, substr( $message, 0, 60 ) );
			return;
		}
		$code   = (int) $response->status_code;
		$header = strtolower( (string) ( $response->headers['x-nwz-cache'] ?? '' ) );
		if ( $code >= 500 ) {
			self::retry_or_fail( $state, $row, 'HTTP ' . $code );
			return;
		}
		if ( 200 !== $code ) {
			self::mark( $state, $row, 'skipped', 'HTTP ' . $code );
			return;
		}
		if ( str_starts_with( $header, 'miss; stored=1' ) ) {
			self::mark( $state, $row, 'warmed', 'stored' );
		} elseif ( str_starts_with( $header, 'hit' ) ) {
			self::mark( $state, $row, 'cached', 'already-cached' );
		} elseif ( preg_match( '/reason=([a-z0-9-]+)/', $header, $m ) ) {
			self::mark( $state, $row, 'skipped', $m[1] );
		} else {
			self::mark( $state, $row, 'skipped', '' === $header ? 'sem-cabecalho' : 'not-stored' );
		}
	}

	private static function retry_or_fail( array &$state, array $row, string $reason ): void {
		global $wpdb;
		$attempts = (int) $row['attempts'] + 1;
		if ( $attempts < self::MAX_TRIES ) {
			$wpdb->update( self::table(), array( 'attempts' => $attempts, 'result' => $reason, 'updated_at' => time() ), array( 'id' => (int) $row['id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			return;
		}
		self::mark( $state, $row, 'failed', $reason, $attempts );
		self::note( $state, (string) $row['url'], $reason );
	}

	private static function mark( array &$state, array $row, string $status, string $reason, ?int $attempts = null ): void {
		global $wpdb;
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			self::table(),
			array(
				'status'     => $status,
				'result'     => substr( $reason, 0, 60 ),
				'attempts'   => $attempts ?? (int) $row['attempts'] + 1,
				'updated_at' => time(),
			),
			array( 'id' => (int) $row['id'] )
		);
		++$state['counters']['processed'];
		++$state['counters'][ $status ];
		if ( 'skipped' === $status || 'failed' === $status ) {
			$state['reasons'][ $reason ] = (int) ( $state['reasons'][ $reason ] ?? 0 ) + 1;
		}
	}

	private static function note( array &$state, string $url, string $reason ): void {
		array_unshift(
			$state['errors'],
			array(
				'url'    => esc_url_raw( $url ),
				'reason' => sanitize_text_field( $reason ),
				'time'   => time(),
			)
		);
		$state['errors'] = array_slice( $state['errors'], 0, 20 );
	}

	private static function finish( array $state ): array {
		$state['status']   = 'done';
		$state['finished'] = time();
		$state['last']     = array(
			'started'  => $state['started'],
			'finished' => $state['finished'],
			'counters' => $state['counters'],
		);
		wp_clear_scheduled_hook( self::TICK );
		return $state;
	}

	/**
	 * Resumo para a interface.
	 */
	public static function summary(): array {
		$state = self::state();
		$next  = wp_next_scheduled( self::TICK );
		return array(
			'status'    => $state['status'],
			'counters'  => $state['counters'],
			'reasons'   => $state['reasons'],
			'errors'    => array_slice( $state['errors'], 0, 8 ),
			'started'   => (int) ( $state['started'] ?? 0 ),
			'finished'  => (int) ( $state['finished'] ?? 0 ),
			'last_tick' => (int) ( $state['last_tick'] ?? 0 ),
			'next'      => $next ? (int) $next : 0,
			'daily'     => (int) wp_next_scheduled( self::DAILY ),
			'docs'      => count( $state['docs'] ),
			'detected'  => $state['detected'],
			'enabled'   => self::enabled(),
		);
	}
}
