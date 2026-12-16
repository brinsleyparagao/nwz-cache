<?php
/**
 * Plugin Name:       NIBWOZ Cache
 * Plugin URI:        https://nibwoz.com/
 * Description:       Public page cache, sitemap preloading and optional HTML, CSS and JavaScript optimizations.
 * Version:           1.3.10
 * Requires at least: 7.0
 * Requires PHP:      8.3
 * Author:            Brinsley Aragão / NIBWOZ
 * Author URI:        https://nibwoz.com/sobre/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       nibwoz-cache
 * Domain Path:       /languages
 *
 * @package NIBWOZ\Cache
 */

defined( 'ABSPATH' ) || exit;

define( 'NWZC_VERSION', '1.3.10' );
define( 'NWZC_FILE', __FILE__ );
define( 'NWZC_DIR', plugin_dir_path( __FILE__ ) );
define( 'NWZC_URL', plugin_dir_url( __FILE__ ) );

/**
 * Requisitos verificados com sintaxe compatível com versões antigas do PHP.
 */
function nwzc_requirements_error() {
	global $wp_version;
	if ( version_compare( PHP_VERSION, '8.3', '<' ) ) {
		/* translators: %s: PHP version. */
		return sprintf( __( 'NIBWOZ Cache requires PHP 8.3 or later. Current version: %s.', 'nibwoz-cache' ), PHP_VERSION );
	}
	if ( version_compare( $wp_version, '7.0', '<' ) ) {
		/* translators: %s: WordPress version. */
		return sprintf( __( 'NIBWOZ Cache requires WordPress 7.0 or later. Current version: %s.', 'nibwoz-cache' ), $wp_version );
	}
	return '';
}

if ( '' !== nwzc_requirements_error() ) {
	add_action(
		'admin_notices',
		function () {
			echo '<div class="notice notice-error"><p>' . esc_html( nwzc_requirements_error() ) . '</p></div>';
		}
	);
	register_activation_hook(
		__FILE__,
		function () {
			wp_die( esc_html( nwzc_requirements_error() ), '', array( 'back_link' => true ) );
		}
	);
	return;
}

spl_autoload_register(
	static function ( $class ) {
		$prefix = 'NIBWOZ\\Cache\\';
		if ( 0 !== strpos( $class, $prefix ) ) {
			return;
		}
		$name = substr( $class, strlen( $prefix ) );
		if ( preg_match( '/^[A-Za-z]+$/', $name ) ) {
			$file = NWZC_DIR . 'includes/' . $name . '.php';
			if ( is_file( $file ) ) {
				require_once $file;
			}
		}
	}
);

register_activation_hook( __FILE__, array( \NIBWOZ\Cache\Plugin::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( \NIBWOZ\Cache\Plugin::class, 'deactivate' ) );

\NIBWOZ\Cache\Plugin::boot();
