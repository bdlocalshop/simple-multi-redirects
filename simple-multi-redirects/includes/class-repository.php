<?php
/**
 * Data repository, URL normalizer, and safety checks for Simple Multi Redirects.
 *
 * @package Simple_Multi_Redirects
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handles CRUD operations, caching, normalization, and validation helpers.
 */
class SMR_Repository {

	/**
	 * Transient key for cached active redirect rules.
	 */
	public const CACHE_KEY = 'smr_active_redirects';

	/**
	 * WordPress object cache group.
	 */
	public const CACHE_GROUP = 'smr_redirects';

	/**
	 * Transient TTL in seconds (12 hours).
	 */
	public const CACHE_TTL = 43200;

	/**
	 * Max number of active rules to store in the transient lookup map.
	 * Above this threshold, lookups fall back to a single indexed DB query.
	 */
	private const CACHE_MAX_ROWS = 1000;

	/**
	 * Allowed destination URL protocols.
	 *
	 * @var array<int, string>
	 */
	public const ALLOWED_PROTOCOLS = array( 'https', 'http' );

	/**
	 * Allowed HTTP redirect status codes.
	 *
	 * @var array<int, int>
	 */
	public const ALLOWED_STATUS_CODES = array( 301, 302, 307, 308 );

	/**
	 * Returns the redirects table name.
	 *
	 * @return string
	 */
	public static function table_name(): string {
		return SMR_Installer::get_table_name();
	}

	/**
	 * Checks whether the raw input starts with an explicit http:// or https:// scheme.
	 *
	 * @param string $raw Raw URL input.
	 * @return bool
	 */
	public static function has_protocol_prefix( string $raw ): bool {
		return (bool) preg_match( '#^\s*https?://#i', $raw );
	}

	/**
	 * Normalizes a URL without protocol for storage, matching, or comparison.
	 *
	 * Steps:
	 * 1. Trim whitespace and control characters.
	 * 2. Strip leading http://, https:// (case-insensitive), or //.
	 * 3. Split fragment (#...) and query (?...).
	 * 4. Lowercase host and strip leading www. from host.
	 * 5. For source URLs: strip query/fragment, lowercase path, collapse duplicate slashes, trim trailing slashes.
	 *    For target URLs: preserve path case, query string, and fragment while trimming trailing slashes on path.
	 *
	 * @param string $raw       Raw URL input.
	 * @param bool   $is_source Whether the URL is a source URL (true) or target URL (false).
	 * @return string
	 */
	public static function normalize_url( string $raw, bool $is_source = true ): string {
		$url = trim( $raw );

		if ( '' === $url ) {
			return '';
		}

		// Strip leading scheme (http:// or https://) or protocol-relative prefix (//).
		$url = (string) preg_replace( '#^https?://#i', '', $url );
		$url = (string) preg_replace( '#^//+#', '', $url );

		// Strip fragment first.
		$fragment = '';
		$hash_pos = strpos( $url, '#' );
		if ( false !== $hash_pos ) {
			$fragment = substr( $url, $hash_pos + 1 );
			$url      = substr( $url, 0, $hash_pos );
		}

		// Strip query string next.
		$query     = '';
		$query_pos = strpos( $url, '?' );
		if ( false !== $query_pos ) {
			$query = substr( $url, $query_pos + 1 );
			$url   = substr( $url, 0, $query_pos );
		}

		// Split host and path at the first slash.
		$slash_pos = strpos( $url, '/' );
		if ( false !== $slash_pos ) {
			$host = substr( $url, 0, $slash_pos );
			$path = substr( $url, $slash_pos + 1 );
		} else {
			$host = $url;
			$path = '';
		}

		// Lowercase host and strip leading www.
		$host = strtolower( trim( $host ) );
		$host = (string) preg_replace( '#^www\.#', '', $host );

		if ( '' === $host ) {
			return '';
		}

		if ( $is_source ) {
			$path = (string) preg_replace( '#/+#', '/', $path );
			$path = strtolower( trim( $path, '/' ) );

			return '' !== $path ? $host . '/' . $path : $host;
		}

		// Target URL: preserve path case, query string, and fragment.
		$path = trim( $path, '/' );

		$normalized = '' !== $path ? $host . '/' . $path : $host;

		if ( '' !== $query ) {
			$normalized .= '?' . $query;
		}

		if ( '' !== $fragment ) {
			$normalized .= '#' . $fragment;
		}

		return $normalized;
	}

	/**
	 * Extracts the normalized host (including non-standard port if present).
	 *
	 * @param string $normalized Normalized URL (without protocol).
	 * @return string
	 */
	public static function extract_host( string $normalized ): string {
		$value = self::normalize_url( $normalized, true );
		if ( '' === $value ) {
			return '';
		}

		$slash_pos = strpos( $value, '/' );
		$host      = false !== $slash_pos ? substr( $value, 0, $slash_pos ) : $value;

		return self::strip_default_port( strtolower( $host ) );
	}

	/**
	 * Returns the current WordPress site's normalized host from home_url().
	 *
	 * @return string
	 */
	public static function get_site_host(): string {
		$home = home_url();
		$host = wp_parse_url( $home, PHP_URL_HOST );
		$port = wp_parse_url( $home, PHP_URL_PORT );

		if ( ! is_string( $host ) || '' === $host ) {
			return '';
		}

		$host = strtolower( $host );
		$host = (string) preg_replace( '#^www\.#', '', $host );

		if ( is_int( $port ) && ! in_array( $port, array( 80, 443 ), true ) ) {
			$host .= ':' . $port;
		}

		return $host;
	}

	/**
	 * Removes default HTTP/HTTPS ports (:80, :443) from a host string.
	 *
	 * @param string $host Host string possibly containing a port.
	 * @return string
	 */
	private static function strip_default_port( string $host ): string {
		return (string) preg_replace( '#:(80|443)$#', '', $host );
	}

	/**
	 * Validates a normalized URL input (without protocol).
	 *
	 * @param string $normalized Normalized URL string.
	 * @return bool
	 */
	public static function is_valid_url_input( string $normalized ): bool {
		if ( '' === $normalized ) {
			return false;
		}

		if ( preg_match( '/[\s<>"\'\\\\]/', $normalized ) ) {
			return false;
		}

		$host = self::extract_host( $normalized );
		if ( '' === $host ) {
			return false;
		}

		// Strip optional :port for host validation.
		$host_only = (string) preg_replace( '/:\d{1,5}$/', '', $host );

		if ( 'localhost' === $host_only ) {
			return true;
		}

		// IPv6 literal in brackets or IPv4 address.
		if ( str_starts_with( $host_only, '[' ) && str_ends_with( $host_only, ']' ) ) {
			$ip = trim( $host_only, '[]' );
			return false !== filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 );
		}

		if ( false !== filter_var( $host_only, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
			return true;
		}

		// Domain name must contain at least one dot and valid hostname characters.
		if ( false === strpos( $host_only, '.' ) ) {
			return false;
		}

		return (bool) preg_match( '/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9-]{2,63}$/i', $host_only );
	}

	/**
	 * Checks if a source URL's host differs from the current WordPress site host.
	 *
	 * @param string $source_url Source URL (raw or normalized).
	 * @return bool
	 */
	public static function is_host_mismatch( string $source_url ): bool {
		$site_host   = self::get_site_host();
		$source_host = self::extract_host( $source_url );

		if ( '' === $site_host || '' === $source_host ) {
			return false;
		}

		return $source_host !== $site_host;
	}

	/**
	 * Checks whether source and target URLs form a direct self-redirect loop.
	 *
	 * @param string $source_url Source URL.
	 * @param string $target_url Target URL.
	 * @return bool
	 */
	public static function is_self_loop( string $source_url, string $target_url ): bool {
		$norm_source = self::normalize_url( $source_url, true );
		$norm_target = self::normalize_url( $target_url, true );

		return '' !== $norm_source && $norm_source === $norm_target;
	}

	/**
	 * Finds an existing redirect rule whose source_url matches the given target_url.
	 * Used to warn about redirect chains without blocking saves.
	 *
	 * @param string $target_url Target URL to check.
	 * @param int    $exclude_id Rule ID to exclude (for edit operations).
	 * @return object|null
	 */
	public static function find_chain_target( string $target_url, int $exclude_id = 0 ): ?object {
		global $wpdb;

		$comparison_key = self::normalize_url( $target_url, true );
		if ( '' === $comparison_key ) {
			return null;
		}

		$table = self::table_name();

		if ( $exclude_id > 0 ) {
			$sql = $wpdb->prepare(
				"SELECT id, source_url, target_url, target_protocol, status_code, is_active FROM {$table} WHERE source_url = %s AND id != %d LIMIT 1",
				$comparison_key,
				$exclude_id
			);
		} else {
			$sql = $wpdb->prepare(
				"SELECT id, source_url, target_url, target_protocol, status_code, is_active FROM {$table} WHERE source_url = %s LIMIT 1",
				$comparison_key
			);
		}

		$row = $wpdb->get_row( $sql );

		return is_object( $row ) ? $row : null;
	}

	/**
	 * Checks whether a target URL supports HTTPS via a single HEAD request.
	 *
	 * IMPORTANT: Call this strictly during admin rule saves, NEVER during frontend redirects.
	 *
	 * @param string $target_url Target URL (with or without protocol).
	 * @return array{ok: bool, code: int, message: string, is_ssl: bool}
	 */
	public static function check_https_support( string $target_url ): array {
		$normalized = self::normalize_url( $target_url, false );

		if ( '' === $normalized ) {
			return array(
				'ok'      => false,
				'code'    => 0,
				'message' => __( 'Target URL is empty.', 'simple-multi-redirects' ),
				'is_ssl'  => false,
			);
		}

		$probe_url = esc_url_raw( 'https://' . $normalized, array( 'https' ) );
		if ( '' === $probe_url ) {
			return array(
				'ok'      => false,
				'code'    => 0,
				'message' => __( 'Could not construct a valid HTTPS URL for verification.', 'simple-multi-redirects' ),
				'is_ssl'  => false,
			);
		}

		$response = wp_remote_head(
			$probe_url,
			array(
				'timeout'     => 3,
				'redirection' => 0,
				'sslverify'   => true,
			)
		);

		if ( is_wp_error( $response ) ) {
			$error_message = $response->get_error_message();
			$is_ssl_error  = (bool) preg_match(
				'/(ssl|tls|certificate|handshake|curl error (?:35|51|58|59|60|77|83))/i',
				$error_message
			);

			return array(
				'ok'      => false,
				'code'    => 0,
				'message' => $error_message,
				'is_ssl'  => $is_ssl_error,
			);
		}

		$status_code = (int) wp_remote_retrieve_response_code( $response );

		return array(
			'ok'      => true,
			'code'    => $status_code,
			'message' => '',
			'is_ssl'  => false,
		);
	}

	/**
	 * Builds the full destination URL at redirect execution time.
	 *
	 * @param object $rule           Redirect rule object.
	 * @param string $incoming_query Raw incoming query string without leading '?'.
	 * @return string Validated destination URL or empty string on failure.
	 */
	public static function build_destination_url( object $rule, string $incoming_query = '' ): string {
		$protocol = in_array( $rule->target_protocol, self::ALLOWED_PROTOCOLS, true )
			? $rule->target_protocol
			: 'https';

		$target = self::normalize_url( (string) $rule->target_url, false );
		if ( '' === $target ) {
			return '';
		}

		$destination = $protocol . '://' . $target;

		$incoming_query = ltrim( trim( $incoming_query ), '?' );
		if ( 1 === (int) $rule->preserve_query && '' !== $incoming_query ) {
			$fragment = '';
			$hash_pos = strpos( $destination, '#' );
			if ( false !== $hash_pos ) {
				$fragment    = substr( $destination, $hash_pos );
				$destination = substr( $destination, 0, $hash_pos );
			}

			$query_pos = strpos( $destination, '?' );
			if ( false !== $query_pos ) {
				$base_url       = substr( $destination, 0, $query_pos );
				$existing_query = substr( $destination, $query_pos + 1 );

				$existing_params = array();
				$incoming_params = array();
				parse_str( $existing_query, $existing_params );
				parse_str( $incoming_query, $incoming_params );

				$merged_query = http_build_query(
					array_merge( $existing_params, $incoming_params ),
					'',
					'&',
					PHP_QUERY_RFC3986
				);

				$destination = $base_url . ( '' !== $merged_query ? '?' . $merged_query : '' ) . $fragment;
			} else {
				$destination .= '?' . $incoming_query . $fragment;
			}
		}

		return esc_url_raw( $destination, array( 'http', 'https' ) );
	}

	/**
	 * Looks up an active redirect rule by normalized source URL.
	 * Uses a transient map when the table fits within CACHE_MAX_ROWS,
	 * otherwise executes a single indexed DB query.
	 *
	 * @param string $source_url Raw or normalized source URL.
	 * @return object|null
	 */
	public static function find_active_by_source( string $source_url ): ?object {
		$normalized = self::normalize_url( $source_url, true );
		if ( '' === $normalized ) {
			return null;
		}

		$cached = get_transient( self::CACHE_KEY );

		if ( is_array( $cached ) ) {
			if ( isset( $cached[ $normalized ] ) && is_array( $cached[ $normalized ] ) ) {
				return (object) $cached[ $normalized ];
			}

			return null;
		}

		if ( 'db_only' === $cached ) {
			return self::find_active_by_source_from_db( $normalized );
		}

		$map = self::warm_active_cache();

		if ( is_array( $map ) ) {
			return isset( $map[ $normalized ] ) ? (object) $map[ $normalized ] : null;
		}

		return self::find_active_by_source_from_db( $normalized );
	}

	/**
	 * Executes a single indexed lookup on the unique source_url column.
	 *
	 * @param string $normalized_source Normalized source URL.
	 * @return object|null
	 */
	public static function find_active_by_source_from_db( string $normalized_source ): ?object {
		global $wpdb;

		$table = self::table_name();
		$row   = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT id, source_url, target_url, target_protocol, status_code, preserve_query FROM {$table} WHERE source_url = %s AND is_active = 1 LIMIT 1",
				$normalized_source
			)
		);

		return is_object( $row ) ? $row : null;
	}

	/**
	 * Populates the transient lookup map for active rules if within the safe row cap.
	 *
	 * @return array<string, array<string, mixed>>|null Map array if cached, null if falling back to DB lookup.
	 */
	private static function warm_active_cache(): ?array {
		global $wpdb;

		$table = self::table_name();
		$limit = self::CACHE_MAX_ROWS + 1;

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, source_url, target_url, target_protocol, status_code, preserve_query FROM {$table} WHERE is_active = 1 LIMIT %d",
				$limit
			),
			ARRAY_A
		);

		if ( ! is_array( $rows ) ) {
			return null;
		}

		if ( count( $rows ) > self::CACHE_MAX_ROWS ) {
			set_transient( self::CACHE_KEY, 'db_only', self::CACHE_TTL );
			return null;
		}

		$map = array();
		foreach ( $rows as $row ) {
			if ( isset( $row['source_url'] ) ) {
				$map[ (string) $row['source_url'] ] = $row;
			}
		}

		set_transient( self::CACHE_KEY, $map, self::CACHE_TTL );

		return $map;
	}

	/**
	 * Invalidates cached redirect lookup data.
	 *
	 * @return void
	 */
	public static function invalidate_cache(): void {
		delete_transient( self::CACHE_KEY );
		wp_cache_delete( self::CACHE_KEY, self::CACHE_GROUP );
	}

	/**
	 * Retrieves all redirect rules, optionally filtered by a search term.
	 *
	 * @param string $search Optional search term.
	 * @return array<int, object>
	 */
	public static function get_all( string $search = '' ): array {
		global $wpdb;

		$table  = self::table_name();
		$search = trim( $search );

		if ( '' !== $search ) {
			$like = '%' . $wpdb->esc_like( $search ) . '%';
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT * FROM {$table} WHERE source_url LIKE %s OR target_url LIKE %s OR notes LIKE %s ORDER BY id DESC",
					$like,
					$like,
					$like
				)
			);
		} else {
			$rows = $wpdb->get_results( "SELECT * FROM {$table} ORDER BY id DESC" );
		}

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Retrieves a single redirect rule by ID.
	 *
	 * @param int $id Rule ID.
	 * @return object|null
	 */
	public static function get_by_id( int $id ): ?object {
		global $wpdb;

		if ( $id <= 0 ) {
			return null;
		}

		$table = self::table_name();
		$row   = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE id = %d LIMIT 1",
				$id
			)
		);

		return is_object( $row ) ? $row : null;
	}

	/**
	 * Checks if a source_url already exists (optionally excluding a rule ID).
	 *
	 * @param string $normalized_source Normalized source URL.
	 * @param int    $exclude_id        Rule ID to exclude.
	 * @return bool
	 */
	public static function source_exists( string $normalized_source, int $exclude_id = 0 ): bool {
		global $wpdb;

		$table = self::table_name();

		if ( $exclude_id > 0 ) {
			$found = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT id FROM {$table} WHERE source_url = %s AND id != %d LIMIT 1",
					$normalized_source,
					$exclude_id
				)
			);
		} else {
			$found = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT id FROM {$table} WHERE source_url = %s LIMIT 1",
					$normalized_source
				)
			);
		}

		return null !== $found;
	}

	/**
	 * Returns quick summary stats for the admin UI.
	 *
	 * @return array{total: int, active: int, hits: int}
	 */
	public static function get_stats(): array {
		global $wpdb;

		$table = self::table_name();
		$row   = $wpdb->get_row(
			"SELECT COUNT(*) AS total, COALESCE(SUM(is_active), 0) AS active, COALESCE(SUM(hit_count), 0) AS hits FROM {$table}"
		);

		return array(
			'total'  => isset( $row->total ) ? (int) $row->total : 0,
			'active' => isset( $row->active ) ? (int) $row->active : 0,
			'hits'   => isset( $row->hits ) ? (int) $row->hits : 0,
		);
	}

	/**
	 * Validates and sanitizes rule data prior to insert/update.
	 *
	 * @param array<string, mixed> $data       Raw rule input data.
	 * @param int                  $exclude_id Rule ID being updated (0 for new rule).
	 * @return array<string, mixed>|WP_Error
	 */
	private static function prepare_rule_data( array $data, int $exclude_id = 0 ) {
		$source_url      = self::normalize_url( (string) ( $data['source_url'] ?? '' ), true );
		$target_url      = self::normalize_url( (string) ( $data['target_url'] ?? '' ), false );
		$target_protocol = strtolower( trim( (string) ( $data['target_protocol'] ?? 'https' ) ) );
		$status_code     = (int) ( $data['status_code'] ?? 301 );
		$preserve_query  = ! empty( $data['preserve_query'] ) ? 1 : 0;
		$is_active       = ! empty( $data['is_active'] ) ? 1 : 0;
		$notes           = sanitize_text_field( (string) ( $data['notes'] ?? '' ) );

		if ( '' === $source_url || ! self::is_valid_url_input( $source_url ) ) {
			return new WP_Error(
				'smr_invalid_source',
				__( 'Please enter a valid Source URL (1st URL) without spaces, such as domain.com/old-page.', 'simple-multi-redirects' )
			);
		}

		if ( strlen( $source_url ) > 255 ) {
			return new WP_Error(
				'smr_source_too_long',
				__( 'Source URL must be 255 characters or fewer.', 'simple-multi-redirects' )
			);
		}

		if ( '' === $target_url || ! self::is_valid_url_input( $target_url ) ) {
			return new WP_Error(
				'smr_invalid_target',
				__( 'Please enter a valid Target URL (2nd URL) without spaces, such as sub.domain.com/new-page.', 'simple-multi-redirects' )
			);
		}

		if ( ! in_array( $target_protocol, self::ALLOWED_PROTOCOLS, true ) ) {
			$target_protocol = 'https';
		}

		if ( ! in_array( $status_code, self::ALLOWED_STATUS_CODES, true ) ) {
			$status_code = 301;
		}

		if ( self::is_self_loop( $source_url, $target_url ) ) {
			return new WP_Error(
				'smr_self_loop',
				__( 'Self-redirect loop blocked: the Source URL and Target URL cannot point to the exact same location.', 'simple-multi-redirects' )
			);
		}

		if ( self::source_exists( $source_url, $exclude_id ) ) {
			return new WP_Error(
				'smr_duplicate_source',
				__( 'A redirect rule for this Source URL already exists. Edit the existing rule instead.', 'simple-multi-redirects' )
			);
		}

		if ( strlen( $notes ) > 255 ) {
			$notes = substr( $notes, 0, 255 );
		}

		return array(
			'source_url'      => $source_url,
			'target_url'      => $target_url,
			'target_protocol' => $target_protocol,
			'status_code'     => $status_code,
			'preserve_query'  => $preserve_query,
			'is_active'       => $is_active,
			'notes'           => '' !== $notes ? $notes : null,
		);
	}

	/**
	 * Creates a new redirect rule.
	 *
	 * @param array<string, mixed> $data Rule fields.
	 * @return int|WP_Error Inserted rule ID or WP_Error on validation/DB failure.
	 */
	public static function create( array $data ) {
		global $wpdb;

		$prepared = self::prepare_rule_data( $data, 0 );
		if ( is_wp_error( $prepared ) ) {
			return $prepared;
		}

		$now = current_time( 'mysql' );
		$prepared['created_at'] = $now;
		$prepared['updated_at'] = $now;

		$inserted = $wpdb->insert(
			self::table_name(),
			$prepared,
			array( '%s', '%s', '%s', '%d', '%d', '%d', '%s', '%s', '%s' )
		);

		if ( false === $inserted ) {
			return new WP_Error(
				'smr_db_insert_failed',
				__( 'Failed to save the redirect rule to the database.', 'simple-multi-redirects' )
			);
		}

		self::invalidate_cache();

		return (int) $wpdb->insert_id;
	}

	/**
	 * Updates an existing redirect rule.
	 *
	 * @param int                  $id   Rule ID.
	 * @param array<string, mixed> $data Rule fields.
	 * @return bool|WP_Error
	 */
	public static function update( int $id, array $data ) {
		global $wpdb;

		$existing = self::get_by_id( $id );
		if ( null === $existing ) {
			return new WP_Error(
				'smr_not_found',
				__( 'The redirect rule you tried to edit no longer exists.', 'simple-multi-redirects' )
			);
		}

		$prepared = self::prepare_rule_data( $data, $id );
		if ( is_wp_error( $prepared ) ) {
			return $prepared;
		}

		$prepared['updated_at'] = current_time( 'mysql' );

		$updated = $wpdb->update(
			self::table_name(),
			$prepared,
			array( 'id' => $id ),
			array( '%s', '%s', '%s', '%d', '%d', '%d', '%s', '%s' ),
			array( '%d' )
		);

		if ( false === $updated ) {
			return new WP_Error(
				'smr_db_update_failed',
				__( 'Failed to update the redirect rule in the database.', 'simple-multi-redirects' )
			);
		}

		self::invalidate_cache();

		return true;
	}

	/**
	 * Toggles the active state of a redirect rule.
	 *
	 * @param int $id Rule ID.
	 * @return bool|WP_Error New active state (true = active, false = disabled) or WP_Error.
	 */
	public static function toggle_active( int $id ) {
		global $wpdb;

		$existing = self::get_by_id( $id );
		if ( null === $existing ) {
			return new WP_Error(
				'smr_not_found',
				__( 'Redirect rule not found.', 'simple-multi-redirects' )
			);
		}

		$new_state = 1 === (int) $existing->is_active ? 0 : 1;

		$updated = $wpdb->update(
			self::table_name(),
			array(
				'is_active'  => $new_state,
				'updated_at' => current_time( 'mysql' ),
			),
			array( 'id' => $id ),
			array( '%d', '%s' ),
			array( '%d' )
		);

		if ( false === $updated ) {
			return new WP_Error(
				'smr_db_toggle_failed',
				__( 'Failed to toggle redirect status.', 'simple-multi-redirects' )
			);
		}

		self::invalidate_cache();

		return 1 === $new_state;
	}

	/**
	 * Updates only the target protocol of an existing redirect rule.
	 *
	 * @param int    $id       Rule ID.
	 * @param string $protocol Target protocol ('https' or 'http').
	 * @return bool|WP_Error
	 */
	public static function update_protocol( int $id, string $protocol ) {
		global $wpdb;

		$protocol = strtolower( trim( $protocol ) );
		if ( ! in_array( $protocol, self::ALLOWED_PROTOCOLS, true ) ) {
			return new WP_Error(
				'smr_invalid_protocol',
				__( 'Invalid protocol specified.', 'simple-multi-redirects' )
			);
		}

		$existing = self::get_by_id( $id );
		if ( null === $existing ) {
			return new WP_Error(
				'smr_not_found',
				__( 'Redirect rule not found.', 'simple-multi-redirects' )
			);
		}

		$updated = $wpdb->update(
			self::table_name(),
			array(
				'target_protocol' => $protocol,
				'updated_at'      => current_time( 'mysql' ),
			),
			array( 'id' => $id ),
			array( '%s', '%s' ),
			array( '%d' )
		);

		if ( false === $updated ) {
			return new WP_Error(
				'smr_db_protocol_failed',
				__( 'Failed to update target protocol.', 'simple-multi-redirects' )
			);
		}

		self::invalidate_cache();

		return true;
	}

	/**
	 * Resets hit_count to 0 and clears last_hit_at for a rule.
	 *
	 * @param int $id Rule ID.
	 * @return bool|WP_Error
	 */
	public static function reset_hits( int $id ) {
		global $wpdb;

		$existing = self::get_by_id( $id );
		if ( null === $existing ) {
			return new WP_Error(
				'smr_not_found',
				__( 'Redirect rule not found.', 'simple-multi-redirects' )
			);
		}

		$table   = self::table_name();
		$updated = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET hit_count = 0, last_hit_at = NULL WHERE id = %d",
				$id
			)
		);

		if ( false === $updated ) {
			return new WP_Error(
				'smr_db_reset_failed',
				__( 'Failed to reset hit count.', 'simple-multi-redirects' )
			);
		}

		return true;
	}

	/**
	 * Deletes a redirect rule by ID.
	 *
	 * @param int $id Rule ID.
	 * @return bool|WP_Error
	 */
	public static function delete( int $id ) {
		global $wpdb;

		$existing = self::get_by_id( $id );
		if ( null === $existing ) {
			return new WP_Error(
				'smr_not_found',
				__( 'Redirect rule not found.', 'simple-multi-redirects' )
			);
		}

		$deleted = $wpdb->delete(
			self::table_name(),
			array( 'id' => $id ),
			array( '%d' )
		);

		if ( false === $deleted ) {
			return new WP_Error(
				'smr_db_delete_failed',
				__( 'Failed to delete redirect rule.', 'simple-multi-redirects' )
			);
		}

		self::invalidate_cache();

		return true;
	}

	/**
	 * Atomically increments hit_count and updates last_hit_at for a matched rule.
	 * Does not invalidate the routing cache to preserve high frontend performance.
	 *
	 * @param int $id Rule ID.
	 * @return void
	 */
	public static function increment_hit( int $id ): void {
		global $wpdb;

		if ( $id <= 0 ) {
			return;
		}

		$table = self::table_name();
		$now   = current_time( 'mysql' );

		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET hit_count = hit_count + 1, last_hit_at = %s WHERE id = %d",
				$now,
				$id
			)
		);
	}
}
