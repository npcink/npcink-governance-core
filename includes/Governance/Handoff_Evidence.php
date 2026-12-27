<?php
/**
 * One proposal-bound view of execution audit facts.
 *
 * @package NpcinkGovernanceCore
 */

namespace Npcink\GovernanceCore\Governance;

use Npcink\GovernanceCore\Audit\Audit_Log_Repository;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Handoff_Evidence {
	/**
	 * Use the exact persisted payload order used by the Adapter handoff.
	 *
	 * @param mixed $payload Approved payload.
	 */
	public static function payload_hash( $payload ): string {
		$json = wp_json_encode( $payload );
		return hash( 'sha256', is_string( $json ) ? $json : '' );
	}

	/**
	 * Never filter by caller binding: it would hide conflicting evidence.
	 *
	 * @param array<string,mixed> $proposal Persisted proposal.
	 * @return array<string,mixed>|WP_Error
	 */
	public static function read( Audit_Log_Repository $audit, array $proposal ) {
		$events = array();
		foreach ( array( 'commit.preflighted', 'proposal.execution_provisional', 'proposal.executed', 'proposal.execution_failed' ) as $name ) {
			$rows = $audit->list_filtered_checked(
				array( 'proposal_id' => $proposal['proposal_id'], 'event_name' => $name, 'limit' => 2 )
			);
			if ( is_wp_error( $rows ) ) {
				return $rows;
			}
			$events[ $name ] = $rows;
		}

		$conflict = array( 'observation' => 'inconsistent' );
		$issued   = $events['commit.preflighted'];
		$interim  = $events['proposal.execution_provisional'];
		$finals   = array_merge( $events['proposal.executed'], $events['proposal.execution_failed'] );
		$terminal = in_array( $proposal['status'], array( Proposal_Repository::STATUS_EXECUTED, Proposal_Repository::STATUS_EXECUTION_FAILED ), true );
		if ( ! $issued && ! $interim && ! $finals && ! $terminal ) {
			return array( 'observation' => 'not_issued' );
		}
		if ( 1 !== count( $issued ) || count( $interim ) > 1 || count( $finals ) !== (int) $terminal ) {
			return $conflict;
		}
		$handoff = $issued[0]['metadata'];
		foreach ( array( 'ability_id', 'correlation_id', 'approved_input_hash', 'expires_at' ) as $key ) {
			if ( ! is_string( $handoff[ $key ] ?? null ) || '' === $handoff[ $key ] ) {
				return $conflict;
			}
		}
		$expires = strtotime( $handoff['expires_at'] );
		if ( false === $expires || gmdate( 'c', $expires ) !== $handoff['expires_at']
			|| $proposal['ability_id'] !== $handoff['ability_id']
			|| self::payload_hash( $proposal['input'] ?? array() ) !== $handoff['approved_input_hash'] ) {
			return $conflict;
		}
		foreach ( array_merge( $interim, $finals ) as $event ) {
			foreach ( array( 'correlation_id', 'approved_input_hash' ) as $key ) {
				if ( ( $event['metadata'][ $key ] ?? null ) !== $handoff[ $key ] ) {
					return $conflict;
				}
			}
		}
		if ( $terminal ) {
			$final = $finals[0]['metadata'];
			if ( 'proposal.' . $proposal['status'] !== $finals[0]['event_name']
				|| ( $final['ability_id'] ?? null ) !== $proposal['ability_id']
				|| ( $final['status'] ?? null ) !== $proposal['status']
				|| ! is_string( $final['execution_status'] ?? null )
				|| self::proposal_status_for_execution_result( $final['execution_status'] ) !== $proposal['status'] ) {
				return $conflict;
			}
			return array( 'observation' => 'recorded', 'final' => $final );
		}
		if ( Proposal_Repository::STATUS_APPROVED !== $proposal['status'] ) {
			return $conflict;
		}
		return array(
			'observation' => $expires <= time() ? 'missing_late' : 'awaiting_receipt',
			'handoff'     => $handoff,
			'provisional' => ! empty( $interim ),
		);
	}

	public static function conflict(): WP_Error {
		return new WP_Error(
			'npcink_governance_core_execution_evidence_inconsistent',
			__( 'Execution evidence is inconsistent. Do not retry execution.', 'npcink-governance-core' ),
			array( 'status' => 409 )
		);
	}

	/**
	 * Maps Adapter execution status to Core proposal terminal status.
	 *
	 * @param string $execution_status Adapter execution status.
	 * @return string Core proposal status or empty string when unsupported.
	 */
	public static function proposal_status_for_execution_result( string $execution_status ): string {
		if ( in_array( $execution_status, array( 'succeeded', 'success', 'executed' ), true ) ) {
			return Proposal_Repository::STATUS_EXECUTED;
		}

		if ( in_array( $execution_status, array( 'failed', 'failure', 'error' ), true ) ) {
			return Proposal_Repository::STATUS_EXECUTION_FAILED;
		}

		return '';
	}
}
