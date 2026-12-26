<?php
/**
 * Audit log repository.
 *
 * @package NpcinkGovernanceCore
 */

namespace Npcink\GovernanceCore\Audit;

use Npcink\GovernanceCore\Security\Request_Context;
use Npcink\GovernanceCore\Security\Sensitive_Data_Redactor;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Stores append-only governance events.
 */
final class Audit_Log_Repository {
	/**
	 * Returns table name.
	 *
	 * @return string
	 */
	public function table_name(): string {
		global $wpdb;

		return $wpdb->prefix . 'npcink_governance_core_audit_log';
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
				event_id varchar(64) NOT NULL,
				event_name varchar(120) NOT NULL,
				proposal_id varchar(64) DEFAULT '' NOT NULL,
				actor_id bigint(20) unsigned DEFAULT 0 NOT NULL,
				ability_id varchar(190) DEFAULT '' NOT NULL,
				app_id varchar(64) DEFAULT '' NOT NULL,
				key_id varchar(64) DEFAULT '' NOT NULL,
				caller_type varchar(80) DEFAULT '' NOT NULL,
				correlation_id varchar(64) DEFAULT '' NOT NULL,
				metadata_json longtext NULL,
				created_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY event_id (event_id),
				KEY event_name (event_name),
				KEY proposal_id (proposal_id),
				KEY ability_id (ability_id),
				KEY app_id (app_id),
				KEY key_id (key_id),
				KEY caller_type (caller_type),
				KEY correlation_id (correlation_id),
				KEY created_at (created_at)
			) {$charset_collate};"
		);
	}

	/**
	 * Records one event.
	 *
	 * @param string              $event_name Event name.
	 * @param array<string,mixed> $metadata Event metadata.
	 * @param string              $proposal_id Optional proposal id.
	 * @return string
	 */
	public function record( string $event_name, array $metadata = array(), string $proposal_id = '' ): string {
		$event_id = function_exists( 'wp_generate_uuid4' ) ? wp_generate_uuid4() : uniqid( 'npcink_governance_core_audit_', true );

		return $this->record_with_event_id( $event_id, $event_name, $metadata, $proposal_id );
	}

	/**
	 * Records one event using a caller-provided unique event id.
	 *
	 * This lets lifecycle handoffs use the audit table unique key as a race
	 * guard without adding execution or queue state.
	 *
	 * @param string              $event_id Stable event id.
	 * @param string              $event_name Event name.
	 * @param array<string,mixed> $metadata Event metadata.
	 * @param string              $proposal_id Optional proposal id.
	 * @return string
	 */
	public function record_with_event_id( string $event_id, string $event_name, array $metadata = array(), string $proposal_id = '' ): string {
		global $wpdb;

		$event_id = substr( sanitize_key( $event_id ), 0, 64 );
		if ( '' === $event_id ) {
			return '';
		}

		$now      = current_time( 'mysql', true );
		$auth     = Request_Context::audit_metadata();
		if ( ! empty( $auth ) ) {
			$metadata['auth'] = $auth;
		}
		$metadata = $this->sanitize_metadata( $metadata );
		$indexes  = $this->indexed_metadata( is_array( $metadata ) ? $metadata : array() );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Core owns this custom governance table.
		$inserted = $wpdb->insert(
			$this->table_name(),
			array(
				'event_id'      => $event_id,
				'event_name'    => sanitize_text_field( $event_name ),
				'proposal_id'   => sanitize_text_field( $proposal_id ),
				'actor_id'      => get_current_user_id(),
				'ability_id'    => $indexes['ability_id'],
				'app_id'        => $indexes['app_id'],
				'key_id'        => $indexes['key_id'],
				'caller_type'   => $indexes['caller_type'],
				'correlation_id' => $indexes['correlation_id'],
				'metadata_json' => wp_json_encode( $metadata ),
				'created_at'    => $now,
			),
			array( '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s' )
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		return false === $inserted ? '' : $event_id;
	}

	/**
	 * Lists recent events.
	 *
	 * @param int $limit Maximum rows.
	 * @return array<int,array<string,mixed>>
	 */
	public function list_recent( int $limit = 50 ): array {
		return $this->list_filtered( array( 'limit' => $limit ) );
	}

	/**
	 * Lists filtered events.
	 *
	 * @param array<string,mixed> $filters Filters.
	 * @return array<int,array<string,mixed>>
	 */
	public function list_filtered( array $filters = array() ): array {
		$result = $this->list_filtered_checked( $filters );
		return is_wp_error( $result ) ? array() : $result;
	}

	/**
	 * Distinguish a failed lookup from a confirmed miss at authorization boundaries.
	 * @param array<string,mixed> $filters Lookup criteria.
	 * @return array<int,array<string,mixed>>|\WP_Error
	 */
	public function list_filtered_checked( array $filters = array() ) {
		global $wpdb;

		$limit          = max( 1, min( 200, absint( $filters['limit'] ?? 50 ) ) );
		$offset         = max( 0, absint( $filters['offset'] ?? 0 ) );
		$order          = 'asc' === sanitize_key( (string) ( $filters['order'] ?? 'desc' ) ) ? 'ASC' : 'DESC';
		$parts          = $this->filtered_query_parts( $filters );
		$where          = $parts['where'];
		$args           = $parts['args'];

		$sql = 'SELECT event_id, event_name, proposal_id, actor_id, ability_id, app_id, key_id, caller_type, correlation_id, metadata_json, created_at FROM %i';
		array_unshift( $args, $this->table_name() );

		if ( ! empty( $where ) ) {
			$sql .= ' WHERE ' . $this->join_where_clauses( $where );
		}

		$sql   .= ' ORDER BY id ' . $order . ' LIMIT %d OFFSET %d';
		$args[] = $limit;
		$args[] = $offset;

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- SQL is assembled from fixed clauses, whitelisted sort order, and placeholder values for a custom governance table.
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( ! is_array( $rows ) || '' !== ( $wpdb->last_error ?? '' ) ) {
			return new \WP_Error( 'npcink_governance_core_evidence_query_failed', __( 'Governance evidence could not be verified.', 'npcink-governance-core' ), array( 'status' => 503 ) );
		}

		return array_map( array( $this, 'normalize_row' ), $rows );
	}

	/**
	 * Counts filtered events.
	 *
	 * @param array<string,mixed> $filters Filters.
	 * @return int
	 */
	public function count_filtered( array $filters = array() ): int {
		global $wpdb;

		$parts = $this->filtered_query_parts( $filters );
		$where = $parts['where'];
		$args  = $parts['args'];
		$sql   = 'SELECT COUNT(*) FROM %i';
		array_unshift( $args, $this->table_name() );

		if ( ! empty( $where ) ) {
			$sql .= ' WHERE ' . $this->join_where_clauses( $where );
		}

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- SQL is assembled from fixed clauses and placeholder values for a custom governance table.
		$count = (int) $wpdb->get_var( $wpdb->prepare( $sql, $args ) );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		return $count;
	}

	/**
	 * Counts filtered events grouped by event name.
	 *
	 * The event-name filter is ignored so the grouping covers every event
	 * class within the same scope as the "All events" filtered list; every
	 * other filter, including read-event exclusion, keeps applying.
	 *
	 * @param array<string,mixed> $filters Filters.
	 * @return array<string,int> Map of event name to event count.
	 */
	public function count_grouped_by_event_name( array $filters = array() ): array {
		global $wpdb;

		unset( $filters['event_name'] );

		$parts = $this->filtered_query_parts( $filters );
		$where = $parts['where'];
		$args  = $parts['args'];
		$sql   = 'SELECT event_name, COUNT(*) AS event_count FROM %i';
		array_unshift( $args, $this->table_name() );

		if ( ! empty( $where ) ) {
			$sql .= ' WHERE ' . $this->join_where_clauses( $where );
		}

		$sql .= ' GROUP BY event_name';

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- SQL is assembled from fixed clauses and placeholder values for a custom governance table.
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		$counts = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$counts[ (string) ( $row['event_name'] ?? '' ) ] = (int) ( $row['event_count'] ?? 0 );
		}

		return $counts;
	}

	/**
	 * Counts audit records.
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
	 * Counts old low-value access/list audit events that are eligible for cleanup.
	 *
	 * @param string $cutoff_utc UTC cutoff datetime.
	 * @return int
	 */
	public function count_access_events_before( string $cutoff_utc ): int {
		global $wpdb;

		$cutoff_utc  = sanitize_text_field( $cutoff_utc );
		$event_names = $this->retention_cleanup_event_names();
		$placeholders = implode( ', ', array_fill( 0, count( $event_names ), '%s' ) );
		$args        = array_merge( array( $this->table_name() ), $event_names, array( $cutoff_utc ) );

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- SQL uses fixed clauses, generated placeholders, and Core's custom governance table.
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE event_name IN (' . $placeholders . ') AND created_at < %s',
				...$args
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	/**
	 * Deletes old low-value access/list audit events under the retention policy.
	 *
	 * @param string $cutoff_utc UTC cutoff datetime.
	 * @param int    $limit Maximum records to delete in one pass.
	 * @return int|null Deleted row count, or null on database failure.
	 */
	public function delete_access_events_before( string $cutoff_utc, int $limit = 200 ): ?int {
		global $wpdb;

		$cutoff_utc  = sanitize_text_field( $cutoff_utc );
		$limit       = max( 1, min( 1000, $limit ) );
		$event_names = $this->retention_cleanup_event_names();
		$placeholders = implode( ', ', array_fill( 0, count( $event_names ), '%s' ) );
		$args        = array_merge( array( $this->table_name() ), $event_names, array( $cutoff_utc, $limit ) );

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- SQL uses fixed clauses, generated placeholders, bounded deletion, and Core's custom governance table.
		$deleted = $wpdb->query(
			$wpdb->prepare(
				'DELETE FROM %i WHERE event_name IN (' . $placeholders . ') AND created_at < %s ORDER BY id ASC LIMIT %d',
				...$args
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		return false === $deleted ? null : (int) $deleted;
	}

	/**
	 * Normalizes DB row.
	 *
	 * @param array<string,mixed> $row DB row.
	 * @return array<string,mixed>
	 */
	private function normalize_row( array $row ): array {
		$metadata = json_decode( (string) ( $row['metadata_json'] ?? '{}' ), true );

		return array(
			'event_id'    => sanitize_text_field( (string) ( $row['event_id'] ?? '' ) ),
			'event_name'  => sanitize_text_field( (string) ( $row['event_name'] ?? '' ) ),
			'proposal_id' => sanitize_text_field( (string) ( $row['proposal_id'] ?? '' ) ),
			'actor_id'    => (int) ( $row['actor_id'] ?? 0 ),
			'metadata'    => is_array( $metadata ) ? $metadata : array(),
			'created_at'  => sanitize_text_field( (string) ( $row['created_at'] ?? '' ) ),
		);
	}

	/**
	 * Builds filtered audit query parts.
	 *
	 * @param array<string,mixed> $filters Filters.
	 * @return array{where:array<int,string>,args:array<int,mixed>}
	 */
	private function filtered_query_parts( array $filters ): array {
		global $wpdb;

		$search         = sanitize_text_field( (string) ( $filters['search'] ?? '' ) );
		$proposal_id    = sanitize_text_field( (string) ( $filters['proposal_id'] ?? '' ) );
		$event_name     = sanitize_text_field( (string) ( $filters['event_name'] ?? '' ) );
		$ability_id     = sanitize_text_field( (string) ( $filters['ability_id'] ?? '' ) );
		$app_id         = sanitize_text_field( (string) ( $filters['app_id'] ?? '' ) );
		$key_id         = sanitize_text_field( (string) ( $filters['key_id'] ?? '' ) );
		$caller_type    = sanitize_key( (string) ( $filters['caller_type'] ?? '' ) );
		$correlation_id = sanitize_text_field( (string) ( $filters['correlation_id'] ?? '' ) );
		$created_after  = sanitize_text_field( (string) ( $filters['created_after'] ?? '' ) );
		$exclude_events = is_array( $filters['exclude_event_names'] ?? null ) ? $this->sanitize_event_names( (array) $filters['exclude_event_names'] ) : array();
		$where          = array();
		$args           = array();

		if ( '' !== $search ) {
			$like    = $wpdb->esc_like( $search ) . '%';
			$where[] = '(proposal_id LIKE %s OR event_name LIKE %s OR ability_id LIKE %s OR app_id LIKE %s OR key_id LIKE %s OR caller_type LIKE %s OR correlation_id LIKE %s)';
			for ( $index = 0; $index < 7; $index++ ) {
				$args[] = $like;
			}
		}

		if ( '' !== $proposal_id ) {
			$where[] = 'proposal_id = %s';
			$args[]  = $proposal_id;
		}

		if ( '' !== $event_name ) {
			$where[] = 'event_name = %s';
			$args[]  = $event_name;
		} elseif ( ! empty( $exclude_events ) ) {
			$where[] = 'event_name NOT IN (' . implode( ', ', array_fill( 0, count( $exclude_events ), '%s' ) ) . ')';
			foreach ( $exclude_events as $excluded ) {
				$args[] = $excluded;
			}
		}

		foreach (
			array(
				'ability_id'     => $ability_id,
				'app_id'         => $app_id,
				'key_id'         => $key_id,
				'caller_type'    => $caller_type,
				'correlation_id' => $correlation_id,
			) as $column => $value
		) {
			if ( '' !== $value ) {
				$where[] = sanitize_key( (string) $column ) . ' = %s';
				$args[]  = $value;
			}
		}

		if ( '' !== $created_after ) {
			$where[] = 'created_at >= %s';
			$args[]  = $created_after;
		}

		return array(
			'where' => $where,
			'args'  => $args,
		);
	}

	/**
	 * Sanitizes audit event names.
	 *
	 * @param array<int,string> $event_names Event names.
	 * @return array<int,string>
	 */
	private function sanitize_event_names( array $event_names ): array {
		$clean = array();

		foreach ( $event_names as $event_name ) {
			$event_name = sanitize_text_field( (string) $event_name );
			if ( '' !== $event_name ) {
				$clean[] = $event_name;
			}
		}

		return array_values( array_unique( $clean ) );
	}

	/**
	 * Returns noisy read-access events that list consumers exclude by default.
	 *
	 * These are the same events eligible for retention cleanup; hiding them by
	 * default keeps REST offset pagination stable because listing an audit page
	 * writes an `audit.listed` row that must never shift the next page.
	 *
	 * @return array<int,string>
	 */
	public function read_noise_event_names(): array {
		return array(
			'audit.listed',
			'app.listed',
			'capabilities.listed',
			'proposal.listed',
			'proposal.viewed',
			'read_request.listed',
			'read_request.viewed',
		);
	}

	/**
	 * Returns noisy access/list events eligible for retention cleanup.
	 *
	 * @return array<int,string>
	 */
	private function retention_cleanup_event_names(): array {
		return $this->read_noise_event_names();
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
	 * Sanitizes metadata recursively.
	 *
	 * @param mixed $value Raw value.
	 * @return mixed
	 */
	private function sanitize_metadata( $value ) {
		return Sensitive_Data_Redactor::sanitize_payload( $value );
	}

	/**
	 * Extracts indexed audit metadata fields.
	 *
	 * @param array<string,mixed> $metadata Sanitized metadata.
	 * @return array{ability_id:string,app_id:string,key_id:string,caller_type:string,correlation_id:string}
	 */
	private function indexed_metadata( array $metadata ): array {
		$auth = is_array( $metadata['auth'] ?? null ) ? (array) $metadata['auth'] : array();

		return array(
			'ability_id'     => sanitize_text_field( (string) ( $metadata['ability_id'] ?? '' ) ),
			'app_id'         => sanitize_text_field( (string) ( $metadata['app_id'] ?? ( $auth['app_id'] ?? '' ) ) ),
			'key_id'         => sanitize_text_field( (string) ( $metadata['key_id'] ?? ( $auth['key_id'] ?? '' ) ) ),
			'caller_type'    => sanitize_key( (string) ( $metadata['caller_type'] ?? ( $auth['caller_type'] ?? '' ) ) ),
			'correlation_id' => sanitize_text_field( (string) ( $metadata['correlation_id'] ?? '' ) ),
		);
	}
}
