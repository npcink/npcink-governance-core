<?php
/**
 * Proposal repository.
 *
 * @package NpcinkGovernanceCore
 */

namespace Npcink\GovernanceCore\Governance;

use Npcink\GovernanceCore\Security\Sensitive_Data_Redactor;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Persists AI operation proposals.
 */
final class Proposal_Repository {
	const STATUS_PENDING  = 'pending';
	const STATUS_APPROVED = 'approved';
	const STATUS_REJECTED = 'rejected';
	const STATUS_EXPIRED  = 'expired';
	const STATUS_ARCHIVED = 'archived';
	const STATUS_EXECUTED = 'executed';
	const STATUS_EXECUTION_FAILED = 'execution_failed';

	/**
	 * Returns table name.
	 *
	 * @return string
	 */
	public function table_name(): string {
		global $wpdb;

		return $wpdb->prefix . 'npcink_governance_core_proposals';
	}

	/**
	 * Installs table.
	 *
	 * @return void
	 */
	public function install(): void {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset_collate = $wpdb->get_charset_collate();
		$table           = $this->table_name();

		dbDelta(
			"CREATE TABLE {$table} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				proposal_id varchar(64) NOT NULL,
				ability_id varchar(190) NOT NULL,
				status varchar(40) NOT NULL,
				title text NULL,
				summary longtext NULL,
				input_json longtext NULL,
				preview_json longtext NULL,
				caller_json longtext NULL,
				pending_quota_key varchar(190) DEFAULT '' NOT NULL,
				created_by bigint(20) unsigned DEFAULT 0 NOT NULL,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY proposal_id (proposal_id),
				KEY ability_id (ability_id),
				KEY status (status),
				KEY pending_quota_key (pending_quota_key),
				KEY status_quota (status, pending_quota_key),
				KEY created_at (created_at)
			) {$charset_collate};"
		);
	}

	/**
	 * Creates a proposal.
	 *
	 * @param array<string,mixed> $data Proposal data.
	 * @return array<string,mixed>|WP_Error
	 */
	public function create( array $data ) {
		global $wpdb;

		$proposal_id = function_exists( 'wp_generate_uuid4' ) ? wp_generate_uuid4() : uniqid( 'proposal_', true );
		$now         = current_time( 'mysql', true );
		$ability_id  = sanitize_text_field( (string) ( $data['ability_id'] ?? '' ) );
		$input       = is_array( $data['input'] ?? null ) ? $data['input'] : array();
		$caller      = $this->sanitize_payload( $data['caller'] ?? array() );
		$caller      = is_array( $caller ) ? $caller : array();
		$record      = array(
			'proposal_id'       => $proposal_id,
			'ability_id'        => $ability_id,
			'status'            => self::STATUS_PENDING,
			'title'             => sanitize_text_field( (string) ( $data['title'] ?? '' ) ),
			'summary'           => sanitize_textarea_field( (string) ( $data['summary'] ?? '' ) ),
			'input_json'        => wp_json_encode( $this->sanitize_input_for_ability( $ability_id, $input ) ),
			'preview_json'      => wp_json_encode( $this->sanitize_payload( $data['preview'] ?? array() ) ),
			'caller_json'       => wp_json_encode( $caller ),
			'pending_quota_key' => $this->pending_quota_key_from_caller( $caller, get_current_user_id() ),
			'created_by'        => get_current_user_id(),
			'created_at'        => $now,
			'updated_at'        => $now,
		);

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Core owns this custom governance table.
		$inserted = $wpdb->insert(
			$this->table_name(),
			$record,
			array( '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s' )
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( false === $inserted ) {
			return new WP_Error(
				'npcink_governance_core_proposal_insert_failed',
				__( 'Proposal could not be stored.', 'npcink-governance-core' ),
				array( 'status' => 500 )
			);
		}

		return $this->normalize_row( $record );
	}

	/**
	 * Deletes a proposal by public id.
	 *
	 * @param string $proposal_id Proposal id.
	 * @return bool Whether a row was deleted.
	 */
	public function delete_by_proposal_id( string $proposal_id ): bool {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Core owns this custom governance table.
		$deleted = $wpdb->delete(
			$this->table_name(),
			array( 'proposal_id' => sanitize_text_field( $proposal_id ) ),
			array( '%s' )
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		return false !== $deleted && $deleted > 0;
	}

	/**
	 * Lists recent proposals.
	 *
	 * @param int    $limit Maximum rows.
	 * @param string $status Optional status filter.
	 * @param int    $offset Rows to skip.
	 * @return array<int,array<string,mixed>>
	 */
	public function list_recent( int $limit = 50, string $status = '', int $offset = 0 ): array {
		global $wpdb;

		$limit  = max( 1, min( 200, $limit ) );
		$offset = max( 0, $offset );
		$status = sanitize_key( $status );
		if ( '' !== $status ) {
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Core owns this custom governance table.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT proposal_id, ability_id, status, title, summary, input_json, preview_json, caller_json, created_by, created_at, updated_at FROM %i WHERE status = %s ORDER BY id DESC LIMIT %d OFFSET %d',
					$this->table_name(),
					$status,
					$limit,
					$offset
				),
				ARRAY_A
			);
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			return array_map( array( $this, 'normalize_row' ), is_array( $rows ) ? $rows : array() );
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Core owns this custom governance table.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT proposal_id, ability_id, status, title, summary, input_json, preview_json, caller_json, created_by, created_at, updated_at FROM %i ORDER BY id DESC LIMIT %d OFFSET %d',
				$this->table_name(),
				$limit,
				$offset
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		return array_map( array( $this, 'normalize_row' ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Lists recent proposals without loading large JSON payload columns.
	 *
	 * @param int    $limit Maximum rows.
	 * @param string $status Optional status filter.
	 * @param int    $offset Rows to skip.
	 * @return array<int,array<string,mixed>>
	 */
	public function list_recent_summaries( int $limit = 50, string $status = '', int $offset = 0 ): array {
		global $wpdb;

		$limit  = max( 1, min( 200, $limit ) );
		$offset = max( 0, $offset );
		$status = sanitize_key( $status );
		if ( '' !== $status ) {
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Core owns this custom governance table.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT proposal_id, ability_id, status, title, summary, created_by, created_at, updated_at FROM %i WHERE status = %s ORDER BY id DESC LIMIT %d OFFSET %d',
					$this->table_name(),
					$status,
					$limit,
					$offset
				),
				ARRAY_A
			);
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			return array_map( array( $this, 'normalize_summary_row' ), is_array( $rows ) ? $rows : array() );
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Core owns this custom governance table.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT proposal_id, ability_id, status, title, summary, created_by, created_at, updated_at FROM %i ORDER BY id DESC LIMIT %d OFFSET %d',
				$this->table_name(),
				$limit,
				$offset
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		return array_map( array( $this, 'normalize_summary_row' ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Lists recent proposals by status set.
	 *
	 * @param array<int,string> $statuses Status filters.
	 * @param int               $limit Maximum rows.
	 * @param int               $offset Rows to skip.
	 * @return array<int,array<string,mixed>>
	 */
	public function list_by_statuses( array $statuses, int $limit = 50, int $offset = 0 ): array {
		global $wpdb;

		$statuses = $this->sanitize_statuses( $statuses );
		if ( empty( $statuses ) ) {
			return array();
		}

		$limit        = max( 1, min( 200, $limit ) );
		$offset       = max( 0, $offset );
		$placeholders = implode( ', ', array_fill( 0, count( $statuses ), '%s' ) );
		$args         = $statuses;
		$args[]       = $limit;
		$args[]       = $offset;

		array_unshift( $args, $this->table_name() );

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- SQL uses fixed clauses, generated placeholders, and Core's custom governance table.
		$rows = $wpdb->get_results(
					$wpdb->prepare(
						'SELECT proposal_id, ability_id, status, title, summary, input_json, preview_json, caller_json, created_by, created_at, updated_at FROM %i WHERE status IN (' . $placeholders . ') ORDER BY id DESC LIMIT %d OFFSET %d',
						...$args
					),
				ARRAY_A
			);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		return array_map( array( $this, 'normalize_row' ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Builds the WHERE clauses for filtered pending-proposal queries.
	 *
	 * Supported filters: exact ability_id and created_before (UTC cutoff,
	 * inclusive) for age-based narrowing.
	 *
	 * @param array<string,mixed> $filters Filters.
	 * @return array{where:string,args:array<int,mixed>}
	 */
	private function pending_filter_parts( array $filters ): array {
		global $wpdb;

		$where          = 'status = %s';
		$args           = array( self::STATUS_PENDING );
		$ability_id     = sanitize_text_field( (string) ( $filters['ability_id'] ?? '' ) );
		$created_before = sanitize_text_field( (string) ( $filters['created_before'] ?? '' ) );

		if ( '' !== $ability_id ) {
			$where  .= ' AND ability_id = %s';
			$args[] = $ability_id;
		}

		if ( '' !== $created_before && false !== strtotime( $created_before ) ) {
			$where  .= ' AND created_at <= %s';
			$args[] = $created_before;
		}

		return array( 'where' => $where, 'args' => $args );
	}

	/**
	 * Lists pending proposals with review-queue filters.
	 *
	 * @param int                $limit Maximum rows.
	 * @param int                $offset Rows to skip.
	 * @param array<string,mixed> $filters Filters.
	 * @return array<int,array<string,mixed>>
	 */
	public function list_pending_filtered( int $limit = 50, int $offset = 0, array $filters = array() ): array {
		global $wpdb;

		$limit  = max( 1, min( 200, $limit ) );
		$offset = max( 0, $offset );
		$parts  = $this->pending_filter_parts( $filters );
		$args   = $parts['args'];
		$args[] = $limit;
		$args[] = $offset;
		array_unshift( $args, $this->table_name() );

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- SQL uses fixed clauses with placeholder values for Core's custom governance table.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT proposal_id, ability_id, status, title, summary, input_json, preview_json, caller_json, created_by, created_at, updated_at FROM %i WHERE ' . $parts['where'] . ' ORDER BY id DESC LIMIT %d OFFSET %d',
				...$args
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		return array_map( array( $this, 'normalize_row' ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Counts pending proposals with review-queue filters.
	 *
	 * @param array<string,mixed> $filters Filters.
	 * @return int
	 */
	public function count_pending_filtered( array $filters = array() ): int {
		global $wpdb;

		$parts = $this->pending_filter_parts( $filters );
		$args  = $parts['args'];
		array_unshift( $args, $this->table_name() );

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- SQL uses fixed clauses with placeholder values for Core's custom governance table.
		$count = (int) $wpdb->get_var(
			$wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE ' . $parts['where'], ...$args )
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		return $count;
	}

	/**
	 * Lists distinct ability ids among pending proposals for queue filters.
	 *
	 * @param int $limit Maximum distinct ids.
	 * @return array<int,string>
	 */
	public function distinct_pending_ability_ids( int $limit = 100 ): array {
		global $wpdb;

		$limit = max( 1, min( 200, $limit ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Core owns this custom governance table.
		$rows = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT DISTINCT ability_id FROM %i WHERE status = %s ORDER BY ability_id ASC LIMIT %d',
				$this->table_name(),
				self::STATUS_PENDING,
				$limit
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		return is_array( $rows ) ? array_values( array_filter( array_map( 'strval', $rows ) ) ) : array();
	}

	/**
	 * Lists stale pending proposals older than a TTL.
	 *
	 * @param int $ttl_seconds Pending TTL in seconds.
	 * @param int $limit Maximum rows.
	 * @return array<int,array<string,mixed>>
	 */
	public function list_stale_pending( int $ttl_seconds, int $limit = 100 ): array {
		global $wpdb;

		$ttl_seconds = max( 60, $ttl_seconds );
		$limit       = max( 1, min( 200, $limit ) );
		$cutoff      = gmdate( 'Y-m-d H:i:s', time() - $ttl_seconds );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Core owns this custom governance table.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT proposal_id, ability_id, status, title, summary, input_json, preview_json, caller_json, created_by, created_at, updated_at FROM %i WHERE status = %s AND created_at < %s ORDER BY id ASC LIMIT %d',
				$this->table_name(),
				self::STATUS_PENDING,
				$cutoff,
				$limit
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		return array_map( array( $this, 'normalize_row' ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Lists pending proposals that may belong to one create guardrail bucket.
	 *
	 * @param string $quota_key Guardrail quota key.
	 * @param string $ability_id Optional ability filter.
	 * @param int    $limit Maximum rows.
	 * @return array<int,array<string,mixed>>
	 */
	public function list_pending_for_guardrail( string $quota_key, string $ability_id = '', int $limit = 500 ): array {
		global $wpdb;

		$quota_key = sanitize_text_field( $quota_key );
		if ( '' === $quota_key ) {
			return array();
		}

		$ability_id = sanitize_text_field( $ability_id );
		$limit      = max( 1, min( 1000, $limit ) );
		$where      = array( 'status = %s', 'pending_quota_key = %s' );
		$args       = array( $this->table_name(), self::STATUS_PENDING, $quota_key );

		if ( '' !== $ability_id ) {
			$where[] = 'ability_id = %s';
			$args[]  = $ability_id;
		}

		$args[]  = $limit;

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- SQL uses fixed clauses, generated placeholders, and Core's custom governance table.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT proposal_id, ability_id, status, title, summary, input_json, preview_json, caller_json, created_by, created_at, updated_at FROM %i WHERE ' . $this->join_where_clauses( $where ) . ' ORDER BY id DESC LIMIT %d',
				...$args
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		return array_map( array( $this, 'normalize_row' ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Lists pending proposal summaries for guardrail checks.
	 *
	 * This omits input_json and preview_json because duplicate and quota checks
	 * use caller guardrail metadata, not full proposal payloads.
	 *
	 * @param string $quota_key Pending quota key.
	 * @param string $ability_id Optional ability id.
	 * @param int    $limit Limit.
	 * @return array<int,array<string,mixed>>|\WP_Error
	 */
	public function list_pending_guardrail_summaries( string $quota_key, string $ability_id = '', int $limit = 500 ) {
		global $wpdb;

		$quota_key = sanitize_text_field( $quota_key );
		if ( '' === $quota_key ) {
			return array();
		}

		$ability_id = sanitize_text_field( $ability_id );
		$limit      = max( 1, min( 1000, $limit ) );
		$where      = array( 'status = %s', 'pending_quota_key = %s' );
		$args       = array( $this->table_name(), self::STATUS_PENDING, $quota_key );

		if ( '' !== $ability_id ) {
			$where[] = 'ability_id = %s';
			$args[]  = $ability_id;
		}

		$args[] = $limit;

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- SQL uses fixed clauses, generated placeholders, and Core's custom governance table.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT proposal_id, ability_id, status, caller_json, created_by, created_at, updated_at FROM %i WHERE ' . $this->join_where_clauses( $where ) . ' ORDER BY id DESC LIMIT %d',
				...$args
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( ! is_array( $rows ) || '' !== ( $wpdb->last_error ?? '' ) ) {
			return new \WP_Error( 'npcink_governance_core_evidence_query_failed', __( 'Governance evidence could not be verified.', 'npcink-governance-core' ), array( 'status' => 503 ) );
		}

		return array_map( array( $this, 'normalize_row' ), $rows );
	}

	/**
	 * Finds a proposal by id.
	 *
	 * @param string $proposal_id Proposal id.
	 * @return array<string,mixed>|null
	 */
	public function find( string $proposal_id ): ?array {
		$result = $this->find_checked( $proposal_id );
		return is_wp_error( $result ) ? null : $result;
	}

	/**
	 * Distinguish a failed lookup from a confirmed miss at authorization boundaries.
	 * @param string $proposal_id Lookup criteria.
	 * @return array<string,mixed>|null|\WP_Error
	 */
	public function find_checked( string $proposal_id ) {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Core owns this custom governance table.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT proposal_id, ability_id, status, title, summary, input_json, preview_json, caller_json, created_by, created_at, updated_at FROM %i WHERE proposal_id = %s LIMIT 1',
				$this->table_name(),
				sanitize_text_field( $proposal_id )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( '' !== ( $wpdb->last_error ?? '' ) ) {
			return new \WP_Error( 'npcink_governance_core_evidence_query_failed', __( 'Governance evidence could not be verified.', 'npcink-governance-core' ), array( 'status' => 503 ) );
		}

		return is_array( $row ) ? $this->normalize_row( $row ) : null;
	}

	/**
	 * Finds a proposal by its human-facing display id.
	 *
	 * Display ids are deterministic aliases derived from proposal_id. They are
	 * for operator lookup only; proposal_id remains the public stable id.
	 *
	 * @param string $display_id Display id such as P-1234ABCD-EF90.
	 * @return array<string,mixed>|null
	 */
	public function find_by_display_id( string $display_id ): ?array {
		global $wpdb;

		$parts = $this->display_id_parts( $display_id );
		if ( null === $parts ) {
			return null;
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Core owns this custom governance table.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT proposal_id, ability_id, status, title, summary, input_json, preview_json, caller_json, created_by, created_at, updated_at FROM %i WHERE proposal_id LIKE %s AND proposal_id LIKE %s ORDER BY id DESC LIMIT 2',
				$this->table_name(),
				$wpdb->esc_like( strtolower( $parts['prefix'] ) ) . '%',
				'%' . $wpdb->esc_like( strtolower( $parts['suffix'] ) )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( ! is_array( $rows ) || 1 !== count( $rows ) ) {
			return null;
		}

		$row = $rows[0];
		return is_array( $row ) ? $this->normalize_row( $row ) : null;
	}

	/**
	 * Updates proposal status.
	 *
	 * @param string $proposal_id Proposal id.
	 * @param string $status New status.
	 * @return array<string,mixed>|null
	 */
	private function update_status( string $proposal_id, string $status ): ?array {
		global $wpdb;

		$proposal_id = sanitize_text_field( $proposal_id );
		$status      = sanitize_key( $status );
		$allowed     = $this->allowed_statuses();

		if ( ! in_array( $status, $allowed, true ) ) {
			return null;
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Core owns this custom governance table.
		$wpdb->update(
			$this->table_name(),
			array(
				'status'     => $status,
				'updated_at' => current_time( 'mysql', true ),
			),
			array( 'proposal_id' => $proposal_id ),
			array( '%s', '%s' ),
			array( '%s' )
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		return $this->find( $proposal_id );
	}

	/**
	 * Updates proposal status only when the current status still matches.
	 *
	 * @param string $proposal_id Proposal id.
	 * @param string $expected_status Expected current status.
	 * @param string $status New status.
	 * @param array<string,mixed>|null $checked_row Already checked preimage for an audited transition.
	 * @return array<string,mixed>|null
	 */
	public function update_status_when( string $proposal_id, string $expected_status, string $status, ?array $checked_row = null ): ?array {
		global $wpdb;

		$proposal_id     = sanitize_text_field( $proposal_id );
		$expected_status = sanitize_key( $expected_status );
		$status          = sanitize_key( $status );
		$allowed         = $this->allowed_statuses();

		if ( ! in_array( $expected_status, $allowed, true ) || ! in_array( $status, $allowed, true ) ) {
			return null;
		}

		if ( null !== $checked_row && ( ( $checked_row['proposal_id'] ?? null ) !== $proposal_id || ( $checked_row['status'] ?? null ) !== $expected_status ) ) {
			return null;
		}
		$changes = array(
			'status'     => $status,
			'updated_at' => current_time( 'mysql', true ),
		);

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Core owns this custom governance table.
		$updated = $wpdb->update(
			$this->table_name(),
			$changes,
			array(
				'proposal_id' => $proposal_id,
				'status'      => $expected_status,
			),
			array( '%s', '%s' ),
			array( '%s', '%s' )
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( 1 !== $updated ) {
			return null;
		}
		// Do not put a fallible SELECT between a successful transition and its audit.
		return null === $checked_row ? $this->find( $proposal_id ) : array_replace( $checked_row, $changes );
	}

	/**
	 * Reopens a proposal and resets the review clock.
	 *
	 * @param string $proposal_id Proposal id.
	 * @return array<string,mixed>|null
	 */
	public function reopen( string $proposal_id ): ?array {
		return $this->reopen_when( $proposal_id, self::STATUS_EXPIRED );
	}

	/**
	 * Reopens a proposal only when the current status still matches.
	 *
	 * @param string $proposal_id Proposal id.
	 * @param string $expected_status Expected current status.
	 * @return array<string,mixed>|null
	 */
	public function reopen_when( string $proposal_id, string $expected_status ): ?array {
		global $wpdb;

		$proposal_id = sanitize_text_field( $proposal_id );
		$expected_status = sanitize_key( $expected_status );
		$now         = current_time( 'mysql', true );
		if ( ! in_array( $expected_status, array( self::STATUS_EXPIRED, self::STATUS_ARCHIVED ), true ) ) {
			return null;
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Core owns this custom governance table.
		$updated = $wpdb->update(
			$this->table_name(),
			array(
				'status'     => self::STATUS_PENDING,
				'created_at' => $now,
				'updated_at' => $now,
			),
			array(
				'proposal_id' => $proposal_id,
				'status'      => $expected_status,
			),
			array( '%s', '%s', '%s' ),
			array( '%s', '%s' )
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		return 1 === $updated ? $this->find( $proposal_id ) : null;
	}


	/**
	 * Counts proposals.
	 *
	 * @return int
	 */
	public function count(): int {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Core owns this custom governance table.
		$count = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i',
				$this->table_name()
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		return $count;
	}

	/**
	 * Counts proposals regardless of status.
	 *
	 * @return int
	 */
	public function count_all(): int {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Core owns this custom governance table.
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $this->table_name() ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	/**
	 * Counts proposals by status.
	 *
	 * @param string $status Status filter.
	 * @return int
	 */
	public function count_by_status( string $status ): int {
		return $this->count_by_statuses( array( $status ) );
	}

	/**
	 * Counts proposals by status set.
	 *
	 * @param array<int,string> $statuses Status filters.
	 * @return int
	 */
	public function count_by_statuses( array $statuses ): int {
		global $wpdb;

		$statuses = $this->sanitize_statuses( $statuses );
		if ( empty( $statuses ) ) {
			return 0;
		}

		$placeholders = implode( ', ', array_fill( 0, count( $statuses ), '%s' ) );

		array_unshift( $statuses, $this->table_name() );

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- SQL uses fixed clauses, generated placeholders, and Core's custom governance table.
		return (int) $wpdb->get_var(
				$wpdb->prepare(
					'SELECT COUNT(*) FROM %i WHERE status IN (' . $placeholders . ')',
					...$statuses
				)
			);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	/**
	 * Counts pending proposals that are still inside the pending TTL window.
	 *
	 * Read-only badge helper: mirrors what the review queue would show after
	 * stale-pending expiry runs, without mutating rows or writing audit events
	 * on every admin page load.
	 *
	 * @param int $ttl_seconds Pending TTL in seconds.
	 * @return int
	 */
	public function count_pending_within_ttl( int $ttl_seconds ): int {
		global $wpdb;

		$cutoff = gmdate( 'Y-m-d H:i:s', time() - max( 1, $ttl_seconds ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Core owns this custom governance table.
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE status = %s AND created_at > %s',
				$this->table_name(),
				self::STATUS_PENDING,
				$cutoff
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	/**
	 * Counts historical proposal records older than a cutoff.
	 *
	 * @param string $cutoff_utc UTC cutoff datetime.
	 * @return int
	 */
	public function count_historical_before( string $cutoff_utc ): int {
		global $wpdb;

		$cutoff_utc  = sanitize_text_field( $cutoff_utc );
		$statuses    = array( self::STATUS_EXPIRED, self::STATUS_ARCHIVED );
		$placeholders = implode( ', ', array_fill( 0, count( $statuses ), '%s' ) );
		$args        = array_merge( array( $this->table_name() ), $statuses, array( $cutoff_utc ) );

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- SQL uses fixed clauses, generated placeholders, and Core's custom governance table.
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE status IN (' . $placeholders . ') AND updated_at < %s',
				...$args
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	/**
	 * Deletes historical proposal records older than a cutoff.
	 *
	 * @param string $cutoff_utc UTC cutoff datetime.
	 * @param int    $limit Maximum records to delete in one pass.
	 * @return int|null Deleted row count, or null on database failure.
	 */
	public function delete_historical_before( string $cutoff_utc, int $limit = 200 ): ?int {
		global $wpdb;

		$cutoff_utc  = sanitize_text_field( $cutoff_utc );
		$limit       = max( 1, min( 1000, $limit ) );
		$statuses    = array( self::STATUS_EXPIRED, self::STATUS_ARCHIVED );
		$placeholders = implode( ', ', array_fill( 0, count( $statuses ), '%s' ) );
		$args        = array_merge( array( $this->table_name() ), $statuses, array( $cutoff_utc, $limit ) );

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- SQL uses fixed clauses, generated placeholders, bounded deletion, and Core's custom governance table.
		$deleted = $wpdb->query(
			$wpdb->prepare(
				'DELETE FROM %i WHERE status IN (' . $placeholders . ') AND updated_at < %s ORDER BY id ASC LIMIT %d',
				...$args
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		return false === $deleted ? null : (int) $deleted;
	}

	/**
	 * Returns allowed proposal statuses.
	 *
	 * @return array<int,string>
	 */
	public function allowed_statuses(): array {
		return array(
			self::STATUS_PENDING,
			self::STATUS_APPROVED,
			self::STATUS_REJECTED,
			self::STATUS_EXPIRED,
			self::STATUS_ARCHIVED,
			self::STATUS_EXECUTED,
			self::STATUS_EXECUTION_FAILED,
		);
	}

	/**
	 * Sanitizes proposal input for a target ability before persistence or hashing.
	 *
	 * Most structured proposal input remains plain-text sanitized. The create-draft
	 * content field is a reviewed WordPress post-content field, so explicit
	 * content_format=html uses WordPress safe post HTML filtering instead.
	 * Gutenberg block object keys are also case-sensitive, so block write abilities
	 * preserve reviewed block-tree keys while still sanitizing values.
	 *
	 * @param string              $ability_id Target ability id.
	 * @param array<string,mixed> $input Raw proposal input.
	 * @return array<string,mixed>
	 */
	public function sanitize_input_for_ability( string $ability_id, array $input ): array {
		$ability_id = sanitize_text_field( $ability_id );
		$clean      = $this->sanitize_payload( $input );
		$clean      = is_array( $clean ) ? $clean : array();

		if ( $this->is_create_draft_html_input( $ability_id, $input ) ) {
			$clean['content'] = $this->sanitize_post_content_html( (string) ( $input['content'] ?? '' ) );
		}

		if ( $this->is_update_post_blocks_input( $ability_id, $input ) ) {
			$clean = $this->sanitize_update_post_blocks_input( $input, $clean );
		}

		if ( is_array( $input['write_actions'] ?? null ) && is_array( $clean['write_actions'] ?? null ) ) {
			foreach ( array_values( $input['write_actions'] ) as $index => $action ) {
				if ( ! is_array( $action ) || ! is_array( $action['input'] ?? null ) ) {
					continue;
				}
				if ( ! isset( $clean['write_actions'][ $index ] ) || ! is_array( $clean['write_actions'][ $index ] ) ) {
					continue;
				}
				if ( ! isset( $clean['write_actions'][ $index ]['input'] ) || ! is_array( $clean['write_actions'][ $index ]['input'] ) ) {
					continue;
				}
				$target_ability_id = sanitize_text_field( (string) ( $action['target_ability_id'] ?? '' ) );
				if ( ! $this->is_create_draft_html_input( $target_ability_id, $action['input'] ) ) {
					if ( $this->is_update_post_blocks_input( $target_ability_id, $action['input'] ) ) {
						$clean['write_actions'][ $index ]['input'] = $this->sanitize_update_post_blocks_input( $action['input'], $clean['write_actions'][ $index ]['input'] );
					}
					continue;
				}
				$clean['write_actions'][ $index ]['input']['content'] = $this->sanitize_post_content_html( (string) ( $action['input']['content'] ?? '' ) );
			}
		}

		return $clean;
	}

	/**
	 * Normalizes row.
	 *
	 * @param array<string,mixed> $row DB row.
	 * @return array<string,mixed>
	 */
	private function normalize_row( array $row ): array {
		$caller = $this->decode_json_field( $row['caller_json'] ?? '' );
		$policy = $this->policy_fields_from_caller( is_array( $caller ) ? $caller : array() );
		$proposal_id = sanitize_text_field( (string) ( $row['proposal_id'] ?? '' ) );

		return array(
			'proposal_id'     => $proposal_id,
			'display_id'      => self::display_id_for_proposal_id( $proposal_id ),
			'ability_id'      => sanitize_text_field( (string) ( $row['ability_id'] ?? '' ) ),
			'status'          => sanitize_key( (string) ( $row['status'] ?? '' ) ),
			'title'           => sanitize_text_field( (string) ( $row['title'] ?? '' ) ),
			'summary'         => sanitize_textarea_field( (string) ( $row['summary'] ?? '' ) ),
			'input'           => $this->decode_json_field( $row['input_json'] ?? '' ),
			'preview'         => $this->decode_json_field( $row['preview_json'] ?? '' ),
			'caller'          => is_array( $caller ) ? $caller : array(),
			'policy_decision' => $policy['policy_decision'],
			'policy_profile'  => $policy['policy_profile'],
			'policy_version'  => $policy['policy_version'],
			'policy_reasons'  => $policy['policy_reasons'],
			'created_by'      => (int) ( $row['created_by'] ?? 0 ),
			'created_at'      => sanitize_text_field( (string) ( $row['created_at'] ?? '' ) ),
			'updated_at'      => sanitize_text_field( (string) ( $row['updated_at'] ?? '' ) ),
		);
	}

	/**
	 * Normalizes a list summary row that intentionally excludes payload JSON.
	 *
	 * @param array<string,mixed> $row DB row.
	 * @return array<string,mixed>
	 */
	private function normalize_summary_row( array $row ): array {
		$proposal_id = sanitize_text_field( (string) ( $row['proposal_id'] ?? '' ) );

		return array(
			'proposal_id'      => $proposal_id,
			'display_id'       => self::display_id_for_proposal_id( $proposal_id ),
			'ability_id'       => sanitize_text_field( (string) ( $row['ability_id'] ?? '' ) ),
			'status'           => sanitize_key( (string) ( $row['status'] ?? '' ) ),
			'title'            => sanitize_text_field( (string) ( $row['title'] ?? '' ) ),
			'summary'          => sanitize_textarea_field( (string) ( $row['summary'] ?? '' ) ),
			'payload_included' => false,
			'created_by'       => (int) ( $row['created_by'] ?? 0 ),
			'created_at'       => sanitize_text_field( (string) ( $row['created_at'] ?? '' ) ),
			'updated_at'       => sanitize_text_field( (string) ( $row['updated_at'] ?? '' ) ),
		);
	}

	/**
	 * Returns a stable display id for human communication.
	 *
	 * @param string $proposal_id Stable proposal id.
	 * @return string
	 */
	public static function display_id_for_proposal_id( string $proposal_id ): string {
		$compact = preg_replace( '/[^A-Za-z0-9]/', '', $proposal_id );
		$compact = is_string( $compact ) ? strtoupper( $compact ) : '';
		if ( '' === $compact ) {
			return '';
		}

		if ( strlen( $compact ) <= 12 ) {
			return 'P-' . $compact;
		}

		return 'P-' . substr( $compact, 0, 8 ) . '-' . substr( $compact, -4 );
	}

	/**
	 * Parses a display id into proposal id lookup parts.
	 *
	 * @param string $display_id Display id.
	 * @return array{prefix:string,suffix:string}|null
	 */
	private function display_id_parts( string $display_id ): ?array {
		$display_id = strtoupper( trim( $display_id ) );
		if ( ! preg_match( '/^P-([A-Z0-9]{4,32})(?:-([A-Z0-9]{2,16}))?$/', $display_id, $matches ) ) {
			return null;
		}

		return array(
			'prefix' => $matches[1],
			'suffix' => (string) ( $matches[2] ?? $matches[1] ),
		);
	}

	/**
	 * Returns normalized policy fields from caller metadata.
	 *
	 * @param array<string,mixed> $caller Caller metadata.
	 * @return array{policy_decision:string,policy_profile:string,policy_version:string,policy_reasons:array<int,string>}
	 */
	private function policy_fields_from_caller( array $caller ): array {
		$policy = is_array( $caller['core_policy'] ?? null ) ? $caller['core_policy'] : array();

		return array(
			'policy_decision' => sanitize_key( (string) ( $policy['policy_decision'] ?? Approval_Policy_Evaluator::DECISION_MANUAL_REQUIRED ) ),
			'policy_profile'  => sanitize_key( (string) ( $policy['policy_profile'] ?? Approval_Policy_Evaluator::PROFILE_MANUAL ) ),
			'policy_version'  => sanitize_key( (string) ( $policy['policy_version'] ?? Approval_Policy_Evaluator::VERSION ) ),
			'policy_reasons'  => array_values( array_map( 'sanitize_key', (array) ( $policy['policy_reasons'] ?? array( 'default_manual_required' ) ) ) ),
		);
	}

	/**
	 * Decodes JSON payload field.
	 *
	 * @param mixed $json JSON string.
	 * @return mixed
	 */
	private function decode_json_field( $json ) {
		$decoded = json_decode( (string) $json, true );

		return null === $decoded ? array() : $decoded;
	}

	/**
	 * Returns whether a create-draft input explicitly requests HTML post content.
	 *
	 * @param string              $ability_id Target ability id.
	 * @param array<string,mixed> $input Raw input.
	 * @return bool
	 */
	private function is_create_draft_html_input( string $ability_id, array $input ): bool {
		return 'npcink-abilities-toolkit/create-draft' === sanitize_text_field( $ability_id )
			&& array_key_exists( 'content', $input )
			&& 'html' === sanitize_key( (string) ( $input['content_format'] ?? '' ) );
	}

	/**
	 * Returns whether an input contains Gutenberg block objects.
	 *
	 * @param string              $ability_id Target ability id.
	 * @param array<string,mixed> $input Raw input.
	 * @return bool
	 */
	private function is_update_post_blocks_input( string $ability_id, array $input ): bool {
		return in_array(
			sanitize_text_field( $ability_id ),
			array(
				'npcink-abilities-toolkit/update-post-blocks',
				'npcink-abilities-toolkit/update-template-blocks',
				'npcink-abilities-toolkit/upsert-template-blocks',
				'npcink-abilities-toolkit/update-template-part-blocks',
			),
			true
		)
			&& is_array( $input['blocks'] ?? null );
	}

	/**
	 * Preserves block tree keys while sanitizing block values.
	 *
	 * @param array<string,mixed> $input Raw update-post-blocks input.
	 * @param array<string,mixed> $clean Plain sanitized input.
	 * @return array<string,mixed>
	 */
	private function sanitize_update_post_blocks_input( array $input, array $clean ): array {
		$clean['blocks'] = $this->sanitize_block_payload( $input['blocks'] ?? array(), 'blocks' );

		return $clean;
	}

	/**
	 * Sanitizes reviewed draft HTML through WordPress post-content KSES rules.
	 *
	 * @param string $content Raw HTML content.
	 * @return string
	 */
	private function sanitize_post_content_html( string $content ): string {
		if ( function_exists( 'wp_kses_post' ) ) {
			return wp_kses_post( $content );
		}

		return sanitize_textarea_field( $content );
	}

	/**
	 * Sanitizes a Gutenberg block payload without lowercasing object keys.
	 *
	 * @param mixed  $value Raw block payload value.
	 * @param string $parent_key Parent object key.
	 * @return mixed
	 */
	private function sanitize_block_payload( $value, string $parent_key = '' ) {
		if ( is_array( $value ) ) {
			$clean = array();
			foreach ( $value as $key => $item ) {
				$clean_key = is_int( $key ) ? $key : self::sanitize_block_payload_key( (string) $key );
				if ( '' === $clean_key ) {
					continue;
				}
				$child_parent_key    = is_int( $key ) && 'innerContent' === $parent_key ? $parent_key : (string) $clean_key;
				$clean[ $clean_key ] = $this->sanitize_block_payload( $item, $child_parent_key );
			}
			return $clean;
		}

		if ( is_string( $value ) ) {
			if ( 'innerHTML' === $parent_key || 'innerContent' === $parent_key ) {
				return $this->sanitize_post_content_html( $value );
			}
			return sanitize_textarea_field( $value );
		}

		if ( is_bool( $value ) || is_int( $value ) || is_float( $value ) || null === $value ) {
			return $value;
		}

		return sanitize_text_field( (string) $value );
	}

	/**
	 * Reject aliases before review instead of letting persistence rename keys.
	 *
	 * @param array<mixed> $payload Draft block payload.
	 */
	public static function has_stable_block_keys( array $payload ): bool {
		foreach ( $payload as $key => $value ) {
			if ( is_string( $key ) && ( '' === $key || self::sanitize_block_payload_key( $key ) !== $key ) ) {
				return false;
			}
			if ( is_array( $value ) && ! self::has_stable_block_keys( $value ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Sanitizes a Gutenberg block object key while preserving camelCase.
	 *
	 * @param string $key Raw key.
	 * @return string
	 */
	private static function sanitize_block_payload_key( string $key ): string {
		$key = preg_replace( '/[^A-Za-z0-9_-]/', '', $key );

		return is_string( $key ) ? $key : '';
	}

	/**
	 * Sanitizes and validates proposal statuses.
	 *
	 * @param array<int,string> $statuses Raw statuses.
	 * @return array<int,string>
	 */
	private function sanitize_statuses( array $statuses ): array {
		$allowed = $this->allowed_statuses();
		$clean   = array();

		foreach ( $statuses as $status ) {
			$status = sanitize_key( (string) $status );
			if ( in_array( $status, $allowed, true ) ) {
				$clean[] = $status;
			}
		}

		return array_values( array_unique( $clean ) );
	}

	/**
	 * Returns the indexed pending quota key for proposal guardrail queries.
	 *
	 * @param array<string,mixed> $caller Caller metadata.
	 * @param int                 $created_by WordPress user id.
	 * @return string
	 */
	private function pending_quota_key_from_caller( array $caller, int $created_by ): string {
		$guardrails = is_array( $caller['core_guardrails'] ?? null ) ? $caller['core_guardrails'] : array();
		$quota_key  = sanitize_text_field( (string) ( $guardrails['pending_quota_key'] ?? '' ) );
		if ( '' !== $quota_key ) {
			return $quota_key;
		}

		$auth   = is_array( $caller['auth'] ?? null ) ? $caller['auth'] : array();
		$app_id = sanitize_text_field( (string) ( $auth['app_id'] ?? '' ) );
		if ( '' !== $app_id ) {
			return 'app:' . $app_id;
		}

		return 'user:' . max( 0, $created_by );
	}

	/**
	 * Joins query clauses that were built from fixed repository templates.
	 *
	 * @param array<int,string> $clauses WHERE clauses.
	 * @return string
	 */
	private function join_where_clauses( array $clauses ): string {
		return implode( ' AND ', array_filter( array_map( 'trim', $clauses ) ) );
	}

	/**
	 * Sanitizes structured payload recursively.
	 *
	 * @param mixed $value Raw value.
	 * @return mixed
	 */
	private function sanitize_payload( $value ) {
		return Sensitive_Data_Redactor::sanitize_payload( $value );
	}
}
