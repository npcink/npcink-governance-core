<?php
/**
 * Proposal service.
 *
 * @package NpcinkGovernanceCore
 */

namespace Npcink\GovernanceCore\Governance;

use Npcink\GovernanceCore\Audit\Audit_Log_Repository;
use Npcink\GovernanceCore\Governance\Commit_Preflight_Service;
use Npcink\GovernanceCore\Capabilities\Ability_Registry_Adapter;
use Npcink\GovernanceCore\Security\Request_Context;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Coordinates proposal records and audit events.
 */
final class Proposal_Service {
	const PENDING_TTL_SECONDS = 86400;
	const PENDING_QUOTA_PER_APP = 20;
	const PENDING_QUOTA_PER_USER = 1000;
	const MAX_PROPOSAL_PAYLOAD_BYTES = 262144;

	/**
	 * Proposal repository.
	 *
	 * @var Proposal_Repository
	 */
	private $proposals;

	/**
	 * Ability adapter.
	 *
	 * @var Ability_Registry_Adapter
	 */
	private $abilities;

	/**
	 * Audit repository.
	 *
	 * @var Audit_Log_Repository
	 */
	private $audit;

	/**
	 * Approval policy evaluator.
	 *
	 * @var Approval_Policy_Evaluator
	 */
	private $policy_evaluator;

	/**
	 * Whether stale pending expiry has run before create in this request.
	 *
	 * @var bool
	 */
	private $stale_expired_for_create = false;

	/**
	 * Constructor.
	 *
	 * @param Proposal_Repository      $proposals Proposal repository.
	 * @param Ability_Registry_Adapter $abilities Ability adapter.
	 * @param Audit_Log_Repository     $audit Audit repository.
	 * @param Approval_Policy_Evaluator $policy_evaluator Policy evaluator.
	 */
	public function __construct(
		Proposal_Repository $proposals,
		Ability_Registry_Adapter $abilities,
		Audit_Log_Repository $audit,
		Approval_Policy_Evaluator $policy_evaluator
	) {
		$this->proposals        = $proposals;
		$this->abilities        = $abilities;
		$this->audit            = $audit;
		$this->policy_evaluator = $policy_evaluator;
	}

	/**
	 * Creates a proposal.
	 *
	 * @param array<string,mixed> $payload Payload.
	 * @return array<string,mixed>|WP_Error
	 */
	public function create( array $payload ) {
		$ability_id = sanitize_text_field( (string) ( $payload['ability_id'] ?? '' ) );
		if ( '' === $ability_id || false === strpos( $ability_id, '/' ) ) {
			return new WP_Error(
				'npcink_governance_core_invalid_ability_id',
				__( 'A namespaced ability_id is required.', 'npcink-governance-core' ),
				array( 'status' => 400 )
			);
		}

		$capability = $this->abilities->find( $ability_id );
		if ( null === $capability ) {
			return new WP_Error(
				'npcink_governance_core_ability_not_available',
				__( 'Proposal target ability is not available.', 'npcink-governance-core' ),
				array( 'status' => 404 )
			);
		}

		if ( 'ready' !== (string) ( $capability['intake_status'] ?? '' ) ) {
			return new WP_Error(
				'npcink_governance_core_ability_intake_blocked',
				__( 'Proposal target ability is blocked by the Core ability intake contract.', 'npcink-governance-core' ),
				array(
					'status'         => 409,
					'ability_id'     => $ability_id,
					'intake_reasons' => (array) ( $capability['intake_reasons'] ?? array() ),
				)
			);
		}
		if (
			! in_array( (string) ( $capability['risk_level'] ?? '' ), array( 'write', 'destructive' ), true )
			|| true !== (bool) ( $capability['requires_approval'] ?? false )
			|| 'proposal_required' !== (string) ( $capability['governance_mode'] ?? '' )
			|| 'adapter_after_core_preflight' !== (string) ( $capability['execution_surface'] ?? '' )
		) {
			return new WP_Error(
				'npcink_governance_core_ability_not_proposal_eligible',
				__( 'Proposal target ability is not eligible for governed write approval.', 'npcink-governance-core' ),
				array(
					'status'            => 409,
					'ability_id'        => $ability_id,
					'risk_level'        => (string) ( $capability['risk_level'] ?? '' ),
					'requires_approval' => (bool) ( $capability['requires_approval'] ?? false ),
					'governance_mode'   => (string) ( $capability['governance_mode'] ?? '' ),
					'execution_surface' => (string) ( $capability['execution_surface'] ?? '' ),
				)
			);
		}

		$input  = is_array( $payload['input'] ?? null ) ? $payload['input'] : array();
		$article_rejection = Article_Trash_Policy::rejection( $ability_id, $input );
		if ( null !== $article_rejection ) {
			return $article_rejection;
		}
		$preview = is_array( $payload['preview'] ?? null ) ? $payload['preview'] : array();
		$caller = is_array( $payload['caller'] ?? null ) ? $payload['caller'] : array();
		if ( Request_Context::is_app() ) {
			$caller['auth'] = Request_Context::audit_metadata();
		}

		$classification = $this->proposal_intake_classification( $ability_id, $input, $preview );
		if ( is_wp_error( $classification ) ) {
			return $classification;
		}
		$preview['operation_classification'] = $classification;

		$payload_size_error = $this->validate_proposal_payload_size( $ability_id, $payload, $input, $preview, $caller );
		if ( is_wp_error( $payload_size_error ) ) {
			return $payload_size_error;
		}

		$guardrail = $this->proposal_create_guardrail( $ability_id, $input, $capability );
		if ( ! empty( $input['write_actions'] ) && is_array( $input['write_actions'] ) ) {
			$guardrail['batch_action_guardrails'] = $this->batch_action_guardrails( $input['write_actions'] );
		}
		$caller['core_guardrails'] = $guardrail;
		$policy = $this->policy_evaluator->evaluate(
			array(
				'ability_id' => $ability_id,
				'input'      => $input,
				'preview'    => $preview,
				'caller'     => $caller,
			)
		);
		$caller['core_policy'] = $policy;
		$this->expire_stale_pending_before_create();

		$pending = $this->proposals->list_pending_guardrail_summaries( (string) $guardrail['pending_quota_key'], '', max( 500, (int) $guardrail['pending_quota_limit'] ) );
		$duplicate = $this->find_duplicate_pending_proposal( $pending, $ability_id, (string) $guardrail['input_hash'], (string) $guardrail['pending_quota_key'] );
		if ( null !== $duplicate ) {
			$full_duplicate = $this->proposals->find( (string) $duplicate['proposal_id'] );
			if ( null !== $full_duplicate ) {
				$duplicate = $full_duplicate;
			}

			$duplicate['deduplicated'] = true;
			$duplicate['dedupe']       = array(
				'reason'      => 'pending_equivalent_exists',
				'ability_id'  => $ability_id,
				'input_hash'  => (string) $guardrail['input_hash'],
			);
			$this->audit->record(
				'proposal.deduplicated',
				array(
					'ability_id' => $ability_id,
					'status'     => $duplicate['status'],
				),
				(string) $duplicate['proposal_id']
			);
			return $duplicate;
		}

		$quota_pending = array();
		foreach ( $pending as $quota_candidate ) {
			if ( $this->proposal_matches_quota_key( $quota_candidate, (string) $guardrail['pending_quota_key'] ) ) {
				$quota_pending[] = $quota_candidate;
			}
		}
		$pending_count = count( $quota_pending );
		if ( $pending_count >= (int) $guardrail['pending_quota_limit'] ) {
			$this->audit->record(
				'proposal.quota_blocked',
				array(
					'ability_id'    => $ability_id,
					'pending_count' => $pending_count,
					'quota_limit'   => (int) $guardrail['pending_quota_limit'],
					'quota_subject' => (string) $guardrail['pending_quota_subject'],
				)
			);

			return new WP_Error(
				'npcink_governance_core_pending_proposal_quota_exceeded',
				__( 'Too many pending proposals exist for this caller.', 'npcink-governance-core' ),
				array(
					'status'                      => 429,
					'pending_count'               => $pending_count,
					'quota_limit'                 => (int) $guardrail['pending_quota_limit'],
					'quota_subject'               => (string) $guardrail['pending_quota_subject'],
					'earliest_pending_expires_at' => $this->earliest_pending_expires_at( $quota_pending ),
				)
			);
		}

		$proposal = $this->proposals->create(
			array(
				'ability_id' => $ability_id,
				'title'      => $payload['title'] ?? '',
				'summary'    => $payload['summary'] ?? '',
				'input'      => $input,
				'preview'    => $preview,
				'caller'     => $caller,
			)
		);

		if ( is_wp_error( $proposal ) ) {
			return $proposal;
		}

		$event_id = $this->audit->record(
			'proposal.created',
			$this->policy_audit_metadata( $proposal, $policy, false ),
			(string) $proposal['proposal_id']
		);

		if ( '' === $event_id ) {
			$this->proposals->delete_by_proposal_id( (string) $proposal['proposal_id'] );
			return $this->audit_failed_error( 'npcink_governance_core_proposal_audit_failed' );
		}

		$policy_event_id = $this->audit->record(
			'proposal.policy_evaluated',
			$this->policy_audit_metadata( $proposal, $policy, false ),
			(string) $proposal['proposal_id']
		);

		if ( '' === $policy_event_id ) {
			$this->proposals->delete_by_proposal_id( (string) $proposal['proposal_id'] );
			return $this->audit_failed_error( 'npcink_governance_core_policy_decision_audit_failed' );
		}

		$auto_approved = $this->maybe_auto_approve_created_proposal( $proposal, $policy );
		if ( is_wp_error( $auto_approved ) ) {
			return $auto_approved;
		}
		if ( is_array( $auto_approved ) ) {
			$proposal = $auto_approved;
		}

		return $proposal;
	}

	/**
	 * Builds policy audit metadata.
	 *
	 * @param array<string,mixed> $proposal Proposal row.
	 * @param array<string,mixed> $policy Policy decision.
	 * @param bool                $auto_approval_applied Whether status changed automatically.
	 * @return array<string,mixed>
	 */
	private function policy_audit_metadata( array $proposal, array $policy, bool $auto_approval_applied ): array {
		return array_merge(
			array(
				'ability_id'            => (string) ( $proposal['ability_id'] ?? '' ),
				'status'                => (string) ( $proposal['status'] ?? '' ),
				'policy_decision'       => (string) ( $policy['policy_decision'] ?? Approval_Policy_Evaluator::DECISION_MANUAL_REQUIRED ),
				'policy_profile'        => (string) ( $policy['policy_profile'] ?? Approval_Policy_Evaluator::PROFILE_MANUAL ),
				'policy_version'        => (string) ( $policy['policy_version'] ?? Approval_Policy_Evaluator::VERSION ),
				'policy_mode'           => sanitize_key( (string) ( $policy['policy_mode'] ?? Approval_Policy_Evaluator::MODE_MANUAL ) ),
				'policy_reasons'        => array_values( array_map( 'sanitize_key', (array) ( $policy['policy_reasons'] ?? array() ) ) ),
				'auto_approval_quota'   => $this->auto_approval_quota_audit_metadata( is_array( $policy['auto_approval_quota'] ?? null ) ? $policy['auto_approval_quota'] : array() ),
				'auto_approval_applied' => $auto_approval_applied,
				'commit_execution'      => false,
			),
			$this->media_alt_audit_metadata( $proposal )
		);
	}

	/**
	 * Returns bounded missing-ALT evidence for proposal lifecycle audit rows.
	 *
	 * @param array<string,mixed> $proposal Proposal row.
	 * @return array<string,mixed>
	 */
	private function media_alt_audit_metadata( array $proposal ): array {
		$preview  = is_array( $proposal['preview'] ?? null ) ? $proposal['preview'] : array();
		$evidence = is_array( $preview['media_alt_apply'] ?? null ) ? $preview['media_alt_apply'] : array();
		if ( 'media_alt_apply_plan_item' !== sanitize_key( (string) ( $evidence['artifact_type'] ?? '' ) ) ) {
			return array();
		}
		$input = is_array( $proposal['input'] ?? null ) ? $proposal['input'] : array();

		return array(
			'media_alt_evidence' => array(
				'contract_version'                 => sanitize_text_field( (string) ( $evidence['contract_version'] ?? '' ) ),
				'review_set_contract'              => sanitize_text_field( (string) ( $evidence['review_set_contract'] ?? '' ) ),
				'source_item_id'                   => sanitize_text_field( (string) ( $evidence['source_item_id'] ?? '' ) ),
				'attachment_id'                    => absint( $input['attachment_id'] ?? 0 ),
				'expected_current_alt'             => (string) ( $input['expected_current_alt'] ?? '' ),
				'proposed_alt'                     => sanitize_text_field( (string) ( $input['alt'] ?? '' ) ),
				'operator_visual_review_confirmed' => true === ( $input['operator_visual_review_confirmed'] ?? false ),
				'idempotency_key'                  => sanitize_text_field( (string) ( $input['idempotency_key'] ?? '' ) ),
				'evidence_refs'                    => array_values( array_map( 'sanitize_text_field', array_slice( (array) ( $evidence['evidence_refs'] ?? array() ), 0, 20 ) ) ),
			),
		);
	}

	/**
	 * Applies a successful auto-approval policy decision after creation audit.
	 *
	 * @param array<string,mixed> $proposal Created proposal.
	 * @param array<string,mixed> $policy Policy decision.
	 * @return array<string,mixed>|WP_Error|null
	 */
	private function maybe_auto_approve_created_proposal( array $proposal, array $policy ) {
		if ( Approval_Policy_Evaluator::DECISION_AUTO_APPROVED !== (string) ( $policy['policy_decision'] ?? '' ) ) {
			return null;
		}

		$proposal_id = sanitize_text_field( (string) ( $proposal['proposal_id'] ?? '' ) );
		if ( '' === $proposal_id ) {
			return $this->transition_failed_error();
		}

		if ( ! $this->policy_evaluator->consume_auto_approval_quota( $policy ) ) {
			$this->proposals->delete_by_proposal_id( $proposal_id );
			return new WP_Error(
				'npcink_governance_core_auto_approval_quota_failed',
				__( 'Auto approval quota could not be consumed.', 'npcink-governance-core' ),
				array( 'status' => 500 )
			);
		}

		$approved = $this->proposals->update_status_when( $proposal_id, Proposal_Repository::STATUS_PENDING, Proposal_Repository::STATUS_APPROVED );
		if ( null === $approved ) {
			$this->proposals->delete_by_proposal_id( $proposal_id );
			return $this->transition_failed_error();
		}

		$event_id = $this->audit->record(
			'proposal.auto_approved',
			$this->policy_audit_metadata( $approved, $policy, true ),
			$proposal_id
		);

		if ( '' === $event_id ) {
			$this->proposals->update_status_when( $proposal_id, Proposal_Repository::STATUS_APPROVED, Proposal_Repository::STATUS_PENDING );
			return $this->audit_failed_error( 'npcink_governance_core_auto_approval_audit_failed' );
		}

		return $approved;
	}

	/**
	 * Builds safe auto-approval quota audit metadata.
	 *
	 * @param array<string,mixed> $quota Quota metadata.
	 * @return array<string,mixed>
	 */
	private function auto_approval_quota_audit_metadata( array $quota ): array {
		if ( empty( $quota ) ) {
			return array();
		}

		return array(
			'subject'    => sanitize_text_field( (string) ( $quota['subject'] ?? '' ) ),
			'hour_limit' => absint( $quota['hour_limit'] ?? 0 ),
			'day_limit'  => absint( $quota['day_limit'] ?? 0 ),
		);
	}

	/**
	 * Approves a proposal without executing commit.
	 *
	 * @param string              $proposal_id Proposal id.
	 * @param array<string,mixed> $metadata Decision metadata.
	 * @param int                 $reviewed_article_id Article checked in the Core admin form, or zero.
	 * @param string              $article_review_nonce Nonce tied to the article displayed for review.
	 * @return array<string,mixed>|WP_Error
	 */
	public function approve( string $proposal_id, array $metadata = array(), int $reviewed_article_id = 0, string $article_review_nonce = '' ) {
		return $this->transition( $proposal_id, 'approved', 'proposal.approved', $metadata, $reviewed_article_id, $article_review_nonce );
	}

	/**
	 * Rejects a proposal.
	 *
	 * @param string              $proposal_id Proposal id.
	 * @param array<string,mixed> $metadata Decision metadata.
	 * @return array<string,mixed>|WP_Error
	 */
	public function reject( string $proposal_id, array $metadata = array() ) {
		return $this->transition( $proposal_id, 'rejected', 'proposal.rejected', $metadata );
	}

	/**
	 * Reads bounded audit evidence without issuing, extending or recording a handoff.
	 *
	 * @param string $proposal_id Proposal id.
	 * @return array<string,mixed>|WP_Error
	 */
	public function execution_receipt( string $proposal_id ) {
		$proposal = $this->proposals->find_checked( $proposal_id );
		if ( is_wp_error( $proposal ) ) {
			return $proposal;
		}
		if ( null === $proposal || $proposal_id !== $proposal['proposal_id'] ) {
			return $this->not_found_error();
		}

		$events = array();
		foreach ( array( 'commit.preflighted', 'proposal.executed', 'proposal.execution_failed' ) as $name ) {
			$rows = $this->audit->list_filtered_checked(
				array( 'proposal_id' => $proposal_id, 'event_name' => $name, 'limit' => 2 )
			);
			if ( is_wp_error( $rows ) ) {
				return $rows;
			}
			$events[ $name ] = $rows;
		}

		$result = array(
			'proposal_id' => $proposal_id,
			'ability_id'  => $proposal['ability_id'],
			'status'      => $proposal['status'],
			'recorded'    => false,
			'observation' => 'inconsistent',
		);
		$finals = array_merge( $events['proposal.executed'], $events['proposal.execution_failed'] );
		if ( ! $events['commit.preflighted'] && ! $finals && ! in_array( $proposal['status'], array( 'executed', 'execution_failed' ), true ) ) {
			$result['observation'] = 'not_issued';
			return $result;
		}
		if ( 1 !== count( $events['commit.preflighted'] ) || count( $finals ) > 1 ) {
			return $result;
		}
		$handoff = $events['commit.preflighted'][0]['metadata'];
		foreach ( array( 'ability_id', 'correlation_id', 'approved_input_hash', 'expires_at' ) as $key ) {
			if ( ! is_string( $handoff[ $key ] ?? null ) || '' === $handoff[ $key ] ) {
				return $result;
			}
		}
		if ( $proposal['ability_id'] !== $handoff['ability_id'] || false === strtotime( $handoff['expires_at'] ) ) {
			return $result;
		}
		if ( ! $finals ) {
			if ( Proposal_Repository::STATUS_APPROVED === $proposal['status'] ) {
				$result['observation'] = $this->is_preflight_handoff_expired( $handoff ) ? 'missing_late' : 'awaiting_receipt';
			}
			return $result;
		}

		$final = $finals[0]['metadata'];
		if ( 'proposal.' . $proposal['status'] !== $finals[0]['event_name']
			|| ( $final['status'] ?? null ) !== $proposal['status']
			|| ! is_string( $final['execution_status'] ?? null )
			|| $this->proposal_status_for_execution_result( $final['execution_status'] ) !== $proposal['status'] ) {
			return $result;
		}
		foreach ( array( 'ability_id', 'correlation_id', 'approved_input_hash' ) as $key ) {
			if ( ( $final[ $key ] ?? null ) !== $handoff[ $key ] ) {
				return $result;
			}
		}
		$result['recorded']            = true;
		$result['observation']         = 'recorded';
		$result['correlation_id']      = $final['correlation_id'];
		$result['approved_input_hash'] = $final['approved_input_hash'];
		$result['adapter_request_id']  = $final['adapter_request_id'] ?? '';
		return $result;
	}

	/**
	 * Records Adapter-owned execution result after Core approval and preflight.
	 *
	 * Core records the lifecycle outcome and audit evidence only. It does not
	 * execute the target ability or store full ability result payloads.
	 *
	 * @param string              $proposal_id Proposal id.
	 * @param array<string,mixed> $metadata Execution metadata.
	 * @return array<string,mixed>|WP_Error
	 */
	public function record_execution_result( string $proposal_id, array $metadata = array() ) {
		$proposal_id = sanitize_text_field( $proposal_id );
		$existing    = $this->proposals->find_checked( $proposal_id );
		if ( is_wp_error( $existing ) ) {
			return $existing;
		}

		if ( null === $existing ) {
			return $this->not_found_error();
		}

		$previous_status = (string) ( $existing['status'] ?? '' );
		if ( in_array( $previous_status, array( Proposal_Repository::STATUS_EXECUTED, Proposal_Repository::STATUS_EXECUTION_FAILED ), true ) ) {
			return new WP_Error(
				'npcink_governance_core_execution_record_already_recorded',
				__( 'This proposal already has a recorded final execution result.', 'npcink-governance-core' ),
				array(
					'status'          => 409,
					'proposal_status' => $previous_status,
				)
			);
		}

		if ( Proposal_Repository::STATUS_APPROVED !== $previous_status ) {
			return new WP_Error(
				'npcink_governance_core_execution_record_not_allowed',
				__( 'Only approved proposals can record final execution results.', 'npcink-governance-core' ),
				array(
					'status'          => 409,
					'proposal_status' => $previous_status,
				)
			);
		}

		$execution_status = sanitize_key( (string) ( $metadata['execution_status'] ?? $metadata['status'] ?? '' ) );
		$target_status    = $this->proposal_status_for_execution_result( $execution_status );
		if ( '' === $target_status ) {
			return new WP_Error(
				'npcink_governance_core_invalid_execution_status',
				__( 'Execution status must be succeeded or failed.', 'npcink-governance-core' ),
				array( 'status' => 400 )
			);
		}

		$approved_input_hash = sanitize_text_field( (string) ( $metadata['approved_input_hash'] ?? '' ) );
		$correlation_id      = sanitize_text_field( (string) ( $metadata['correlation_id'] ?? '' ) );
		if ( '' === $approved_input_hash || '' === $correlation_id ) {
			return new WP_Error(
				'npcink_governance_core_execution_record_binding_required',
				__( 'Execution records must include the approved input hash and preflight correlation id.', 'npcink-governance-core' ),
				array( 'status' => 400 )
			);
		}

		$handoff_status = $this->preflight_handoff_status( $proposal_id, $approved_input_hash, $correlation_id );
		if ( is_wp_error( $handoff_status ) ) {
			return $handoff_status;
		}
		if ( 'expired' === $handoff_status ) {
			return new WP_Error(
				'npcink_governance_core_execution_record_preflight_expired',
				__( 'Execution record uses an expired Core commit-preflight handoff.', 'npcink-governance-core' ),
				array(
					'status'              => 409,
					'approved_input_hash' => $approved_input_hash,
					'correlation_id'      => $correlation_id,
				)
			);
		}

		if ( 'matched' !== $handoff_status ) {
			return new WP_Error(
				'npcink_governance_core_execution_record_preflight_missing',
				__( 'Execution record does not match a Core commit-preflight handoff.', 'npcink-governance-core' ),
				array(
					'status'              => 409,
					'approved_input_hash' => $approved_input_hash,
					'correlation_id'      => $correlation_id,
				)
			);
		}

		$proposal = $this->proposals->update_status_when( $proposal_id, Proposal_Repository::STATUS_APPROVED, $target_status, $existing );
		if ( null === $proposal ) {
			return $this->transition_failed_error();
		}

		$event_name = Proposal_Repository::STATUS_EXECUTED === $target_status ? 'proposal.executed' : 'proposal.execution_failed';
		$event_id   = $this->audit->record(
			$event_name,
			$this->execution_result_audit_metadata( $proposal, $metadata, $previous_status, $target_status ),
			$proposal_id
		);

		if ( '' === $event_id ) {
			$this->proposals->update_status_when( $proposal_id, $target_status, $previous_status );
			return $this->audit_failed_error( 'npcink_governance_core_execution_record_audit_failed' );
		}

		return $proposal;
	}

	/**
	 * Records the provisional execution phase and mints result-bound verification reads.
	 *
	 * ADR-012 option 2: the executing channel records what actually ran (per-action
	 * resolved objects) before running post-execution readbacks; Core binds every
	 * minted verification read to this recorded evidence, never to caller assertions.
	 * The proposal stays approved - the final record transitions it as usual.
	 *
	 * @param string              $proposal_id Proposal id.
	 * @param array<string,mixed> $metadata Record metadata (binding + action results).
	 * @param Commit_Preflight_Service|null $preflight Preflight service carrying the verification mint.
	 * @return array<string,mixed>|WP_Error Provisional record response with minted reads.
	 */
	public function record_provisional_execution( string $proposal_id, array $metadata = array(), ?Commit_Preflight_Service $preflight = null ) {
		$proposal_id = sanitize_text_field( $proposal_id );
		$existing    = $this->proposals->find_checked( $proposal_id );
		if ( is_wp_error( $existing ) ) {
			return $existing;
		}

		if ( null === $existing ) {
			return $this->not_found_error();
		}

		if ( Proposal_Repository::STATUS_APPROVED !== (string) ( $existing['status'] ?? '' ) ) {
			return new WP_Error(
				'npcink_governance_core_provisional_record_not_allowed',
				__( 'Only approved proposals can record a provisional execution.', 'npcink-governance-core' ),
				array(
					'status'          => 409,
					'proposal_status' => (string) ( $existing['status'] ?? '' ),
				)
			);
		}

		$approved_input_hash = sanitize_text_field( (string) ( $metadata['approved_input_hash'] ?? '' ) );
		$correlation_id      = sanitize_text_field( (string) ( $metadata['correlation_id'] ?? '' ) );
		if ( '' === $approved_input_hash || '' === $correlation_id ) {
			return new WP_Error(
				'npcink_governance_core_execution_record_binding_required',
				__( 'Execution records must include the approved input hash and preflight correlation id.', 'npcink-governance-core' ),
				array( 'status' => 400 )
			);
		}

		$handoff_status = $this->preflight_handoff_status( $proposal_id, $approved_input_hash, $correlation_id );
		if ( is_wp_error( $handoff_status ) ) {
			return $handoff_status;
		}
		if ( 'matched' !== $handoff_status ) {
			return new WP_Error(
				'npcink_governance_core_execution_record_preflight_missing',
				__( 'Provisional execution record does not match a Core commit-preflight handoff.', 'npcink-governance-core' ),
				array(
					'status'              => 409,
					'approved_input_hash' => $approved_input_hash,
					'correlation_id'      => $correlation_id,
				)
			);
		}

		$verification_reads = array( 'granted' => array(), 'denied' => array() );
		if ( null !== $preflight ) {
			$actions = is_array( $metadata['actions'] ?? null ) ? array_values( (array) $metadata['actions'] ) : array();
			$verification_reads = $preflight->mint_result_bound_verification_reads( $proposal_id, $correlation_id, $actions, is_array( $existing ) ? $existing : array() );
		}

		$event_id = $this->audit->record(
			'proposal.execution_provisional',
			array(
				'proposal_id'          => $proposal_id,
				'correlation_id'       => $correlation_id,
				'approved_input_hash'  => $approved_input_hash,
				'verification_granted' => count( (array) $verification_reads['granted'] ),
				'verification_denied'  => count( (array) $verification_reads['denied'] ),
			),
			$proposal_id
		);

		if ( '' === $event_id ) {
			return $this->audit_failed_error( 'npcink_governance_core_provisional_record_audit_failed' );
		}

		return array(
			'record_phase'                 => 'provisional',
			'proposal_id'                  => $proposal_id,
			'correlation_id'               => $correlation_id,
			'execution_verification_reads' => $verification_reads,
		);
	}

	/**
	 * Archives an expired proposal.
	 *
	 * @param string              $proposal_id Proposal id.
	 * @param array<string,mixed> $metadata Archive metadata.
	 * @return array<string,mixed>|WP_Error
	 */
	public function archive( string $proposal_id, array $metadata = array() ) {
		$proposal_id = sanitize_text_field( $proposal_id );
		$existing    = $this->proposals->find( $proposal_id );

		if ( null === $existing ) {
			return $this->not_found_error();
		}

		if ( Proposal_Repository::STATUS_EXPIRED !== (string) ( $existing['status'] ?? '' ) ) {
			return new WP_Error(
				'npcink_governance_core_proposal_archive_not_allowed',
				__( 'Only expired proposals can be archived.', 'npcink-governance-core' ),
				array( 'status' => 409 )
			);
		}

		$proposal = $this->proposals->update_status_when( $proposal_id, Proposal_Repository::STATUS_EXPIRED, Proposal_Repository::STATUS_ARCHIVED );
		if ( null === $proposal ) {
			return $this->transition_failed_error();
		}

		$event_id = $this->audit->record(
			'proposal.archived',
			array_merge(
				array(
					'ability_id'       => $proposal['ability_id'],
					'status'           => $proposal['status'],
					'previous_status'  => Proposal_Repository::STATUS_EXPIRED,
					'archive_terminal' => true,
				),
				$metadata
			),
			$proposal_id
		);

		if ( '' === $event_id ) {
			$this->proposals->update_status_when( $proposal_id, Proposal_Repository::STATUS_ARCHIVED, Proposal_Repository::STATUS_EXPIRED );
			return $this->audit_failed_error( 'npcink_governance_core_proposal_archive_audit_failed' );
		}

		return $proposal;
	}

	/**
	 * Reopens an expired or archived proposal into pending review.
	 *
	 * @param string              $proposal_id Proposal id.
	 * @param array<string,mixed> $metadata Reopen metadata.
	 * @return array<string,mixed>|WP_Error
	 */
	public function reopen( string $proposal_id, array $metadata = array() ) {
		$proposal_id = sanitize_text_field( $proposal_id );
		$existing    = $this->proposals->find( $proposal_id );

		if ( null === $existing ) {
			return $this->not_found_error();
		}

		$previous_status = (string) ( $existing['status'] ?? '' );
		if ( ! in_array( $previous_status, array( Proposal_Repository::STATUS_EXPIRED, Proposal_Repository::STATUS_ARCHIVED ), true ) ) {
			return new WP_Error(
				'npcink_governance_core_proposal_reopen_not_allowed',
				__( 'Only expired or archived proposals can be reopened.', 'npcink-governance-core' ),
				array( 'status' => 409 )
			);
		}

		$proposal = $this->proposals->reopen_when( $proposal_id, $previous_status );
		if ( null === $proposal ) {
			return $this->transition_failed_error();
		}

		$event_id = $this->audit->record(
			'proposal.reopened',
			array_merge(
				array(
					'ability_id'      => $proposal['ability_id'],
					'status'          => $proposal['status'],
					'previous_status' => $previous_status,
				),
				$metadata
			),
			$proposal_id
		);

		if ( '' === $event_id ) {
			$this->proposals->update_status_when( $proposal_id, Proposal_Repository::STATUS_PENDING, $previous_status );
			return $this->audit_failed_error( 'npcink_governance_core_proposal_reopen_audit_failed' );
		}

		return $proposal;
	}

	/**
	 * Expires stale pending proposals.
	 *
	 * @param int $limit Maximum proposals to expire.
	 * @return int Expired proposal count.
	 */
	public function expire_stale_pending( int $limit = 100 ): int {
		$stale = $this->proposals->list_stale_pending( self::PENDING_TTL_SECONDS, $limit );
		$count = 0;

		foreach ( $stale as $proposal ) {
			if ( $this->expire_one( $proposal, 'ttl_elapsed' ) ) {
				++$count;
			}
		}

		return $count;
	}

	/**
	 * Expires stale pending proposals once before create guardrail checks.
	 *
	 * @return void
	 */
	private function expire_stale_pending_before_create(): void {
		if ( $this->stale_expired_for_create ) {
			return;
		}

		$this->stale_expired_for_create = true;
		$this->expire_stale_pending( 25 );
	}

	/**
	 * Builds proposal creation guardrail metadata.
	 *
	 * @param string              $ability_id Ability id.
	 * @param array<string,mixed> $input Proposal input.
	 * @return array<string,mixed>
	 */
	private function proposal_create_guardrail( string $ability_id, array $input, array $capability ): array {
		$subject = 'user';
		$limit   = self::PENDING_QUOTA_PER_USER;
		$key     = 'user:' . max( 0, get_current_user_id() );

		if ( Request_Context::is_app() ) {
			$auth   = Request_Context::audit_metadata();
			$app_id = sanitize_text_field( (string) ( $auth['app_id'] ?? '' ) );
			if ( '' !== $app_id ) {
				$subject = 'app';
				$limit   = self::PENDING_QUOTA_PER_APP;
				$key     = 'app:' . $app_id;
			}
		}

		$input_hash  = $this->stable_input_hash( $ability_id, $input );
		$dedupe_hash = $this->stable_payload_hash(
			array(
				'ability_id' => $ability_id,
				'quota_key'  => $key,
				'input_hash' => $input_hash,
			)
		);

		return array(
			'pending_quota_key'     => $key,
			'pending_quota_subject' => $subject,
			'pending_quota_limit'   => $limit,
			'input_hash'            => $input_hash,
			'dedupe_hash'           => $dedupe_hash,
			'ability_contract_hash' => $this->ability_contract_hash( $capability ),
			'ability_contract'      => $this->ability_contract_fingerprint( $capability ),
		);
	}

	/**
	 * Captures an independent contract snapshot for every ordered batch action.
	 *
	 * @param array<int,mixed> $actions Ordered write actions.
	 * @return array<int,array<string,mixed>>
	 */
	private function batch_action_guardrails( array $actions ): array {
		$guardrails = array();
		foreach ( array_values( $actions ) as $index => $action ) {
			if ( ! is_array( $action ) ) {
				continue;
			}
			$target_id = sanitize_text_field( (string) ( $action['target_ability_id'] ?? '' ) );
			$target    = $this->abilities->find( $target_id );
			if ( null === $target ) {
				continue;
			}
			$guardrail = $this->proposal_create_guardrail( $target_id, is_array( $action['input'] ?? null ) ? $action['input'] : array(), $target );
			$guardrails[] = array(
				'action_id'          => sanitize_key( (string) ( $action['action_id'] ?? '' ) ),
				'action_index'       => absint( $action['action_index'] ?? $index ),
				'target_ability_id'  => $target_id,
				'ability_contract_hash' => (string) $guardrail['ability_contract_hash'],
				'ability_contract'   => $guardrail['ability_contract'],
				'input_hash'         => (string) $guardrail['input_hash'],
				'input_payload_hash' => hash( 'sha256', (string) wp_json_encode( is_array( $action['input'] ?? null ) ? $action['input'] : array() ) ),
			);
		}
		return $guardrails;
	}

	/**
	 * Rejects direct proposal payloads that would persist oversized JSON blobs.
	 *
	 * @param string              $ability_id Target ability id.
	 * @param array<string,mixed> $payload Raw request payload.
	 * @param array<string,mixed> $input Raw proposal input.
	 * @param array<string,mixed> $preview Raw proposal preview.
	 * @param array<string,mixed> $caller Caller metadata.
	 * @return true|WP_Error
	 */
	private function validate_proposal_payload_size( string $ability_id, array $payload, array $input, array $preview, array $caller ) {
		$encoded = wp_json_encode(
			$this->normalize_payload_for_hash(
				array(
					'ability_id' => $ability_id,
					'title'      => sanitize_text_field( (string) ( $payload['title'] ?? '' ) ),
					'summary'    => sanitize_textarea_field( (string) ( $payload['summary'] ?? '' ) ),
					'input'      => $this->proposals->sanitize_input_for_ability( $ability_id, $input ),
					'preview'    => $this->sanitize_payload_for_hash( $preview ),
					'caller'     => $this->sanitize_payload_for_hash( $caller ),
				)
			)
		);
		$byte_count = strlen( is_string( $encoded ) ? $encoded : '' );

		if ( $byte_count <= self::MAX_PROPOSAL_PAYLOAD_BYTES ) {
			return true;
		}

		return new WP_Error(
			'npcink_governance_core_proposal_payload_too_large',
			__( 'Proposal payload is too large for Core governance storage.', 'npcink-governance-core' ),
			array(
				'status'    => 413,
				'max_bytes' => self::MAX_PROPOSAL_PAYLOAD_BYTES,
			)
		);
	}

	/**
	 * Builds and validates the operation classification evidence for Core proposal intake.
	 *
	 * @param string              $ability_id Target ability id.
	 * @param array<string,mixed> $input Proposal input.
	 * @param array<string,mixed> $preview Proposal preview.
	 * @return array<string,mixed>|WP_Error
	 */
	private function proposal_intake_classification( string $ability_id, array $input, array $preview ) {
		$submitted = $this->submitted_classification_from_preview( $preview );
		if ( '' !== $submitted && Operation_Classifier::CLASSIFICATION_CORE_PROPOSAL_REQUIRED !== $submitted ) {
			return new WP_Error(
				'npcink_governance_core_proposal_classification_rejected',
				__( 'Proposals submitted to Core must classify as Core proposal required.', 'npcink-governance-core' ),
				array(
					'status'         => 422,
					'classification' => $submitted,
				)
			);
		}

		$classifier     = new Operation_Classifier();
		$classification = $classifier->classify(
			array(
				'request_source'          => Request_Context::is_app() ? Operation_Classifier::SOURCE_EXTERNAL_ADAPTER : Operation_Classifier::SOURCE_WP_ADMIN_UI,
				'actor_presence'         => Request_Context::is_app() ? Operation_Classifier::ACTOR_DELEGATED : Operation_Classifier::ACTOR_BACKGROUND,
				'preview_completeness'   => empty( $preview ) ? Operation_Classifier::PREVIEW_NONE : Operation_Classifier::PREVIEW_PARTIAL,
				'scope'                  => $this->proposal_scope_for_input( $input ),
				'reversibility'          => Operation_Classifier::REVERSIBILITY_HARD_RESTORE,
				'operation_kind'         => $this->proposal_operation_kind( $ability_id, $input ),
				'writes_wordpress_state' => true,
			)
		);

		if ( Operation_Classifier::CLASSIFICATION_CORE_PROPOSAL_REQUIRED !== (string) ( $classification['classification'] ?? '' ) ) {
			return new WP_Error(
				'npcink_governance_core_proposal_classification_mismatch',
				__( 'Core proposal intake could not produce a Core proposal required classification.', 'npcink-governance-core' ),
				array(
					'status'         => 500,
					'classification' => (string) ( $classification['classification'] ?? '' ),
				)
			);
		}

		$classification['intake_path'] = 'core_proposal';
		return $classification;
	}

	/**
	 * Extracts submitted classification evidence from known preview locations.
	 *
	 * @param array<string,mixed> $preview Proposal preview.
	 * @return string
	 */
	private function submitted_classification_from_preview( array $preview ): string {
		foreach ( array( 'operation_classification', 'classification_evidence', 'authorization' ) as $key ) {
			$evidence = is_array( $preview[ $key ] ?? null ) ? $preview[ $key ] : array();
			$envelope = is_array( $evidence['decision_envelope'] ?? null ) ? $evidence['decision_envelope'] : array();
			$classification = sanitize_key( (string) ( $evidence['classification'] ?? ( $envelope['classification'] ?? '' ) ) );
			if ( '' !== $classification ) {
				return $classification;
			}
		}

		return '';
	}

	/**
	 * Derives bounded scope evidence for proposal intake classification.
	 *
	 * @param array<string,mixed> $input Proposal input.
	 * @return string
	 */
	private function proposal_scope_for_input( array $input ): string {
		$write_actions = is_array( $input['write_actions'] ?? null ) ? $input['write_actions'] : array();
		if ( count( $write_actions ) > 1 ) {
			return Operation_Classifier::SCOPE_MULTIPLE_OBJECTS;
		}

		return Operation_Classifier::SCOPE_ONE_OBJECT;
	}

	/**
	 * Derives a conservative operation kind for proposal intake classification.
	 *
	 * @param string              $ability_id Target ability id.
	 * @param array<string,mixed> $input Proposal input.
	 * @return string
	 */
	private function proposal_operation_kind( string $ability_id, array $input ): string {
		if ( is_array( $input['write_actions'] ?? null ) ) {
			return Operation_Classifier::KIND_BATCH_PLAN;
		}

		if ( false !== strpos( $ability_id, 'create-draft' ) ) {
			return Operation_Classifier::KIND_CREATE_DRAFT;
		}
		if ( false !== strpos( $ability_id, 'publish' ) ) {
			return Operation_Classifier::KIND_PUBLISH;
		}
		if ( false !== strpos( $ability_id, 'delete' ) || false !== strpos( $ability_id, 'trash' ) ) {
			return Operation_Classifier::KIND_DELETE;
		}
		if ( false !== strpos( $ability_id, 'replace' ) || false !== strpos( $ability_id, 'rename-media-file' ) ) {
			return Operation_Classifier::KIND_REPLACE_FILE;
		}
		if ( false !== strpos( $ability_id, 'settings' ) ) {
			return Operation_Classifier::KIND_SETTINGS_CHANGE;
		}
		if ( false !== strpos( $ability_id, 'permission' ) || false !== strpos( $ability_id, 'capability' ) ) {
			return Operation_Classifier::KIND_PERMISSION_CHANGE;
		}

		return Operation_Classifier::KIND_UPDATE_METADATA;
	}

	/**
	 * Returns the stable contract hash for a normalized ability row.
	 *
	 * @param array<string,mixed> $capability Normalized capability row.
	 * @return string
	 */
	private function ability_contract_hash( array $capability ): string {
		$json = wp_json_encode( $this->ability_contract_fingerprint( $capability ) );

		return hash( 'sha256', is_string( $json ) ? $json : '' );
	}

	/**
	 * Returns the governance-relevant part of a normalized ability row.
	 *
	 * @param array<string,mixed> $capability Normalized capability row.
	 * @return array<string,mixed>
	 */
	private function ability_contract_fingerprint( array $capability ): array {
		$required_scopes = array_values( array_map( 'sanitize_text_field', (array) ( $capability['required_scopes'] ?? array() ) ) );
		sort( $required_scopes );

		return array(
			'ability_id'        => sanitize_text_field( (string) ( $capability['ability_id'] ?? '' ) ),
			'risk_level'        => sanitize_key( (string) ( $capability['risk_level'] ?? '' ) ),
			'requires_approval' => (bool) ( $capability['requires_approval'] ?? false ),
			'intake_status'     => sanitize_key( (string) ( $capability['intake_status'] ?? '' ) ),
			'intake_reasons'    => array_values( array_map( 'sanitize_key', (array) ( $capability['intake_reasons'] ?? array() ) ) ),
			'governance_mode'   => sanitize_key( (string) ( $capability['governance_mode'] ?? '' ) ),
			'execution_surface' => sanitize_key( (string) ( $capability['execution_surface'] ?? '' ) ),
			'capability'        => sanitize_key( (string) ( $capability['capability'] ?? '' ) ),
			'required_scope'    => sanitize_text_field( (string) ( $capability['required_scope'] ?? '' ) ),
			'required_scopes'   => $required_scopes,
			'implementation_posture' => $this->normalize_payload_for_hash( is_array( $capability['implementation_posture'] ?? null ) ? $capability['implementation_posture'] : array() ),
			'input_schema'      => $this->normalize_payload_for_hash( $this->sanitize_payload_for_hash( $capability['input_schema'] ?? array() ) ),
		);
	}

	/**
	 * Finds an equivalent pending proposal for the same caller.
	 *
	 * @param array<int,array<string,mixed>> $pending Pending proposals.
	 * @param string                         $ability_id Ability id.
	 * @param string                         $input_hash Input hash.
	 * @param string                         $quota_key Quota key.
	 * @return array<string,mixed>|null
	 */
	private function find_duplicate_pending_proposal( array $pending, string $ability_id, string $input_hash, string $quota_key ): ?array {
		foreach ( $pending as $proposal ) {
			if ( ! $this->proposal_matches_quota_key( $proposal, $quota_key ) ) {
				continue;
			}
			if ( $ability_id !== (string) ( $proposal['ability_id'] ?? '' ) ) {
				continue;
			}
			if ( $input_hash !== $this->proposal_input_hash( $proposal ) ) {
				continue;
			}

			return $proposal;
		}

		return null;
	}

	/**
	 * Returns whether a proposal belongs to a quota key.
	 *
	 * @param array<string,mixed> $proposal Proposal row.
	 * @param string              $quota_key Quota key.
	 * @return bool
	 */
	private function proposal_matches_quota_key( array $proposal, string $quota_key ): bool {
		$caller     = is_array( $proposal['caller'] ?? null ) ? $proposal['caller'] : array();
		$guardrails = is_array( $caller['core_guardrails'] ?? null ) ? $caller['core_guardrails'] : array();
		if ( $quota_key === (string) ( $guardrails['pending_quota_key'] ?? '' ) ) {
			return true;
		}

		if ( 0 === strpos( $quota_key, 'app:' ) ) {
			$app_id = substr( $quota_key, 4 );
			$auth   = is_array( $caller['auth'] ?? null ) ? $caller['auth'] : array();
			return '' !== $app_id && $app_id === (string) ( $auth['app_id'] ?? '' );
		}

		if ( 0 === strpos( $quota_key, 'user:' ) ) {
			return absint( substr( $quota_key, 5 ) ) === (int) ( $proposal['created_by'] ?? 0 );
		}

		return false;
	}

	/**
	 * Returns the stored or computed input hash for a proposal.
	 *
	 * @param array<string,mixed> $proposal Proposal row.
	 * @return string
	 */
	private function proposal_input_hash( array $proposal ): string {
		$caller     = is_array( $proposal['caller'] ?? null ) ? $proposal['caller'] : array();
		$guardrails = is_array( $caller['core_guardrails'] ?? null ) ? $caller['core_guardrails'] : array();
		$stored     = sanitize_text_field( (string) ( $guardrails['input_hash'] ?? '' ) );

		return '' !== $stored ? $stored : $this->stable_input_hash( (string) ( $proposal['ability_id'] ?? '' ), is_array( $proposal['input'] ?? null ) ? $proposal['input'] : array() );
	}

	/**
	 * Returns a stable hash for target ability input after persistence-equivalent sanitization.
	 *
	 * @param string              $ability_id Target ability id.
	 * @param array<string,mixed> $input Proposal input.
	 * @return string
	 */
	private function stable_input_hash( string $ability_id, array $input ): string {
		$json = wp_json_encode( $this->normalize_payload_for_hash( $this->proposals->sanitize_input_for_ability( $ability_id, $input ) ) );

		return hash( 'sha256', is_string( $json ) ? $json : '' );
	}

	/**
	 * Returns a stable hash for a structured payload.
	 *
	 * @param mixed $payload Payload.
	 * @return string
	 */
	private function stable_payload_hash( $payload ): string {
		$json = wp_json_encode( $this->normalize_payload_for_hash( $this->sanitize_payload_for_hash( $payload ) ) );

		return hash( 'sha256', is_string( $json ) ? $json : '' );
	}

	/**
	 * Maps Adapter execution status to Core proposal terminal status.
	 *
	 * @param string $execution_status Adapter execution status.
	 * @return string Core proposal status or empty string when unsupported.
	 */
	private function proposal_status_for_execution_result( string $execution_status ): string {
		if ( in_array( $execution_status, array( 'succeeded', 'success', 'executed' ), true ) ) {
			return Proposal_Repository::STATUS_EXECUTED;
		}

		if ( in_array( $execution_status, array( 'failed', 'failure', 'error' ), true ) ) {
			return Proposal_Repository::STATUS_EXECUTION_FAILED;
		}

		return '';
	}

	/**
	 * Returns the matching status for an issued Core preflight handoff.
	 *
	 * @param string $proposal_id Proposal id.
	 * @param string $approved_input_hash Approved input hash.
	 * @param string $correlation_id Preflight correlation id.
	 * @return string|WP_Error Matching status: matched, expired, or missing.
	 */
	private function preflight_handoff_status( string $proposal_id, string $approved_input_hash, string $correlation_id ) {
		$events = $this->audit->list_filtered_checked(
			array(
				'proposal_id'    => $proposal_id,
				'event_name'     => 'commit.preflighted',
				'correlation_id' => $correlation_id,
				'limit'          => 1,
			)
		);
		if ( is_wp_error( $events ) ) {
			return $events;
		}

		foreach ( $events as $event ) {
			$metadata = is_array( $event['metadata'] ?? null ) ? $event['metadata'] : array();
			if (
				$approved_input_hash === sanitize_text_field( (string) ( $metadata['approved_input_hash'] ?? '' ) )
				&& $correlation_id === sanitize_text_field( (string) ( $metadata['correlation_id'] ?? '' ) )
			) {
				return $this->is_preflight_handoff_expired( $metadata ) ? 'expired' : 'matched';
			}
		}

		return 'missing';
	}

	/**
	 * Returns whether a preflight handoff is expired or lacks a valid TTL.
	 *
	 * @param array<string,mixed> $metadata Preflight audit metadata.
	 * @return bool
	 */
	private function is_preflight_handoff_expired( array $metadata ): bool {
		$expires_at = sanitize_text_field( (string) ( $metadata['expires_at'] ?? '' ) );
		$expires    = '' === $expires_at ? false : strtotime( $expires_at );

		return false === $expires || $expires <= time();
	}

	/**
	 * Gates approval of illegal_content_no_backup flagged media removal on the
	 * recorded no-backup attestation.
	 *
	 * Intake already rejects plans without the attestation, so this is
	 * defense in depth for records that reached the pending queue another
	 * way.
	 *
	 * @param array<string,mixed> $proposal Existing proposal row.
	 * @return WP_Error|null Error when approval must stay blocked.
	 */
	private function flagged_media_attestation_gate( array $proposal ) {
		if ( ! Plan_Contract_Validator::is_flagged_media_removal_proposal( $proposal ) ) {
			return null;
		}

		$branch     = Plan_Contract_Validator::flagged_media_removal_branch( $proposal );
		if ( Plan_Contract_Validator::DELETION_POLICY_BRANCH_ILLEGAL_NO_BACKUP !== $branch ) {
			return null;
		}

		$context     = Plan_Contract_Validator::flagged_media_removal_context( $proposal );
		$attestation = is_array( $context['no_backup_attestation'] ?? null ) ? $context['no_backup_attestation'] : array();
		$confirmed   = true === ( $attestation['confirmed'] ?? null );
		$statement   = is_string( $attestation['statement'] ?? null ) ? trim( $attestation['statement'] ) : '';
		if ( $confirmed && '' !== $statement ) {
			return null;
		}

		return new WP_Error(
			'npcink_governance_core_flagged_media_attestation_required',
			__( 'illegal_content_no_backup flagged media removal needs the recorded no-backup attestation before approval.', 'npcink-governance-core' ),
			array(
				'status'                => 409,
				'deletion_policy_branch' => $branch,
			)
		);
	}

	/**
	 * Builds public-safe audit metadata for execution result records.
	 *
	 * @param array<string,mixed> $proposal Proposal row after status update.
	 * @param array<string,mixed> $metadata Raw request metadata.
	 * @param string              $previous_status Previous proposal status.
	 * @param string              $target_status New proposal status.
	 * @return array<string,mixed>
	 */
	private function execution_result_audit_metadata( array $proposal, array $metadata, string $previous_status, string $target_status ): array {
		$audit_metadata = array(
			'ability_id'            => sanitize_text_field( (string) ( $proposal['ability_id'] ?? '' ) ),
			'status'                => $target_status,
			'previous_status'       => sanitize_key( $previous_status ),
			'execution_status'      => sanitize_key( (string) ( $metadata['execution_status'] ?? $metadata['status'] ?? '' ) ),
			'correlation_id'        => sanitize_text_field( (string) ( $metadata['correlation_id'] ?? '' ) ),
			'approved_input_hash'   => sanitize_text_field( (string) ( $metadata['approved_input_hash'] ?? '' ) ),
			'adapter_request_id'    => sanitize_text_field( (string) ( $metadata['adapter_request_id'] ?? '' ) ),
			'execution_mode'        => sanitize_key( (string) ( $metadata['execution_mode'] ?? '' ) ),
			'execution_surface'     => 'wp_abilities_rest',
			'executed_count'        => absint( $metadata['executed_count'] ?? 0 ),
			'failed_count'          => absint( $metadata['failed_count'] ?? 0 ),
			'error_code'            => sanitize_key( (string) ( $metadata['error_code'] ?? '' ) ),
			'commit_execution'      => false,
			'core_proxy_execute'    => false,
			'write_execution_owner' => 'adapter_after_core_preflight',
		);

		if ( Plan_Contract_Validator::is_flagged_media_removal_proposal( $proposal ) ) {
			$audit_metadata['flagged_media_removal'] = $this->flagged_media_execution_audit_description( $proposal, $metadata );
		}

		return $audit_metadata;
	}

	/**
	 * Builds the deletion-description audit block for executed flagged media removal.
	 *
	 * @param array<string,mixed> $proposal Proposal row.
	 * @param array<string,mixed> $metadata Execution result metadata.
	 * @return array<string,mixed>
	 */
	private function flagged_media_execution_audit_description( array $proposal, array $metadata ): array {
		$context = Plan_Contract_Validator::flagged_media_removal_context( $proposal );
		$branch  = Plan_Contract_Validator::flagged_media_removal_branch( $proposal );

		$description = array(
			'attachment_id'          => absint( $context['attachment_id'] ?? 0 ),
			'deletion_policy_branch' => $branch,
			'reason'                 => sanitize_textarea_field( (string) ( $context['reason'] ?? '' ) ),
		);

		if ( Plan_Contract_Validator::DELETION_POLICY_BRANCH_GOVERNED_WITH_BACKUP === $branch ) {
			$description['backup_evidence_present'] = isset( $context['backup_evidence'] );
		} elseif ( Plan_Contract_Validator::DELETION_POLICY_BRANCH_ILLEGAL_NO_BACKUP === $branch ) {
			$reported = $metadata['no_backup_artifacts_created'] ?? null;
			if ( is_bool( $reported ) ) {
				$description['no_backup_artifacts_created'] = $reported;
			}
		}

		return $description;
	}

	/**
	 * Normalizes array key order before hashing.
	 *
	 * @param mixed $value Value.
	 * @return mixed
	 */
	private function normalize_payload_for_hash( $value ) {
		if ( ! is_array( $value ) ) {
			return $value;
		}

		$normalized = array();
		foreach ( $value as $key => $item ) {
			$normalized[ $key ] = $this->normalize_payload_for_hash( $item );
		}
		ksort( $normalized );

		return $normalized;
	}

	/**
	 * Sanitizes structured payloads before hashing.
	 *
	 * @param mixed $value Value.
	 * @return mixed
	 */
	private function sanitize_payload_for_hash( $value ) {
		if ( is_array( $value ) ) {
			$clean = array();
			foreach ( $value as $key => $item ) {
				$clean[ sanitize_key( (string) $key ) ] = $this->sanitize_payload_for_hash( $item );
			}
			return $clean;
		}

		if ( is_string( $value ) ) {
			return sanitize_textarea_field( $value );
		}

		if ( is_bool( $value ) || is_int( $value ) || is_float( $value ) || null === $value ) {
			return $value;
		}

		return sanitize_text_field( (string) $value );
	}

	/**
	 * Returns whether a proposal is pending and past the TTL.
	 *
	 * @param array<string,mixed> $proposal Proposal row.
	 * @return bool
	 */
	public function is_stale_pending( array $proposal ): bool {
		if ( Proposal_Repository::STATUS_PENDING !== (string) ( $proposal['status'] ?? '' ) ) {
			return false;
		}

		$created_at = strtotime( (string) ( $proposal['created_at'] ?? '' ) );
		return false !== $created_at && $created_at < ( time() - self::PENDING_TTL_SECONDS );
	}

	/**
	 * Returns the pending proposal TTL in seconds.
	 *
	 * @return int
	 */
	public function pending_ttl_seconds(): int {
		return self::PENDING_TTL_SECONDS;
	}

	/**
	 * Deletes a proposal row created inside a failed multi-record intake.
	 *
	 * @param string $proposal_id Proposal id.
	 * @return bool
	 */
	public function delete_created_proposal( string $proposal_id ): bool {
		return $this->proposals->delete_by_proposal_id( $proposal_id );
	}

	/**
	 * Records proposal list access.
	 *
	 * @param int $count Returned row count.
	 * @return void
	 */
	public function record_listed( int $count ): void {
		$this->audit->record(
			'proposal.listed',
			array(
				'count' => max( 0, $count ),
			)
		);
	}

	/**
	 * Records proposal detail access.
	 *
	 * @param array<string,mixed> $proposal Proposal row.
	 * @return void
	 */
	public function record_viewed( array $proposal ): void {
		$this->audit->record(
			'proposal.viewed',
			array(
				'ability_id' => (string) ( $proposal['ability_id'] ?? '' ),
				'status'     => (string) ( $proposal['status'] ?? '' ),
			),
			(string) ( $proposal['proposal_id'] ?? '' )
		);
	}

	/**
	 * Returns proposal audit timeline.
	 *
	 * The newest events come first so approval, preflight, and execution
	 * evidence survives the bounded window on busy proposals.
	 *
	 * @param string $proposal_id Proposal id.
	 * @return array<int,array<string,mixed>>
	 */
	public function audit_timeline( string $proposal_id ): array {
		return $this->audit->list_filtered(
			array(
				'proposal_id' => sanitize_text_field( $proposal_id ),
				'limit'       => 50,
				'order'       => 'desc',
			)
		);
	}

	/**
	 * Returns the total audit event count for one proposal.
	 *
	 * Lets consumers detect that the bounded timeline is truncated instead of
	 * silently missing evidence.
	 *
	 * @param string $proposal_id Proposal id.
	 * @return int
	 */
	public function audit_timeline_total( string $proposal_id ): int {
		return $this->audit->count_filtered(
			array( 'proposal_id' => sanitize_text_field( $proposal_id ) )
		);
	}

	/**
	 * Returns the earliest pending-quota release time from pending summaries.
	 *
	 * The pending quota frees when a pending proposal is decided or expires;
	 * the oldest pending row bounds the worst-case wait, so the 429 can point
	 * the consumer at a concrete time instead of an opaque quota.
	 *
	 * @param array<int,array<string,mixed>> $pending Pending proposal summaries.
	 * @return string ISO8601 timestamp, or an empty string when unknown.
	 */
	private function earliest_pending_expires_at( array $pending ): string {
		$oldest = 0;
		foreach ( $pending as $row ) {
			$created_at = strtotime( (string) ( $row['created_at'] ?? '' ) );
			if ( false !== $created_at && ( 0 === $oldest || $created_at < $oldest ) ) {
				$oldest = $created_at;
			}
		}

		return 0 === $oldest ? '' : gmdate( 'c', $oldest + self::PENDING_TTL_SECONDS );
	}

	/**
	 * Returns the shared not-found error.
	 *
	 * @return WP_Error
	 */
	public function not_found_error(): WP_Error {
		return new WP_Error(
			'npcink_governance_core_proposal_not_found',
			__( 'Proposal was not found.', 'npcink-governance-core' ),
			array( 'status' => 404 )
		);
	}

	/**
	 * Transitions a proposal status and records audit.
	 *
	 * @param string              $proposal_id Proposal id.
	 * @param string              $status New status.
	 * @param string              $event_name Audit event.
	 * @param array<string,mixed> $metadata Decision metadata.
	 * @param int                 $reviewed_article_id Article checked in the Core admin form, or zero.
	 * @param string              $article_review_nonce Nonce tied to the article displayed for review.
	 * @return array<string,mixed>|WP_Error
	 */
	private function transition( string $proposal_id, string $status, string $event_name, array $metadata, int $reviewed_article_id = 0, string $article_review_nonce = '' ) {
		$proposal_id = sanitize_text_field( $proposal_id );
		$existing    = $this->proposals->find( $proposal_id );

		if ( null === $existing ) {
			return $this->not_found_error();
		}

		if ( $this->is_stale_pending( $existing ) ) {
			$this->expire_one( $existing, 'decision_attempt_after_ttl' );
			return new WP_Error(
				'npcink_governance_core_proposal_expired',
				__( 'Proposal expired before a decision was made.', 'npcink-governance-core' ),
				array( 'status' => 409 )
			);
		}

		if ( 'pending' !== (string) ( $existing['status'] ?? '' ) ) {
			return new WP_Error(
				'npcink_governance_core_proposal_already_decided',
				__( 'Only pending proposals can be approved or rejected.', 'npcink-governance-core' ),
				array(
					'status'          => 409,
					'proposal_status' => (string) ( $existing['status'] ?? '' ),
				)
			);
		}

		if ( 'approved' === $status ) {
			$ability_id = (string) ( $existing['ability_id'] ?? '' );
			$input      = is_array( $existing['input'] ?? null ) ? $existing['input'] : array();
			$article_rejection = Article_Trash_Policy::rejection( $ability_id, $input );
			if ( null !== $article_rejection ) {
				return $article_rejection;
			}
			if ( Article_Trash_Policy::TRASH === $ability_id ) {
				if ( $reviewed_article_id !== $input['post_id'] || ! Article_Trash_Policy::has_approval_actor() ) {
					return new WP_Error( 'npcink_governance_core_article_trash_manual_approval_required', __( 'A WordPress administrator must review this article trash proposal.', 'npcink-governance-core' ), array( 'status' => 403 ) );
				}
				$article = Article_Trash_Policy::target( $reviewed_article_id );
				if ( null === $article ) {
					return new WP_Error( 'npcink_governance_core_article_trash_target_unavailable', __( 'The article is no longer available for this action.', 'npcink-governance-core' ), array( 'status' => 403 ) );
				}
				if ( ! wp_verify_nonce( $article_review_nonce, Article_Trash_Policy::review_nonce_action( $proposal_id, $article ) ) ) {
					return new WP_Error( 'npcink_governance_core_article_trash_manual_approval_required', __( 'Refresh the review and select the current article before approving.', 'npcink-governance-core' ), array( 'status' => 403 ) );
				}
				$metadata['article_trash_post_id'] = $input['post_id'];
			}
			$attestation_error = $this->flagged_media_attestation_gate( $existing );
			if ( null !== $attestation_error ) {
				return $attestation_error;
			}
		}

		$proposal = $this->proposals->update_status_when( $proposal_id, Proposal_Repository::STATUS_PENDING, $status );
		if ( null === $proposal ) {
			return $this->transition_failed_error();
		}

		$event_id = $this->audit->record(
			$event_name,
			array_merge(
				array(
					'ability_id' => $proposal['ability_id'],
					'status'     => $proposal['status'],
				),
				$metadata
			),
			$proposal_id
		);

		if ( '' === $event_id ) {
			$this->proposals->update_status_when( $proposal_id, $status, (string) $existing['status'] );
			return $this->audit_failed_error( 'npcink_governance_core_proposal_decision_audit_failed' );
		}

		return $proposal;
	}

	/**
	 * Expires one pending proposal and records audit.
	 *
	 * @param array<string,mixed> $proposal Existing proposal row.
	 * @param string              $reason Expiration reason.
	 * @return bool Whether expiration succeeded.
	 */
	private function expire_one( array $proposal, string $reason ): bool {
		$proposal_id = sanitize_text_field( (string) ( $proposal['proposal_id'] ?? '' ) );
		if ( '' === $proposal_id || Proposal_Repository::STATUS_PENDING !== (string) ( $proposal['status'] ?? '' ) ) {
			return false;
		}

		$expired = $this->proposals->update_status_when( $proposal_id, Proposal_Repository::STATUS_PENDING, Proposal_Repository::STATUS_EXPIRED );
		if ( null === $expired ) {
			return false;
		}

		$event_id = $this->audit->record(
			'proposal.expired',
			array(
				'ability_id'             => (string) $expired['ability_id'],
				'status'                 => (string) $expired['status'],
				'previous_status'        => Proposal_Repository::STATUS_PENDING,
				'expired_after_seconds'  => self::PENDING_TTL_SECONDS,
				'expiration_reason'      => sanitize_key( $reason ),
			),
			$proposal_id
		);

		if ( '' === $event_id ) {
			$this->proposals->update_status_when( $proposal_id, Proposal_Repository::STATUS_EXPIRED, Proposal_Repository::STATUS_PENDING );
			return false;
		}

		return true;
	}

	/**
	 * Returns transition failed error.
	 *
	 * @return WP_Error
	 */
	private function transition_failed_error(): WP_Error {
		return new WP_Error(
			'npcink_governance_core_proposal_transition_failed',
			__( 'Proposal status could not be updated.', 'npcink-governance-core' ),
			array( 'status' => 500 )
		);
	}

	/**
	 * Returns audit persistence error.
	 *
	 * @param string $code Stable error code.
	 * @return WP_Error
	 */
	private function audit_failed_error( string $code ): WP_Error {
		return new WP_Error(
			$code,
			__( 'Proposal lifecycle could not be audited.', 'npcink-governance-core' ),
			array( 'status' => 500 )
		);
	}
}
