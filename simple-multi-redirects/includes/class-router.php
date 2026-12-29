<?php
/**
 * Early frontend redirect interceptor for Simple Multi Redirects.
 *
 * @package Simple_Multi_Redirects
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Intercepts frontend requests on init (priority 1) before 404 handling.
 */
class SMR_Router {

	/**
	 * System path prefixes that must never be redirected.
	 *
	 * @var array<int, string>
	 */
	private const EXCLUDED_PREFIXES = array(
		'/wp-admin',
		'/wp-login.php',
		'/wp-json',
		'/admin-ajax.php',
		'/wp-cron.php',
		'/xmlrpc.php',
	);

	/**
	 * Checks the current incoming request against active redirect rules and redirects immediately.
	 * Never performs remote HTTP/HTTPS checks during frontend execution.
	 *
	 * @return void
	 */
	public static function maybe_redirect(): void {
		if ( self::should_skip_context() ) {
			return;
		}

		if ( empty( $_SERVER['HTTP_HOST'] ) || empty( $_SERVER['REQUEST_URI'] ) ) {
			return;
		}

		$host        = wp_unslash( $_SERVER['HTTP_HOST'] );
		$request_uri = wp_unslash( $_SERVER['REQUEST_URI'] );

		if ( ! is_string( $host ) || ! is_string( $request_uri ) ) {
			return;
		}

		$parsed_path = wp_parse_url( $request_uri, PHP_URL_PATH );
		$path        = is_string( $parsed_path ) ? $parsed_path : '/';

		if ( self::is_excluded_path( $path ) ) {
			return;
		}

		$normalized_source = SMR_Repository::normalize_url( $host . $path, true );
		if ( '' === $normalized_source ) {
			return;
		}

		$rule = SMR_Repository::find_active_by_source( $normalized_source );
		if ( null === $rule ) {
			return;
		}

		$parsed_query = wp_parse_url( $request_uri, PHP_URL_QUERY );
		$query_string = is_string( $parsed_query ) ? $parsed_query : '';

		$destination = SMR_Repository::build_destination_url( $rule, $query_string );
		if ( '' === $destination ) {
			return;
		}

		// Runtime safety guard against self-redirect loops (e.g., direct DB edits).
		if ( SMR_Repository::is_self_loop( $normalized_source, $destination ) ) {
			return;
		}

		$status_code = (int) $rule->status_code;
		if ( ! in_array( $status_code, SMR_Repository::ALLOWED_STATUS_CODES, true ) ) {
			$status_code = 301;
		}

		SMR_Repository::increment_hit( (int) $rule->id );

		wp_redirect( $destination, $status_code, 'Simple-Multi-Redirects' );
		exit;
	}

	/**
	 * Determines if the current WordPress execution context should bypass redirect matching.
	 *
	 * @return bool
	 */
	private static function should_skip_context(): bool {
		if ( 'cli' === PHP_SAPI ) {
			return true;
		}

		if ( is_admin() ) {
			return true;
		}

		if ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() ) {
			return true;
		}

		if ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() ) {
			return true;
		}

		if ( defined( 'DOING_AJAX' ) && DOING_AJAX ) {
			return true;
		}

		if ( defined( 'DOING_CRON' ) && DOING_CRON ) {
			return true;
		}

		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			return true;
		}

		if ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) {
			return true;
		}

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return true;
		}

		return false;
	}

	/**
	 * Checks whether the request path targets an excluded admin or system endpoint.
	 * Handles both root and subdirectory WordPress installations.
	 *
	 * @param string $path Raw URL path from REQUEST_URI.
	 * @return bool
	 */
	private static function is_excluded_path( string $path ): bool {
		$lower_path = strtolower( $path );

		// Determine optional subdirectory base path from home_url().
		$home_path = wp_parse_url( home_url(), PHP_URL_PATH );
		$base_path = '';
		if ( is_string( $home_path ) ) {
			$trimmed = trim( $home_path, '/' );
			if ( '' !== $trimmed ) {
				$base_path = '/' . strtolower( $trimmed );
			}
		}

		foreach ( self::EXCLUDED_PREFIXES as $prefix ) {
			if ( self::path_matches_prefix( $lower_path, $prefix ) ) {
				return true;
			}

			if ( '' !== $base_path && self::path_matches_prefix( $lower_path, $base_path . $prefix ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Checks if a path equals a prefix or continues with a slash beneath it.
	 *
	 * @param string $path   Lowercased request path.
	 * @param string $prefix Lowercased excluded prefix.
	 * @return bool
	 */
	private static function path_matches_prefix( string $path, string $prefix ): bool {
		if ( $path === $prefix ) {
			return true;
		}

		return str_starts_with( $path, $prefix . '/' );
	}
}
