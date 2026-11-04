<?php
/**
 * Local PDF cache (see ADR 0003).
 *
 * Files live in uploads/pennylane-invoices/ under a random, non-enumerable
 * filename. The directory is hardened with deny rules + an index file, but the
 * REAL barrier is that the path is random and never emitted — access happens
 * only through the gated proxy. A TTL purge keeps it a cache, not an archive.
 *
 * File writes go through WP_Filesystem (direct method: the files are written
 * by PHP itself in the uploads folder, from cron and AJAX — never through FTP
 * credentials); deletions through wp_delete_file().
 *
 * @package HeaveInvoiceManagerForPennylane
 */

defined( 'ABSPATH' ) || exit;

final class Pennylane_Sync_Storage {

	const SUBDIR = 'pennylane-invoices';

	private static ?WP_Filesystem_Direct $fs = null;

	/**
	 * WP_Filesystem direct instance (the uploads folder is written by PHP).
	 */
	private static function fs(): WP_Filesystem_Direct {
		if ( null === self::$fs ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
			require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
			// Same defaults as core's WP_Filesystem(), which is not called in
			// cron/AJAX: WP_Filesystem_Direct::chmod() relies on them.
			if ( ! defined( 'FS_CHMOD_DIR' ) ) {
				define( 'FS_CHMOD_DIR', ( fileperms( ABSPATH ) & 0777 | 0755 ) );
			}
			if ( ! defined( 'FS_CHMOD_FILE' ) ) {
				define( 'FS_CHMOD_FILE', ( fileperms( ABSPATH . 'index.php' ) & 0777 | 0644 ) );
			}
			self::$fs = new WP_Filesystem_Direct( null );
		}
		return self::$fs;
	}

	private static function put( string $path, string $content ): bool {
		return (bool) self::fs()->put_contents( $path, $content, FS_CHMOD_FILE );
	}

	/**
	 * Absolute path to the storage directory (without trailing slash).
	 */
	public static function dir(): string {
		$uploads = wp_upload_dir();
		return trailingslashit( $uploads['basedir'] ) . self::SUBDIR;
	}

	/**
	 * Create the directory and drop protection files. Idempotent.
	 *
	 * @return bool True if the directory exists and is usable.
	 */
	public static function ensure_protected(): bool {
		$dir = self::dir();
		if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			return false;
		}

		// Always (re)write the .htaccess so existing installs pick up hardening.
		$htaccess = $dir . '/.htaccess';
		$rules    = self::htaccess_rules();
		if ( ! file_exists( $htaccess ) || md5_file( $htaccess ) !== md5( $rules ) ) {
			self::put( $htaccess, $rules );
		}

		$index = $dir . '/index.html';
		if ( ! file_exists( $index ) ) {
			self::put( $index, '' );
		}

		return true;
	}

	/**
	 * Hardened .htaccess: deny direct access AND neutralise script execution,
	 * so even a stray uploaded .php in this dir cannot be run (Apache).
	 */
	private static function htaccess_rules(): string {
		return implode(
			"\n",
			array(
				'# Heave Invoice Manager for Pennylane - deny direct access + disable script execution.',
				'<IfModule mod_authz_core.c>',
				'	Require all denied',
				'</IfModule>',
				'<IfModule !mod_authz_core.c>',
				'	Order deny,allow',
				'	Deny from all',
				'</IfModule>',
				'# Never execute interpreters in this directory.',
				'<IfModule mod_php.c>',
				'	php_admin_flag engine off',
				'</IfModule>',
				'<IfModule mod_php7.c>',
				'	php_admin_flag engine off',
				'</IfModule>',
				'<IfModule mod_php8.c>',
				'	php_admin_flag engine off',
				'</IfModule>',
				'<FilesMatch "\.(php|phtml|phar|php[0-9]|pl|py|cgi|asp|sh)$">',
				'	<IfModule mod_authz_core.c>',
				'		Require all denied',
				'	</IfModule>',
				'	<IfModule !mod_authz_core.c>',
				'		Deny from all',
				'	</IfModule>',
				'</FilesMatch>',
				'',
			)
		);
	}

	/**
	 * Generate a fresh random storage token (filename without extension).
	 */
	public static function new_token(): string {
		return bin2hex( random_bytes( 16 ) ); // 128 bits, 32 hex chars.
	}

	/**
	 * Validate a token shape before touching the filesystem (defence against
	 * any path traversal via a tampered meta value).
	 */
	public static function is_valid_token( string $token ): bool {
		return (bool) preg_match( '/^[a-f0-9]{32}$/', $token );
	}

	/**
	 * Absolute path for a token, or '' if the token is malformed.
	 */
	public static function path( string $token ): string {
		if ( ! self::is_valid_token( $token ) ) {
			return '';
		}
		return self::dir() . '/' . $token . '.pdf';
	}

	public static function exists( string $token ): bool {
		$path = self::path( $token );
		return '' !== $path && is_file( $path );
	}

	/**
	 * Cheap content check: a 200 response from an intermediary (Cloudflare
	 * challenge, maintenance page…) can carry HTML instead of the PDF. Never
	 * cache or serve such a body as application/pdf. The PDF header must sit
	 * in the first 1024 bytes (per spec; offset 0 in practice).
	 */
	public static function looks_like_pdf( string $body ): bool {
		return '' !== $body && false !== strpos( substr( $body, 0, 1024 ), '%PDF-' );
	}

	const MAX_PDF_BYTES = 25 * 1024 * 1024;

	/**
	 * Download a PDF from a URL given by the Pennylane API — the ONLY place
	 * the plugin fetches a URL it did not build itself, so it is locked down:
	 * - https only;
	 * - wp_safe_remote_get: private / loopback / reserved IPs refused, on the
	 *   initial URL and on every redirect (SSRF);
	 * - body capped (a huge response can't exhaust PHP memory);
	 * - TLS verified, and the body must actually be a PDF.
	 *
	 * @return string|WP_Error Validated PDF bytes.
	 */
	public static function fetch_pdf( string $pdf_url ) {
		if ( 'https' !== wp_parse_url( $pdf_url, PHP_URL_SCHEME ) || ! wp_http_validate_url( $pdf_url ) ) {
			return new WP_Error( 'pennylane_pdf_url', 'Refused PDF URL' );
		}
		$response = wp_safe_remote_get(
			$pdf_url,
			array(
				'timeout'             => 25,
				'sslverify'           => true,
				'redirection'         => 3,
				'limit_response_size' => self::MAX_PDF_BYTES,
			)
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		if ( 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return new WP_Error( 'pennylane_pdf_http', 'Bad status' );
		}
		$body = (string) wp_remote_retrieve_body( $response );
		if ( ! self::looks_like_pdf( $body ) ) {
			// A 200 that is not a PDF (interstitial / error page) is a failure.
			return new WP_Error( 'pennylane_pdf_body', 'Not a PDF' );
		}
		return $body;
	}

	/**
	 * Fetch a PDF from a URL and store it. Returns the token, or '' on failure.
	 */
	public static function store_from_url( string $pdf_url ): string {
		$body = self::fetch_pdf( $pdf_url );
		return is_wp_error( $body ) ? '' : self::store_bytes( $body );
	}

	/**
	 * Store already-fetched PDF bytes. Returns the token, or '' on failure
	 * (including when the bytes are not actually a PDF).
	 */
	public static function store_bytes( string $body ): string {
		if ( ! self::looks_like_pdf( $body ) || ! self::ensure_protected() ) {
			return '';
		}
		$token = self::new_token();
		$path  = self::path( $token );
		if ( '' === $path || ! self::put( $path, $body ) ) {
			return '';
		}
		return $token;
	}

	public static function read( string $token ): ?string {
		$path = self::path( $token );
		if ( '' === $path || ! is_file( $path ) ) {
			return null;
		}
		$body = self::fs()->get_contents( $path );
		return false === $body ? null : (string) $body;
	}

	public static function delete( string $token ): void {
		$path = self::path( $token );
		if ( '' !== $path && is_file( $path ) ) {
			wp_delete_file( $path );
		}
	}

	/**
	 * Materialise PDF bytes as a customer-named file for an email attachment.
	 *
	 * The mailer uses the file's basename as the attachment name, so we must
	 * NOT attach the cached `<token>.pdf` directly: the token is the access
	 * barrier of this directory and must never leak. Instead the bytes are
	 * copied under a friendly name inside a random `tmp-*` subdirectory of the
	 * protected dir (inherits .htaccess on Apache; random path on NGINX).
	 *
	 * @return string Absolute file path, or '' on failure. Caller MUST call
	 *                cleanup_export() after sending; a daily purge catches
	 *                leftovers from crashes.
	 */
	public static function export_for_attachment( string $body, string $filename ): string {
		if ( ! self::looks_like_pdf( $body ) || ! self::ensure_protected() ) {
			return '';
		}
		$sub = self::dir() . '/tmp-' . bin2hex( random_bytes( 16 ) );
		if ( ! wp_mkdir_p( $sub ) ) {
			return '';
		}
		$filename = sanitize_file_name( $filename );
		if ( '' === $filename || '.pdf' !== substr( $filename, -4 ) ) {
			$filename = 'invoice.pdf';
		}
		$path = $sub . '/' . $filename;
		return self::put( $path, $body ) ? $path : '';
	}

	/**
	 * Remove an attachment export (file + its tmp-* subdirectory). Refuses to
	 * touch anything outside our own export subdirectories.
	 */
	public static function cleanup_export( string $path ): void {
		$dir = dirname( $path );
		if ( 0 !== strpos( $dir, self::dir() . '/tmp-' ) ) {
			return;
		}
		self::remove_dir( $dir );
	}

	/**
	 * Delete a directory and the plain files it contains (one level).
	 */
	private static function remove_dir( string $dir ): bool {
		// scandir(), not glob(GLOB_BRACE): unavailable on musl PHP (Alpine).
		$names = scandir( $dir );
		foreach ( false === $names ? array() : $names as $name ) {
			if ( '.' !== $name && '..' !== $name && is_file( $dir . '/' . $name ) ) {
				wp_delete_file( $dir . '/' . $name );
			}
		}
		return (bool) self::fs()->rmdir( $dir );
	}

	/**
	 * Remove export subdirectories older than a day (crash between send and
	 * cleanup). Returns the number of directories removed.
	 */
	public static function purge_exports(): int {
		$removed = 0;
		$cutoff  = time() - DAY_IN_SECONDS;
		foreach ( (array) glob( self::dir() . '/tmp-*', GLOB_ONLYDIR ) as $sub ) {
			if ( filemtime( $sub ) < $cutoff && self::remove_dir( $sub ) ) {
				++$removed;
			}
		}
		return $removed;
	}

	/**
	 * Delete cached PDFs older than $days. Returns the number removed.
	 */
	public static function purge_older_than( int $days ): int {
		$dir = self::dir();
		if ( ! is_dir( $dir ) ) {
			return 0;
		}
		$cutoff  = time() - ( max( 1, $days ) * DAY_IN_SECONDS );
		$removed = 0;
		foreach ( (array) glob( $dir . '/*.pdf' ) as $file ) {
			if ( is_file( $file ) && filemtime( $file ) < $cutoff ) {
				wp_delete_file( $file );
				if ( ! file_exists( $file ) ) {
					++$removed;
				}
			}
		}
		return $removed;
	}

	/**
	 * Audit the storage directory: confirm it holds only PDFs + the two
	 * protection files, and flag anything unexpected (e.g. a stray script).
	 *
	 * @return array{exists:bool,pdf_count:int,has_htaccess:bool,has_index:bool,unexpected:array<int,string>}
	 */
	public static function audit(): array {
		$dir    = self::dir();
		$result = array(
			'exists'       => is_dir( $dir ),
			'pdf_count'    => 0,
			'has_htaccess' => false,
			'has_index'    => false,
			'unexpected'   => array(),
		);
		if ( ! $result['exists'] ) {
			return $result;
		}

		// scandir() rather than glob(GLOB_BRACE): the brace flag is not
		// available on musl-based PHP builds (Alpine) and dotfiles matter here.
		$names = scandir( $dir );
		if ( false === $names ) {
			return $result;
		}
		foreach ( $names as $name ) {
			if ( '.' === $name || '..' === $name || ! is_file( $dir . '/' . $name ) ) {
				continue;
			}
			if ( '.htaccess' === $name ) {
				$result['has_htaccess'] = true;
			} elseif ( 'index.html' === $name ) {
				$result['has_index'] = true;
			} elseif ( preg_match( '/^[a-f0-9]{32}\.pdf$/', $name ) ) {
				++$result['pdf_count'];
			} else {
				// Anything else is unexpected (and never written by this plugin).
				$result['unexpected'][] = $name;
			}
		}

		return $result;
	}

	/**
	 * Remove the whole directory (used on uninstall), protection files included.
	 */
	public static function delete_all(): void {
		$dir = self::dir();
		if ( ! is_dir( $dir ) ) {
			return;
		}
		$names = scandir( $dir );
		foreach ( false === $names ? array() : $names as $name ) {
			if ( '.' === $name || '..' === $name ) {
				continue;
			}
			$entry = $dir . '/' . $name;
			if ( is_file( $entry ) ) {
				wp_delete_file( $entry );
			} elseif ( is_dir( $entry ) && 0 === strpos( $name, 'tmp-' ) ) {
				self::remove_dir( $entry );
			}
		}
		self::fs()->rmdir( $dir );
	}
}
