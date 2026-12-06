<?php
/**
 * Invalidação automática e seletiva.
 *
 * @package NIBWOZ\Cache
 */

namespace NIBWOZ\Cache;

defined( 'ABSPATH' ) || exit;

final class Invalidator {

	private const MAX_TARGETS = 150;

	/** Opções cuja mudança altera a saída pública inteira. */
	private const GLOBAL_OPTIONS = array(
		'blogname',
		'blogdescription',
		'home',
		'siteurl',
		'permalink_structure',
		'category_base',
		'tag_base',
		'show_on_front',
		'page_on_front',
		'page_for_posts',
		'posts_per_page',
		'date_format',
		'time_format',
		'site_icon',
		'WPLANG',
		'timezone_string',
		'gmt_offset',
		'sidebars_widgets',
		'stylesheet',
		'template',
		'blog_public',
		'thread_comments',
		'page_comments',
		'comments_per_page',
		'default_comments_page',
		'comment_order',
		'wp_page_for_privacy_policy',
	);

	/** @var array<string,string> url => exact|prefix */
	private static array $targets = array();
	private static ?string $global = null;
	private static array $old_links = array();

	public static function register(): void {
		add_action( 'pre_post_update', array( self::class, 'remember_old_link' ), 10, 1 );
		add_action( 'transition_post_status', array( self::class, 'post_transition' ), 10, 3 );
		add_action( 'save_post', array( self::class, 'post_saved' ), 10, 2 );
		add_action( 'set_object_terms', array( self::class, 'object_terms' ), 10, 1 );
		add_action( 'wp_insert_comment', array( self::class, 'comment_inserted' ), 10, 2 );
		add_action( 'transition_comment_status', array( self::class, 'comment_transition' ), 10, 3 );
		add_action( 'edit_comment', array( self::class, 'comment_changed' ), 10, 1 );
		add_action( 'delete_comment', array( self::class, 'comment_changed' ), 10, 1 );
		add_action( 'edited_term', array( self::class, 'term_changed' ), 10, 3 );
		add_action( 'pre_delete_term', array( self::class, 'term_deleting' ), 10, 2 );
		add_action( 'wp_update_nav_menu', array( self::class, 'global_menu' ) );
		add_action( 'wp_update_nav_menu_item', array( self::class, 'global_menu' ) );
		add_action( 'wp_delete_nav_menu', array( self::class, 'global_menu' ) );
		add_action( 'switch_theme', array( self::class, 'global_theme' ) );
		add_action( 'customize_save_after', array( self::class, 'global_theme' ) );
		add_action( 'activated_plugin', array( self::class, 'global_plugins' ) );
		add_action( 'deactivated_plugin', array( self::class, 'global_plugins' ) );
		add_action( 'upgrader_process_complete', array( self::class, 'global_update' ) );
		add_action( 'updated_option', array( self::class, 'option_changed' ), 10, 1 );
		add_action( 'shutdown', array( self::class, 'flush' ), 0 );
	}

	public static function add( string $url, string $mode = 'exact' ): void {
		if ( '' === $url || null !== self::$global ) {
			return;
		}
		if ( 'prefix' === $mode || ! isset( self::$targets[ $url ] ) ) {
			self::$targets[ $url ] = $mode;
		}
		if ( count( self::$targets ) > self::MAX_TARGETS ) {
			self::global( 'muitos destinos relacionados' );
		}
	}

	public static function global( string $reason ): void {
		if ( null === self::$global ) {
			self::$global  = $reason;
			self::$targets = array();
		}
	}

	public static function pending(): array {
		return array(
			'global'  => self::$global,
			'targets' => self::$targets,
		);
	}

	public static function remember_old_link( $post_id ): void {
		$post = get_post( $post_id );
		if ( $post instanceof \WP_Post && 'publish' === $post->post_status ) {
			self::$old_links[ $post->ID ] = (string) get_permalink( $post );
		}
	}

	public static function post_transition( string $new, string $old, $post ): void {
		if ( ! $post instanceof \WP_Post || ( 'publish' !== $new && 'publish' !== $old ) ) {
			return;
		}
		self::post_related( $post );
	}

	public static function post_saved( $post_id, $post ): void {
		if ( $post instanceof \WP_Post && 'publish' === $post->post_status && ! wp_is_post_revision( $post ) && ! wp_is_post_autosave( $post ) ) {
			self::post_related( $post );
		}
	}

	public static function object_terms( $object_id ): void {
		$post = get_post( $object_id );
		if ( $post instanceof \WP_Post && 'publish' === $post->post_status ) {
			self::post_related( $post );
		}
	}

	/**
	 * Página do post, página inicial, arquivos de termos, autor, datas e tipo.
	 */
	public static function post_related( \WP_Post $post ): void {
		if ( in_array( $post->post_type, array( 'nav_menu_item', 'wp_navigation', 'wp_template', 'wp_template_part', 'wp_global_styles', 'wp_block' ), true ) ) {
			self::global( 'estrutura do tema, menu ou bloco reutilizável alterados' );
			return;
		}
		$type = get_post_type_object( $post->post_type );
		if ( ! $type || ! $type->public || wp_is_post_revision( $post ) ) {
			return;
		}
		$link = get_permalink( $post );
		if ( $link ) {
			self::add( $link, untrailingslashit( $link ) === untrailingslashit( home_url() ) ? 'exact' : 'prefix' );
		}
		if ( isset( self::$old_links[ $post->ID ] ) && self::$old_links[ $post->ID ] !== $link ) {
			self::add( self::$old_links[ $post->ID ], 'prefix' );
		}
		self::add( home_url( '/' ) );
		self::add( home_url( '/page/' ), 'prefix' );
		$posts_page = (int) get_option( 'page_for_posts' );
		if ( $posts_page > 0 ) {
			self::add( (string) get_permalink( $posts_page ), 'prefix' );
		}
		$archive = get_post_type_archive_link( $post->post_type );
		if ( $archive && untrailingslashit( $archive ) !== untrailingslashit( home_url() ) ) {
			self::add( $archive, 'prefix' );
		}
		foreach ( get_object_taxonomies( $post->post_type ) as $taxonomy ) {
			$terms = get_the_terms( $post, $taxonomy );
			if ( is_array( $terms ) ) {
				foreach ( $terms as $term ) {
					$term_link = get_term_link( $term );
					if ( is_string( $term_link ) ) {
						self::add( $term_link, 'prefix' );
					}
				}
			}
		}
		if ( post_type_supports( $post->post_type, 'author' ) ) {
			self::add( get_author_posts_url( (int) $post->post_author ), 'prefix' );
		}
		if ( 'post' === $post->post_type ) {
			$time = strtotime( $post->post_date );
			if ( $time ) {
				$year  = (int) gmdate( 'Y', $time );
				$month = (int) gmdate( 'm', $time );
				$day   = (int) gmdate( 'd', $time );
				foreach ( array( get_year_link( $year ), get_month_link( $year, $month ), get_day_link( $year, $month, $day ) ) as $date_link ) {
					self::add( $date_link );
					self::add( trailingslashit( $date_link ) . 'page/', 'prefix' );
				}
			}
		}
		/**
		 * Permite adicionar URLs relacionadas a um post.
		 *
		 * @param string[] $urls URLs exatas a limpar.
		 * @param \WP_Post $post Post alterado.
		 */
		foreach ( (array) apply_filters( 'nwzc_related_urls', array(), $post ) as $extra ) {
			self::add( (string) $extra );
		}
	}

	public static function comment_inserted( $comment_id, $comment ): void {
		if ( $comment instanceof \WP_Comment && '1' === (string) $comment->comment_approved ) {
			self::comment_changed( $comment_id );
		}
	}

	public static function comment_transition( $new, $old, $comment ): void {
		if ( $comment instanceof \WP_Comment && ( 'approved' === $new || 'approved' === $old ) ) {
			self::comment_changed( $comment->comment_ID );
		}
	}

	public static function comment_changed( $comment_id ): void {
		$comment = get_comment( $comment_id );
		if ( $comment instanceof \WP_Comment ) {
			$post = get_post( (int) $comment->comment_post_ID );
			if ( $post instanceof \WP_Post && 'publish' === $post->post_status ) {
				self::add( (string) get_permalink( $post ), 'prefix' );
			}
		}
	}

	public static function term_changed( $term_id, $tt_id, $taxonomy ): void {
		$link = get_term_link( (int) $term_id, (string) $taxonomy );
		if ( is_string( $link ) ) {
			self::add( $link, 'prefix' );
		}
		self::global( 'termo alterado (nome pode aparecer em menus e listas)' );
	}

	public static function term_deleting( $term_id, $taxonomy ): void {
		self::term_changed( $term_id, 0, $taxonomy );
	}

	public static function global_menu(): void {
		self::global( 'menu alterado' );
	}

	public static function global_theme(): void {
		self::global( 'tema ou personalização alterados' );
	}

	public static function global_plugins(): void {
		self::global( 'plugin ativado ou desativado' );
	}

	public static function global_update(): void {
		self::global( 'atualização de núcleo, tema ou plugin' );
	}

	public static function option_changed( $option ): void {
		$option = (string) $option;
		if ( in_array( $option, self::GLOBAL_OPTIONS, true ) || str_starts_with( $option, 'widget_' ) || str_starts_with( $option, 'theme_mods_' ) ) {
			self::global( 'opção que altera a saída pública: ' . $option );
		}
	}

	/**
	 * Executa a invalidação acumulada uma única vez, no fim da requisição.
	 */
	public static function flush(): void {
		if ( null !== self::$global ) {
			Store::purge_all( self::$global );
		} else {
			foreach ( self::$targets as $url => $mode ) {
				if ( 'prefix' === $mode ) {
					Store::purge_prefix( $url );
				} else {
					Store::purge_url( $url );
				}
			}
		}
		self::$global  = null;
		self::$targets = array();
	}
}
