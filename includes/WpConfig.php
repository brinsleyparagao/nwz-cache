<?php
/**
 * Diagnóstico e escrita controlada de WP_CACHE no wp-config.php.
 *
 * @package NIBWOZ\Cache
 */

namespace NIBWOZ\Cache;

defined( 'ABSPATH' ) || exit;

final class WpConfig {

	public const LINE_MARKER = '// NIBWOZ Cache';

	/**
	 * Localiza o wp-config.php como o wp-load.php faz.
	 */
	public static function locate(): ?string {
		if ( file_exists( ABSPATH . 'wp-config.php' ) ) {
			return ABSPATH . 'wp-config.php';
		}
		$parent = dirname( ABSPATH ) . '/wp-config.php';
		if ( file_exists( $parent ) && ! file_exists( dirname( ABSPATH ) . '/wp-settings.php' ) ) {
			return $parent;
		}
		return null;
	}

	/**
	 * Analisa o código sem executá-lo.
	 *
	 * @return array{state:string,count:int,definitions:array,open_tag:bool}
	 *   state: true | false | absent | duplicate | dynamic | unreadable | invalid
	 */
	public static function analyze_source( string $source, string $constant = 'WP_CACHE' ): array {
		try {
			$tokens = token_get_all( $source, TOKEN_PARSE );
		} catch ( \ParseError $error ) {
			return array(
				'state'       => 'invalid',
				'count'       => 0,
				'definitions' => array(),
				'open_tag'    => false,
			);
		}
		$code = array();
		foreach ( $tokens as $index => $token ) {
			if ( is_array( $token ) && in_array( $token[0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) {
				continue;
			}
			$code[] = array( $index, $token );
		}
		$definitions = array();
		$total       = count( $code );
		for ( $i = 0; $i < $total; $i++ ) {
			$token = $code[ $i ][1];
			if ( is_array( $token ) && T_CONST === $token[0] && isset( $code[ $i + 1 ] ) && is_array( $code[ $i + 1 ][1] ) && $constant === $code[ $i + 1 ][1][1] ) {
				$definitions[] = array( 'kind' => 'dynamic' );
				continue;
			}
			if ( ! is_array( $token ) || ! in_array( $token[0], array( T_STRING, T_NAME_FULLY_QUALIFIED ), true ) || 'define' !== strtolower( ltrim( $token[1], '\\' ) ) ) {
				continue;
			}
			if ( isset( $code[ $i - 1 ] ) && ( ( is_array( $code[ $i - 1 ][1] ) && in_array( $code[ $i - 1 ][1][0], array( T_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NULLSAFE_OBJECT_OPERATOR ), true ) ) ) ) {
				continue;
			}
			$open = $code[ $i + 1 ][1] ?? null;
			$name = $code[ $i + 2 ][1] ?? null;
			if ( '(' !== $open || ! is_array( $name ) || T_CONSTANT_ENCAPSED_STRING !== $name[0] ) {
				continue;
			}
			if ( trim( $name[1], '\'"' ) !== $constant || strlen( $name[1] ) !== strlen( $constant ) + 2 ) {
				continue;
			}
			if ( ',' !== ( $code[ $i + 3 ][1] ?? null ) ) {
				$definitions[] = array( 'kind' => 'dynamic' );
				continue;
			}
			$value = $code[ $i + 4 ][1] ?? null;
			$after = $code[ $i + 5 ][1] ?? null;
			if ( is_array( $value ) && T_STRING === $value[0] && in_array( strtolower( $value[1] ), array( 'true', 'false' ), true ) && ( ')' === $after || ( ',' === $after && ')' === ( $code[ $i + 6 ][1] ?? null ) ) ) ) {
				$definitions[] = array(
					'kind'        => strtolower( $value[1] ),
					'token_index' => $code[ $i + 4 ][0],
					'line'        => $value[2],
				);
			} else {
				$definitions[] = array( 'kind' => 'dynamic' );
			}
		}
		$count = count( $definitions );
		if ( 0 === $count ) {
			$state = 'absent';
		} elseif ( $count > 1 ) {
			$state = 'duplicate';
		} else {
			$state = $definitions[0]['kind'];
		}
		return array(
			'state'       => $state,
			'count'       => $count,
			'definitions' => $definitions,
			'open_tag'    => isset( $tokens[0] ) && is_array( $tokens[0] ) && T_OPEN_TAG === $tokens[0][0],
		);
	}

	/**
	 * Diagnóstico completo, incluindo o valor carregado no processo atual.
	 */
	public static function diagnose(): array {
		$path = self::locate();
		$out  = array(
			'path'     => $path,
			'state'    => 'unreadable',
			'count'    => 0,
			'loaded'   => defined( 'WP_CACHE' ) ? (bool) WP_CACHE : null,
			'writable' => false,
			'managed'  => false,
			'diverges' => false,
		);
		if ( null === $path || ! is_readable( $path ) ) {
			return $out;
		}
		$source = (string) file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- leitura sem execução.
		$result = self::analyze_source( $source );
		$out['state']    = $result['state'];
		$out['count']    = $result['count'];
		$out['writable'] = ! is_link( $path ) && wp_is_writable( $path ) && wp_is_writable( dirname( $path ) );
		$out['managed']  = str_contains( $source, self::LINE_MARKER );
		if ( 'true' === $result['state'] ) {
			$out['diverges'] = true !== $out['loaded'];
		} elseif ( in_array( $result['state'], array( 'false', 'absent' ), true ) ) {
			$out['diverges'] = true === $out['loaded'];
		}
		return $out;
	}

	/**
	 * Define WP_CACHE como true quando a situação não é ambígua.
	 *
	 * @return true|string Mensagem de erro.
	 */
	public static function enable() {
		$path = self::locate();
		if ( null === $path || ! is_readable( $path ) ) {
			return __( 'wp-config.php was not found or cannot be read.', 'nibwoz-cache' );
		}
		if ( is_link( $path ) ) {
			return __( 'wp-config.php is a symbolic link (common in automated deploys). Add the line manually in the target file.', 'nibwoz-cache' );
		}
		if ( ! wp_is_writable( $path ) || ! wp_is_writable( dirname( $path ) ) ) {
			return __( 'wp-config.php or its folder is not writable. Add the line manually.', 'nibwoz-cache' );
		}
		$source = (string) file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$result = self::analyze_source( $source );
		switch ( $result['state'] ) {
			case 'true':
				return true;
			case 'absent':
				if ( ! $result['open_tag'] ) {
					return __( 'wp-config.php does not start with the <?php tag. Nothing was changed.', 'nibwoz-cache' );
				}
				$new = self::insert_after_open_tag( $source );
				if ( null === $new ) {
					return __( 'wp-config.php starts with a namespace or has a structure that prevents a safe insertion. Add the line manually.', 'nibwoz-cache' );
				}
				break;
			case 'false':
				$new = self::replace_token( $source, $result['definitions'][0]['token_index'], 'true' );
				update_option( 'nwzc_wp_cache_original', 'false', false );
				break;
			default:
				return __( 'The WP_CACHE definition is duplicated, dynamic, or the file has a syntax error. Adjust it manually.', 'nibwoz-cache' );
		}
		return self::write_with_backup( $path, $source, $new, 'true' );
	}

	/**
	 * Remove somente a linha que o plugin inseriu.
	 *
	 * @return true|string
	 */
	public static function remove_managed_line() {
		$path = self::locate();
		if ( null === $path || ! is_readable( $path ) ) {
			return true;
		}
		$source = (string) file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$line   = "define( 'WP_CACHE', true ); " . self::LINE_MARKER . "\n";
		if ( ! str_contains( $source, $line ) ) {
			return true;
		}
		if ( is_link( $path ) || ! wp_is_writable( $path ) || ! wp_is_writable( dirname( $path ) ) ) {
			return __( 'wp-config.php is not writable; the NIBWOZ Cache line remained.', 'nibwoz-cache' );
		}
		$new = preg_replace( '/' . preg_quote( $line, '/' ) . '/', '', $source, 1 );
		return self::write_with_backup( $path, $source, (string) $new, 'absent' );
	}

	/**
	 * Insere a definição logo após a tag de abertura e depois de declarações
	 * declare(), que precisam ser as primeiras instruções do arquivo. Recusa
	 * (null) arquivos com namespace.
	 */
	/**
	 * Desfaz a troca de false para true feita pelo plugin (desinstalação).
	 *
	 * @return true|string
	 */
	public static function restore_original() {
		if ( 'false' !== get_option( 'nwzc_wp_cache_original' ) ) {
			return true;
		}
		$path = self::locate();
		if ( null === $path || ! is_readable( $path ) || is_link( $path ) || ! wp_is_writable( $path ) || ! wp_is_writable( dirname( $path ) ) ) {
			return __( 'wp-config.php is not writable; WP_CACHE remains true.', 'nibwoz-cache' );
		}
		$source = (string) file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$result = self::analyze_source( $source );
		if ( 'true' !== $result['state'] ) {
			delete_option( 'nwzc_wp_cache_original' );
			return true;
		}
		$written = self::write_with_backup( $path, $source, self::replace_token( $source, $result['definitions'][0]['token_index'], 'false' ), 'false' );
		if ( true === $written ) {
			delete_option( 'nwzc_wp_cache_original' );
		}
		return $written;
	}

	public static function insert_after_open_tag( string $source ): ?string {
		$tokens = token_get_all( $source, TOKEN_PARSE );
		$offset = strlen( $tokens[0][1] );
		$pos    = $offset;
		$count  = count( $tokens );
		for ( $i = 1; $i < $count; $i++ ) {
			$token = $tokens[ $i ];
			$text  = is_array( $token ) ? $token[1] : $token;
			if ( is_array( $token ) && in_array( $token[0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) {
				$pos += strlen( $text );
				continue;
			}
			if ( is_array( $token ) && T_NAMESPACE === $token[0] ) {
				return null;
			}
			if ( is_array( $token ) && T_DECLARE === $token[0] ) {
				for ( ; $i < $count; $i++ ) {
					$part = is_array( $tokens[ $i ] ) ? $tokens[ $i ][1] : $tokens[ $i ];
					$pos += strlen( $part );
					if ( ';' === $part ) {
						break;
					}
					if ( '{' === $part ) {
						return null;
					}
				}
				$offset = $pos;
				continue;
			}
			break;
		}
		$line = "define( 'WP_CACHE', true ); " . self::LINE_MARKER . "\n";
		if ( ! str_ends_with( substr( $source, 0, $offset ), "\n" ) ) {
			$line = "\n" . $line;
		}
		return substr( $source, 0, $offset ) . $line . substr( $source, $offset );
	}

	public static function replace_token( string $source, int $index, string $value ): string {
		$out = '';
		foreach ( token_get_all( $source, TOKEN_PARSE ) as $i => $token ) {
			$text = is_array( $token ) ? $token[1] : $token;
			$out .= $i === $index ? $value : $text;
		}
		return $out;
	}

	/**
	 * Backup protegido, gravação atômica, conferência e reversão se a conferência falhar.
	 *
	 * @return true|string
	 */
	private static function write_with_backup( string $path, string $old, string $new, string $expected ) {
		if ( null !== Store::prepare() ) {
			return __( 'The protected folder for the backup could not be prepared.', 'nibwoz-cache' );
		}
		$backup = self::backup( $old, fileperms( $path ) & 0777 );
		if ( null === $backup ) {
			return __( 'The wp-config.php backup could not be created. Nothing was changed.', 'nibwoz-cache' );
		}
		$perms = fileperms( $path ) & 0777;
		$temp  = dirname( $path ) . '/.nwzc-wpconfig-' . bin2hex( random_bytes( 6 ) ) . '.php';
		if ( ! self::write_private( $temp, $new, $perms ) ) {
			return __( 'Writing the temporary file failed. Nothing was changed.', 'nibwoz-cache' );
		}
		if ( ! @rename( $temp, $path ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions.rename_rename -- substituição atômica; WP_Filesystem::move() apaga o destino antes de mover.
			wp_delete_file( $temp );
			return __( 'Replacing wp-config.php failed. Nothing was changed.', 'nibwoz-cache' );
		}
		clearstatcache( true, $path );
		if ( function_exists( 'opcache_invalidate' ) ) {
			@opcache_invalidate( $path, true ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}
		$written = (string) file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( $written !== $new || self::analyze_source( $written )['state'] !== $expected ) {
			@file_put_contents( $path, $old, LOCK_EX ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			/* translators: %s: backup path. */
			return sprintf( __( 'The verification failed and the original content was restored. Backup: %s', 'nibwoz-cache' ), basename( $backup ) );
		}
		return true;
	}

	/**
	 * Grava arquivo já nascendo com permissões restritas (nunca mais abertas que as do original).
	 */
	private static function write_private( string $file, string $content, int $perms ): bool {
		$previous = umask( 0077 );
		$ok       = false !== @file_put_contents( $file, $content, LOCK_EX ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		umask( $previous );
		if ( $ok ) {
			Store::fs()->chmod( $file, $perms ); // mesmas permissões do original.
		}
		return $ok;
	}

	/**
	 * Backup com primeira linha que impede execução e leitura por URL.
	 */
	private static function backup( string $source, int $perms ): ?string {
		$file = Store::runtime_dir() . '/wp-config.' . gmdate( 'YmdHis' ) . '-' . bin2hex( random_bytes( 4 ) ) . '.bak.php';
		$temp = Store::runtime_dir() . '/.tmp-' . bin2hex( random_bytes( 8 ) );
		if ( ! self::write_private( $temp, "<?php exit; /* NIBWOZ Cache: backup do wp-config.php. Remova esta primeira linha para restaurar. */ ?>\n" . $source, $perms ) || ! @rename( $temp, $file ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions.rename_rename -- backup aparece completo ou não aparece.
			wp_delete_file( $temp );
			return null;
		}
		$backups = glob( Store::runtime_dir() . '/wp-config.*.bak.php' ) ?: array();
		sort( $backups );
		while ( count( $backups ) > 3 ) {
			wp_delete_file( array_shift( $backups ) );
		}
		return $file;
	}
}
