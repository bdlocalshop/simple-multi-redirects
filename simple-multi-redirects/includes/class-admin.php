<?php
/**
 * WordPress Admin UI for Simple Multi Redirects.
 *
 * @package Simple_Multi_Redirects
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Manages Tools -> Multi Redirects admin screen and all nonce-protected actions.
 */
class SMR_Admin {

	/**
	 * Admin page slug under Tools.
	 */
	public const PAGE_SLUG = 'simple-multi-redirects';

	/**
	 * Required capability for all admin routes and actions.
	 */
	private const CAPABILITY = 'manage_options';

	/**
	 * Short TTL (seconds) for flash notice and form-draft transients.
	 */
	private const FLASH_TTL = 60;

	/**
	 * Registers admin hooks.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( 'admin_menu', array( __CLASS__, 'register_menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'handle_actions' ) );
		add_filter( 'plugin_action_links_' . SMR_PLUGIN_BASENAME, array( __CLASS__, 'add_plugin_action_link' ) );
	}

	/**
	 * Adds a quick link to Multi Redirects on the Plugins list screen.
	 *
	 * @param array<int, string> $links Existing plugin action links.
	 * @return array<int, string>
	 */
	public static function add_plugin_action_link( array $links ): array {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return $links;
		}

		$url  = self::get_page_url();
		$link = sprintf(
			'<a href="%s">%s</a>',
			esc_url( $url ),
			esc_html__( 'Manage Redirects', 'simple-multi-redirects' )
		);

		array_unshift( $links, $link );

		return $links;
	}

	/**
	 * Registers the Tools -> Multi Redirects submenu page.
	 *
	 * @return void
	 */
	public static function register_menu(): void {
		add_management_page(
			__( 'Simple Multi Redirects', 'simple-multi-redirects' ),
			__( 'Multi Redirects', 'simple-multi-redirects' ),
			self::CAPABILITY,
			self::PAGE_SLUG,
			array( __CLASS__, 'render_page' )
		);
	}

	/**
	 * Returns the base admin page URL with optional query parameters.
	 *
	 * @param array<string, mixed> $args Optional query arguments.
	 * @return string
	 */
	public static function get_page_url( array $args = array() ): string {
		$base = add_query_arg( array( 'page' => self::PAGE_SLUG ), admin_url( 'tools.php' ) );

		if ( ! empty( $args ) ) {
			return add_query_arg( $args, $base );
		}

		return $base;
	}

	/**
	 * Returns the current user's flash notice transient key.
	 *
	 * @return string
	 */
	private static function get_notice_key(): string {
		return 'smr_notices_' . get_current_user_id();
	}

	/**
	 * Returns the current user's form draft transient key.
	 *
	 * @return string
	 */
	private static function get_draft_key(): string {
		return 'smr_draft_' . get_current_user_id();
	}

	/**
	 * Queues a flash admin notice for the next page load.
	 *
	 * @param string $type        Notice style: success, error, warning, or info.
	 * @param string $message     Escaped plain-text message or pre-escaped HTML message.
	 * @param string $action_url  Optional action button URL (escaped on render).
	 * @param string $action_text Optional action button label.
	 * @return void
	 */
	private static function add_notice( string $type, string $message, string $action_url = '', string $action_text = '' ): void {
		$allowed_types = array( 'success', 'error', 'warning', 'info' );
		if ( ! in_array( $type, $allowed_types, true ) ) {
			$type = 'info';
		}

		$key     = self::get_notice_key();
		$notices = get_transient( $key );
		if ( ! is_array( $notices ) ) {
			$notices = array();
		}

		$notices[] = array(
			'type'        => $type,
			'message'     => $message,
			'action_url'  => $action_url,
			'action_text' => $action_text,
		);

		set_transient( $key, $notices, self::FLASH_TTL );
	}

	/**
	 * Retrieves and clears queued flash notices for the current user.
	 *
	 * @return array<int, array{type: string, message: string, action_url: string, action_text: string}>
	 */
	private static function pop_notices(): array {
		$key     = self::get_notice_key();
		$notices = get_transient( $key );
		delete_transient( $key );

		return is_array( $notices ) ? $notices : array();
	}

	/**
	 * Retrieves and clears any saved form draft after a validation error.
	 *
	 * @return array<string, mixed>|null
	 */
	private static function pop_draft(): ?array {
		$key   = self::get_draft_key();
		$draft = get_transient( $key );
		delete_transient( $key );

		return is_array( $draft ) ? $draft : null;
	}

	/**
	 * Handles form submissions and row actions before output begins.
	 *
	 * @return void
	 */
	public static function handle_actions(): void {
		if ( ! isset( $_REQUEST['page'] ) || self::PAGE_SLUG !== sanitize_key( wp_unslash( $_REQUEST['page'] ) ) ) {
			return;
		}

		// Handle POST save action.
		if ( isset( $_POST['smr_action'] ) && 'save_rule' === sanitize_key( wp_unslash( $_POST['smr_action'] ) ) ) {
			self::handle_save();
			return;
		}

		// Handle GET row actions.
		if ( isset( $_GET['smr_action'] ) ) {
			$action = sanitize_key( wp_unslash( $_GET['smr_action'] ) );
			$id     = isset( $_GET['rule_id'] ) ? absint( wp_unslash( $_GET['rule_id'] ) ) : 0;

			switch ( $action ) {
				case 'toggle':
					self::handle_toggle( $id );
					break;
				case 'switch_protocol':
					$protocol = isset( $_GET['protocol'] ) ? sanitize_key( wp_unslash( $_GET['protocol'] ) ) : 'http';
					self::handle_switch_protocol( $id, $protocol );
					break;
				case 'reset_hits':
					self::handle_reset_hits( $id );
					break;
				case 'delete':
					self::handle_delete( $id );
					break;
			}
		}
	}

	/**
	 * Handles creating or updating a redirect rule, including save-time HTTPS verification.
	 *
	 * @return void
	 */
	private static function handle_save(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to manage redirects.', 'simple-multi-redirects' ), 403 );
		}

		check_admin_referer( 'smr_save_rule' );

		$rule_id         = isset( $_POST['rule_id'] ) ? absint( wp_unslash( $_POST['rule_id'] ) ) : 0;
		$raw_source      = isset( $_POST['source_url'] ) ? (string) wp_unslash( $_POST['source_url'] ) : '';
		$raw_target      = isset( $_POST['target_url'] ) ? (string) wp_unslash( $_POST['target_url'] ) : '';
		$target_protocol = isset( $_POST['target_protocol'] ) ? sanitize_key( wp_unslash( $_POST['target_protocol'] ) ) : 'https';
		$status_code     = isset( $_POST['status_code'] ) ? absint( wp_unslash( $_POST['status_code'] ) ) : 301;
		$preserve_query  = isset( $_POST['preserve_query'] ) ? 1 : 0;
		$is_active       = isset( $_POST['is_active'] ) ? 1 : 0;
		$notes           = isset( $_POST['notes'] ) ? sanitize_text_field( wp_unslash( $_POST['notes'] ) ) : '';

		if ( ! in_array( $target_protocol, SMR_Repository::ALLOWED_PROTOCOLS, true ) ) {
			$target_protocol = 'https';
		}

		if ( ! in_array( $status_code, SMR_Repository::ALLOWED_STATUS_CODES, true ) ) {
			$status_code = 301;
		}

		$source_had_scheme = SMR_Repository::has_protocol_prefix( $raw_source );
		$target_had_scheme = SMR_Repository::has_protocol_prefix( $raw_target );

		$data = array(
			'source_url'      => $raw_source,
			'target_url'      => $raw_target,
			'target_protocol' => $target_protocol,
			'status_code'     => $status_code,
			'preserve_query'  => $preserve_query,
			'is_active'       => $is_active,
			'notes'           => $notes,
		);

		$is_edit = $rule_id > 0;

		if ( $is_edit ) {
			$result   = SMR_Repository::update( $rule_id, $data );
			$saved_id = $rule_id;
		} else {
			$result   = SMR_Repository::create( $data );
			$saved_id = is_int( $result ) ? $result : 0;
		}

		if ( is_wp_error( $result ) ) {
			set_transient(
				self::get_draft_key(),
				array_merge( $data, array( 'rule_id' => $rule_id ) ),
				self::FLASH_TTL
			);
			self::add_notice( 'error', $result->get_error_message() );

			$redirect_args = $is_edit ? array( 'edit' => $rule_id ) : array();
			wp_safe_redirect( self::get_page_url( $redirect_args ) );
			exit;
		}

		$normalized_source = SMR_Repository::normalize_url( $raw_source, true );
		$normalized_target = SMR_Repository::normalize_url( $raw_target, false );

		self::add_notice(
			'success',
			$is_edit
				? sprintf(
					/* translators: %d: rule ID */
					__( 'Redirect rule #%d updated successfully.', 'simple-multi-redirects' ),
					$saved_id
				)
				: sprintf(
					/* translators: %s: normalized source URL */
					__( 'Redirect rule added for %s.', 'simple-multi-redirects' ),
					$normalized_source
				)
		);

		if ( $source_had_scheme || $target_had_scheme ) {
			self::add_notice(
				'info',
				__( 'Detected http:// or https:// in your input and stripped it automatically so URLs are stored consistently without protocol.', 'simple-multi-redirects' )
			);
		}

		if ( SMR_Repository::is_host_mismatch( $normalized_source ) ) {
			$site_host   = SMR_Repository::get_site_host();
			$source_host = SMR_Repository::extract_host( $normalized_source );

			self::add_notice(
				'warning',
				sprintf(
					/* translators: 1: source host, 2: site host */
					__( 'Host mismatch warning: "%1$s" does not match this WordPress site host ("%2$s"). WordPress can only intercept requests that actually reach this server.', 'simple-multi-redirects' ),
					$source_host,
					$site_host
				)
			);
		}

		$chain_rule = SMR_Repository::find_chain_target( $normalized_target, $saved_id );
		if ( null !== $chain_rule ) {
			self::add_notice(
				'warning',
				sprintf(
					/* translators: 1: chain rule source URL, 2: chain rule protocol, 3: chain rule target URL */
					__( 'Redirect chain warning: Your target matches existing rule "%1$s" → "%2$s://%3$s". Consider pointing directly to the final destination for better SEO and speed.', 'simple-multi-redirects' ),
					$chain_rule->source_url,
					$chain_rule->target_protocol,
					$chain_rule->target_url
				)
			);
		}

		// Save-time HTTPS check ONLY (never executed during frontend redirects).
		if ( 'https' === $target_protocol && $saved_id > 0 ) {
			$https_check = SMR_Repository::check_https_support( $normalized_target );

			if ( ! $https_check['ok'] ) {
				$switch_url = wp_nonce_url(
					self::get_page_url(
						array(
							'smr_action' => 'switch_protocol',
							'rule_id'    => $saved_id,
							'protocol'   => 'http',
						)
					),
					'smr_switch_protocol_' . $saved_id
				);

				$reason = '' !== $https_check['message']
					? $https_check['message']
					: __( 'Connection failed.', 'simple-multi-redirects' );

				$prefix = $https_check['is_ssl']
					? __( 'HTTPS/SSL check failed for this target URL', 'simple-multi-redirects' )
					: __( 'HTTPS check could not reach this target URL', 'simple-multi-redirects' );

				self::add_notice(
					'warning',
					sprintf(
						/* translators: 1: warning prefix, 2: target URL, 3: error reason */
						__( '%1$s ("https://%2$s"): %3$s. The rule was still saved with HTTPS. If this destination is HTTP-only, switch this rule to HTTP.', 'simple-multi-redirects' ),
						$prefix,
						$normalized_target,
						$reason
					),
					$switch_url,
					__( 'Switch this rule to HTTP', 'simple-multi-redirects' )
				);
			}
		}

		wp_safe_redirect( self::get_page_url() );
		exit;
	}

	/**
	 * Toggles active/disabled status for a rule.
	 *
	 * @param int $id Rule ID.
	 * @return void
	 */
	private static function handle_toggle( int $id ): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to manage redirects.', 'simple-multi-redirects' ), 403 );
		}

		check_admin_referer( 'smr_toggle_rule_' . $id );

		$result = SMR_Repository::toggle_active( $id );
		if ( is_wp_error( $result ) ) {
			self::add_notice( 'error', $result->get_error_message() );
		} else {
			self::add_notice(
				'success',
				$result
					? sprintf(
						/* translators: %d: rule ID */
						__( 'Redirect rule #%d enabled.', 'simple-multi-redirects' ),
						$id
					)
					: sprintf(
						/* translators: %d: rule ID */
						__( 'Redirect rule #%d disabled.', 'simple-multi-redirects' ),
						$id
					)
			);
		}

		wp_safe_redirect( self::get_page_url() );
		exit;
	}

	/**
	 * Switches a rule's target protocol (e.g., from https to http).
	 *
	 * @param int    $id       Rule ID.
	 * @param string $protocol Target protocol ('https' or 'http').
	 * @return void
	 */
	private static function handle_switch_protocol( int $id, string $protocol ): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to manage redirects.', 'simple-multi-redirects' ), 403 );
		}

		check_admin_referer( 'smr_switch_protocol_' . $id );

		$result = SMR_Repository::update_protocol( $id, $protocol );
		if ( is_wp_error( $result ) ) {
			self::add_notice( 'error', $result->get_error_message() );
		} else {
			self::add_notice(
				'success',
				sprintf(
					/* translators: 1: rule ID, 2: protocol scheme */
					__( 'Redirect rule #%1$d updated to use %2$s://.', 'simple-multi-redirects' ),
					$id,
					strtolower( $protocol )
				)
			);
		}

		wp_safe_redirect( self::get_page_url() );
		exit;
	}

	/**
	 * Resets hit counter for a rule.
	 *
	 * @param int $id Rule ID.
	 * @return void
	 */
	private static function handle_reset_hits( int $id ): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to manage redirects.', 'simple-multi-redirects' ), 403 );
		}

		check_admin_referer( 'smr_reset_hits_' . $id );

		$result = SMR_Repository::reset_hits( $id );
		if ( is_wp_error( $result ) ) {
			self::add_notice( 'error', $result->get_error_message() );
		} else {
			self::add_notice(
				'success',
				sprintf(
					/* translators: %d: rule ID */
					__( 'Hit count reset for redirect rule #%d.', 'simple-multi-redirects' ),
					$id
				)
			);
		}

		wp_safe_redirect( self::get_page_url() );
		exit;
	}

	/**
	 * Deletes a redirect rule.
	 *
	 * @param int $id Rule ID.
	 * @return void
	 */
	private static function handle_delete( int $id ): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to manage redirects.', 'simple-multi-redirects' ), 403 );
		}

		check_admin_referer( 'smr_delete_rule_' . $id );

		$result = SMR_Repository::delete( $id );
		if ( is_wp_error( $result ) ) {
			self::add_notice( 'error', $result->get_error_message() );
		} else {
			self::add_notice(
				'success',
				sprintf(
					/* translators: %d: rule ID */
					__( 'Redirect rule #%d deleted.', 'simple-multi-redirects' ),
					$id
				)
			);
		}

		wp_safe_redirect( self::get_page_url() );
		exit;
	}

	/**
	 * Renders the Tools -> Multi Redirects admin screen.
	 *
	 * @return void
	 */
	public static function render_page(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'simple-multi-redirects' ), 403 );
		}

		$notices   = self::pop_notices();
		$draft     = self::pop_draft();
		$edit_id   = isset( $_GET['edit'] ) ? absint( wp_unslash( $_GET['edit'] ) ) : 0;
		$search    = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
		$site_host = SMR_Repository::get_site_host();

		$editing_rule = null;
		if ( $edit_id > 0 ) {
			$editing_rule = SMR_Repository::get_by_id( $edit_id );
			if ( null === $editing_rule ) {
				$notices[] = array(
					'type'        => 'error',
					'message'     => __( 'The requested redirect rule was not found.', 'simple-multi-redirects' ),
					'action_url'  => '',
					'action_text' => '',
				);
				$edit_id = 0;
			}
		}

		// Determine initial form field values (draft > editing rule > defaults).
		if ( null !== $draft ) {
			$form_rule_id    = (int) ( $draft['rule_id'] ?? $edit_id );
			$form_source     = (string) ( $draft['source_url'] ?? '' );
			$form_target     = (string) ( $draft['target_url'] ?? '' );
			$form_protocol   = (string) ( $draft['target_protocol'] ?? 'https' );
			$form_status     = (int) ( $draft['status_code'] ?? 301 );
			$form_preserve   = ! empty( $draft['preserve_query'] );
			$form_active     = ! empty( $draft['is_active'] );
			$form_notes      = (string) ( $draft['notes'] ?? '' );
		} elseif ( null !== $editing_rule ) {
			$form_rule_id    = (int) $editing_rule->id;
			$form_source     = (string) $editing_rule->source_url;
			$form_target     = (string) $editing_rule->target_url;
			$form_protocol   = (string) $editing_rule->target_protocol;
			$form_status     = (int) $editing_rule->status_code;
			$form_preserve   = 1 === (int) $editing_rule->preserve_query;
			$form_active     = 1 === (int) $editing_rule->is_active;
			$form_notes      = (string) ( $editing_rule->notes ?? '' );
		} else {
			$form_rule_id    = 0;
			$form_source     = '';
			$form_target     = '';
			$form_protocol   = 'https';
			$form_status     = 301;
			$form_preserve   = true;
			$form_active     = true;
			$form_notes      = '';
		}

		$is_editing = $form_rule_id > 0;
		$rules      = SMR_Repository::get_all( $search );
		$stats      = SMR_Repository::get_stats();

		// Precompute source lookup set for chain indicator badges in the table.
		$all_sources = array();
		$source_rows = '' === $search ? $rules : SMR_Repository::get_all();
		foreach ( $source_rows as $item ) {
			$all_sources[ (string) $item->source_url ] = (int) $item->id;
		}
		?>
		<div class="wrap smr-wrap">
			<style>
				.smr-stats {
					display: flex;
					flex-wrap: wrap;
					gap: 12px;
					margin: 14px 0 18px;
				}
				.smr-stat-pill {
					background: #fff;
					border: 1px solid #c3c4c7;
					border-radius: 3px;
					padding: 8px 14px;
					font-size: 13px;
					color: #50575e;
				}
				.smr-stat-pill strong {
					color: #1d2327;
					margin-left: 4px;
				}
				.smr-card {
					background: #fff;
					border: 1px solid #c3c4c7;
					box-shadow: 0 1px 1px rgba(0, 0, 0, 0.04);
					padding: 16px 20px 18px;
					margin-bottom: 20px;
					max-width: 980px;
				}
				.smr-card h2 {
					margin-top: 0;
					padding-bottom: 10px;
					border-bottom: 1px solid #dcdcde;
					font-size: 15px;
				}
				.smr-card .form-table th {
					width: 190px;
					padding: 12px 10px 12px 0;
				}
				.smr-card .form-table td {
					padding: 10px 0;
				}
				.smr-badge {
					display: inline-block;
					padding: 2px 7px;
					border-radius: 3px;
					font-size: 11px;
					font-weight: 600;
					line-height: 1.5;
					vertical-align: middle;
				}
				.smr-badge-active {
					background: #e7f6ec;
					color: #0f5132;
					border: 1px solid #badbcc;
				}
				.smr-badge-disabled {
					background: #f0f0f1;
					color: #50575e;
					border: 1px solid #c3c4c7;
				}
				.smr-badge-warning {
					background: #fcf9e8;
					color: #7c5600;
					border: 1px solid #e6d178;
					margin-top: 4px;
				}
				.smr-badge-code {
					background: #f0f6fc;
					color: #135e96;
					border: 1px solid #c5d9ed;
				}
				.smr-table-toolbar {
					display: flex;
					flex-wrap: wrap;
					justify-content: space-between;
					align-items: center;
					gap: 10px;
					margin: 14px 0 8px;
				}
				.smr-submeta {
					display: block;
					font-size: 12px;
					color: #646970;
					margin-top: 2px;
				}
				.smr-inline-actions {
					display: flex;
					flex-wrap: wrap;
					align-items: center;
					gap: 8px;
					margin-top: 12px;
				}
				.smr-url-text {
					word-break: break-all;
					font-weight: 600;
				}
				.smr-table td {
					vertical-align: middle;
				}
			</style>

			<h1><?php echo esc_html__( 'Simple Multi Redirects', 'simple-multi-redirects' ); ?></h1>

			<?php foreach ( $notices as $notice ) : ?>
				<div class="notice notice-<?php echo esc_attr( $notice['type'] ); ?> is-dismissible">
					<p>
						<?php echo esc_html( $notice['message'] ); ?>
						<?php if ( '' !== $notice['action_url'] && '' !== $notice['action_text'] ) : ?>
							&nbsp;
							<a class="button button-small" href="<?php echo esc_url( $notice['action_url'] ); ?>">
								<?php echo esc_html( $notice['action_text'] ); ?>
							</a>
						<?php endif; ?>
					</p>
				</div>
			<?php endforeach; ?>

			<div class="smr-stats">
				<span class="smr-stat-pill">
					<?php echo esc_html__( 'Site Host:', 'simple-multi-redirects' ); ?>
					<strong><?php echo esc_html( '' !== $site_host ? $site_host : __( 'Unknown', 'simple-multi-redirects' ) ); ?></strong>
				</span>
				<span class="smr-stat-pill">
					<?php echo esc_html__( 'Total Rules:', 'simple-multi-redirects' ); ?>
					<strong><?php echo esc_html( number_format_i18n( $stats['total'] ) ); ?></strong>
				</span>
				<span class="smr-stat-pill">
					<?php echo esc_html__( 'Active:', 'simple-multi-redirects' ); ?>
					<strong><?php echo esc_html( number_format_i18n( $stats['active'] ) ); ?></strong>
				</span>
				<span class="smr-stat-pill">
					<?php echo esc_html__( 'Total Hits:', 'simple-multi-redirects' ); ?>
					<strong><?php echo esc_html( number_format_i18n( $stats['hits'] ) ); ?></strong>
				</span>
			</div>

			<div class="smr-card">
				<h2>
					<?php
					echo $is_editing
						? esc_html(
							sprintf(
								/* translators: %d: rule ID */
								__( 'Edit Redirect Rule #%d', 'simple-multi-redirects' ),
								$form_rule_id
							)
						)
						: esc_html__( 'Add New Redirect Rule', 'simple-multi-redirects' );
					?>
				</h2>

				<form method="post" action="<?php echo esc_url( self::get_page_url() ); ?>">
					<?php wp_nonce_field( 'smr_save_rule' ); ?>
					<input type="hidden" name="smr_action" value="save_rule" />
					<input type="hidden" name="rule_id" value="<?php echo esc_attr( (string) $form_rule_id ); ?>" />

					<table class="form-table" role="presentation">
						<tr>
							<th scope="row">
								<label for="smr-source-url"><?php echo esc_html__( 'Source URL (1st URL)', 'simple-multi-redirects' ); ?></label>
							</th>
							<td>
								<input
									type="text"
									id="smr-source-url"
									name="source_url"
									class="regular-text code"
									value="<?php echo esc_attr( $form_source ); ?>"
									placeholder="<?php echo esc_attr( ( '' !== $site_host ? $site_host : 'site.tld' ) . '/old-page' ); ?>"
									maxlength="255"
									required
								/>
								<p class="description">
									<?php echo esc_html__( 'Enter full URL without http:// or https:// (any pasted scheme is stripped automatically). Trailing slashes and leading "www." are ignored when matching.', 'simple-multi-redirects' ); ?>
								</p>
							</td>
						</tr>

						<tr>
							<th scope="row">
								<label for="smr-target-url"><?php echo esc_html__( 'Target URL (2nd URL)', 'simple-multi-redirects' ); ?></label>
							</th>
							<td>
								<input
									type="text"
									id="smr-target-url"
									name="target_url"
									class="regular-text code"
									value="<?php echo esc_attr( $form_target ); ?>"
									placeholder="<?php echo esc_attr( 'sub.' . ( '' !== $site_host ? $site_host : 'destination.tld' ) . '/landing' ); ?>"
									required
								/>
								<p class="description">
									<?php echo esc_html__( 'Enter destination URL without http:// or https://. Can point to this domain, a subdomain, or any external site.', 'simple-multi-redirects' ); ?>
								</p>
							</td>
						</tr>

						<tr>
							<th scope="row">
								<label for="smr-target-protocol"><?php echo esc_html__( 'Target Protocol', 'simple-multi-redirects' ); ?></label>
							</th>
							<td>
								<select id="smr-target-protocol" name="target_protocol">
									<option value="https" <?php selected( $form_protocol, 'https' ); ?>>
										<?php echo esc_html__( 'https:// (Default, Recommended)', 'simple-multi-redirects' ); ?>
									</option>
									<option value="http" <?php selected( $form_protocol, 'http' ); ?>>
										<?php echo esc_html__( 'http://', 'simple-multi-redirects' ); ?>
									</option>
								</select>
								<p class="description">
									<?php echo esc_html__( 'When saving with https://, a single 3-second check verifies SSL support and warns you if the target appears HTTP-only. Never runs on frontend visitor requests.', 'simple-multi-redirects' ); ?>
								</p>
							</td>
						</tr>

						<tr>
							<th scope="row">
								<label for="smr-status-code"><?php echo esc_html__( 'HTTP Status Code', 'simple-multi-redirects' ); ?></label>
							</th>
							<td>
								<select id="smr-status-code" name="status_code">
									<option value="301" <?php selected( $form_status, 301 ); ?>>
										<?php echo esc_html__( '301 — Moved Permanently (Default)', 'simple-multi-redirects' ); ?>
									</option>
									<option value="302" <?php selected( $form_status, 302 ); ?>>
										<?php echo esc_html__( '302 — Found (Temporary)', 'simple-multi-redirects' ); ?>
									</option>
									<option value="307" <?php selected( $form_status, 307 ); ?>>
										<?php echo esc_html__( '307 — Temporary Redirect (Keep Method)', 'simple-multi-redirects' ); ?>
									</option>
									<option value="308" <?php selected( $form_status, 308 ); ?>>
										<?php echo esc_html__( '308 — Permanent Redirect (Keep Method)', 'simple-multi-redirects' ); ?>
									</option>
								</select>
							</td>
						</tr>

						<tr>
							<th scope="row"><?php echo esc_html__( 'Options', 'simple-multi-redirects' ); ?></th>
							<td>
								<fieldset>
									<label for="smr-preserve-query">
										<input
											type="checkbox"
											id="smr-preserve-query"
											name="preserve_query"
											value="1"
											<?php checked( $form_preserve ); ?>
										/>
										<?php echo esc_html__( 'Preserve query strings (e.g., ?utm_source=fb)', 'simple-multi-redirects' ); ?>
									</label>
									<br />
									<label for="smr-is-active">
										<input
											type="checkbox"
											id="smr-is-active"
											name="is_active"
											value="1"
											<?php checked( $form_active ); ?>
										/>
										<?php echo esc_html__( 'Active (redirect immediately)', 'simple-multi-redirects' ); ?>
									</label>
								</fieldset>
							</td>
						</tr>

						<tr>
							<th scope="row">
								<label for="smr-notes"><?php echo esc_html__( 'Notes (Optional)', 'simple-multi-redirects' ); ?></label>
							</th>
							<td>
								<input
									type="text"
									id="smr-notes"
									name="notes"
									class="regular-text"
									value="<?php echo esc_attr( $form_notes ); ?>"
									placeholder="<?php echo esc_attr__( 'Campaign label or reason for redirect', 'simple-multi-redirects' ); ?>"
									maxlength="255"
								/>
							</td>
						</tr>
					</table>

					<div class="smr-inline-actions">
						<button type="submit" class="button button-primary">
							<?php
							echo $is_editing
								? esc_html__( 'Update Redirect Rule', 'simple-multi-redirects' )
								: esc_html__( 'Add Redirect Rule', 'simple-multi-redirects' );
							?>
						</button>
						<?php if ( $is_editing ) : ?>
							<a href="<?php echo esc_url( self::get_page_url() ); ?>" class="button">
								<?php echo esc_html__( 'Cancel Edit', 'simple-multi-redirects' ); ?>
							</a>
						<?php endif; ?>
					</div>
				</form>
			</div>

			<div class="smr-table-toolbar">
				<h2 style="margin: 0; font-size: 16px;">
					<?php echo esc_html__( 'Configured Redirect Rules', 'simple-multi-redirects' ); ?>
				</h2>
				<form method="get" action="<?php echo esc_url( admin_url( 'tools.php' ) ); ?>">
					<input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE_SLUG ); ?>" />
					<label class="screen-reader-text" for="smr-search-input">
						<?php echo esc_html__( 'Search redirect rules', 'simple-multi-redirects' ); ?>
					</label>
					<input
						type="search"
						id="smr-search-input"
						name="s"
						value="<?php echo esc_attr( $search ); ?>"
						placeholder="<?php echo esc_attr__( 'Search URL or notes...', 'simple-multi-redirects' ); ?>"
					/>
					<button type="submit" class="button"><?php echo esc_html__( 'Search', 'simple-multi-redirects' ); ?></button>
					<?php if ( '' !== $search ) : ?>
						<a href="<?php echo esc_url( self::get_page_url() ); ?>" class="button">
							<?php echo esc_html__( 'Clear', 'simple-multi-redirects' ); ?>
						</a>
					<?php endif; ?>
				</form>
			</div>

			<table class="wp-list-table widefat fixed striped smr-table">
				<thead>
					<tr>
						<th scope="col" style="width: 24%;"><?php echo esc_html__( 'Source URL (1st URL)', 'simple-multi-redirects' ); ?></th>
						<th scope="col" style="width: 27%;"><?php echo esc_html__( 'Target URL (2nd URL)', 'simple-multi-redirects' ); ?></th>
						<th scope="col" style="width: 8%;"><?php echo esc_html__( 'Code', 'simple-multi-redirects' ); ?></th>
						<th scope="col" style="width: 8%;"><?php echo esc_html__( 'Query', 'simple-multi-redirects' ); ?></th>
						<th scope="col" style="width: 9%;"><?php echo esc_html__( 'Status', 'simple-multi-redirects' ); ?></th>
						<th scope="col" style="width: 11%;"><?php echo esc_html__( 'Hits', 'simple-multi-redirects' ); ?></th>
						<th scope="col" style="width: 13%;"><?php echo esc_html__( 'Notes', 'simple-multi-redirects' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php if ( empty( $rules ) ) : ?>
						<tr>
							<td colspan="7">
								<?php
								echo '' !== $search
									? esc_html__( 'No redirect rules matched your search.', 'simple-multi-redirects' )
									: esc_html__( 'No redirect rules added yet. Use the form above to create your first redirect.', 'simple-multi-redirects' );
								?>
							</td>
						</tr>
					<?php else : ?>
						<?php foreach ( $rules as $rule ) : ?>
							<?php
							$rule_id        = (int) $rule->id;
							$is_active      = 1 === (int) $rule->is_active;
							$preserve_query = 1 === (int) $rule->preserve_query;
							$protocol       = in_array( $rule->target_protocol, SMR_Repository::ALLOWED_PROTOCOLS, true ) ? $rule->target_protocol : 'https';
							$full_target    = $protocol . '://' . $rule->target_url;
							$host_mismatch  = SMR_Repository::is_host_mismatch( (string) $rule->source_url );
							$target_key     = SMR_Repository::normalize_url( (string) $rule->target_url, true );
							$is_chained     = isset( $all_sources[ $target_key ] ) && $all_sources[ $target_key ] !== $rule_id;

							$edit_url = self::get_page_url( array( 'edit' => $rule_id ) );

							$toggle_url = wp_nonce_url(
								self::get_page_url(
									array(
										'smr_action' => 'toggle',
										'rule_id'    => $rule_id,
									)
								),
								'smr_toggle_rule_' . $rule_id
							);

							$reset_url = wp_nonce_url(
								self::get_page_url(
									array(
										'smr_action' => 'reset_hits',
										'rule_id'    => $rule_id,
									)
								),
								'smr_reset_hits_' . $rule_id
							);

							$delete_url = wp_nonce_url(
								self::get_page_url(
									array(
										'smr_action' => 'delete',
										'rule_id'    => $rule_id,
									)
								),
								'smr_delete_rule_' . $rule_id
							);
							?>
							<tr>
								<td class="has-row-actions column-primary">
									<span class="smr-url-text code"><?php echo esc_html( (string) $rule->source_url ); ?></span>
									<?php if ( $host_mismatch ) : ?>
										<div>
											<span class="smr-badge smr-badge-warning" title="<?php echo esc_attr__( 'This host differs from home_url(). WordPress can only redirect requests that reach this server.', 'simple-multi-redirects' ); ?>">
												<?php echo esc_html__( 'Different Host', 'simple-multi-redirects' ); ?>
											</span>
										</div>
									<?php endif; ?>
									<div class="row-actions">
										<span class="edit">
											<a href="<?php echo esc_url( $edit_url ); ?>"><?php echo esc_html__( 'Edit', 'simple-multi-redirects' ); ?></a> |
										</span>
										<span class="toggle">
											<a href="<?php echo esc_url( $toggle_url ); ?>">
												<?php echo $is_active ? esc_html__( 'Disable', 'simple-multi-redirects' ) : esc_html__( 'Enable', 'simple-multi-redirects' ); ?>
											</a> |
										</span>
										<span class="reset">
											<a href="<?php echo esc_url( $reset_url ); ?>"><?php echo esc_html__( 'Reset Hits', 'simple-multi-redirects' ); ?></a> |
										</span>
										<span class="delete">
											<a
												href="<?php echo esc_url( $delete_url ); ?>"
												class="submitdelete"
												onclick="return confirm('<?php echo esc_js( __( 'Delete this redirect rule permanently?', 'simple-multi-redirects' ) ); ?>');"
											>
												<?php echo esc_html__( 'Delete', 'simple-multi-redirects' ); ?>
											</a>
										</span>
									</div>
								</td>
								<td>
									<a href="<?php echo esc_url( $full_target ); ?>" target="_blank" rel="noopener noreferrer" class="smr-url-text code">
										<?php echo esc_html( $full_target ); ?>
									</a>
									<?php if ( $is_chained ) : ?>
										<div>
											<span class="smr-badge smr-badge-warning" title="<?php echo esc_attr__( 'This target matches another rule source URL (redirect chain).', 'simple-multi-redirects' ); ?>">
												<?php echo esc_html__( 'Chain Detected', 'simple-multi-redirects' ); ?>
											</span>
										</div>
									<?php endif; ?>
								</td>
								<td>
									<span class="smr-badge smr-badge-code"><?php echo esc_html( (string) (int) $rule->status_code ); ?></span>
								</td>
								<td>
									<?php echo $preserve_query ? esc_html__( 'Yes', 'simple-multi-redirects' ) : esc_html__( 'No', 'simple-multi-redirects' ); ?>
								</td>
								<td>
									<?php if ( $is_active ) : ?>
										<span class="smr-badge smr-badge-active"><?php echo esc_html__( 'Active', 'simple-multi-redirects' ); ?></span>
									<?php else : ?>
										<span class="smr-badge smr-badge-disabled"><?php echo esc_html__( 'Disabled', 'simple-multi-redirects' ); ?></span>
									<?php endif; ?>
								</td>
								<td>
									<strong><?php echo esc_html( number_format_i18n( (int) $rule->hit_count ) ); ?></strong>
									<span class="smr-submeta">
										<?php
										if ( ! empty( $rule->last_hit_at ) ) {
											echo esc_html( (string) $rule->last_hit_at );
										} else {
											echo esc_html__( 'Never', 'simple-multi-redirects' );
										}
										?>
									</span>
								</td>
								<td>
									<?php
									$notes_text = isset( $rule->notes ) ? trim( (string) $rule->notes ) : '';
									echo '' !== $notes_text ? esc_html( $notes_text ) : '&mdash;';
									?>
								</td>
							</tr>
						<?php endforeach; ?>
					<?php endif; ?>
				</tbody>
			</table>
		</div>
		<?php
	}
}
