<?php
/**
 * WP-CLI commands.
 *
 * @package Silkrix
 */

namespace Silkrix;

use Silkrix\Data\LinkRepository;
use Silkrix\Data\ReportQuery;
use WP_CLI;

// phpcs:disable Generic.CodeAnalysis.UnusedFunctionParameter -- WP-CLI passes ( $args, $assoc_args ) to every command.

/**
 * Scan and check links from the command line.
 */
class Cli {

	/**
	 * Rows read at a time by list.
	 */
	const LIST_PAGE = 1000;

	/**
	 * Lists the checked links, with the IDs that fix and fix-link need.
	 *
	 * ## OPTIONS
	 *
	 * [--status=<status>]
	 * : Statuses, separated by commas: broken, unverifiable, redirect, ok, or all of them with "all". "ignored" lists the ignored links and goes alone.
	 * ---
	 * default: broken
	 * ---
	 *
	 * [--by-url]
	 * : One row per URL, for fix-link, instead of one per link in a post, for fix.
	 *
	 * [--post-type=<post-type>]
	 * : Post types, separated by commas.
	 *
	 * [--element=<element>]
	 * : Elements, separated by commas: link, button, image, shortcode.
	 *
	 * [--host=<host>]
	 * : Only URLs of this domain.
	 *
	 * [--scope=<scope>]
	 * : Only links to this site, or only links to other sites.
	 * ---
	 * options:
	 *   - internal
	 *   - external
	 * ---
	 *
	 * [--search=<text>]
	 * : Text in the URL or in the link text.
	 *
	 * [--limit=<limit>]
	 * : Maximum rows. All of them by default.
	 *
	 * [--fields=<fields>]
	 * : Columns, separated by commas.
	 *
	 * [--format=<format>]
	 * : Output format. "ids" prints instance IDs, or link IDs with --by-url.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - csv
	 *   - json
	 *   - yaml
	 *   - ids
	 *   - count
	 * ---
	 *
	 * ## AVAILABLE FIELDS
	 *
	 * Default fields: id, link_id, status, path, url, final_url, element, post_id.
	 * With --by-url: link_id, status, path, url, final_url, posts, instances.
	 *
	 * "path" is what the server answered, in order, like "301 > 404".
	 *
	 * Also: host, http_code, error_code, ssl_invalid, last_checked_at and,
	 * without --by-url, raw_href, anchor_text, post_title, post_type.
	 *
	 * ## EXAMPLES
	 *
	 *     # Broken links, one row per link in a post.
	 *     wp silkrix list
	 *
	 *     # Redirects, one row per URL.
	 *     wp silkrix list --status=redirect --by-url
	 *
	 *     # Export every link to other sites.
	 *     wp silkrix list --status=all --scope=external --format=csv
	 *
	 * @subcommand list
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function list_links( $args, $assoc_args ) {
		$by_url  = (bool) WP_CLI\Utils\get_flag_value( $assoc_args, 'by-url', false );
		$format  = (string) WP_CLI\Utils\get_flag_value( $assoc_args, 'format', 'table' );
		$limit   = max( 0, (int) WP_CLI\Utils\get_flag_value( $assoc_args, 'limit', 0 ) );
		$filters = self::list_filters( $assoc_args );

		if ( is_wp_error( $filters ) ) {
			WP_CLI::error( $filters->get_error_message() );
		}

		$rows = self::list_rows( $filters, $by_url, $limit );

		if ( 'count' === $format ) {
			WP_CLI::line( (string) count( $rows ) );
			return;
		}

		if ( 'ids' === $format ) {
			WP_CLI::line( implode( ' ', wp_list_pluck( $rows, $by_url ? 'link_id' : 'id' ) ) );
			return;
		}

		$fields = $by_url
			? array( 'link_id', 'status', 'path', 'url', 'final_url', 'posts', 'instances' )
			: array( 'id', 'link_id', 'status', 'path', 'url', 'final_url', 'element', 'post_id' );

		WP_CLI\Utils\format_items( $format, $rows, WP_CLI\Utils\get_flag_value( $assoc_args, 'fields', $fields ) );
	}

	/**
	 * Reads the filters of list. An unknown value is an error: ReportQuery
	 * would drop it and list more than the user asked for.
	 *
	 * Static, so WP-CLI does not offer it as a command.
	 *
	 * @param array $assoc_args Named arguments.
	 * @return array<string, mixed>|\WP_Error Filters for ReportQuery::query().
	 */
	public static function list_filters( array $assoc_args ) {
		$lists = array();
		$known = array(
			'status'    => array_merge( ReportQuery::STATUSES, array( 'ignored', 'all' ) ),
			'element'   => ReportQuery::ELEMENTS,
			'post-type' => get_post_types(),
		);

		$assoc_args += array( 'status' => 'broken' );

		foreach ( $known as $name => $allowed ) {
			$lists[ $name ] = isset( $assoc_args[ $name ] ) ? wp_parse_list( $assoc_args[ $name ] ) : array();
			$unknown        = array_diff( $lists[ $name ], $allowed );

			if ( $unknown || ( isset( $assoc_args[ $name ] ) && ! $lists[ $name ] ) ) {
				return new \WP_Error( 'silkrix_invalid_filter', sprintf( 'Invalid --%1$s: "%2$s". Use: %3$s.', $name, implode( ', ', $unknown ), implode( ', ', $allowed ) ) );
			}
		}

		if ( in_array( 'ignored', $lists['status'], true ) && count( $lists['status'] ) > 1 ) {
			return new \WP_Error( 'silkrix_invalid_filter', 'The "ignored" status cannot be combined with others.' );
		}

		return array(
			'status'    => in_array( 'all', $lists['status'], true ) ? ReportQuery::STATUSES : $lists['status'],
			'element'   => $lists['element'],
			'post_type' => $lists['post-type'],
			'host'      => isset( $assoc_args['host'] ) ? (string) $assoc_args['host'] : '',
			'internal'  => isset( $assoc_args['scope'] ) ? (string) $assoc_args['scope'] : '',
			'search'    => isset( $assoc_args['search'] ) ? (string) $assoc_args['search'] : '',
		);
	}

	/**
	 * Rows of list, with their path.
	 *
	 * Static, so WP-CLI does not offer it as a command.
	 *
	 * @param array<string, mixed> $filters Filters for ReportQuery::query().
	 * @param bool                 $by_url  One row per URL.
	 * @param int                  $limit   Maximum rows; 0 for all.
	 * @return array<int, array<string, mixed>>
	 */
	public static function list_rows( array $filters, $by_url, $limit = 0 ) {
		$query = new ReportQuery();
		$rows  = array();
		$page  = 1;

		do {
			$found = $query->query( $filters, $by_url, $page, self::LIST_PAGE )['rows'];

			foreach ( $found as $row ) {
				$row         = (array) $row;
				$chain       = empty( $row['redirect_chain'] ) ? array() : (array) json_decode( $row['redirect_chain'], true );
				$steps       = wp_list_pluck( $chain, 'code' );
				$steps[]     = $row['http_code'] ? $row['http_code'] : $row['error_code'];
				$row['path'] = implode( ' > ', array_filter( $steps ) );
				$rows[]      = $row;
			}

			$more = count( $found ) === self::LIST_PAGE && ( 0 === $limit || count( $rows ) < $limit );
			++$page;
		} while ( $more );

		return $limit > 0 ? array_slice( $rows, 0, $limit ) : $rows;
	}

	/**
	 * Extracts the links of every scannable post.
	 *
	 * ## EXAMPLES
	 *
	 *     wp silkrix index
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function index( $args, $assoc_args ) {
		$indexer = Plugin::indexer();
		$last    = 0;
		$batches = 0;

		do {
			$last = $indexer->index_batch( $last );
			++$batches;
		} while ( null !== $last );

		WP_CLI::success( sprintf( 'Indexed posts in %d batches.', $batches - 1 ) );
		$this->status( array(), array() );
	}

	/**
	 * Checks the URLs that are due.
	 *
	 * ## OPTIONS
	 *
	 * [--limit=<limit>]
	 * : URLs per batch.
	 * ---
	 * default: 25
	 * ---
	 *
	 * [--all]
	 * : Keep running batches until no URL is due.
	 *
	 * ## EXAMPLES
	 *
	 *     wp silkrix check --all
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function check( $args, $assoc_args ) {
		$checker = new Checker();
		$limit   = max( 1, (int) WP_CLI\Utils\get_flag_value( $assoc_args, 'limit', Checker::BATCH_SIZE ) );
		$all     = (bool) WP_CLI\Utils\get_flag_value( $assoc_args, 'all', false );
		$total   = 0;
		$start   = microtime( true );

		do {
			$done   = $checker->run_batch( $limit );
			$total += $done;

			if ( $all && $done > 0 ) {
				WP_CLI::log( sprintf( 'Checked %d URLs (%.0f s).', $total, microtime( true ) - $start ) );
			}
		} while ( $all && $done > 0 );

		WP_CLI::success( sprintf( 'Checked %d URLs in %.1f s.', $total, microtime( true ) - $start ) );
		$this->status( array(), array() );
	}

	/**
	 * Checks one URL now, with the same rules as a scheduled check.
	 *
	 * ## OPTIONS
	 *
	 * <url>
	 * : URL as stored (normalized), or its row ID.
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function recheck( $args, $assoc_args ) {
		$links = new LinkRepository();
		$link  = ctype_digit( $args[0] ) ? $links->get( (int) $args[0] ) : $links->get_by_url( $args[0] );

		if ( ! $link ) {
			WP_CLI::error( 'That URL is not in the Silkrix tables. Run "wp silkrix index" first.' );
		}

		$link = ( new Checker() )->check_now( (int) $link->id );

		WP_CLI\Utils\format_items( 'yaml', array( (array) $link ), array( 'url', 'status', 'http_code', 'error_code', 'ssl_invalid', 'final_url', 'redirect_chain', 'fail_count', 'fail_days', 'next_check_at' ) );
	}

	/**
	 * Fixes one instance of a link. Needs --user with permission to edit the post.
	 *
	 * ## OPTIONS
	 *
	 * <instance-id>
	 * : Column "id" of "wp silkrix list".
	 *
	 * --action=<action>
	 * : What to do.
	 * ---
	 * options:
	 *   - unlink
	 *   - remove_button
	 *   - replace_url
	 *   - use_final_url
	 * ---
	 *
	 * [--new-url=<url>]
	 * : New URL, for replace_url.
	 *
	 * [--force]
	 * : Fix it even if the URL works again.
	 *
	 * ## EXAMPLES
	 *
	 *     wp silkrix fix 42 --action=unlink --user=admin
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function fix( $args, $assoc_args ) {
		$result = ( new FixService() )->fix_instance( (int) $args[0], (string) $assoc_args['action'], $this->fix_args( $assoc_args ) );

		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
		}

		WP_CLI::success( sprintf( 'Fixed post %d. Undo with: wp silkrix undo %d', $result['post_id'], $result['action_id'] ) );
	}

	/**
	 * Fixes every instance of a URL. Needs --user with permission to edit the posts.
	 *
	 * ## OPTIONS
	 *
	 * <link-id>
	 * : Column "link_id" of "wp silkrix list".
	 *
	 * --action=<action>
	 * : What to do.
	 * ---
	 * options:
	 *   - unlink
	 *   - remove_button
	 *   - replace_url
	 *   - use_final_url
	 * ---
	 *
	 * [--new-url=<url>]
	 * : New URL, for replace_url.
	 *
	 * [--force]
	 * : Fix it even if the URL works again.
	 *
	 * [--dry-run]
	 * : Only count the posts and links that would change.
	 *
	 * @subcommand fix-link
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function fix_link( $args, $assoc_args ) {
		$service = new FixService();
		$action  = (string) $assoc_args['action'];

		if ( WP_CLI\Utils\get_flag_value( $assoc_args, 'dry-run', false ) ) {
			$plan = $service->plan_link( (int) $args[0], $action );

			if ( is_wp_error( $plan ) ) {
				WP_CLI::error( $plan->get_error_message() );
			}

			WP_CLI::log( sprintf( '%d links in %d posts would change; %d skipped.', $plan['instances'], $plan['posts'], count( $plan['skipped'] ) ) );
			return;
		}

		$summary = $service->fix_link( (int) $args[0], $action, $this->fix_args( $assoc_args ) );

		if ( is_wp_error( $summary ) ) {
			WP_CLI::error( $summary->get_error_message() );
		}

		if ( $summary['works_again'] ) {
			WP_CLI::warning( 'This URL works again, so nothing was changed. Use --force to fix it anyway.' );
			return;
		}

		foreach ( $summary['fixed'] as $fixed ) {
			WP_CLI::log( sprintf( 'Post %d: %d links fixed (undo: wp silkrix undo %d).', $fixed['post_id'], $fixed['instances'], $fixed['action_id'] ) );
		}

		foreach ( $summary['skipped'] as $skipped ) {
			WP_CLI::log( sprintf( 'Post %d skipped: %s', $skipped['post_id'], $skipped['message'] ) );
		}

		WP_CLI::success( sprintf( '%d posts fixed, %d skipped.', count( $summary['fixed'] ), count( $summary['skipped'] ) ) );
	}

	/**
	 * Undoes a fix. Needs --user with permission to edit the post.
	 *
	 * ## OPTIONS
	 *
	 * <action-id>
	 * : Row ID in the actions table, as printed by fix.
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function undo( $args, $assoc_args ) {
		$result = ( new UndoService() )->undo( (int) $args[0] );

		if ( is_wp_error( $result ) ) {
			$data = $result->get_error_data();
			$hint = is_array( $data ) && isset( $data['revisions_url'] ) ? ' ' . $data['revisions_url'] : '';

			WP_CLI::error( $result->get_error_message() . $hint );
		}

		WP_CLI::success( sprintf( 'Post %d restored.', $result['post_id'] ) );
	}

	/**
	 * Arguments for FixService from command options.
	 *
	 * @param array $assoc_args Named arguments.
	 * @return array<string, mixed>
	 */
	private function fix_args( $assoc_args ) {
		return array(
			'new_url' => isset( $assoc_args['new-url'] ) ? (string) $assoc_args['new-url'] : '',
			'force'   => (bool) WP_CLI\Utils\get_flag_value( $assoc_args, 'force', false ),
		);
	}

	/**
	 * Sends the broken link e-mail now, if it is on and there is something new.
	 *
	 * ## EXAMPLES
	 *
	 *     wp silkrix notify
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function notify( $args, $assoc_args ) {
		if ( ! Settings::notification_recipients() ) {
			WP_CLI::warning( 'Broken link e-mails are off.' );
			return;
		}

		$sent = ( new Notifier() )->send();

		if ( $sent > 0 ) {
			WP_CLI::success( sprintf( 'Reported %d broken URLs.', $sent ) );
		} else {
			WP_CLI::log( 'Nothing sent: no new broken URLs, or wp_mail() failed.' );
		}
	}

	/**
	 * Shows how many URLs there are in each status.
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function status( $args, $assoc_args ) {
		$rows = array();

		foreach ( ( new LinkRepository() )->count_by_status() as $status => $count ) {
			$rows[] = array(
				'status' => $status,
				'urls'   => $count,
			);
		}

		WP_CLI\Utils\format_items( 'table', $rows, array( 'status', 'urls' ) );
	}
}
