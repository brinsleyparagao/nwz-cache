<?php
/**
 * Interface administrativa em Ferramentas → NWZ Cache.
 *
 * @package NIBWOZ\Cache
 */

namespace NIBWOZ\Cache;

use NIBWOZ\UI\V1_4_0\Ui;

defined( 'ABSPATH' ) || exit;

require_once NWZC_DIR . 'assets/nibwoz-ui/Ui.php';

final class Admin {

	private const SAVE_VIEWS = array( 'cache', 'optimization', 'preload', 'diagnostics' );

	public const SLUG = 'nibwoz-cache';
	private const CAP = 'manage_options';

	private static string $hook = '';

	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'assets' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( NWZC_FILE ), array( self::class, 'action_links' ) );
		foreach ( array( 'save', 'purge_all', 'purge_url', 'dropin_install', 'dropin_remove', 'wpcache_enable', 'preload', 'critical_remove', 'reset', 'recalculate' ) as $action ) {
			add_action( 'admin_post_nwzc_' . $action, array( self::class, 'handle_' . $action ) );
		}
		add_action( 'wp_ajax_nwzc_status', array( self::class, 'ajax_status' ) );
		add_action( 'wp_ajax_nwzc_critical_generate', array( self::class, 'ajax_critical' ) );
		add_action( 'wp_ajax_nwzc_redis_test', array( self::class, 'ajax_redis' ) );
	}

	public static function views(): array {
		return array(
			'dashboard'    => array( __( 'Home', 'nibwoz-cache' ), 'dashicons-admin-home' ),
			'cache'        => array( __( 'Cache', 'nibwoz-cache' ), 'dashicons-database' ),
			'optimization' => array( __( 'Optimization', 'nibwoz-cache' ), 'dashicons-performance' ),
			'preload'      => array( __( 'Preload', 'nibwoz-cache' ), 'dashicons-update' ),
			'diagnostics'  => array( __( 'Diagnostics', 'nibwoz-cache' ), 'dashicons-heart' ),
			'about'        => array( __( 'About', 'nibwoz-cache' ), 'dashicons-info-outline' ),
		);
	}

	public static function menu(): void {
		self::$hook = (string) add_management_page( __( 'NWZ Cache', 'nibwoz-cache' ), __( 'NWZ Cache', 'nibwoz-cache' ), self::CAP, self::SLUG, array( self::class, 'render' ) );
	}

	public static function url( string $view = 'dashboard', array $args = array() ): string {
		return add_query_arg( array_merge( array( 'page' => self::SLUG, 'view' => $view ), $args ), admin_url( 'tools.php' ) );
	}

	public static function action_links( array $links ): array {
		array_unshift( $links, '<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Settings', 'nibwoz-cache' ) . '</a>' );
		return $links;
	}

	public static function assets( string $hook ): void {
		if ( $hook !== self::$hook ) {
			return;
		}
		$ui = Ui::enqueue( 'nwzc', NWZC_URL . 'assets/nibwoz-ui/' );
		wp_enqueue_style( 'nwzc-admin', NWZC_URL . 'assets/admin.css', array( $ui ), NWZC_VERSION );
		wp_enqueue_script( 'nwzc-admin', NWZC_URL . 'assets/admin.js', array(), NWZC_VERSION, array( 'in_footer' => true ) );
		wp_localize_script(
			'nwzc-admin',
			'nwzcAdmin',
			array(
				'ajax'  => admin_url( 'admin-ajax.php' ),
				'nonce' => wp_create_nonce( 'nwzc_ajax' ),
				'i18n'  => array(
					'generating' => __( 'Generating critical CSS. This can take up to 30 seconds…', 'nibwoz-cache' ),
					'testing'    => __( 'Testing connection…', 'nibwoz-cache' ),
					'failed'     => __( 'The request failed. Reload the page and try again.', 'nibwoz-cache' ),
					'copied'     => __( 'Example copied.', 'nibwoz-cache' ),
					'status'     => self::preload_labels(),
					'reasons'    => self::reason_labels(),
					'never'      => __( 'Never', 'nibwoz-cache' ),
					'none'       => __( 'None', 'nibwoz-cache' ),
					'of'         => __( 'of', 'nibwoz-cache' ),
				),
			)
		);
	}

	/* ------------------------------------------------------------------ */
	/* Ações                                                              */
	/* ------------------------------------------------------------------ */

	private static function guard( string $action ): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You are not allowed to perform this action.', 'nibwoz-cache' ), 403 );
		}
		check_admin_referer( 'nwzc_' . $action );
	}

	private static function view_from_request(): string {
		$view = isset( $_POST['nwzc_view'] ) ? sanitize_key( wp_unslash( $_POST['nwzc_view'] ) ) : 'dashboard'; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verificado em guard().
		return array_key_exists( $view, self::views() ) ? $view : 'dashboard';
	}

	/**
	 * Palavra digitada para confirmar a restauração; traduzível (RESTAURAR em pt_BR).
	 */
	private static function confirm_word(): string {
		return _x( 'RESET', 'word typed to confirm restoring the default settings', 'nibwoz-cache' );
	}

	private static function done( string $type, $messages, ?string $view = null ): void {
		set_transient( 'nwzc_notice_' . get_current_user_id(), array( 'type' => $type, 'messages' => (array) $messages ), 120 );
		wp_safe_redirect( self::url( $view ?? self::view_from_request() ) );
		exit;
	}

	public static function handle_save(): void {
		self::guard( 'save' );
		$started = microtime( true );
		$section = isset( $_POST['nwzc_section'] ) ? sanitize_key( wp_unslash( $_POST['nwzc_section'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verificado em guard().
		if ( ! in_array( $section, array( 'cache', 'optimization', 'preload', 'diagnostics', 'uninstall' ), true ) ) {
			self::done( 'error', __( 'Invalid section.', 'nibwoz-cache' ) );
		}
		$input  = isset( $_POST['nwzc'] ) && is_array( $_POST['nwzc'] ) ? wp_unslash( $_POST['nwzc'] ) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- validado campo a campo em Settings::sanitize_section().
		$before = Settings::all();
		$result = Settings::sanitize_section( $section, $input );
		if ( 'preload' === $section && ! empty( $input['preload_selection_shown'] ) && empty( $result['values']['preload_selected'] ) ) {
			unset( $result['values']['preload_selected'] );
			$result['errors'][] = __( 'Choose at least one sitemap for preloading. The previous choice was kept.', 'nibwoz-cache' );
		}
		Settings::save( $result['values'] );
		$after = Settings::all();
		$notes = array( __( 'Settings saved.', 'nibwoz-cache' ) );
		if ( ! Store::write_runtime_config() ) {
			$notes[] = __( 'Warning: the early delivery configuration could not be written. The cache keeps working through the PHP layer.', 'nibwoz-cache' );
		}
		Plugin::sync_schedules();
		if ( $before['preload_enabled'] && ! $after['preload_enabled'] ) {
			if ( true === Preload::cancel() ) {
				$notes[] = __( 'The running job was cancelled.', 'nibwoz-cache' );
			}
			$notes[] = __( 'Preload turned off: pages enter the cache when the first visitor opens each one.', 'nibwoz-cache' );
		}
		if ( 'preload' === $section && isset( $_POST['nwzc_also'] ) && 'detect' === sanitize_key( wp_unslash( $_POST['nwzc_also'] ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verificado em guard().
			$found = Preload::detect();
			/* translators: %d: number of sitemaps. */
			$notes[] = empty( $found ) ? __( 'No sitemap found.', 'nibwoz-cache' ) : sprintf( _n( '%d sitemap found.', '%d sitemaps found.', count( $found ), 'nibwoz-cache' ), count( $found ) );
		}
		$public_keys = array( 'cache_enabled', 'exclude_paths', 'exclude_cookies', 'html_minify', 'html_comments', 'css_minify', 'css_concat', 'css_exclude', 'js_minify', 'js_concat', 'js_exclude', 'js_defer', 'js_delay', 'js_delay_timeout', 'preload_fonts', 'preload_images', 'lazy_threshold', 'lazy_html', 'critical_enabled' );
		foreach ( $public_keys as $key ) {
			if ( $before[ $key ] !== $after[ $key ] ) {
				Store::purge_all( __( 'setting that changes the public output', 'nibwoz-cache' ) );
				$notes[] = __( 'The cache was cleared because the change affects the delivered pages.', 'nibwoz-cache' );
				break;
			}
		}
		$state              = Store::state();
		$state['last_save'] = array(
			'time' => time(),
			'ms'   => (int) round( ( microtime( true ) - $started ) * 1000 ),
		);
		Store::save_state( $state );
		self::done( empty( $result['errors'] ) ? 'success' : 'warning', array_merge( $notes, $result['errors'] ) );
	}

	public static function handle_purge_all(): void {
		self::guard( 'purge_all' );
		$ok = Store::purge_all( __( 'manual purge', 'nibwoz-cache' ) );
		self::done( $ok ? 'success' : 'error', $ok ? __( 'Cache cleared. Pages will be generated again on the next visits; old files are removed in the background.', 'nibwoz-cache' ) : __( 'The pages folder could not be moved. Check the permissions of wp-content/cache.', 'nibwoz-cache' ) );
	}

	public static function handle_purge_url(): void {
		self::guard( 'purge_url' );
		$url = isset( $_POST['nwzc_url'] ) ? esc_url_raw( wp_unslash( $_POST['nwzc_url'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verificado em guard().
		if ( '' === $url || null === Store::dir_for_url( $url ) ) {
			self::done( 'error', __( 'Enter a full address of this site.', 'nibwoz-cache' ) );
		}
		$count = Store::purge_url( $url );
		/* translators: %d: number of files. */
		self::done( 'success', 0 === $count ? __( 'That address was not in the cache.', 'nibwoz-cache' ) : sprintf( _n( '%d file removed.', '%d files removed.', $count, 'nibwoz-cache' ), $count ) );
	}

	public static function handle_dropin_install(): void {
		self::guard( 'dropin_install' );
		$result = DropIn::install();
		self::done( true === $result ? 'success' : 'error', true === $result ? __( 'advanced-cache.php installed and verified.', 'nibwoz-cache' ) : $result );
	}

	public static function handle_dropin_remove(): void {
		self::guard( 'dropin_remove' );
		$ok = DropIn::remove();
		self::done( $ok ? 'success' : 'error', $ok ? __( 'Drop-in removed. The cache keeps working through the plugin\'s PHP layer.', 'nibwoz-cache' ) : __( 'The file does not belong to NIBWOZ Cache or could not be removed.', 'nibwoz-cache' ) );
	}

	public static function handle_wpcache_enable(): void {
		self::guard( 'wpcache_enable' );
		$result = WpConfig::enable();
		self::done( true === $result ? 'success' : 'error', true === $result ? __( 'WP_CACHE set to true in wp-config.php. A protected backup was created.', 'nibwoz-cache' ) : $result );
	}

	public static function handle_preload(): void {
		self::guard( 'preload' );
		$op = isset( $_POST['nwzc_op'] ) ? sanitize_key( wp_unslash( $_POST['nwzc_op'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verificado em guard().
		switch ( $op ) {
			case 'start':
				$result = Preload::start();
				$ok     = __( 'Preload started. It keeps running even with this screen closed.', 'nibwoz-cache' );
				break;
			case 'restart':
				$result = Preload::start( true );
				$ok     = __( 'Preload restarted from scratch.', 'nibwoz-cache' );
				break;
			case 'pause':
				$result = Preload::pause();
				$ok     = __( 'Preload paused.', 'nibwoz-cache' );
				break;
			case 'resume':
				$result = Preload::resume();
				$ok     = __( 'Preload resumed.', 'nibwoz-cache' );
				break;
			case 'cancel':
				$result = Preload::cancel();
				$ok     = __( 'Preload cancelled.', 'nibwoz-cache' );
				break;
			case 'detect':
				$found  = Preload::detect();
				$result = true;
				/* translators: %d: number of sitemaps. */
				$ok = empty( $found ) ? __( 'No sitemap found.', 'nibwoz-cache' ) : sprintf( _n( '%d sitemap found.', '%d sitemaps found.', count( $found ), 'nibwoz-cache' ), count( $found ) );
				break;
			default:
				$result = __( 'Invalid action.', 'nibwoz-cache' );
				$ok     = '';
		}
		self::done( true === $result ? 'success' : 'error', true === $result ? $ok : $result, 'preload' );
	}

	public static function handle_critical_remove(): void {
		self::guard( 'critical_remove' );
		Critical::remove();
		self::done( 'success', __( 'Critical CSS result removed. The home page loads its stylesheets normally again.', 'nibwoz-cache' ), 'optimization' );
	}

	public static function handle_reset(): void {
		self::guard( 'reset' );
		$confirm = isset( $_POST['nwzc_confirm'] ) ? sanitize_text_field( wp_unslash( $_POST['nwzc_confirm'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verificado em guard().
		if ( self::confirm_word() !== $confirm ) {
			/* translators: %s: confirmation word. */
			self::done( 'error', sprintf( __( 'Type %s to confirm.', 'nibwoz-cache' ), self::confirm_word() ), 'about' );
		}
		Settings::reset();
		Store::write_runtime_config();
		Plugin::sync_schedules();
		Store::purge_all( __( 'restore of the default settings', 'nibwoz-cache' ) );
		self::done( 'success', __( 'Default settings restored and cache cleared. Drop-in, WP_CACHE and the preload queue were not changed.', 'nibwoz-cache' ), 'about' );
	}

	public static function handle_recalculate(): void {
		self::guard( 'recalculate' );
		$report = Store::maintenance( 10.0 );
		self::done( $report['scan_done'] ? 'success' : 'warning', $report['scan_done'] ? __( 'Metrics recalculated.', 'nibwoz-cache' ) : __( 'The count did not finish within the time limit; the numbers are partial.', 'nibwoz-cache' ), 'dashboard' );
	}

	private static function ajax_guard(): void {
		if ( ! current_user_can( self::CAP ) || ! check_ajax_referer( 'nwzc_ajax', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Session expired or not allowed.', 'nibwoz-cache' ) ), 403 );
		}
	}

	public static function ajax_status(): void {
		self::ajax_guard();
		wp_send_json_success( Preload::summary() );
	}

	public static function ajax_critical(): void {
		self::ajax_guard();
		$result = Critical::generate();
		if ( $result['ok'] ) {
			// A tela recarrega para mostrar o resultado; a confirmação aparece como aviso temporário depois do recarregamento.
			set_transient( 'nwzc_notice_' . get_current_user_id(), array( 'type' => 'success', 'messages' => array( $result['message'] ) ), 120 );
			wp_send_json_success( $result );
		}
		wp_send_json_error( $result );
	}

	public static function ajax_redis(): void {
		self::ajax_guard();
		$result = Diagnostics::redis_ping();
		$result['ok'] ? wp_send_json_success( $result ) : wp_send_json_error( $result );
	}

	/* ------------------------------------------------------------------ */
	/* Componentes                                                        */
	/* ------------------------------------------------------------------ */

	private static function action_form( string $action, string $label, array $args = array() ): void {
		$class   = $args['class'] ?? 'button';
		$view    = $args['view'] ?? ( isset( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : 'dashboard' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- só navegação.
		$confirm = $args['confirm'] ?? '';
		echo '<form class="nwz-inline-form" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( 'nwzc_' . $action ) . '">';
		echo '<input type="hidden" name="nwzc_view" value="' . esc_attr( $view ) . '">';
		foreach ( (array) ( $args['fields'] ?? array() ) as $name => $value ) {
			echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '">';
		}
		wp_nonce_field( 'nwzc_' . $action );
		echo '<button type="submit" class="' . esc_attr( $class ) . '" data-nwz-busy-on-submit' . ( '' !== $confirm ? ' data-nwz-confirm="' . esc_attr( $confirm ) . '"' : '' ) . ( ! empty( $args['disabled'] ) ? ' disabled' : '' ) . '>';
		if ( ! empty( $args['icon'] ) ) {
			echo '<span class="dashicons ' . esc_attr( $args['icon'] ) . '" aria-hidden="true"></span>';
		}
		echo esc_html( $label ) . '</button></form>';
	}

	private static function settings_open( string $section, string $view ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="nwzc-settings-form" id="nwzc-settings" data-nwz-settings>';
		echo '<input type="hidden" name="action" value="nwzc_save">';
		echo '<input type="hidden" name="nwzc_section" value="' . esc_attr( $section ) . '">';
		echo '<input type="hidden" name="nwzc_view" value="' . esc_attr( $view ) . '">';
		wp_nonce_field( 'nwzc_save' );
	}

	private static function settings_form_open( string $section, string $view ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="nwzc_save">';
		echo '<input type="hidden" name="nwzc_section" value="' . esc_attr( $section ) . '">';
		echo '<input type="hidden" name="nwzc_view" value="' . esc_attr( $view ) . '">';
		wp_nonce_field( 'nwzc_save' );
	}

	private static function settings_close(): void {
		echo '</form>';
	}

	private static function toggle( string $key, string $label, string $help = '' ): void {
		Ui::toggle(
			array(
				'id'      => 'nwzc-' . str_replace( '_', '-', $key ),
				'name'    => 'nwzc[' . $key . ']',
				'checked' => (bool) Settings::get( $key ),
				'label'   => $label,
				'help'    => $help,
			)
		);
	}

	private static function number( string $key, string $label, string $help, string $unit ): void {
		$def = Settings::schema()[ $key ];
		Ui::number(
			array(
				'id'    => 'nwzc-' . str_replace( '_', '-', $key ),
				'name'  => 'nwzc[' . $key . ']',
				'value' => (string) Settings::get( $key ),
				'min'   => $def[3],
				'max'   => $def[4],
				'label' => $label,
				'help'  => $help,
				'unit'  => $unit,
			)
		);
	}

	private static function lines( string $key, string $label, string $help, string $placeholder = '' ): void {
		$id = 'nwzc-' . str_replace( '_', '-', $key );
		echo '<div class="nwz-field"><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label>';
		echo '<textarea id="' . esc_attr( $id ) . '" name="nwzc[' . esc_attr( $key ) . ']" rows="4" spellcheck="false" placeholder="' . esc_attr( $placeholder ) . '" aria-describedby="' . esc_attr( $id ) . '-help">' . esc_textarea( implode( "\n", (array) Settings::get( $key ) ) ) . '</textarea>';
		echo '<small id="' . esc_attr( $id ) . '-help">' . esc_html( $help ) . '</small></div>';
	}

	private static function stat( string $label, string $value, string $note = '', string $tone = '' ): void {
		Ui::stat( $label, $value, $note, $tone );
	}

	private static function badge( bool $ok, string $yes, string $no ): string {
		return Ui::badge( $ok, $yes, $no );
	}

	private static function dl( array $rows ): void {
		Ui::dl( $rows );
	}

	private static function head( string $kicker, string $title, string $text, ?callable $actions = null ): void {
		Ui::page_head( $kicker, $title, $text, $actions );
	}

	private static function datetime( int $time ): string {
		return $time > 0 ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $time ) : __( 'Never', 'nibwoz-cache' );
	}

	public static function preload_labels(): array {
		return array(
			'idle'        => __( 'Idle', 'nibwoz-cache' ),
			'discovering' => __( 'Reading sitemaps', 'nibwoz-cache' ),
			'running'     => __( 'Warming pages', 'nibwoz-cache' ),
			'paused'      => __( 'Paused', 'nibwoz-cache' ),
			'cancelled'   => __( 'Cancelled', 'nibwoz-cache' ),
			'done'        => __( 'Finished', 'nibwoz-cache' ),
		);
	}

	public static function reason_labels(): array {
		return array(
			'already-cached' => __( 'already cached', 'nibwoz-cache' ),
			'stored'         => __( 'stored', 'nibwoz-cache' ),
			'set-cookie'     => __( 'response sets a cookie', 'nibwoz-cache' ),
			'cache-control'  => __( 'private Cache-Control', 'nibwoz-cache' ),
			'donotcachepage' => __( 'marked as not cacheable', 'nibwoz-cache' ),
			'password'       => __( 'password protected', 'nibwoz-cache' ),
			'page-type'      => __( 'page type not cacheable', 'nibwoz-cache' ),
			'shop-session'   => __( 'cart, checkout or account', 'nibwoz-cache' ),
			'excluded'       => __( 'excluded path', 'nibwoz-cache' ),
			'system-path'    => __( 'system path', 'nibwoz-cache' ),
			'query-string'   => __( 'has a query string', 'nibwoz-cache' ),
			'status'         => __( 'status other than 200', 'nibwoz-cache' ),
			'size'           => __( 'page larger than the limit', 'nibwoz-cache' ),
			'filter'         => __( 'refused by an integration', 'nibwoz-cache' ),
			'incomplete-html' => __( 'incomplete HTML', 'nibwoz-cache' ),
			'csp-nonce'      => __( 'CSP with nonce', 'nibwoz-cache' ),
			'not-stored'     => __( 'not stored', 'nibwoz-cache' ),
			'sem-cabecalho'  => __( 'response without the plugin header', 'nibwoz-cache' ),
			'host'           => __( 'different host', 'nibwoz-cache' ),
			'path'           => __( 'path not cacheable', 'nibwoz-cache' ),
			'non-canonical'  => __( 'non-canonical address', 'nibwoz-cache' ),
			'unknown-canonical' => __( 'page type without a known canonical address', 'nibwoz-cache' ),
			'vary'           => __( 'response varies by header', 'nibwoz-cache' ),
		);
	}

	/* ------------------------------------------------------------------ */
	/* Telas                                                              */
	/* ------------------------------------------------------------------ */

	public static function render(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You are not allowed to access this page.', 'nibwoz-cache' ) );
		}
		$view  = isset( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : 'dashboard'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- só navegação.
		$views = self::views();
		if ( ! isset( $views[ $view ] ) ) {
			$view = 'dashboard';
		}
		$items = array();
		foreach ( $views as $key => $item ) {
			$items[] = array( $item[0], self::url( $key ), $item[1], $key === $view );
		}
		Ui::shell_open(
			array(
				'title'        => __( 'NWZ Cache', 'nibwoz-cache' ),
				'product'      => 'NWZ Cache',
				/* translators: %s: version number. */
				'version'      => sprintf( __( 'Version %s', 'nibwoz-cache' ), NWZC_VERSION ),
				'wordmark_url' => NWZC_URL . 'assets/nibwoz-ui/nibwoz-wordmark.svg',
				'nav_label'    => __( 'NWZ Cache sections', 'nibwoz-cache' ),
				'items'        => $items,
				'save'         => in_array( $view, self::SAVE_VIEWS, true ) ? array(
					'form'  => 'nwzc-settings',
					'label' => __( 'Save settings', 'nibwoz-cache' ),
					'dirty' => __( 'Unsaved changes', 'nibwoz-cache' ),
				) : null,
				'leave'        => __( 'There are unsaved changes on this screen.', 'nibwoz-cache' ),
				'class'        => 'nwzc',
			)
		);
		self::notices();
		call_user_func( array( self::class, 'view_' . $view ) );
		Ui::shell_close();
	}

	private static function notices(): void {
		$key    = 'nwzc_notice_' . get_current_user_id();
		$notice = get_transient( $key );
		if ( is_array( $notice ) && ! empty( $notice['messages'] ) ) {
			delete_transient( $key );
			$type     = in_array( $notice['type'], array( 'success', 'error', 'warning' ), true ) ? $notice['type'] : 'info';
			$messages = array_map( 'strval', (array) $notice['messages'] );
			if ( 'success' === $type ) {
				// Confirmação vira aviso temporário no centro (NIBWOZ UI 1.2.0); detalhes extras ficam fixos para leitura.
				Ui::toast( (string) array_shift( $messages ) );
				if ( empty( $messages ) ) {
					$messages = null;
				}
				$type = 'info';
			}
			if ( null !== $messages ) {
				Ui::notice( $type, $messages );
			}
		}
		if ( 'running' === Preload::state()['status'] || 'discovering' === Preload::state()['status'] ) {
			echo '<div class="nwz-running-note"><span class="nwz-live" aria-hidden="true"></span><p>' . esc_html__( 'Preload in progress.', 'nibwoz-cache' ) . '</p><a class="button" href="' . esc_url( self::url( 'preload' ) ) . '">' . esc_html__( 'Follow', 'nibwoz-cache' ) . '</a></div>';
		}
	}

	private static function view_dashboard(): void {
		$delivery = Diagnostics::delivery();
		$stats    = Store::stats();
		$s        = Settings::all();
		self::head(
			__( 'Overview', 'nibwoz-cache' ),
			__( 'Page cache', 'nibwoz-cache' ),
			__( 'Real state of the cache, the delivery and the optimizations of this site.', 'nibwoz-cache' ),
			static function () {
				self::action_form( 'purge_all', __( 'Clear all cache', 'nibwoz-cache' ), array( 'icon' => 'dashicons-trash', 'confirm' => __( 'Clear all stored pages?', 'nibwoz-cache' ) ) );
			}
		);
		$layers = array(
			'early'  => __( 'Early', 'nibwoz-cache' ),
			'plugin' => __( 'Plugin PHP layer', 'nibwoz-cache' ),
			'off'    => __( 'Off', 'nibwoz-cache' ),
		);
		echo '<div class="nwz-stat-grid nwzc-dashboard-stats">';
		self::stat( __( 'Operational status', 'nibwoz-cache' ), $s['cache_enabled'] ? __( 'Cache on', 'nibwoz-cache' ) : __( 'Cache off', 'nibwoz-cache' ), $s['cache_enabled'] ? __( 'Eligible public pages are stored.', 'nibwoz-cache' ) : __( 'No page is stored.', 'nibwoz-cache' ), 'blue' );
		self::stat( __( 'Delivery layer', 'nibwoz-cache' ), $layers[ $delivery['layer'] ], 'early' === $delivery['layer'] ? __( 'advanced-cache.php serves before WordPress loads.', 'nibwoz-cache' ) : ( 'plugin' === $delivery['layer'] ? __( 'Goes through PHP and the start of WordPress.', 'nibwoz-cache' ) : '' ), 'green' );
		self::stat( __( 'Stored pages', 'nibwoz-cache' ), null === $stats ? '—' : number_format_i18n( (int) $stats['files'] ), null === $stats ? __( 'Not measured yet.', 'nibwoz-cache' ) : sprintf( /* translators: %s: date. */ __( 'Measured %s', 'nibwoz-cache' ), self::datetime( (int) $stats['computed_at'] ) ), 'amber' );
		self::stat( __( 'Storage', 'nibwoz-cache' ), null === $stats ? '—' : size_format( (int) $stats['bytes'], 1 ), sprintf( /* translators: %s: size limit. */ __( 'Limit: %s', 'nibwoz-cache' ), size_format( (int) $s['max_storage_mb'] * MB_IN_BYTES ) ), 'violet' );
		echo '</div><div class="nwz-grid-2">';

		echo '<section class="nwz-card"><h3>' . esc_html__( 'Lifetime and purging', 'nibwoz-cache' ) . '</h3>';
		$state = Store::state();
		$last  = $state['last_purge'] ?? null;
		self::dl(
			array(
				array( __( 'Lifetime of each page', 'nibwoz-cache' ), esc_html( sprintf( /* translators: %d: number of hours. */ _n( '%d hour', '%d hours', (int) $s['ttl_hours'], 'nibwoz-cache' ), (int) $s['ttl_hours'] ) ) ),
				array( __( 'Last global purge', 'nibwoz-cache' ), is_array( $last ) ? esc_html( self::datetime( (int) $last['time'] ) . ' · ' . $last['reason'] ) : esc_html__( 'None recorded', 'nibwoz-cache' ) ),
				array( __( 'Next maintenance', 'nibwoz-cache' ), esc_html( self::datetime( (int) wp_next_scheduled( 'nwzc_maintenance' ) ) ) ),
			)
		);
		echo '</section>';

		echo '<section class="nwz-card"><h3>' . esc_html__( 'Active features', 'nibwoz-cache' ) . '</h3><ul class="nwz-chips">';
		$features = array(
			__( 'Page cache', 'nibwoz-cache' )      => $s['cache_enabled'],
			__( 'Early delivery', 'nibwoz-cache' )    => $delivery['active'],
			__( 'Minified HTML', 'nibwoz-cache' )       => $s['html_minify'],
			__( 'Minified CSS', 'nibwoz-cache' )        => $s['css_minify'],
			__( 'Combined CSS', 'nibwoz-cache' )       => $s['css_concat'],
			__( 'Minified JS', 'nibwoz-cache' )         => $s['js_minify'],
			__( 'Combined JS', 'nibwoz-cache' )        => $s['js_concat'],
			__( 'Selective defer', 'nibwoz-cache' )        => ! empty( $s['js_defer'] ),
			__( 'Selective delay', 'nibwoz-cache' )        => ! empty( $s['js_delay'] ),
			__( 'Preload', 'nibwoz-cache' )               => ! empty( $s['preload_fonts'] ) || ! empty( $s['preload_images'] ),
			__( 'Extra lazy loading', 'nibwoz-cache' )    => $s['lazy_html'],
			__( 'Critical CSS', 'nibwoz-cache' )           => $s['critical_enabled'] && 'ok' === Critical::state()['status'],
		);
		foreach ( $features as $label => $on ) {
			echo '<li class="' . ( $on ? 'is-on' : 'is-off' ) . '"><span class="dashicons ' . ( $on ? 'dashicons-yes' : 'dashicons-minus' ) . '" aria-hidden="true"></span>' . esc_html( $label ) . '<span class="screen-reader-text">: ' . esc_html( $on ? __( 'active', 'nibwoz-cache' ) : __( 'inactive', 'nibwoz-cache' ) ) . '</span></li>';
		}
		echo '</ul></section></div>';

		echo '<section class="nwz-card"><div class="nwz-card-head"><h3>' . esc_html__( 'Measured metrics', 'nibwoz-cache' ) . '</h3>';
		self::action_form( 'recalculate', __( 'Recalculate now', 'nibwoz-cache' ), array( 'icon' => 'dashicons-update', 'view' => 'dashboard' ) );
		echo '</div>';
		if ( null === $stats ) {
			echo '<p class="description">' . esc_html__( 'No measurement yet. Maintenance calculates the numbers every hour, or use “Recalculate now”.', 'nibwoz-cache' ) . '</p>';
		} else {
			$saved = (int) $stats['bytes_before'] - (int) $stats['bytes_after'];
			self::dl(
				array(
					array( __( 'Stored size', 'nibwoz-cache' ), esc_html( size_format( (int) $stats['bytes'], 1 ) ) ),
					array( __( 'Bytes saved by HTML optimization', 'nibwoz-cache' ), $stats['samples'] > 0 ? esc_html( sprintf( /* translators: 1: bytes, 2: percentage, 3: number of samples. */ __( '%1$s (%2$s%%) in %3$d sample(s)', 'nibwoz-cache' ), size_format( $saved, 1 ), number_format_i18n( 100 * $saved / max( 1, (int) $stats['bytes_before'] ), 1 ), (int) $stats['samples'] ) ) : esc_html__( 'No sample with savings', 'nibwoz-cache' ) ),
					array( __( 'Average time to generate a page', 'nibwoz-cache' ), $stats['gen_samples'] > 0 ? esc_html( sprintf( /* translators: 1: milliseconds, 2: number of samples. */ __( '%1$s ms in %2$d sample(s)', 'nibwoz-cache' ), number_format_i18n( (int) $stats['gen_ms_total'] / (int) $stats['gen_samples'], 0 ), (int) $stats['gen_samples'] ) ) : esc_html__( 'No samples', 'nibwoz-cache' ) ),
					array( __( 'Avoided requests and hit rate', 'nibwoz-cache' ), esc_html__( 'Not measured: early delivery does not log hits, to avoid writing to disk on every visit.', 'nibwoz-cache' ) ),
					array( __( 'Count', 'nibwoz-cache' ), $stats['complete'] ? esc_html__( 'Complete', 'nibwoz-cache' ) : esc_html__( 'Partial (time limit)', 'nibwoz-cache' ) ),
				)
			);
		}
		echo '</section>';
	}

	private static function view_cache(): void {
		$delivery = Diagnostics::delivery();
		self::head( __( 'Cache', 'nibwoz-cache' ), __( 'Storage and delivery', 'nibwoz-cache' ), __( 'Lifetime rules, exclusions and the layer that delivers the pages.', 'nibwoz-cache' ) );
		self::settings_open( 'cache', 'cache' );
		echo '<section class="nwz-card"><h3>' . esc_html__( 'Page cache', 'nibwoz-cache' ) . '</h3>';
		self::toggle( 'cache_enabled', __( 'Store public pages', 'nibwoz-cache' ), __( 'GET only, logged-out visitor, no query string, HTTP 200, HTML, no session cookies and no Set-Cookie.', 'nibwoz-cache' ) );
		echo '<div class="nwz-fields-3">';
		self::number( 'ttl_hours', __( 'Lifetime', 'nibwoz-cache' ), __( 'After this the page is generated again. Plugin forms that use nonces on public pages may fail on pages older than 12 hours.', 'nibwoz-cache' ), __( 'hours', 'nibwoz-cache' ) );
		self::number( 'max_storage_mb', __( 'Storage limit', 'nibwoz-cache' ), __( 'Above it, the oldest pages go first.', 'nibwoz-cache' ), 'MB' );
		self::number( 'max_page_kb', __( 'Maximum size per page', 'nibwoz-cache' ), __( 'Larger pages are not stored.', 'nibwoz-cache' ), 'KB' );
		echo '</div></section>';
		echo '<section class="nwz-card"><h3>' . esc_html__( 'Exclusions', 'nibwoz-cache' ) . '</h3><div class="nwz-fields-2">';
		self::lines( 'exclude_paths', __( 'Excluded paths', 'nibwoz-cache' ), __( 'One per line, starting with /. Without *, it works as a prefix. With *, the pattern must match the whole path.', 'nibwoz-cache' ), "/minha-conta/\n/eventos/*/inscricao/" );
		self::lines( 'exclude_cookies', __( 'Cookies that prevent caching', 'nibwoz-cache' ), __( 'Cookie name prefixes, one per line. Login, post password, comment and cart cookies are already recognized.', 'nibwoz-cache' ), "meu_plugin_sessao\n" );
		echo '</div>';
		$auto = Store::integration_exclusions();
		echo '<p class="description">' . esc_html__( 'Always excluded: admin, login, .php files, REST API, AJAX, cron, previews, password-protected posts, cart, checkout and account.', 'nibwoz-cache' );
		if ( ! empty( $auto ) ) {
			echo ' ' . esc_html__( 'Detected by integration:', 'nibwoz-cache' ) . ' <code>' . implode( '</code> <code>', array_map( 'esc_html', $auto ) ) . '</code>';
		}
		echo '</p></section>';
		self::settings_close();

		echo '<section class="nwz-card"><h3>' . esc_html__( 'Early delivery', 'nibwoz-cache' ) . '</h3><p class="description">' . esc_html__( 'With the advanced-cache.php drop-in and WP_CACHE active, the page leaves the cache before WordPress loads plugins and theme. Without them, the plugin delivers through its own PHP layer, as soon as it loads.', 'nibwoz-cache' ) . '</p>';
		$steps = array(
			array( $delivery['configured'], __( '1. Feature configured', 'nibwoz-cache' ), __( 'Page cache is turned on in the settings.', 'nibwoz-cache' ) ),
			array( $delivery['installed'], __( '2. File installed', 'nibwoz-cache' ), $delivery['dropin']['exists'] && ! $delivery['dropin']['owned'] ? sprintf( /* translators: %s: owner. */ __( 'There is an advanced-cache.php from another component (%s). It will not be changed.', 'nibwoz-cache' ), $delivery['dropin']['third_party'] ) : __( 'wp-content/advanced-cache.php with the NIBWOZ Cache marker.', 'nibwoz-cache' ) ),
			array( $delivery['updated'], __( '3. File up to date', 'nibwoz-cache' ), __( 'Content identical to this version and this plugin path.', 'nibwoz-cache' ) ),
			array( $delivery['requires'], __( '4. Requirements met', 'nibwoz-cache' ), self::wp_cache_text( $delivery['wp_cache'] ) ),
			array( $delivery['active'], __( '5. Delivery actually active', 'nibwoz-cache' ), $delivery['active'] ? __( 'The drop-in was loaded in this request and the configuration is up to date.', 'nibwoz-cache' ) : __( 'Cache responses still go through the plugin\'s PHP layer.', 'nibwoz-cache' ) ),
		);
		echo '<ol class="nwz-steps">';
		foreach ( $steps as $step ) {
			echo '<li class="' . ( $step[0] ? 'is-ok' : 'is-pending' ) . '"><span class="dashicons ' . ( $step[0] ? 'dashicons-yes-alt' : 'dashicons-marker' ) . '" aria-hidden="true"></span><div><strong>' . esc_html( $step[1] ) . '<span class="screen-reader-text">: ' . esc_html( $step[0] ? __( 'yes', 'nibwoz-cache' ) : __( 'no', 'nibwoz-cache' ) ) . '</span></strong><small>' . esc_html( $step[2] ) . '</small></div></li>';
		}
		echo '</ol><div class="nwz-actions">';
		$third = $delivery['dropin']['exists'] && ! $delivery['dropin']['owned'];
		if ( ! $delivery['updated'] ) {
			self::action_form( 'dropin_install', $delivery['installed'] ? __( 'Update drop-in', 'nibwoz-cache' ) : __( 'Install drop-in', 'nibwoz-cache' ), array( 'class' => 'button button-primary', 'disabled' => $third, 'view' => 'cache' ) );
		}
		if ( in_array( $delivery['wp_cache']['state'], array( 'absent', 'false' ), true ) ) {
			self::action_form( 'wpcache_enable', __( 'Set WP_CACHE in wp-config.php', 'nibwoz-cache' ), array( 'disabled' => ! $delivery['wp_cache']['writable'], 'view' => 'cache', 'confirm' => __( 'The plugin will create a protected backup and change wp-config.php. Continue?', 'nibwoz-cache' ) ) );
		}
		if ( $delivery['installed'] ) {
			self::action_form( 'dropin_remove', __( 'Remove drop-in', 'nibwoz-cache' ), array( 'view' => 'cache' ) );
		}
		echo '</div>';
		if ( in_array( $delivery['wp_cache']['state'], array( 'absent', 'false' ), true ) && ! $delivery['wp_cache']['writable'] ) {
			echo '<p class="description">' . esc_html__( 'wp-config.php is not writable. Add this line right after <?php:', 'nibwoz-cache' ) . ' <code>define( \'WP_CACHE\', true );</code></p>';
		}
		echo '</section>';

		echo '<section class="nwz-card"><h3>' . esc_html__( 'Clear one address', 'nibwoz-cache' ) . '</h3><form class="nwz-inline-field" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="nwzc_purge_url"><input type="hidden" name="nwzc_view" value="cache">';
		wp_nonce_field( 'nwzc_purge_url' );
		echo '<label for="nwzc-purge-url">' . esc_html__( 'Full address', 'nibwoz-cache' ) . '</label><div><input type="url" id="nwzc-purge-url" name="nwzc_url" required placeholder="' . esc_attr( home_url( '/exemplo/' ) ) . '"><button type="submit" class="button">' . esc_html__( 'Clear address', 'nibwoz-cache' ) . '</button></div></form></section>';
	}

	private static function wp_cache_text( array $diag ): string {
		$states = array(
			'true'       => __( 'WP_CACHE defined literally as true.', 'nibwoz-cache' ),
			'false'      => __( 'WP_CACHE defined literally as false.', 'nibwoz-cache' ),
			'absent'     => __( 'WP_CACHE is not defined in wp-config.php.', 'nibwoz-cache' ),
			'duplicate'  => __( 'WP_CACHE is defined more than once. Fix it manually.', 'nibwoz-cache' ),
			'dynamic'    => __( 'WP_CACHE uses a dynamic expression; the plugin does not change this case.', 'nibwoz-cache' ),
			'unreadable' => __( 'wp-config.php was not found or cannot be read.', 'nibwoz-cache' ),
			'invalid'    => __( 'wp-config.php has a syntax error when read.', 'nibwoz-cache' ),
		);
		$text = $states[ $diag['state'] ] ?? '';
		if ( $diag['diverges'] ) {
			$text .= ' ' . __( 'The value loaded in this process differs from the file (another definition or opcode cache).', 'nibwoz-cache' );
		}
		return $text;
	}

	private static function view_optimization(): void {
		self::head( __( 'Optimization', 'nibwoz-cache' ), __( 'HTML, CSS, JavaScript and media', 'nibwoz-cache' ), __( 'Everything starts off. Turn on one feature at a time and check the site as a logged-out visitor.', 'nibwoz-cache' ) );
		self::settings_open( 'optimization', 'optimization' );
		echo '<div class="nwz-grid-2"><section class="nwz-card"><h3>' . esc_html__( 'HTML', 'nibwoz-cache' ) . '</h3>';
		self::toggle( 'html_minify', __( 'Minify HTML', 'nibwoz-cache' ), __( 'Collapses runs of whitespace into one character. Preserves pre, textarea, code, template, scripts and styles.', 'nibwoz-cache' ) );
		self::toggle( 'html_comments', __( 'Remove HTML comments', 'nibwoz-cache' ), __( 'Keeps conditional comments and recognized markers (noindex, googleoff, ESI).', 'nibwoz-cache' ) );
		echo '</section><section class="nwz-card"><h3>' . esc_html__( 'CSS', 'nibwoz-cache' ) . '</h3>';
		self::toggle( 'css_minify', __( 'Minify local CSS', 'nibwoz-cache' ), __( 'Creates minified copies with rewritten URLs; the original is never changed.', 'nibwoz-cache' ) );
		self::toggle( 'css_concat', __( 'Combine adjacent stylesheets', 'nibwoz-cache' ), __( 'Joins consecutive stylesheets with the same media. Stylesheets with @import stay separate. Ids of combined stylesheets no longer exist.', 'nibwoz-cache' ) );
		self::lines( 'css_exclude', __( 'CSS exclusions', 'nibwoz-cache' ), __( 'Handle (without -css) or part of the address, one per line.', 'nibwoz-cache' ) );
		echo '</section></div>';

		echo '<section class="nwz-card"><h3>' . esc_html__( 'JavaScript', 'nibwoz-cache' ) . '</h3><div class="nwz-fields-2"><div>';
		self::toggle( 'js_minify', __( 'Minify local JavaScript', 'nibwoz-cache' ), __( 'Removes comments and whitespace without touching line breaks. Skips modules, scripts with integrity and scripts from other domains.', 'nibwoz-cache' ) );
		self::toggle( 'js_concat', __( 'Combine adjacent scripts', 'nibwoz-cache' ), __( 'Only classic blocking scripts, consecutive and without inline code between them. Higher risk: test carefully.', 'nibwoz-cache' ) );
		self::lines( 'js_exclude', __( 'JavaScript exclusions', 'nibwoz-cache' ), __( 'Handle (without -js) or part of the address, one per line.', 'nibwoz-cache' ) );
		echo '</div><div>';
		self::lines( 'js_defer', __( 'Selective defer (handles)', 'nibwoz-cache' ), __( 'Uses the native WordPress strategy, which falls back to normal loading when there are blocking dependents or later inline code. Strategies already set are respected.', 'nibwoz-cache' ), "contact-form-7\n" );
		self::lines( 'js_delay', __( 'Selective delay (handles)', 'nibwoz-cache' ), __( 'The script and all scripts that depend on it wait for the first interaction (tap, click, key, scroll or movement) or the maximum time. Order is kept; one failure does not stop the others.', 'nibwoz-cache' ) );
		self::number( 'js_delay_timeout', __( 'Maximum delay time', 'nibwoz-cache' ), __( 'Delayed scripts run after this even without interaction.', 'nibwoz-cache' ), __( 'seconds', 'nibwoz-cache' ) );
		echo '</div></div><p class="description">' . esc_html__( 'Priority when a handle appears in more than one place: exclusion, then delay, then defer, then combining and minification.', 'nibwoz-cache' ) . '</p></section>';

		echo '<section class="nwz-card"><h3>' . esc_html__( 'Preload and lazy loading', 'nibwoz-cache' ) . '</h3><div class="nwz-fields-2">';
		self::lines( 'preload_fonts', __( 'Priority fonts', 'nibwoz-cache' ), __( 'Up to 5 .woff2, .woff, .ttf or .otf URLs. Too much preloading competes with more important resources.', 'nibwoz-cache' ) );
		self::lines( 'preload_images', __( 'Priority images', 'nibwoz-cache' ), __( 'Up to 5 URLs (jpg, png, webp, avif, gif or svg), with high fetchpriority. Use it for the main image of the home page.', 'nibwoz-cache' ) );
		echo '</div><div class="nwz-fields-2">';
		self::number( 'lazy_threshold', __( 'Initial media without lazy loading', 'nibwoz-cache' ), __( '0 keeps the WordPress default (3). Native lazy loading stays active.', 'nibwoz-cache' ), __( 'items', 'nibwoz-cache' ) );
		echo '<div>';
		self::toggle( 'lazy_html', __( 'Complete lazy loading in the HTML', 'nibwoz-cache' ), __( 'Adds loading="lazy" to theme images and iframes that lack the attribute, skipping the first ones and those marked as high priority.', 'nibwoz-cache' ) );
		echo '</div></div></section>';

		$critical = Critical::state();
		echo '<section class="nwz-card"><h3>' . esc_html__( 'Home page critical CSS', 'nibwoz-cache' ) . '</h3>';
		self::toggle( 'critical_enabled', __( 'Apply valid critical CSS', 'nibwoz-cache' ), __( 'Only applies a generated result that is still valid. Without a result, nothing changes.', 'nibwoz-cache' ) );
		self::number( 'critical_max_kb', __( 'Maximum result size', 'nibwoz-cache' ), __( 'Larger results are refused.', 'nibwoz-cache' ), 'KB' );
		echo '</section>';
		self::settings_close();

		$labels = array(
			'none'  => __( 'No result generated', 'nibwoz-cache' ),
			'ok'    => __( 'Valid result', 'nibwoz-cache' ),
			'stale' => __( 'Outdated result (not applied)', 'nibwoz-cache' ),
			'error' => __( 'Last generation failed', 'nibwoz-cache' ),
		);
		echo '<section class="nwz-card nwzc-critical" data-nwzc-critical><div class="nwz-card-head"><h3>' . esc_html__( 'Generate critical CSS', 'nibwoz-cache' ) . '</h3><span class="nwz-pill is-' . esc_attr( $critical['status'] ) . '">' . esc_html( $labels[ $critical['status'] ] ?? $critical['status'] ) . '</span></div>';
		echo '<p class="description">' . esc_html__( 'Strategy: the home page is read as a visitor and the plugin keeps the rules whose selectors can match elements present. @media is preserved, so desktop and mobile are covered. It does not detect states created by JavaScript or content loaded later; when in doubt, the rule is kept. External stylesheets, stylesheets with @import or unreadable ones are not deferred. Without JavaScript, stylesheets load through <noscript>.', 'nibwoz-cache' ) . '</p>';
		$rows = array();
		if ( isset( $critical['time'] ) ) {
			$rows[] = array( __( 'Generated on', 'nibwoz-cache' ), esc_html( self::datetime( (int) $critical['time'] ) . ' · ' . sprintf( /* translators: %s: seconds. */ __( '%s s', 'nibwoz-cache' ), number_format_i18n( (float) $critical['duration'], 2 ) ) ) );
			$rows[] = array( __( 'Size', 'nibwoz-cache' ), esc_html( size_format( (int) $critical['bytes'], 1 ) . ' / ' . size_format( (int) $critical['source'], 1 ) . ' ' . __( 'of the original stylesheets', 'nibwoz-cache' ) ) );
			$rows[] = array( __( 'Stylesheets analyzed', 'nibwoz-cache' ), esc_html( (string) (int) $critical['analyzed'] ) );
			if ( ! empty( $critical['external'] ) || ! empty( $critical['skipped'] ) ) {
				$rows[] = array( __( 'Not deferred', 'nibwoz-cache' ), '<code>' . implode( '</code><br><code>', array_map( 'esc_html', array_merge( (array) $critical['external'], (array) $critical['skipped'] ) ) ) . '</code>' );
			}
		}
		if ( ! empty( $critical['message'] ) ) {
			$rows[] = array( __( 'Note', 'nibwoz-cache' ), esc_html( (string) $critical['message'] ) );
		}
		if ( ! empty( $rows ) ) {
			self::dl( $rows );
		}
		echo '<div class="nwz-actions"><button type="button" class="button button-primary" data-nwzc-generate><span class="dashicons dashicons-admin-appearance" aria-hidden="true"></span>' . esc_html( isset( $critical['time'] ) ? __( 'Regenerate', 'nibwoz-cache' ) : __( 'Generate', 'nibwoz-cache' ) ) . '</button>';
		if ( isset( $critical['time'] ) ) {
			self::action_form( 'critical_remove', __( 'Remove result', 'nibwoz-cache' ), array( 'view' => 'optimization', 'confirm' => __( 'Remove the generated critical CSS?', 'nibwoz-cache' ) ) );
		}
		echo '</div><p class="nwz-live-region" data-nwzc-critical-status role="status" aria-live="polite"></p></section>';
	}

	private static function view_preload(): void {
		$summary = Preload::summary();
		$env     = Diagnostics::environment();
		$labels  = self::preload_labels();
		$enabled = Preload::enabled();
		self::head( __( 'Preload', 'nibwoz-cache' ), __( 'Sitemap warm-up', 'nibwoz-cache' ), __( 'Optional. Visits the URLs of the chosen sitemaps as a visitor, in the background, so they are already cached before the first visit.', 'nibwoz-cache' ) );
		if ( $enabled && $env['cron_disabled'] ) {
			echo '<div class="nwz-notice is-warning" role="status"><span class="dashicons dashicons-warning" aria-hidden="true"></span><div><p>' . esc_html__( 'DISABLE_WP_CRON is active. Preloading only advances if an external cron calls wp-cron.php or if loopback triggering works on this host.', 'nibwoz-cache' ) . '</p></div></div>';
		}

		self::settings_open( 'preload', 'preload' );
		echo '<section class="nwz-card"><h3>' . esc_html__( 'Mode', 'nibwoz-cache' ) . '</h3>';
		self::toggle( 'preload_enabled', __( 'Turn on preloading', 'nibwoz-cache' ), __( 'Off: on-demand cache, each page enters the cache when the first visitor opens it, with no background visits. On: you warm the pages of the chosen sitemaps with the Start button or the automatic repetition.', 'nibwoz-cache' ) );
		echo '<div class="nwz-field"><label for="nwzc-preload-schedule">' . esc_html__( 'Automatic repetition', 'nibwoz-cache' ) . '</label><select id="nwzc-preload-schedule" name="nwzc[preload_schedule]" aria-describedby="nwzc-preload-schedule-help">';
		$choices = array(
			'off'    => __( 'Off', 'nibwoz-cache' ),
			'6h'     => __( 'Once every 6 hours', 'nibwoz-cache' ),
			'12h'    => __( 'Once every 12 hours', 'nibwoz-cache' ),
			'daily'  => __( 'Once a day', 'nibwoz-cache' ),
			'weekly' => __( 'Once a week', 'nibwoz-cache' ),
		);
		foreach ( $choices as $value => $label ) {
			echo '<option value="' . esc_attr( $value ) . '"' . selected( Settings::get( 'preload_schedule' ), $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select><small id="nwzc-preload-schedule-help">' . esc_html__( 'Only applies with preloading on. Each repetition goes through the chosen sitemaps from the start.', 'nibwoz-cache' ) . '</small></div></section>';

		$detected = (array) $summary['detected'];
		$selected = (array) Settings::get( 'preload_selected' );
		echo '<section class="nwz-card"><div class="nwz-card-head"><h3>' . esc_html__( 'Sitemaps', 'nibwoz-cache' ) . '</h3>';
		echo '<button type="submit" class="button" name="nwzc_also" value="detect" data-nwz-busy-on-submit><span class="dashicons dashicons-search" aria-hidden="true"></span>' . esc_html__( 'Save and detect again', 'nibwoz-cache' ) . '</button></div>';
		if ( empty( $detected ) ) {
			echo '<p class="description">' . esc_html__( 'None detected yet. Detection reads robots.txt and tests wp-sitemap.xml, sitemap_index.xml and sitemap.xml.', 'nibwoz-cache' ) . '</p>';
		} else {
			echo '<div class="nwz-field"><fieldset class="nwzc-sitemaps" aria-describedby="nwzc-sitemaps-help"><legend>' . esc_html__( 'Sitemaps used for preloading', 'nibwoz-cache' ) . '</legend>';
			echo '<input type="hidden" name="nwzc[preload_selection_shown]" value="1">';
			foreach ( $detected as $i => $url ) {
				$id = 'nwzc-sitemap-' . $i;
				echo '<label for="' . esc_attr( $id ) . '"><input type="checkbox" id="' . esc_attr( $id ) . '" name="nwzc[preload_selected][]" value="' . esc_attr( $url ) . '"' . checked( empty( $selected ) || in_array( $url, $selected, true ), true, false ) . '><code>' . esc_html( $url ) . '</code></label>';
			}
			echo '</fieldset><small id="nwzc-sitemaps-help">' . esc_html__( 'With two SEO plugins, a site usually has two sitemaps with the same pages: check only one. Repeated URLs count once.', 'nibwoz-cache' ) . '</small></div>';
		}
		self::lines( 'preload_sources', __( 'Manual sources', 'nibwoz-cache' ), __( 'Up to 20 .xml sitemaps of this site, one per line. When filled in, it replaces the choice above. Indexes are followed up to 3 levels and 50 documents.', 'nibwoz-cache' ), home_url( '/wp-sitemap.xml' ) );
		echo '</section>';

		echo '<section class="nwz-card"><h3>' . esc_html__( 'Limits', 'nibwoz-cache' ) . '</h3><div class="nwz-fields-3">';
		self::number( 'preload_max_urls', __( 'Maximum URLs', 'nibwoz-cache' ), __( 'Repeated URLs count once.', 'nibwoz-cache' ), 'URLs' );
		self::number( 'preload_delay_ms', __( 'Interval between batches', 'nibwoz-cache' ), __( 'Controls the request rate to the server.', 'nibwoz-cache' ), 'ms' );
		self::number( 'preload_concurrency', __( 'Simultaneous requests', 'nibwoz-cache' ), __( '1 is the lightest for shared hosting.', 'nibwoz-cache' ), '' );
		echo '</div></section>';
		self::settings_close();

		$c       = $summary['counters'];
		$percent = $c['total'] > 0 ? min( 100, round( 100 * $c['processed'] / $c['total'], 1 ) ) : 0;
		$active  = in_array( $summary['status'], array( 'discovering', 'running' ), true );
		echo '<section class="nwz-card nwz-monitor' . ( $active ? ' is-active' : '' ) . '" data-nwzc-preload data-status="' . esc_attr( $summary['status'] ) . '">';
		echo '<div class="nwz-card-head"><h3>' . esc_html__( 'Run', 'nibwoz-cache' ) . '</h3><span class="nwz-state"><span class="nwz-live" aria-hidden="true"></span><span data-nwzc-field="status">' . esc_html( $labels[ $summary['status'] ] ?? $summary['status'] ) . '</span></span></div>';
		if ( ! $enabled ) {
			echo '<p class="nwzc-off-note" data-nwzc-off-note>' . esc_html__( 'Preload is off. Pages enter the cache when the first visitor opens each one; nothing is visited in the background.', 'nibwoz-cache' ) . '</p>';
		}
		echo '<div class="nwz-meter"><div class="nwz-meter-label"><strong data-nwzc-field="progress">' . esc_html( sprintf( '%s %s %s', number_format_i18n( $c['processed'] ), __( 'of', 'nibwoz-cache' ), number_format_i18n( $c['total'] ) ) ) . '</strong><span data-nwzc-field="percent">' . esc_html( number_format_i18n( $percent, 1 ) ) . '%</span></div>';
		echo '<div class="nwz-track" role="progressbar" aria-label="' . esc_attr__( 'Preload progress', 'nibwoz-cache' ) . '" aria-valuemin="0" aria-valuemax="100" aria-valuenow="' . esc_attr( (string) $percent ) . '"><span data-nwzc-field="bar" style="width:' . esc_attr( (string) $percent ) . '%"></span></div></div>';
		echo '<div class="nwz-counters">';
		foreach ( array( 'total' => __( 'Total', 'nibwoz-cache' ), 'processed' => __( 'Processed', 'nibwoz-cache' ), 'warmed' => __( 'Warmed', 'nibwoz-cache' ), 'cached' => __( 'Already stored', 'nibwoz-cache' ), 'skipped' => __( 'Skipped', 'nibwoz-cache' ), 'failed' => __( 'Failures', 'nibwoz-cache' ) ) as $key => $label ) {
			echo '<div class="is-' . esc_attr( $key ) . '"><span>' . esc_html( $label ) . '</span><strong data-nwzc-count="' . esc_attr( $key ) . '">' . esc_html( number_format_i18n( (int) $c[ $key ] ) ) . '</strong></div>';
		}
		echo '</div>';
		$duration = $summary['started'] > 0 ? ( ( $summary['finished'] ?: time() ) - $summary['started'] ) : 0;
		self::dl(
			array(
				array( __( 'Run started', 'nibwoz-cache' ), '<span data-nwzc-field="started">' . esc_html( self::datetime( $summary['started'] ) ) . '</span>' ),
				array( __( 'Run finished', 'nibwoz-cache' ), '<span data-nwzc-field="finished">' . esc_html( $summary['finished'] ? self::datetime( $summary['finished'] ) : '—' ) . '</span>' ),
				array( __( 'Duration', 'nibwoz-cache' ), '<span data-nwzc-field="duration">' . esc_html( $duration > 0 ? human_time_diff( 0, $duration ) : '—' ) . '</span>' ),
				array( __( 'Next scheduled slice', 'nibwoz-cache' ), '<span data-nwzc-field="next">' . esc_html( $summary['next'] ? self::datetime( $summary['next'] ) : '—' ) . '</span>' ),
				array( __( 'Next automatic run', 'nibwoz-cache' ), esc_html( $summary['daily'] ? self::datetime( $summary['daily'] ) : __( 'Not scheduled', 'nibwoz-cache' ) ) ),
			)
		);
		echo '<div class="nwzc-reasons"><h4>' . esc_html__( 'Reasons for skips and failures', 'nibwoz-cache' ) . '</h4><ul data-nwzc-field="reasons">';
		$reason_labels = self::reason_labels();
		if ( empty( $summary['reasons'] ) ) {
			echo '<li>' . esc_html__( 'None', 'nibwoz-cache' ) . '</li>';
		}
		foreach ( $summary['reasons'] as $reason => $count ) {
			echo '<li>' . esc_html( ( $reason_labels[ $reason ] ?? $reason ) . ': ' . number_format_i18n( (int) $count ) ) . '</li>';
		}
		echo '</ul>';
		if ( ! empty( $summary['errors'] ) ) {
			echo '<h4>' . esc_html__( 'Recent events', 'nibwoz-cache' ) . '</h4><ul class="nwzc-errors">';
			foreach ( $summary['errors'] as $error ) {
				echo '<li><code>' . esc_html( $error['url'] ) . '</code> ' . esc_html( $error['reason'] ) . '</li>';
			}
			echo '</ul>';
		}
		echo '</div><p class="description">' . esc_html__( 'The work runs in slices through WP-Cron, triggered by loopback. If loopback is blocked, each slice depends on a site visit or an external cron.', 'nibwoz-cache' ) . '</p>';
		echo '<div class="nwz-actions" data-nwzc-preload-actions>';
		$status = $summary['status'];
		self::action_form( 'preload', __( 'Start', 'nibwoz-cache' ), array( 'class' => 'button button-primary', 'fields' => array( 'nwzc_op' => 'start' ), 'view' => 'preload', 'disabled' => ! $enabled || $active || 'paused' === $status, 'icon' => 'dashicons-controls-play' ) );
		self::action_form( 'preload', __( 'Pause', 'nibwoz-cache' ), array( 'fields' => array( 'nwzc_op' => 'pause' ), 'view' => 'preload', 'disabled' => ! $active, 'icon' => 'dashicons-controls-pause' ) );
		self::action_form( 'preload', __( 'Resume', 'nibwoz-cache' ), array( 'fields' => array( 'nwzc_op' => 'resume' ), 'view' => 'preload', 'disabled' => ! $enabled || 'paused' !== $status, 'icon' => 'dashicons-controls-forward' ) );
		self::action_form( 'preload', __( 'Cancel', 'nibwoz-cache' ), array( 'class' => 'button nwz-button-danger', 'fields' => array( 'nwzc_op' => 'cancel' ), 'view' => 'preload', 'disabled' => ! $active && 'paused' !== $status, 'icon' => 'dashicons-no' ) );
		self::action_form( 'preload', __( 'Restart from scratch', 'nibwoz-cache' ), array( 'fields' => array( 'nwzc_op' => 'restart' ), 'view' => 'preload', 'disabled' => ! $enabled, 'confirm' => __( 'Discard the current progress and start again?', 'nibwoz-cache' ), 'icon' => 'dashicons-image-rotate' ) );
		echo '</div></section>';
	}

	private static function view_diagnostics(): void {
		$env      = Diagnostics::environment();
		$delivery = Diagnostics::delivery();
		$redis    = Diagnostics::redis();
		self::head( __( 'Diagnostics', 'nibwoz-cache' ), __( 'Environment and maintenance', 'nibwoz-cache' ), __( 'Server, delivery and object cache conditions, without guesses.', 'nibwoz-cache' ) );
		echo '<div class="nwz-grid-2"><section class="nwz-card"><h3>' . esc_html__( 'Environment', 'nibwoz-cache' ) . '</h3>';
		self::dl(
			array(
				array( 'PHP', esc_html( $env['php'] . ' (' . $env['sapi'] . ')' ) ),
				array( 'WordPress', esc_html( $env['wp'] ) ),
				array( __( 'Server', 'nibwoz-cache' ), esc_html( '' !== $env['server'] ? $env['server'] : __( 'not reported', 'nibwoz-cache' ) ) ),
				array( __( 'Memory and time', 'nibwoz-cache' ), esc_html( $env['memory'] . ' · ' . ( $env['max_time'] > 0 ? $env['max_time'] . ' s' : __( 'no limit', 'nibwoz-cache' ) ) ) ),
				array( __( 'Cache folder', 'nibwoz-cache' ), self::badge( $env['writable'], __( 'writable', 'nibwoz-cache' ), __( 'not writable', 'nibwoz-cache' ) ) . ' <code>' . esc_html( str_replace( wp_normalize_path( ABSPATH ), '', wp_normalize_path( $env['cache_dir'] ) ) ) . '</code>' ),
				array( 'WP-Cron', $env['cron_disabled'] ? esc_html__( 'DISABLE_WP_CRON active (depends on an external cron)', 'nibwoz-cache' ) : esc_html__( 'Triggered by traffic', 'nibwoz-cache' ) ),
				array( __( 'Proxy or CDN in the current request', 'nibwoz-cache' ), esc_html( empty( $env['proxy'] ) ? __( 'No recognized header', 'nibwoz-cache' ) : implode( ', ', $env['proxy'] ) ) ),
				array( __( 'Other performance plugins', 'nibwoz-cache' ), empty( $env['others'] ) ? esc_html__( 'None recognized', 'nibwoz-cache' ) : '<strong class="is-no">' . esc_html( implode( ', ', $env['others'] ) ) . '</strong> ' . esc_html__( '(two page caches at the same time cause conflicts)', 'nibwoz-cache' ) ),
				array( 'OPcache', self::badge( $env['opcache'], __( 'active', 'nibwoz-cache' ), __( 'inactive', 'nibwoz-cache' ) ) ),
				array( __( 'Last settings save', 'nibwoz-cache' ), esc_html( isset( Store::state()['last_save'] ) ? sprintf( /* translators: 1: date, 2: milliseconds. */ __( '%1$s · %2$s ms on the server', 'nibwoz-cache' ), self::datetime( (int) Store::state()['last_save']['time'] ), number_format_i18n( (int) Store::state()['last_save']['ms'] ) ) : __( 'None recorded', 'nibwoz-cache' ) ) ),
			)
		);
		echo '</section><section class="nwz-card"><h3>' . esc_html__( 'Delivery and WP_CACHE', 'nibwoz-cache' ) . '</h3>';
		$wp = $delivery['wp_cache'];
		self::dl(
			array(
				array( __( 'Current layer', 'nibwoz-cache' ), esc_html( 'early' === $delivery['layer'] ? __( 'Early (advanced-cache.php)', 'nibwoz-cache' ) : ( 'plugin' === $delivery['layer'] ? __( 'Plugin PHP layer', 'nibwoz-cache' ) : __( 'Off', 'nibwoz-cache' ) ) ) ),
				array( __( 'WP_CACHE in the file', 'nibwoz-cache' ), esc_html( self::wp_cache_text( $wp ) ) ),
				array( __( 'WP_CACHE loaded', 'nibwoz-cache' ), esc_html( null === $wp['loaded'] ? __( 'not defined', 'nibwoz-cache' ) : ( $wp['loaded'] ? 'true' : 'false' ) ) ),
				array( __( 'Line managed by the plugin', 'nibwoz-cache' ), self::badge( $wp['managed'], __( 'yes', 'nibwoz-cache' ), __( 'no', 'nibwoz-cache' ) ) ),
				array( __( 'wp-config.php writable', 'nibwoz-cache' ), self::badge( $wp['writable'], __( 'yes', 'nibwoz-cache' ), __( 'no', 'nibwoz-cache' ) ) ),
				array( 'advanced-cache.php', esc_html( $delivery['dropin']['exists'] ? ( $delivery['dropin']['owned'] ? sprintf( /* translators: %s: version number. */ __( 'NIBWOZ Cache %s', 'nibwoz-cache' ), $delivery['dropin']['version'] ) : $delivery['dropin']['third_party'] ) : __( 'missing', 'nibwoz-cache' ) ) ),
				array( __( 'Early delivery configuration', 'nibwoz-cache' ), self::badge( $delivery['runtime'], __( 'up to date', 'nibwoz-cache' ), __( 'outdated', 'nibwoz-cache' ) ) ),
			)
		);
		echo '</section></div>';

		echo '<section class="nwz-card"><div class="nwz-card-head"><h3>' . esc_html__( 'Object cache (Redis)', 'nibwoz-cache' ) . '</h3>';
		echo '<button type="button" class="button" data-nwzc-redis' . ( $redis['extension'] ? '' : ' disabled' ) . '><span class="dashicons dashicons-networking" aria-hidden="true"></span>' . esc_html__( 'Test connection', 'nibwoz-cache' ) . '</button></div>';
		echo '<p class="description">' . esc_html__( 'NIBWOZ Cache does not implement an object cache; it only shows the conditions found. Defined constants do not prove a connection.', 'nibwoz-cache' ) . '</p>';
		$rows = array(
			array( __( 'PHP Redis extension', 'nibwoz-cache' ), self::badge( $redis['extension'], sprintf( /* translators: %s: version number. */ __( 'loaded %s', 'nibwoz-cache' ), $redis['ext_ver'] ), __( 'not loaded', 'nibwoz-cache' ) ) ),
			array( 'object-cache.php', $redis['dropin'] ? esc_html( '' !== $redis['dropin_by'] ? $redis['dropin_by'] : __( 'present (no header)', 'nibwoz-cache' ) ) : esc_html__( 'missing', 'nibwoz-cache' ) ),
			array( __( 'Persistent cache reported by WordPress', 'nibwoz-cache' ), self::badge( $redis['persistent'], __( 'yes', 'nibwoz-cache' ), __( 'no', 'nibwoz-cache' ) ) ),
		);
		if ( empty( $redis['constants'] ) ) {
			$rows[] = array( __( 'Recognized constants', 'nibwoz-cache' ), esc_html__( 'None defined', 'nibwoz-cache' ) );
		}
		foreach ( $redis['constants'] as $name => $info ) {
			$rows[] = array( $name, esc_html( $info['value'] ) . ' <small class="nwz-muted">' . esc_html( $info['source'] ) . '</small>' );
		}
		self::dl( $rows );
		echo '<p class="nwz-live-region" data-nwzc-redis-status role="status" aria-live="polite"></p>';
		echo '<details class="nwz-details"><summary>' . esc_html__( 'Example configuration for wp-config.php', 'nibwoz-cache' ) . '</summary><pre class="nwz-code" data-nwzc-example>' . esc_html( Diagnostics::redis_example() ) . '</pre><button type="button" class="button" data-nwzc-copy>' . esc_html__( 'Copy example', 'nibwoz-cache' ) . '</button><p class="description">' . esc_html__( 'Replace the example values with your server\'s and place the lines before “That\'s all, stop editing!”.', 'nibwoz-cache' ) . '</p></details></section>';

		self::settings_open( 'diagnostics', 'diagnostics' );
		echo '<section class="nwz-card"><h3>' . esc_html__( 'Metrics', 'nibwoz-cache' ) . '</h3>';
		self::toggle( 'metrics_enabled', __( 'Record metrics when generating pages', 'nibwoz-cache' ), __( 'Stores generation time and bytes before and after optimization in the header of each file. Cost: a few bytes per page; nothing is written on visits served by the cache.', 'nibwoz-cache' ) );
		echo '</section>';
		self::settings_close();
	}

	private static function view_about(): void {
		Ui::about(
			array(
				'kicker'             => __( 'Information', 'nibwoz-cache' ),
				'title'              => __( 'About', 'nibwoz-cache' ),
				/* translators: %s: plugin name. */
				'intro'              => sprintf( __( 'Development, environment, support and storage of %s.', 'nibwoz-cache' ), 'NIBWOZ Cache' ),
				'development_title'  => __( 'Development', 'nibwoz-cache' ),
				'developer_label'    => __( 'Developer', 'nibwoz-cache' ),
				'company_label'      => __( 'Company', 'nibwoz-cache' ),
				'version_label'      => __( 'Installed version', 'nibwoz-cache' ),
				'kit_label'          => __( 'Interface kit', 'nibwoz-cache' ),
				'support_title'      => __( 'Support and documentation', 'nibwoz-cache' ),
				'support_text'       => __( 'For questions about the plugin or services, use the official company channels.', 'nibwoz-cache' ),
				'kb_label'           => __( 'Knowledge base', 'nibwoz-cache' ),
				'ticket_label'       => __( 'Open a ticket', 'nibwoz-cache' ),
				'nibwoz_title'       => __( 'About NIBWOZ', 'nibwoz-cache' ),
				'nibwoz_text'        => __( 'Hosting, WordPress, domains, development and technical support.', 'nibwoz-cache' ),
				'site_label'         => __( 'NIBWOZ website', 'nibwoz-cache' ),
				'company_link_label' => __( 'About the company', 'nibwoz-cache' ),
				'storage_title'      => __( 'Storage and connections', 'nibwoz-cache' ),
				'privacy_label'      => __( 'NIBWOZ privacy policy', 'nibwoz-cache' ),
				'uninstall_title'    => __( 'Uninstall', 'nibwoz-cache' ),
				'restore_title'      => __( 'Restore default settings', 'nibwoz-cache' ),
				'version'            => NWZC_VERSION,
				'storage_items'      => array(
					__( 'Settings, state and the preload queue stay in the site database (options starting with <code>nwzc_</code> and the table <code>nwzc_queue</code>). Cached pages and optimized files stay in <code>wp-content/cache/nibwoz-cache</code>.', 'nibwoz-cache' ),
					__( 'Preloading and critical CSS only request pages of this site. The Redis test connects only to the host set in your <code>wp-config.php</code>, and only when you click it.', 'nibwoz-cache' ),
					__( 'Nothing is sent to NIBWOZ or to third parties. No tracking; the interface fonts are bundled with the plugin.', 'nibwoz-cache' ),
					__( 'Uninstalling always removes the cache files, the plugin\'s own drop-in and the managed WP_CACHE line. Settings and the queue are kept unless the option below is on.', 'nibwoz-cache' ),
				),
				'uninstall'          => array( self::class, 'about_uninstall_form' ),
				'restore'            => array( self::class, 'about_restore_form' ),
			)
		);
	}

	/**
	 * Formulário do cartão Desinstalação (o kit desenha cartão e título).
	 * Grava só a preferência delete_on_uninstall, pela mesma ação nwzc_save (nonce e permissão em guard()).
	 */
	public static function about_uninstall_form(): void {
		self::settings_form_open( 'uninstall', 'about' );
		self::toggle( 'delete_on_uninstall', __( 'Delete all data on uninstall', 'nibwoz-cache' ), __( 'Cache files, the plugin\'s own drop-in and the managed WP_CACHE line are always removed on uninstall. This option also decides about the settings and the queue table. Site content and third-party files are never touched.', 'nibwoz-cache' ) );
		echo '<p class="description">' . esc_html__( 'Off is the safe default: settings and the preload queue are kept for a reinstall.', 'nibwoz-cache' ) . '</p>';
		echo '<div class="nwz-actions"><button type="submit" class="button" data-nwz-busy-on-submit><span class="dashicons dashicons-saved" aria-hidden="true"></span>' . esc_html__( 'Save preference', 'nibwoz-cache' ) . '</button></div></form>';
	}

	/**
	 * Formulário do cartão Restaurar configuração padrão (ação nwzc_reset, palavra de confirmação).
	 */
	public static function about_restore_form(): void {
		echo '<p>' . esc_html__( 'Returns every option to the conservative default (optimizations off) and clears the cache. It does not remove the drop-in, does not change wp-config.php, and does not delete the queue or the generated critical CSS.', 'nibwoz-cache' ) . '</p>';
		echo '<form class="nwz-danger-form" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="nwzc_reset"><input type="hidden" name="nwzc_view" value="about">';
		wp_nonce_field( 'nwzc_reset' );
		echo '<div class="nwz-danger-field"><label for="nwzc-confirm">' . esc_html( sprintf( /* translators: %s: confirmation word. */ __( 'Type %s to confirm', 'nibwoz-cache' ), self::confirm_word() ) ) . '</label><input type="text" id="nwzc-confirm" name="nwzc_confirm" autocomplete="off" required pattern="' . esc_attr( preg_quote( self::confirm_word(), '/' ) ) . '"></div>';
		echo '<button type="submit" class="button" data-nwz-busy-on-submit><span class="dashicons dashicons-image-rotate" aria-hidden="true"></span>' . esc_html__( 'Restore defaults', 'nibwoz-cache' ) . '</button></form>';
	}
}
