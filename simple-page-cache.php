<?php
/**
 * Plugin Name: Simple Page Cache (MU Drop-In)
 * Description: Zero-config, single-file WordPress full-page file cache. Drop into wp-content/mu-plugins/ to start caching immediately. Includes WP-CLI management and optional advanced-cache.php early-boot mode.
 * Version: 1.0.0
 * Author: Antigravity
 * License: GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/* =========================================================================
 * Configuration (override in wp-config.php if desired)
 * ========================================================================= */

if ( ! defined( 'SPC_CACHE_TTL' ) ) {
	define( 'SPC_CACHE_TTL', 3600 ); // 1 hour (0 = never expire until purged)
}

if ( ! defined( 'SPC_CACHE_DIR' ) ) {
	$spc_content_dir = defined( 'WP_CONTENT_DIR' ) ? WP_CONTENT_DIR : ABSPATH . 'wp-content';
	define( 'SPC_CACHE_DIR', rtrim( $spc_content_dir, '/\\' ) . '/cache/simple-page-cache' );
}

if ( ! defined( 'SPC_ADD_FOOTER_COMMENT' ) ) {
	define( 'SPC_ADD_FOOTER_COMMENT', true );
}

if ( ! defined( 'SPC_PURGE_ALL_ON_UPDATE' ) ) {
	define( 'SPC_PURGE_ALL_ON_UPDATE', false );
}

if ( ! defined( 'SPC_DROPIN_SIGNATURE' ) ) {
	define( 'SPC_DROPIN_SIGNATURE', 'SIMPLE_PAGE_CACHE_DROPIN_V1' );
}

if ( ! defined( 'SPC_HTACCESS_MARKER' ) ) {
	define( 'SPC_HTACCESS_MARKER', 'Simple Page Cache' );
}

if ( ! defined( 'SPC_CRON_HOOK' ) ) {
	define( 'SPC_CRON_HOOK', 'spc_purge_expired_cache' );
}

/* =========================================================================
 * Core Engine (safe to run at advanced-cache.php OR mu-plugins stage)
 * ========================================================================= */

if ( ! class_exists( 'Simple_Page_Cache' ) ) {

	class Simple_Page_Cache {

		/**
		 * Marketing/tracking query parameters that can be ignored for cache keys.
		 *
		 * @var string[]
		 */
		private static $ignored_query_params = array(
			'utm_source',
			'utm_medium',
			'utm_campaign',
			'utm_term',
			'utm_content',
			'utm_id',
			'fbclid',
			'gclid',
			'dclid',
			'msclkid',
			'mc_cid',
			'mc_eid',
			'_ga',
			'_gl',
			'ref',
		);

		/**
		 * Cookie prefixes that force a cache bypass.
		 *
		 * @var string[]
		 */
		private static $bypass_cookie_prefixes = array(
			// WordPress core.
			'wordpress_logged_in_',
			'comment_author_',
			'wp-postpass_',
			// PHP native sessions.
			'PHPSESSID',
			// WooCommerce & e-commerce.
			'woocommerce_items_in_cart',
			'woocommerce_cart_hash',
			'wp_woocommerce_session_',
			'edd_items_in_cart',
			'yith_wcwl_session_',
			// Multi-currency switchers.
			'wmc_current_currency',
			'aelia_cs_selected_currency',
			'wcml_client_currency',
			// LMS & membership plugins (guest sessions / quizzes / progress).
			'learndash_',
			'tutor_',
			'llms_',
			'lp_',
			'sensei_',
			'mp_',
			'pmpro_',
		);

		/**
		 * URI prefixes/patterns that should never be cached.
		 *
		 * @var string[]
		 */
		private static $bypass_uri_prefixes = array(
			'/wp-admin',
			'/wp-login.php',
			'/wp-signup.php',
			'/wp-activate.php',
			'/wp-cron.php',
			'/xmlrpc.php',
			'/wp-json',
			'/cart',
			'/checkout',
			'/my-account',
			'/lost-password',
			'/reset-password',
			'/student-dashboard',
			'/dashboard',
		);

		/**
		 * Merge default list with an optional wp-config.php constant (array or comma-separated string).
		 *
		 * @param string[] $defaults
		 * @param string   $const_name
		 * @return string[]
		 */
		private static function merge_config_list( $defaults, $const_name ) {
			if ( ! defined( $const_name ) ) {
				return $defaults;
			}

			$extra = constant( $const_name );
			if ( is_string( $extra ) ) {
				$extra = array_map( 'trim', explode( ',', $extra ) );
			}

			if ( ! is_array( $extra ) ) {
				return $defaults;
			}

			$extra = array_filter( $extra, 'strlen' );
			return array_values( array_unique( array_merge( $defaults, $extra ) ) );
		}

		/**
		 * Whether the current request was already checked for early serve.
		 *
		 * @var bool
		 */
		private static $early_checked = false;

		/**
		 * Cached target file path for the current request.
		 *
		 * @var string|null
		 */
		private static $current_cache_file = null;

		/**
		 * Attempt to serve a cached page immediately.
		 *
		 * @param string $stage 'advanced-cache' or 'mu-plugin'.
		 * @return void
		 */
		public static function maybe_serve_cache( $stage = 'mu-plugin' ) {
			if ( self::$early_checked ) {
				return;
			}
			self::$early_checked = true;

			if ( ! self::is_request_cacheable_early() ) {
				return;
			}

			$cache_file = self::get_current_request_cache_file();
			if ( ! $cache_file ) {
				return;
			}

			self::$current_cache_file = $cache_file;

			if ( ! is_file( $cache_file ) || ! is_readable( $cache_file ) ) {
				return;
			}

			$mtime = @filemtime( $cache_file );
			if ( false === $mtime ) {
				return;
			}

			if ( SPC_CACHE_TTL > 0 && ( time() - $mtime ) > SPC_CACHE_TTL ) {
				return;
			}

			// Serve cached file.
			$accept_encoding = isset( $_SERVER['HTTP_ACCEPT_ENCODING'] ) ? (string) $_SERVER['HTTP_ACCEPT_ENCODING'] : '';
			$gz_file         = $cache_file . '.gz';
			$can_serve_gz    = (
				false !== stripos( $accept_encoding, 'gzip' ) &&
				! ini_get( 'zlib.output_compression' ) &&
				is_file( $gz_file ) &&
				is_readable( $gz_file )
			);

			if ( ! headers_sent() ) {
				header( 'Content-Type: text/html; charset=UTF-8' );
				header( 'X-Simple-Cache: HIT (' . $stage . ')' );
				header( 'X-Simple-Cache-Age: ' . ( time() - $mtime ) );
				header( 'Vary: Accept-Encoding' );

				if ( $can_serve_gz ) {
					header( 'Content-Encoding: gzip' );
					header( 'Content-Length: ' . filesize( $gz_file ) );
				} else {
					header( 'Content-Length: ' . filesize( $cache_file ) );
				}
			}

			$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( (string) $_SERVER['REQUEST_METHOD'] ) : 'GET';
			if ( 'HEAD' !== $method ) {
				readfile( $can_serve_gz ? $gz_file : $cache_file );
			}

			exit;
		}

		/**
		 * Early request checks (available before WordPress core loads).
		 *
		 * @return bool
		 */
		public static function is_request_cacheable_early() {
			if ( PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg' ) {
				return false;
			}

			if ( defined( 'WP_CLI' ) && WP_CLI ) {
				return false;
			}

			if ( defined( 'DONOTCACHEPAGE' ) && DONOTCACHEPAGE ) {
				return false;
			}

			if ( defined( 'DOING_AJAX' ) && DOING_AJAX ) {
				return false;
			}

			if ( defined( 'DOING_CRON' ) && DOING_CRON ) {
				return false;
			}

			if ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) {
				return false;
			}

			if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
				return false;
			}

			$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( (string) $_SERVER['REQUEST_METHOD'] ) : '';
			if ( 'GET' !== $method && 'HEAD' !== $method ) {
				return false;
			}

			if ( empty( $_SERVER['HTTP_HOST'] ) || empty( $_SERVER['REQUEST_URI'] ) ) {
				return false;
			}

			// Bypass if any logged-in / dynamic cookie is present.
			if ( ! empty( $_COOKIE ) && is_array( $_COOKIE ) ) {
				$cookie_prefixes = self::merge_config_list( self::$bypass_cookie_prefixes, 'SPC_BYPASS_COOKIES' );
				foreach ( $_COOKIE as $name => $value ) {
					if ( '' === $value ) {
						continue;
					}
					foreach ( $cookie_prefixes as $prefix ) {
						if ( 0 === strpos( $name, $prefix ) ) {
							return false;
						}
					}
				}
			}

			$raw_uri = (string) $_SERVER['REQUEST_URI'];
			$parsed  = parse_url( $raw_uri );
			if ( false === $parsed ) {
				return false;
			}

			$path = isset( $parsed['path'] ) ? $parsed['path'] : '/';

			// Block path traversal or null bytes.
			if ( false !== strpos( $path, '..' ) || false !== strpos( $path, "\0" ) ) {
				return false;
			}

			// Bypass known dynamic paths.
			$lower_path   = strtolower( $path );
			$uri_prefixes = self::merge_config_list( self::$bypass_uri_prefixes, 'SPC_BYPASS_URIS' );
			foreach ( $uri_prefixes as $prefix ) {
				$normalized_prefix = '/' . ltrim( strtolower( $prefix ), '/' );
				if ( 0 === strpos( $lower_path, $normalized_prefix ) ) {
					return false;
				}
			}

			// Bypass robots.txt, sitemaps, and direct PHP scripts (other than index.php).
			if ( preg_match( '#/(robots\.txt|sitemap[^/]*\.xml)$#i', $lower_path ) ) {
				return false;
			}
			if ( preg_match( '#\.php$#i', $lower_path ) && '/index.php' !== $lower_path ) {
				return false;
			}

			// Check query string: allow only ignored marketing params.
			if ( ! empty( $parsed['query'] ) ) {
				parse_str( $parsed['query'], $query_vars );
				if ( is_array( $query_vars ) ) {
					foreach ( array_keys( $query_vars ) as $key ) {
						if ( ! in_array( strtolower( (string) $key ), self::$ignored_query_params, true ) ) {
							return false;
						}
					}
				}
			}

			return true;
		}

		/**
		 * Start output buffering on template_redirect for cache misses.
		 *
		 * @return void
		 */
		public static function start_buffer() {
			if ( ! self::is_request_cacheable_wp() ) {
				if ( ! headers_sent() ) {
					header( 'X-Simple-Cache: BYPASS' );
				}
				return;
			}

			$cache_file = self::$current_cache_file ? self::$current_cache_file : self::get_current_request_cache_file();
			if ( ! $cache_file ) {
				return;
			}

			self::$current_cache_file = $cache_file;

			if ( ! headers_sent() ) {
				header( 'X-Simple-Cache: MISS' );
			}

			ob_start( array( __CLASS__, 'ob_callback' ) );
		}

		/**
		 * WordPress-aware cacheability checks (run on template_redirect).
		 *
		 * @return bool
		 */
		public static function is_request_cacheable_wp() {
			if ( ! self::is_request_cacheable_early() ) {
				return false;
			}

			if ( function_exists( 'is_admin' ) && is_admin() ) {
				return false;
			}

			if ( function_exists( 'is_user_logged_in' ) && is_user_logged_in() ) {
				return false;
			}

			if ( function_exists( 'is_404' ) && is_404() ) {
				return false;
			}

			if ( function_exists( 'is_search' ) && is_search() ) {
				return false;
			}

			if ( function_exists( 'is_feed' ) && is_feed() ) {
				return false;
			}

			if ( function_exists( 'is_preview' ) && is_preview() ) {
				return false;
			}

			if ( function_exists( 'is_trackback' ) && is_trackback() ) {
				return false;
			}

			if ( function_exists( 'is_robots' ) && is_robots() ) {
				return false;
			}

			if ( function_exists( 'is_customize_preview' ) && is_customize_preview() ) {
				return false;
			}

			if ( function_exists( 'post_password_required' ) && post_password_required() ) {
				return false;
			}

			// WooCommerce dynamic pages.
			if ( function_exists( 'is_cart' ) && is_cart() ) {
				return false;
			}
			if ( function_exists( 'is_checkout' ) && is_checkout() ) {
				return false;
			}
			if ( function_exists( 'is_account_page' ) && is_account_page() ) {
				return false;
			}

			/**
			 * Filter whether the current request should be cached.
			 *
			 * @param bool $cacheable
			 */
			if ( function_exists( 'apply_filters' ) ) {
				return (bool) apply_filters( 'spc_is_request_cacheable', true );
			}

			return true;
		}

		/**
		 * Output buffer callback: validate response and write to disk.
		 *
		 * @param string $buffer
		 * @return string
		 */
		public static function ob_callback( $buffer ) {
			if ( ! is_string( $buffer ) || strlen( $buffer ) < 100 ) {
				return $buffer;
			}

			if ( defined( 'DONOTCACHEPAGE' ) && DONOTCACHEPAGE ) {
				return $buffer;
			}

			$status = function_exists( 'http_response_code' ) ? http_response_code() : 200;
			if ( false !== $status && 200 !== (int) $status ) {
				return $buffer;
			}

			// Inspect response headers to avoid caching cookies, non-HTML, or no-store responses.
			if ( function_exists( 'headers_list' ) ) {
				foreach ( headers_list() as $header ) {
					$lower = strtolower( $header );
					if ( 0 === strpos( $lower, 'set-cookie:' ) ) {
						return $buffer;
					}
					if ( 0 === strpos( $lower, 'content-type:' ) && false === strpos( $lower, 'text/html' ) ) {
						return $buffer;
					}
					if ( 0 === strpos( $lower, 'cache-control:' ) ) {
						if (
							false !== strpos( $lower, 'no-store' ) ||
							false !== strpos( $lower, 'no-cache' ) ||
							false !== strpos( $lower, 'private' )
						) {
							return $buffer;
						}
					}
				}
			}

			// Ensure complete HTML document.
			if ( false === stripos( $buffer, '</html>' ) ) {
				return $buffer;
			}

			$cache_file = self::$current_cache_file;
			if ( ! $cache_file ) {
				return $buffer;
			}

			$to_store = $buffer;
			if ( SPC_ADD_FOOTER_COMMENT ) {
				$timestamp = gmdate( 'Y-m-d H:i:s' ) . ' UTC';
				$to_store .= "\n<!-- Simple Page Cache: cached at {$timestamp} -->";
			}

			self::write_cache_file( $cache_file, $to_store );

			return $buffer;
		}

		/**
		 * Atomically write the HTML cache file (and optional .gz twin).
		 *
		 * @param string $cache_file
		 * @param string $contents
		 * @return bool
		 */
		private static function write_cache_file( $cache_file, $contents ) {
			self::ensure_cache_root();

			$dir = dirname( $cache_file );
			if ( ! is_dir( $dir ) && ! @mkdir( $dir, 0755, true ) && ! is_dir( $dir ) ) {
				return false;
			}

			$tmp_suffix = '.tmp.' . getmypid() . '.' . mt_rand( 1000, 9999 );
			$tmp_file   = $cache_file . $tmp_suffix;

			if ( false === @file_put_contents( $tmp_file, $contents, LOCK_EX ) ) {
				@unlink( $tmp_file );
				return false;
			}

			if ( ! @rename( $tmp_file, $cache_file ) ) {
				@unlink( $tmp_file );
				return false;
			}

			// Also write pre-compressed gzip file for fast serving.
			if ( function_exists( 'gzencode' ) ) {
				$gz_data = @gzencode( $contents, 6 );
				if ( false !== $gz_data ) {
					$gz_tmp = $cache_file . '.gz' . $tmp_suffix;
					if ( false !== @file_put_contents( $gz_tmp, $gz_data, LOCK_EX ) ) {
						if ( ! @rename( $gz_tmp, $cache_file . '.gz' ) ) {
							@unlink( $gz_tmp );
						}
					} else {
						@unlink( $gz_tmp );
					}
				}
			}

			return true;
		}

		/**
		 * Ensure cache root exists and is protected from direct browsing.
		 *
		 * @return void
		 */
		public static function ensure_cache_root() {
			$root = SPC_CACHE_DIR;
			if ( ! is_dir( $root ) ) {
				@mkdir( $root, 0755, true );
			}

			$index_file = $root . '/index.php';
			if ( is_dir( $root ) && ! file_exists( $index_file ) ) {
				@file_put_contents( $index_file, "<?php\n// Silence is golden.\n" );
			}

			$htaccess_file = $root . '/.htaccess';
			if ( is_dir( $root ) && ! file_exists( $htaccess_file ) ) {
				$rules = "Options -Indexes\n<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n";
				@file_put_contents( $htaccess_file, $rules );
			}
		}

		/**
		 * Compute the cache file path for the current HTTP request.
		 *
		 * @return string|null
		 */
		public static function get_current_request_cache_file() {
			if ( empty( $_SERVER['HTTP_HOST'] ) || empty( $_SERVER['REQUEST_URI'] ) ) {
				return null;
			}

			$scheme = self::is_https() ? 'https' : 'http';
			$host   = (string) $_SERVER['HTTP_HOST'];
			$parsed = parse_url( (string) $_SERVER['REQUEST_URI'] );
			$path   = isset( $parsed['path'] ) ? $parsed['path'] : '/';

			return self::build_cache_file_path( $scheme, $host, $path );
		}

		/**
		 * Convert any full URL to its corresponding cache file path.
		 *
		 * @param string $url
		 * @return string|null
		 */
		public static function url_to_cache_file( $url ) {
			$parsed = parse_url( $url );
			if ( false === $parsed || empty( $parsed['host'] ) ) {
				return null;
			}

			$scheme = ! empty( $parsed['scheme'] ) ? strtolower( $parsed['scheme'] ) : 'http';
			$host   = $parsed['host'];
			if ( ! empty( $parsed['port'] ) ) {
				$host .= ':' . $parsed['port'];
			}
			$path = isset( $parsed['path'] ) ? $parsed['path'] : '/';

			return self::build_cache_file_path( $scheme, $host, $path );
		}

		/**
		 * Build a safe, deterministic filesystem path for scheme + host + path.
		 *
		 * @param string $scheme
		 * @param string $host
		 * @param string $path
		 * @return string|null
		 */
		private static function build_cache_file_path( $scheme, $host, $path ) {
			$scheme = ( 'https' === strtolower( $scheme ) ) ? 'https' : 'http';

			// Strip port if default, sanitize host.
			$host = strtolower( preg_replace( '/[^a-zA-Z0-9\.\-:]/', '', $host ) );
			$host = str_replace( ':', '_', $host );
			if ( '' === $host ) {
				return null;
			}

			$decoded_path = rawurldecode( $path );
			if ( false !== strpos( $decoded_path, '..' ) || false !== strpos( $decoded_path, "\0" ) ) {
				return null;
			}

			$segments       = array_filter( explode( '/', trim( $decoded_path, '/' ) ), 'strlen' );
			$safe_segments  = array();
			foreach ( $segments as $seg ) {
				if ( preg_match( '/^[a-zA-Z0-9\-_\.]+$/', $seg ) && strlen( $seg ) <= 100 && '.' !== $seg && '..' !== $seg ) {
					$safe_segments[] = $seg;
				} else {
					$safe_segments[] = 'h_' . md5( $seg );
				}
			}

			$relative = $scheme . '/' . $host;
			if ( ! empty( $safe_segments ) ) {
				$relative .= '/' . implode( '/', $safe_segments );
			}

			return rtrim( SPC_CACHE_DIR, '/\\' ) . '/' . $relative . '/index.html';
		}

		/**
		 * Detect HTTPS including behind reverse proxies / load balancers.
		 *
		 * @return bool
		 */
		private static function is_https() {
			if ( ! empty( $_SERVER['HTTPS'] ) && 'off' !== strtolower( (string) $_SERVER['HTTPS'] ) ) {
				return true;
			}
			if ( isset( $_SERVER['SERVER_PORT'] ) && 443 === (int) $_SERVER['SERVER_PORT'] ) {
				return true;
			}
			if ( isset( $_SERVER['HTTP_X_FORWARDED_PROTO'] ) && 'https' === strtolower( (string) $_SERVER['HTTP_X_FORWARDED_PROTO'] ) ) {
				return true;
			}
			return false;
		}

		/* =====================================================================
		 * Cache Purging
		 * ===================================================================== */

		/**
		 * Purge the entire page cache.
		 *
		 * @return int Number of cached HTML pages removed.
		 */
		public static function purge_all() {
			$root = SPC_CACHE_DIR;
			if ( ! is_dir( $root ) ) {
				return 0;
			}

			$removed = 0;
			foreach ( array( 'http', 'https' ) as $scheme ) {
				$scheme_dir = $root . '/' . $scheme;
				if ( is_dir( $scheme_dir ) ) {
					$removed += self::delete_dir_recursive( $scheme_dir );
				}
			}

			if ( function_exists( 'do_action' ) ) {
				do_action( 'spc_cache_purged_all', $removed );
			}

			return $removed;
		}

		/**
		 * Purge only expired cached pages (older than SPC_CACHE_TTL) and stale temp files.
		 *
		 * @return int Number of expired cached HTML pages removed.
		 */
		public static function purge_expired() {
			$ttl = (int) SPC_CACHE_TTL;
			if ( $ttl <= 0 ) {
				return 0;
			}

			$root = SPC_CACHE_DIR;
			if ( ! is_dir( $root ) ) {
				return 0;
			}

			$now     = time();
			$removed = 0;

			foreach ( array( 'http', 'https' ) as $scheme ) {
				$scheme_dir = $root . '/' . $scheme;
				if ( is_dir( $scheme_dir ) ) {
					$removed += self::purge_expired_dir( $scheme_dir, $now, $ttl );
				}
			}

			return $removed;
		}

		/**
		 * Recursively remove expired cache files from a directory and prune empty directories.
		 *
		 * @param string $dir
		 * @param int    $now
		 * @param int    $ttl
		 * @return int
		 */
		private static function purge_expired_dir( $dir, $now, $ttl ) {
			$removed = 0;
			if ( ! is_dir( $dir ) ) {
				return 0;
			}

			$items = @scandir( $dir );
			if ( ! is_array( $items ) ) {
				return 0;
			}

			$remaining = 0;
			foreach ( $items as $item ) {
				if ( '.' === $item || '..' === $item ) {
					continue;
				}
				$path = $dir . '/' . $item;
				if ( is_dir( $path ) ) {
					$removed += self::purge_expired_dir( $path, $now, $ttl );
					if ( is_dir( $path ) ) {
						$remaining++;
					}
					continue;
				}

				if ( 'index.html' === $item ) {
					$mtime = @filemtime( $path );
					if ( false !== $mtime && ( $now - $mtime ) > $ttl ) {
						if ( @unlink( $path ) ) {
							$removed++;
						} else {
							$remaining++;
						}
						if ( is_file( $path . '.gz' ) ) {
							@unlink( $path . '.gz' );
						}
					} else {
						$remaining++;
					}
				} elseif ( 'index.html.gz' === $item ) {
					$html_path = substr( $path, 0, -3 );
					if ( ! is_file( $html_path ) ) {
						@unlink( $path );
					} else {
						$mtime = @filemtime( $html_path );
						if ( false !== $mtime && ( $now - $mtime ) > $ttl ) {
							@unlink( $path );
						} else {
							$remaining++;
						}
					}
				} elseif ( false !== strpos( $item, '.tmp.' ) ) {
					$mtime = @filemtime( $path );
					if ( false !== $mtime && ( $now - $mtime ) > 300 ) {
						if ( ! @unlink( $path ) ) {
							$remaining++;
						}
					} else {
						$remaining++;
					}
				} else {
					$remaining++;
				}
			}

			if ( 0 === $remaining ) {
				@rmdir( $dir );
			}

			return $removed;
		}

		/**
		 * Purge a single URL (both http and https variants).
		 *
		 * @param string $url
		 * @return bool True if at least one file was deleted.
		 */
		public static function purge_url( $url ) {
			if ( empty( $url ) ) {
				return false;
			}

			$deleted = false;
			$parsed  = parse_url( $url );
			if ( false === $parsed || empty( $parsed['host'] ) ) {
				return false;
			}

			$host = $parsed['host'] . ( ! empty( $parsed['port'] ) ? ':' . $parsed['port'] : '' );
			$path = isset( $parsed['path'] ) ? $parsed['path'] : '/';

			foreach ( array( 'http', 'https' ) as $scheme ) {
				$file = self::build_cache_file_path( $scheme, $host, $path );
				if ( $file ) {
					if ( is_file( $file ) && @unlink( $file ) ) {
						$deleted = true;
					}
					if ( is_file( $file . '.gz' ) ) {
						@unlink( $file . '.gz' );
					}
				}
			}

			return $deleted;
		}

		/**
		 * Purge cache when a post is created, updated, trashed, or deleted.
		 *
		 * @param int $post_id
		 * @return void
		 */
		public static function purge_post( $post_id ) {
			$post_id = (int) $post_id;
			if ( $post_id <= 0 ) {
				return;
			}

			if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
				return;
			}

			$post = get_post( $post_id );
			if ( ! $post ) {
				return;
			}

			$post_type_obj = get_post_type_object( $post->post_type );
			if ( ! $post_type_obj || empty( $post_type_obj->public ) ) {
				return;
			}

			if ( SPC_PURGE_ALL_ON_UPDATE ) {
				self::purge_all();
				return;
			}

			// Purge the post itself.
			$permalink = get_permalink( $post_id );
			if ( $permalink ) {
				self::purge_url( $permalink );
			}

			// Purge homepage & posts page.
			self::purge_url( home_url( '/' ) );
			$posts_page_id = (int) get_option( 'page_for_posts' );
			if ( $posts_page_id > 0 ) {
				$posts_page_url = get_permalink( $posts_page_id );
				if ( $posts_page_url ) {
					self::purge_url( $posts_page_url );
				}
			}

			// Purge post type archive if applicable.
			$archive_link = get_post_type_archive_link( $post->post_type );
			if ( $archive_link ) {
				self::purge_url( $archive_link );
			}

			// Purge associated public taxonomy term archives (categories, tags, etc.).
			$taxonomies = get_object_taxonomies( $post->post_type, 'objects' );
			foreach ( $taxonomies as $tax ) {
				if ( empty( $tax->public ) ) {
					continue;
				}
				$terms = get_the_terms( $post_id, $tax->name );
				if ( is_array( $terms ) ) {
					foreach ( $terms as $term ) {
						$term_link = get_term_link( $term );
						if ( ! is_wp_error( $term_link ) ) {
							self::purge_url( $term_link );
						}
					}
				}
			}
		}

		/**
		 * Purge cache for a comment's post.
		 *
		 * @param int $comment_id
		 * @return void
		 */
		public static function purge_comment_post( $comment_id ) {
			$comment = get_comment( $comment_id );
			if ( $comment && ! empty( $comment->comment_post_ID ) ) {
				self::purge_post( (int) $comment->comment_post_ID );
			}
		}

		/**
		 * Purge cache for a WooCommerce product (and its parent if variation) plus shop page.
		 *
		 * @param int|WC_Product $product_or_id
		 * @return void
		 */
		public static function purge_wc_product( $product_or_id ) {
			$product_id = 0;

			if ( is_object( $product_or_id ) && method_exists( $product_or_id, 'get_id' ) ) {
				$product_id = (int) $product_or_id->get_id();
				if ( method_exists( $product_or_id, 'get_parent_id' ) && $product_or_id->get_parent_id() ) {
					$product_id = (int) $product_or_id->get_parent_id();
				}
			} else {
				$product_id = (int) $product_or_id;
				if ( $product_id > 0 && 'product_variation' === get_post_type( $product_id ) ) {
					$parent_id = (int) wp_get_post_parent_id( $product_id );
					if ( $parent_id > 0 ) {
						$product_id = $parent_id;
					}
				}
			}

			if ( $product_id > 0 ) {
				self::purge_post( $product_id );
			}

			if ( function_exists( 'wc_get_page_id' ) ) {
				$shop_id = (int) wc_get_page_id( 'shop' );
				if ( $shop_id > 0 ) {
					$shop_url = get_permalink( $shop_id );
					if ( $shop_url ) {
						self::purge_url( $shop_url );
					}
				}
			}
		}

		/**
		 * Purge cache for all products in a WooCommerce order when order status changes.
		 *
		 * @param int $order_id
		 * @return void
		 */
		public static function purge_wc_order_products( $order_id ) {
			if ( ! function_exists( 'wc_get_order' ) ) {
				return;
			}

			$order = wc_get_order( $order_id );
			if ( ! $order || ! method_exists( $order, 'get_items' ) ) {
				return;
			}

			$purged = array();
			foreach ( $order->get_items() as $item ) {
				if ( method_exists( $item, 'get_product_id' ) ) {
					$pid = (int) $item->get_product_id();
					if ( $pid > 0 && ! isset( $purged[ $pid ] ) ) {
						$purged[ $pid ] = true;
						self::purge_wc_product( $pid );
					}
				}
			}
		}

		/**
		 * Recursively delete a directory and count removed index.html files.
		 *
		 * @param string $dir
		 * @return int
		 */
		private static function delete_dir_recursive( $dir ) {
			$count = 0;
			if ( ! is_dir( $dir ) ) {
				return 0;
			}

			$items = @scandir( $dir );
			if ( ! is_array( $items ) ) {
				return 0;
			}

			foreach ( $items as $item ) {
				if ( '.' === $item || '..' === $item ) {
					continue;
				}
				$path = $dir . '/' . $item;
				if ( is_dir( $path ) ) {
					$count += self::delete_dir_recursive( $path );
				} else {
					if ( 'index.html' === $item ) {
						$count++;
					}
					@unlink( $path );
				}
			}

			@rmdir( $dir );
			return $count;
		}

		/**
		 * Gather cache statistics.
		 *
		 * @return array{pages:int,files:int,bytes:int}
		 */
		public static function get_stats() {
			$stats = array(
				'pages' => 0,
				'files' => 0,
				'bytes' => 0,
			);

			$root = SPC_CACHE_DIR;
			if ( ! is_dir( $root ) ) {
				return $stats;
			}

			foreach ( array( 'http', 'https' ) as $scheme ) {
				$scheme_dir = $root . '/' . $scheme;
				if ( ! is_dir( $scheme_dir ) ) {
					continue;
				}
				try {
					$iterator = new RecursiveIteratorIterator(
						new RecursiveDirectoryIterator( $scheme_dir, FilesystemIterator::SKIP_DOTS )
					);
					foreach ( $iterator as $file ) {
						if ( $file->isFile() ) {
							$stats['files']++;
							$stats['bytes'] += (int) $file->getSize();
							if ( 'index.html' === $file->getFilename() ) {
								$stats['pages']++;
							}
						}
					}
				} catch ( Exception $e ) {
					// Ignore unreadable directories.
				}
			}

			return $stats;
		}

		/* =====================================================================
		 * Drop-In Management (wp-content/advanced-cache.php)
		 * ===================================================================== */

		/**
		 * Path to wp-content/advanced-cache.php.
		 *
		 * @return string
		 */
		public static function get_dropin_path() {
			$content_dir = defined( 'WP_CONTENT_DIR' ) ? WP_CONTENT_DIR : ABSPATH . 'wp-content';
			return rtrim( $content_dir, '/\\' ) . '/advanced-cache.php';
		}

		/**
		 * Check if our advanced-cache.php drop-in is installed.
		 *
		 * @return bool
		 */
		public static function is_dropin_installed() {
			$path = self::get_dropin_path();
			if ( ! is_file( $path ) || ! is_readable( $path ) ) {
				return false;
			}
			$contents = @file_get_contents( $path );
			return is_string( $contents ) && false !== strpos( $contents, SPC_DROPIN_SIGNATURE );
		}

		/**
		 * Install wp-content/advanced-cache.php pointing to this file.
		 *
		 * @param bool $force Overwrite an existing third-party advanced-cache.php.
		 * @return array{ok:bool,message:string}
		 */
		public static function install_dropin( $force = false ) {
			$dropin_path = self::get_dropin_path();

			if ( file_exists( $dropin_path ) && ! self::is_dropin_installed() && ! $force ) {
				return array(
					'ok'      => false,
					'message' => 'An existing third-party advanced-cache.php was detected. Pass --force to overwrite it.',
				);
			}

			$plugin_file_export = var_export( str_replace( '\\', '/', __FILE__ ), true );
			$sig                = SPC_DROPIN_SIGNATURE;

			$stub = <<<PHP
<?php
/**
 * Advanced Cache Drop-In for Simple Page Cache.
 * Signature: {$sig}
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'SPC_EARLY_BOOT' ) ) {
	define( 'SPC_EARLY_BOOT', true );
}

\$spc_plugin_file = {$plugin_file_export};
if ( is_readable( \$spc_plugin_file ) ) {
	include_once \$spc_plugin_file;
}

PHP;

			if ( false === @file_put_contents( $dropin_path, $stub, LOCK_EX ) ) {
				return array(
					'ok'      => false,
					'message' => 'Failed to write ' . $dropin_path . '. Check filesystem permissions.',
				);
			}

			return array(
				'ok'      => true,
				'message' => 'Installed advanced-cache.php drop-in at ' . $dropin_path,
			);
		}

		/**
		 * Remove our advanced-cache.php drop-in.
		 *
		 * @return array{ok:bool,message:string}
		 */
		public static function remove_dropin() {
			$dropin_path = self::get_dropin_path();

			if ( ! file_exists( $dropin_path ) ) {
				return array(
					'ok'      => true,
					'message' => 'advanced-cache.php is not present.',
				);
			}

			if ( ! self::is_dropin_installed() ) {
				return array(
					'ok'      => false,
					'message' => 'advanced-cache.php does not belong to Simple Page Cache; leaving it untouched.',
				);
			}

			if ( ! @unlink( $dropin_path ) ) {
				return array(
					'ok'      => false,
					'message' => 'Failed to remove ' . $dropin_path,
				);
			}

			return array(
				'ok'      => true,
				'message' => 'Removed advanced-cache.php drop-in.',
			);
		}

		/* =====================================================================
		 * .htaccess Management (Apache / LiteSpeed)
		 * ===================================================================== */

		/**
		 * Resolve the site document root path (where root .htaccess lives).
		 *
		 * @return string
		 */
		public static function get_home_root_path() {
			$path = '';
			if ( function_exists( 'get_home_path' ) ) {
				$path = get_home_path();
			} elseif ( defined( 'ABSPATH' ) && function_exists( 'home_url' ) && is_readable( ABSPATH . 'wp-admin/includes/file.php' ) ) {
				require_once ABSPATH . 'wp-admin/includes/file.php';
				if ( function_exists( 'get_home_path' ) ) {
					$path = get_home_path();
				}
			}

			if ( '' === $path && defined( 'ABSPATH' ) ) {
				$path = ABSPATH;
			}

			return rtrim( str_replace( '\\', '/', $path ), '/' );
		}

		/**
		 * Path to the site root .htaccess file.
		 *
		 * @return string
		 */
		public static function get_root_htaccess_path() {
			return self::get_home_root_path() . '/.htaccess';
		}

		/**
		 * Check whether Simple Page Cache rules are present in the root .htaccess.
		 *
		 * @return bool
		 */
		public static function is_htaccess_enabled() {
			$path = self::get_root_htaccess_path();
			if ( ! is_file( $path ) || ! is_readable( $path ) ) {
				return false;
			}
			$contents = @file_get_contents( $path );
			return is_string( $contents ) && false !== strpos( $contents, '# BEGIN ' . SPC_HTACCESS_MARKER );
		}

		/**
		 * Write the cache-directory .htaccess (either strict deny or internal-rewrite-only).
		 *
		 * @param bool   $allow_internal_rewrite
		 * @param string $rel_cache_dir Optional relative cache path for THE_REQUEST guard.
		 * @return bool
		 */
		public static function write_cache_dir_htaccess( $allow_internal_rewrite = false, $rel_cache_dir = '' ) {
			self::ensure_cache_root();
			$htaccess_file = rtrim( SPC_CACHE_DIR, '/\\' ) . '/.htaccess';

			if ( $allow_internal_rewrite ) {
				$guard_pattern = '' !== $rel_cache_dir
					? str_replace( ' ', '\ ', preg_quote( '/' . ltrim( $rel_cache_dir, '/' ), '/' ) )
					: '/cache/simple-page-cache';

				$rules = <<<APACHE
Options -Indexes
<IfModule mod_rewrite.c>
RewriteEngine On
RewriteCond %{THE_REQUEST} {$guard_pattern} [NC]
RewriteRule ^ - [F,L]
</IfModule>
<IfModule mod_mime.c>
AddEncoding gzip .gz
</IfModule>
<FilesMatch "\.html\.gz$">
ForceType text/html
AddDefaultCharset UTF-8
<IfModule mod_env.c>
SetEnv no-gzip 1
</IfModule>
</FilesMatch>
<FilesMatch "\.html$">
ForceType text/html
AddDefaultCharset UTF-8
</FilesMatch>
<IfModule mod_headers.c>
Header set X-Simple-Cache "HIT (htaccess)"
Header append Vary Accept-Encoding
<FilesMatch "\.html\.gz$">
Header set Content-Encoding gzip
Header set Content-Type "text/html; charset=UTF-8"
</FilesMatch>
<FilesMatch "\.html$">
Header set Content-Type "text/html; charset=UTF-8"
</FilesMatch>
</IfModule>

APACHE;
			} else {
				$rules = "Options -Indexes\n<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n";
			}

			return false !== @file_put_contents( $htaccess_file, $rules, LOCK_EX );
		}

		/**
		 * Build Apache mod_rewrite rules for static cache serving.
		 *
		 * @param string $abs_cache_dir
		 * @param string $rel_cache_dir
		 * @return string[]
		 */
		public static function build_htaccess_rules( $abs_cache_dir, $rel_cache_dir ) {
			$cookies         = self::merge_config_list( self::$bypass_cookie_prefixes, 'SPC_BYPASS_COOKIES' );
			$escaped_cookies = array();
			foreach ( $cookies as $cookie ) {
				if ( '' !== $cookie ) {
					$escaped_cookies[] = str_replace( ' ', '\ ', preg_quote( $cookie, '/' ) );
				}
			}
			$cookie_regex = implode( '|', $escaped_cookies );

			$uris         = self::merge_config_list( self::$bypass_uri_prefixes, 'SPC_BYPASS_URIS' );
			$escaped_uris = array();
			foreach ( $uris as $uri ) {
				$trimmed = trim( $uri, " \t\n\r\0\x0B/" );
				if ( '' !== $trimmed ) {
					$escaped_uris[] = str_replace( ' ', '\ ', preg_quote( $trimmed, '/' ) );
				}
			}
			$uri_regex = implode( '|', $escaped_uris );

			$shared_conditions = array(
				'RewriteCond %{ENV:SPC_SAFE_PATH} =1',
				'RewriteCond %{REQUEST_METHOD} ^(GET|HEAD)$',
				'RewriteCond %{QUERY_STRING} ^$',
				'RewriteCond %{REQUEST_URI} !\.\.',
				'RewriteCond %{REQUEST_URI} !//',
				'RewriteCond %{REQUEST_URI} !\.php$ [NC]',
				'RewriteCond %{REQUEST_URI} !/(robots\.txt|sitemap[^/]*\.xml)$ [NC]',
			);

			if ( '' !== $uri_regex ) {
				$shared_conditions[] = 'RewriteCond %{REQUEST_URI} !^/(' . $uri_regex . ')(/|$) [NC]';
			}
			if ( '' !== $cookie_regex ) {
				$shared_conditions[] = 'RewriteCond %{HTTP_COOKIE} !(' . $cookie_regex . ') [NC]';
			}

			$lines = array(
				'<IfModule mod_rewrite.c>',
				'RewriteEngine On',
				'',
				'# Detect scheme (supports reverse proxies)',
				'RewriteRule .* - [E=SPC_SCHEME:http]',
				'RewriteCond %{HTTPS} =on [OR]',
				'RewriteCond %{HTTP:X-Forwarded-Proto} =https [NC]',
				'RewriteRule .* - [E=SPC_SCHEME:https]',
				'',
				'# Only serve static files for root or safe ASCII paths (non-ASCII/special URLs fall back to PHP)',
				'RewriteRule .* - [E=SPC_SAFE_PATH:0,E=SPC_RELPATH:]',
				'RewriteCond %{REQUEST_URI} ^/$',
				'RewriteRule .* - [E=SPC_SAFE_PATH:1,E=SPC_RELPATH:]',
				'RewriteCond %{REQUEST_URI} !\.\.',
				'RewriteCond %{REQUEST_URI} !//',
				'RewriteCond %{REQUEST_URI} ^/([a-zA-Z0-9\-_\./]*[a-zA-Z0-9\-_\.])/?$',
				'RewriteRule .* - [E=SPC_SAFE_PATH:1,E=SPC_RELPATH:%1/]',
				'',
				'# Serve pre-compressed gzip cache if supported',
			);

			foreach ( $shared_conditions as $cond ) {
				$lines[] = $cond;
			}
			$lines[] = 'RewriteCond %{HTTP:Accept-Encoding} gzip [NC]';
			$lines[] = 'RewriteCond "' . $abs_cache_dir . '/%{ENV:SPC_SCHEME}/%{HTTP_HOST}/%{ENV:SPC_RELPATH}index.html.gz" -f';
			$lines[] = 'RewriteRule ^ "' . $rel_cache_dir . '/%{ENV:SPC_SCHEME}/%{HTTP_HOST}/%{ENV:SPC_RELPATH}index.html.gz" [L]';
			$lines[] = '';
			$lines[] = '# Serve uncompressed HTML cache fallback';

			foreach ( $shared_conditions as $cond ) {
				$lines[] = $cond;
			}
			$lines[] = 'RewriteCond "' . $abs_cache_dir . '/%{ENV:SPC_SCHEME}/%{HTTP_HOST}/%{ENV:SPC_RELPATH}index.html" -f';
			$lines[] = 'RewriteRule ^ "' . $rel_cache_dir . '/%{ENV:SPC_SCHEME}/%{HTTP_HOST}/%{ENV:SPC_RELPATH}index.html" [L]';
			$lines[] = '</IfModule>';

			return $lines;
		}

		/**
		 * Insert, update, or remove the marked Simple Page Cache block in .htaccess.
		 *
		 * @param string   $htaccess_path
		 * @param string[] $lines
		 * @return array{ok:bool,message:string}
		 */
		private static function update_htaccess_block( $htaccess_path, $lines ) {
			$begin = '# BEGIN ' . SPC_HTACCESS_MARKER;
			$end   = '# END ' . SPC_HTACCESS_MARKER;

			$exists = file_exists( $htaccess_path );
			if ( $exists && ! is_writable( $htaccess_path ) ) {
				return array(
					'ok'      => false,
					'message' => 'Root .htaccess is not writable: ' . $htaccess_path,
				);
			}
			if ( ! $exists && ! is_writable( dirname( $htaccess_path ) ) ) {
				return array(
					'ok'      => false,
					'message' => 'Directory is not writable to create .htaccess: ' . dirname( $htaccess_path ),
				);
			}

			$existing = '';
			if ( $exists ) {
				$raw = @file_get_contents( $htaccess_path );
				if ( false === $raw ) {
					return array(
						'ok'      => false,
						'message' => 'Failed to read ' . $htaccess_path,
					);
				}
				$existing = str_replace( array( "\r\n", "\r" ), "\n", $raw );
			}

			$has_markers = ( false !== strpos( $existing, $begin ) && false !== strpos( $existing, $end ) );
			$pattern     = '/' . preg_quote( $begin, '/' ) . '.*?' . preg_quote( $end, '/' ) . '\n?/s';

			if ( empty( $lines ) ) {
				if ( ! $has_markers ) {
					return array(
						'ok'      => true,
						'message' => 'Simple Page Cache rules are not present in ' . $htaccess_path,
					);
				}
				$updated = ltrim( (string) preg_replace( $pattern, '', $existing, 1 ) );
			} else {
				$block = $begin . "\n" . implode( "\n", $lines ) . "\n" . $end;
				if ( $has_markers ) {
					$updated = (string) preg_replace_callback(
						$pattern,
						function () use ( $block ) {
							return $block . "\n";
						},
						$existing,
						1
					);
				} else {
					$trimmed = ltrim( $existing );
					$updated = '' === $trimmed ? $block . "\n" : $block . "\n\n" . $trimmed;
				}
			}

			if ( false === @file_put_contents( $htaccess_path, $updated, LOCK_EX ) ) {
				return array(
					'ok'      => false,
					'message' => 'Failed to write ' . $htaccess_path,
				);
			}

			return array(
				'ok'      => true,
				'message' => empty( $lines )
					? 'Removed Simple Page Cache rules from ' . $htaccess_path
					: 'Updated Simple Page Cache rules in ' . $htaccess_path,
			);
		}

		/**
		 * Enable Apache/LiteSpeed .htaccess static cache serving.
		 *
		 * @return array{ok:bool,message:string}
		 */
		public static function enable_htaccess() {
			$home_root     = self::get_home_root_path();
			$abs_cache_dir = rtrim( str_replace( '\\', '/', SPC_CACHE_DIR ), '/' );

			if ( '' === $home_root || 0 !== strpos( $abs_cache_dir . '/', $home_root . '/' ) ) {
				return array(
					'ok'      => false,
					'message' => 'SPC_CACHE_DIR (' . $abs_cache_dir . ') must be inside the site document root (' . $home_root . ') to use .htaccess rules.',
				);
			}

			$rel_cache_dir = ltrim( substr( $abs_cache_dir, strlen( $home_root ) ), '/' );

			if ( ! self::write_cache_dir_htaccess( true, $rel_cache_dir ) ) {
				return array(
					'ok'      => false,
					'message' => 'Failed to update cache directory .htaccess in ' . $abs_cache_dir,
				);
			}

			$lines  = self::build_htaccess_rules( $abs_cache_dir, $rel_cache_dir );
			$result = self::update_htaccess_block( self::get_root_htaccess_path(), $lines );
			if ( ! $result['ok'] ) {
				self::write_cache_dir_htaccess( false );
				return $result;
			}

			self::schedule_cron();

			return array(
				'ok'      => true,
				'message' => 'Enabled .htaccess static cache rules in ' . self::get_root_htaccess_path(),
			);
		}

		/**
		 * Disable Apache/LiteSpeed .htaccess static cache serving and restore strict cache folder deny rules.
		 *
		 * @return array{ok:bool,message:string}
		 */
		public static function disable_htaccess() {
			$root_htaccess = self::get_root_htaccess_path();
			$result        = array(
				'ok'      => true,
				'message' => 'Simple Page Cache .htaccess rules are not present.',
			);

			if ( file_exists( $root_htaccess ) ) {
				$result = self::update_htaccess_block( $root_htaccess, array() );
				if ( ! $result['ok'] ) {
					return $result;
				}
			}

			if ( is_dir( SPC_CACHE_DIR ) ) {
				self::write_cache_dir_htaccess( false );
			}

			return $result;
		}

		/* =====================================================================
		 * WP-Cron TTL Cleanup
		 * ===================================================================== */

		/**
		 * Register custom 15-minute cron schedule.
		 *
		 * @param array $schedules
		 * @return array
		 */
		public static function add_cron_interval( $schedules ) {
			if ( ! isset( $schedules['spc_every_15_minutes'] ) ) {
				$schedules['spc_every_15_minutes'] = array(
					'interval' => 900,
					'display'  => 'Every 15 Minutes (Simple Page Cache)',
				);
			}
			return $schedules;
		}

		/**
		 * Schedule recurring expired-cache cleanup if TTL > 0.
		 *
		 * @return void
		 */
		public static function schedule_cron() {
			if ( (int) SPC_CACHE_TTL <= 0 || ! function_exists( 'wp_next_scheduled' ) || ! function_exists( 'wp_schedule_event' ) ) {
				return;
			}
			if ( ! wp_next_scheduled( SPC_CRON_HOOK ) ) {
				wp_schedule_event( time() + 900, 'spc_every_15_minutes', SPC_CRON_HOOK );
			}
		}

		/* =====================================================================
		 * WordPress Hooks & Admin Bar
		 * ===================================================================== */

		/**
		 * Register all WordPress hooks.
		 *
		 * @return void
		 */
		public static function register_hooks() {
			if ( defined( 'SPC_HOOKS_REGISTERED' ) ) {
				return;
			}
			define( 'SPC_HOOKS_REGISTERED', true );

			// Output buffering for cache misses.
			add_action( 'template_redirect', array( __CLASS__, 'start_buffer' ), -999 );

			// Recurring TTL cleanup via WP-Cron (keeps .htaccess static files fresh).
			add_filter( 'cron_schedules', array( __CLASS__, 'add_cron_interval' ) );
			add_action( 'init', array( __CLASS__, 'schedule_cron' ) );
			add_action( SPC_CRON_HOOK, array( __CLASS__, 'purge_expired' ) );

			// Automatic purging on content changes.
			add_action( 'save_post', array( __CLASS__, 'purge_post' ) );
			add_action( 'deleted_post', array( __CLASS__, 'purge_post' ) );
			add_action( 'trashed_post', array( __CLASS__, 'purge_post' ) );
			add_action( 'untrashed_post', array( __CLASS__, 'purge_post' ) );

			add_action( 'wp_insert_comment', array( __CLASS__, 'purge_comment_post' ) );
			add_action( 'edit_comment', array( __CLASS__, 'purge_comment_post' ) );
			add_action( 'delete_comment', array( __CLASS__, 'purge_comment_post' ) );
			add_action( 'wp_set_comment_status', array( __CLASS__, 'purge_comment_post' ) );

			// WooCommerce stock & order invalidation.
			add_action( 'woocommerce_product_set_stock', array( __CLASS__, 'purge_wc_product' ) );
			add_action( 'woocommerce_variation_set_stock', array( __CLASS__, 'purge_wc_product' ) );
			add_action( 'woocommerce_product_set_stock_status', array( __CLASS__, 'purge_wc_product' ) );
			add_action( 'woocommerce_variation_set_stock_status', array( __CLASS__, 'purge_wc_product' ) );
			add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'purge_wc_order_products' ) );

			// Full purge on site-wide structural changes.
			$full_purge_hooks = array(
				'switch_theme',
				'customize_save_after',
				'wp_update_nav_menu',
				'activated_plugin',
				'deactivated_plugin',
				'upgrader_process_complete',
				'update_option_blogname',
				'update_option_blogdescription',
				'update_option_permalink_structure',
			);
			foreach ( $full_purge_hooks as $hook ) {
				add_action( $hook, array( __CLASS__, 'purge_all' ) );
			}

			// Admin bar purge button.
			add_action( 'admin_bar_menu', array( __CLASS__, 'add_admin_bar_node' ), 100 );
			add_action( 'admin_post_spc_purge_all', array( __CLASS__, 'handle_admin_purge' ) );
			add_action( 'admin_notices', array( __CLASS__, 'render_admin_notice' ) );
		}

		/**
		 * Add a "Purge Cache" button to the WP Admin Bar.
		 *
		 * @param WP_Admin_Bar $wp_admin_bar
		 * @return void
		 */
		public static function add_admin_bar_node( $wp_admin_bar ) {
			if ( ! current_user_can( 'manage_options' ) ) {
				return;
			}

			$purge_url = wp_nonce_url(
				admin_url( 'admin-post.php?action=spc_purge_all' ),
				'spc_purge_all_nonce'
			);

			$wp_admin_bar->add_node(
				array(
					'id'    => 'spc-purge-cache',
					'title' => 'Purge Cache',
					'href'  => $purge_url,
					'meta'  => array(
						'title' => 'Clear all cached pages (Simple Page Cache)',
					),
				)
			);
		}

		/**
		 * Handle the admin bar "Purge Cache" action.
		 *
		 * @return void
		 */
		public static function handle_admin_purge() {
			if ( ! current_user_can( 'manage_options' ) ) {
				wp_die( 'Unauthorized', 403 );
			}

			check_admin_referer( 'spc_purge_all_nonce' );
			$removed = self::purge_all();

			$redirect = wp_get_referer();
			if ( ! $redirect ) {
				$redirect = admin_url();
			}
			$redirect = add_query_arg( 'spc_purged', $removed, $redirect );
			wp_safe_redirect( $redirect );
			exit;
		}

		/**
		 * Show confirmation notice in wp-admin after purging.
		 *
		 * @return void
		 */
		public static function render_admin_notice() {
			if ( ! current_user_can( 'manage_options' ) || ! isset( $_GET['spc_purged'] ) ) {
				return;
			}
			$count = (int) $_GET['spc_purged'];
			echo '<div class="notice notice-success is-dismissible"><p>'
				. esc_html( sprintf( 'Simple Page Cache purged (%d cached page%s removed).', $count, 1 === $count ? '' : 's' ) )
				. '</p></div>';
		}
	}
}

/* =========================================================================
 * Bootstrap Execution
 * ========================================================================= */

// 1. Attempt to serve from cache immediately (at advanced-cache OR mu-plugin stage).
Simple_Page_Cache::maybe_serve_cache( defined( 'SPC_EARLY_BOOT' ) ? 'advanced-cache' : 'mu-plugin' );

// 2. Register WordPress hooks (available both during advanced-cache.php and mu-plugins).
if ( function_exists( 'add_action' ) ) {
	Simple_Page_Cache::register_hooks();
}

/* =========================================================================
 * WP-CLI Commands: `wp simple-cache <subcommand>`
 * ========================================================================= */

if ( defined( 'WP_CLI' ) && WP_CLI && ! class_exists( 'Simple_Page_Cache_CLI' ) ) {

	class Simple_Page_Cache_CLI {

		/**
		 * Show Simple Page Cache status and statistics.
		 *
		 * ## EXAMPLES
		 *
		 *     wp simple-cache status
		 */
		public function status() {
			Simple_Page_Cache::ensure_cache_root();
			$stats      = Simple_Page_Cache::get_stats();
			$wp_cache   = defined( 'WP_CACHE' ) && WP_CACHE;
			$dropin     = Simple_Page_Cache::is_dropin_installed();
			$htaccess   = Simple_Page_Cache::is_htaccess_enabled();
			$writable   = is_writable( SPC_CACHE_DIR ) ? 'yes' : 'NO';
			$size_human = size_format( $stats['bytes'], 2 );

			if ( $htaccess && $wp_cache && $dropin ) {
				$mode = 'htaccess (static) + advanced-cache + mu-plugin';
			} elseif ( $htaccess ) {
				$mode = 'htaccess (static) + mu-plugin';
			} elseif ( $wp_cache && $dropin ) {
				$mode = 'advanced-cache (early boot) + mu-plugin';
			} else {
				$mode = 'mu-plugin (active)';
			}

			if ( (int) SPC_CACHE_TTL <= 0 ) {
				$next_cleanup = 'disabled (TTL=0)';
			} elseif ( function_exists( 'wp_next_scheduled' ) ) {
				$ts           = wp_next_scheduled( SPC_CRON_HOOK );
				$next_cleanup = $ts ? gmdate( 'Y-m-d H:i:s', $ts ) . ' UTC' : 'pending';
			} else {
				$next_cleanup = 'n/a';
			}

			$rows = array(
				array( 'Setting' => 'Status',           'Value' => 'Active' ),
				array( 'Setting' => 'Mode',             'Value' => $mode ),
				array( 'Setting' => 'WP_CACHE',         'Value' => $wp_cache ? 'true' : 'false' ),
				array( 'Setting' => 'advanced-cache',   'Value' => $dropin ? 'installed' : 'not installed' ),
				array( 'Setting' => '.htaccess Rules',  'Value' => $htaccess ? 'enabled' : 'not enabled' ),
				array( 'Setting' => 'Cache Directory',  'Value' => SPC_CACHE_DIR ),
				array( 'Setting' => 'Dir Writable',     'Value' => $writable ),
				array( 'Setting' => 'Cache TTL',        'Value' => SPC_CACHE_TTL . 's' ),
				array( 'Setting' => 'Next TTL Cleanup', 'Value' => $next_cleanup ),
				array( 'Setting' => 'Cached Pages',     'Value' => (string) $stats['pages'] ),
				array( 'Setting' => 'Total Size',       'Value' => $size_human ? $size_human : '0 B' ),
			);

			WP_CLI\Utils\format_items( 'table', $rows, array( 'Setting', 'Value' ) );
		}

		/**
		 * Flush all cached pages, a single URL, or only expired pages.
		 *
		 * ## OPTIONS
		 *
		 * [--url=<url>]
		 * : Flush only a specific URL instead of the entire cache.
		 *
		 * [--expired]
		 * : Remove only expired cached pages (older than SPC_CACHE_TTL).
		 *
		 * ## EXAMPLES
		 *
		 *     wp simple-cache flush
		 *     wp simple-cache flush --url=https://example.com/about/
		 *     wp simple-cache flush --expired
		 *
		 * @param array $args
		 * @param array $assoc_args
		 */
		public function flush( $args, $assoc_args ) {
			if ( ! empty( $assoc_args['url'] ) ) {
				$deleted = Simple_Page_Cache::purge_url( $assoc_args['url'] );
				if ( $deleted ) {
					WP_CLI::success( 'Purged cache for: ' . $assoc_args['url'] );
				} else {
					WP_CLI::log( 'No cached file found for: ' . $assoc_args['url'] );
				}
				return;
			}

			if ( ! empty( $assoc_args['expired'] ) ) {
				$removed = Simple_Page_Cache::purge_expired();
				WP_CLI::success( sprintf( 'Purged %d expired cached page%s.', $removed, 1 === $removed ? '' : 's' ) );
				return;
			}

			$removed = Simple_Page_Cache::purge_all();
			WP_CLI::success( sprintf( 'Flushed Simple Page Cache (%d cached page%s removed).', $removed, 1 === $removed ? '' : 's' ) );
		}

		/**
		 * Enable advanced-cache.php early-boot drop-in and set WP_CACHE=true.
		 *
		 * ## OPTIONS
		 *
		 * [--force]
		 * : Overwrite an existing third-party advanced-cache.php file.
		 *
		 * ## EXAMPLES
		 *
		 *     wp simple-cache enable-dropin
		 *
		 * @subcommand enable-dropin
		 * @param array $args
		 * @param array $assoc_args
		 */
		public function enable_dropin( $args, $assoc_args ) {
			$force  = ! empty( $assoc_args['force'] );
			$result = Simple_Page_Cache::install_dropin( $force );

			if ( ! $result['ok'] ) {
				WP_CLI::error( $result['message'] );
			}

			WP_CLI::log( $result['message'] );

			// Enable WP_CACHE in wp-config.php via WP-CLI.
			$res = WP_CLI::runcommand( 'config set WP_CACHE true --raw', array( 'return' => 'all', 'exit_error' => false ) );
			if ( 0 === $res->return_code ) {
				WP_CLI::success( 'Enabled WP_CACHE=true in wp-config.php. Early-boot caching is now active.' );
			} else {
				WP_CLI::warning( 'advanced-cache.php installed, but could not update wp-config.php automatically. Run: wp config set WP_CACHE true --raw' );
			}
		}

		/**
		 * Disable advanced-cache.php drop-in and set WP_CACHE=false.
		 *
		 * ## EXAMPLES
		 *
		 *     wp simple-cache disable-dropin
		 *
		 * @subcommand disable-dropin
		 */
		public function disable_dropin() {
			$result = Simple_Page_Cache::remove_dropin();
			if ( ! $result['ok'] ) {
				WP_CLI::error( $result['message'] );
			}

			WP_CLI::log( $result['message'] );

			$res = WP_CLI::runcommand( 'config set WP_CACHE false --raw', array( 'return' => 'all', 'exit_error' => false ) );
			if ( 0 === $res->return_code ) {
				WP_CLI::success( 'Disabled advanced-cache.php and set WP_CACHE=false (MU-plugin caching remains active while file is in mu-plugins/).' );
			} else {
				WP_CLI::warning( 'Removed advanced-cache.php, but could not update wp-config.php automatically.' );
			}
		}

		/**
		 * Enable Apache/LiteSpeed .htaccess static cache rules (bypasses PHP on cache hits).
		 *
		 * ## EXAMPLES
		 *
		 *     wp simple-cache enable-htaccess
		 *
		 * @subcommand enable-htaccess
		 */
		public function enable_htaccess() {
			$result = Simple_Page_Cache::enable_htaccess();
			if ( ! $result['ok'] ) {
				WP_CLI::error( $result['message'] );
			}

			WP_CLI::success( $result['message'] );
			WP_CLI::log( 'Tip: Re-run `wp simple-cache enable-htaccess` if you later change SPC_BYPASS_URIS or SPC_BYPASS_COOKIES.' );
			WP_CLI::log( 'WP-Cron cleans up expired cache files every 15 minutes (if DISABLE_WP_CRON is true, schedule `wp simple-cache flush --expired`).' );
		}

		/**
		 * Remove Simple Page Cache .htaccess rules and restore PHP-only serving.
		 *
		 * ## EXAMPLES
		 *
		 *     wp simple-cache disable-htaccess
		 *
		 * @subcommand disable-htaccess
		 */
		public function disable_htaccess() {
			$result = Simple_Page_Cache::disable_htaccess();
			if ( ! $result['ok'] ) {
				WP_CLI::error( $result['message'] );
			}

			WP_CLI::success( $result['message'] );
		}

		/**
		 * Preload (warm) the cache by fetching homepage and recent public posts/pages.
		 *
		 * ## OPTIONS
		 *
		 * [--limit=<number>]
		 * : Maximum number of posts/pages to preload.
		 * ---
		 * default: 50
		 * ---
		 *
		 * ## EXAMPLES
		 *
		 *     wp simple-cache preload
		 *     wp simple-cache preload --limit=100
		 *
		 * @param array $args
		 * @param array $assoc_args
		 */
		public function preload( $args, $assoc_args ) {
			$limit = isset( $assoc_args['limit'] ) ? max( 1, (int) $assoc_args['limit'] ) : 50;

			$urls = array( home_url( '/' ) );

			$post_types = get_post_types( array( 'public' => true ), 'names' );
			unset( $post_types['attachment'] );

			$query = new WP_Query(
				array(
					'post_type'      => array_values( $post_types ),
					'post_status'    => 'publish',
					'posts_per_page' => $limit,
					'fields'         => 'ids',
					'no_found_rows'  => true,
				)
			);

			if ( ! empty( $query->posts ) ) {
				foreach ( $query->posts as $post_id ) {
					$link = get_permalink( $post_id );
					if ( $link ) {
						$urls[] = $link;
					}
				}
			}

			$urls   = array_values( array_unique( $urls ) );
			$total  = count( $urls );
			$ok     = 0;
			$failed = 0;

			WP_CLI::log( sprintf( 'Preloading %d URL(s)...', $total ) );

			foreach ( $urls as $url ) {
				$response = wp_remote_get(
					$url,
					array(
						'timeout'    => 15,
						'sslverify'  => false,
						'user-agent' => 'SimplePageCache-Preloader/1.0',
					)
				);

				if ( is_wp_error( $response ) ) {
					$failed++;
					WP_CLI::warning( sprintf( 'Failed: %s (%s)', $url, $response->get_error_message() ) );
					continue;
				}

				$code  = (int) wp_remote_retrieve_response_code( $response );
				$state = wp_remote_retrieve_header( $response, 'x-simple-cache' );
				if ( 200 === $code ) {
					$ok++;
					WP_CLI::log( sprintf( '[%d] %s -> %s', $code, $url, $state ? $state : 'OK' ) );
				} else {
					$failed++;
					WP_CLI::warning( sprintf( '[%d] %s', $code, $url ) );
				}
			}

			WP_CLI::success( sprintf( 'Preload complete: %d succeeded, %d failed.', $ok, $failed ) );
		}
	}

	WP_CLI::add_command( 'simple-cache', 'Simple_Page_Cache_CLI' );
}
