<?php
/**
 * Proposals REST controller.
 *
 * @package NpcinkGovernanceCore
 */

namespace Npcink\GovernanceCore\Rest;

use Npcink\GovernanceCore\Governance\Commit_Preflight_Service;
use Npcink\GovernanceCore\Governance\Plan_Proposal_Service;
use Npcink\GovernanceCore\Governance\Proposal_Repository;
use Npcink\GovernanceCore\Governance\Proposal_Service;
use Npcink\GovernanceCore\Observability;
use Npcink\GovernanceCore\Security\App_Authenticator;
use WP_REST_Request;
use WP_REST_Response;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Exposes proposal records.
 */
final class Proposals_Controller {
	const NAMESPACE = 'npcink-governance-core/v1';

	/**
	 * Proposal row timestamp fields normalized to ISO8601 in REST responses.
	 *
	 * @var array<int,string>
	 */
	const PROPOSAL_TIMESTAMP_FIELDS = array( 'created_at', 'updated_at' );

	/**
	 * Proposal service.
	 *
	 * @var Proposal_Service
	 */
	private $service;

	/**
	 * Proposal repository.
	 *
	 * @var Proposal_Repository
	 */
	private $repository;

	/**
	 * Commit preflight service.
	 *
	 * @var Commit_Preflight_Service
	 */
	private $preflight;

	/**
	 * Plan-to-proposal service.
	 *
	 * @var Plan_Proposal_Service
	 */
	private $plan_proposals;

	/**
	 * Authenticator.
	 *
	 * @var App_Authenticator
	 */
	private $auth;

	/**
	 * Constructor.
	 *
	 * @param Proposal_Service          $service Proposal service.
	 * @param Proposal_Repository       $repository Proposal repository.
	 * @param Commit_Preflight_Service $preflight Commit preflight service.
	 * @param Plan_Proposal_Service    $plan_proposals Plan-to-proposal service.
	 * @param App_Authenticator        $auth Authenticator.
	 */
	public function __construct(
		Proposal_Service $service,
		Proposal_Repository $repository,
		Commit_Preflight_Service $preflight,
		Plan_Proposal_Service $plan_proposals,
		App_Authenticator $auth
	) {
		$this->service        = $service;
		$this->repository     = $repository;
		$this->preflight      = $preflight;
		$this->plan_proposals = $plan_proposals;
		$this->auth           = $auth;
	}

	/**
	 * Registers routes.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/proposals',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'list_proposals' ),
					'permission_callback' => array( $this->auth, 'can_read_proposals' ),
					'args'                => array(
						'limit' => array(
							'type'              => 'integer',
							'default'           => 50,
							'sanitize_callback' => 'absint',
						),
						'offset' => array(
							'type'              => 'integer',
							'default'           => 0,
							'sanitize_callback' => 'absint',
						),
						'status' => array(
							'type'              => 'string',
							'default'           => '',
							'enum'              => array_merge( array( '' ), $this->repository->allowed_statuses() ),
							'sanitize_callback' => 'sanitize_key',
						),
						'include_payload' => array(
							'type'              => 'boolean',
							'default'           => false,
							'sanitize_callback' => 'rest_sanitize_boolean',
						),
					),
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'create_proposal' ),
					'permission_callback' => array( $this->auth, 'can_create_proposals' ),
					'args'                => array(
						'ability_id' => array(
							'type'              => 'string',
							'required'          => true,
							'sanitize_callback' => 'sanitize_text_field',
						),
						'title'      => array(
							'type'              => 'string',
							'default'           => '',
							'sanitize_callback' => 'sanitize_text_field',
						),
						'summary'    => array(
							'type'              => 'string',
							'default'           => '',
							'sanitize_callback' => 'sanitize_textarea_field',
						),
						'input'      => array(
							'type'    => 'object',
							'default' => array(),
						),
						'preview'    => array(
							'type'    => 'object',
							'default' => array(),
						),
						'caller'     => array(
							'type'    => 'object',
							'default' => array(),
						),
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/proposals/from-plan',
			array(
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'create_proposals_from_plan' ),
					'permission_callback' => array( $this->auth, 'can_create_proposals' ),
					'args'                => array(
						'plan_ability_id' => array(
							'type'              => 'string',
							'required'          => true,
							'sanitize_callback' => 'sanitize_text_field',
						),
						'plan'            => array(
							'type'     => 'object',
							'required' => true,
						),
						'plan_input'      => array(
							'type'    => 'object',
							'default' => array(),
						),
						'caller'          => array(
							'type'    => 'object',
							'default' => array(),
						),
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/proposals/(?P<proposal_id>[A-Za-z0-9_-]+)/approve',
			array(
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'approve_proposal' ),
					'permission_callback' => array( $this->auth, 'can_approve_proposals' ),
					'args'                => array(
						'proposal_id' => array(
							'type'              => 'string',
							'required'          => true,
							'sanitize_callback' => 'sanitize_text_field',
						),
						'note'        => array(
							'type'              => 'string',
							'default'           => '',
							'sanitize_callback' => 'sanitize_textarea_field',
						),
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/proposals/(?P<proposal_id>[A-Za-z0-9_-]+)/reject',
			array(
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'reject_proposal' ),
					'permission_callback' => array( $this->auth, 'can_reject_proposals' ),
					'args'                => array(
						'proposal_id' => array(
							'type'              => 'string',
							'required'          => true,
							'sanitize_callback' => 'sanitize_text_field',
						),
						'note'        => array(
							'type'              => 'string',
							'default'           => '',
							'sanitize_callback' => 'sanitize_textarea_field',
						),
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/proposals/(?P<proposal_id>[A-Za-z0-9_-]+)',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'get_proposal' ),
					'permission_callback' => array( $this->auth, 'can_read_proposals' ),
					'args'                => array(
						'proposal_id' => array(
							'type'              => 'string',
							'required'          => true,
							'sanitize_callback' => 'sanitize_text_field',
						),
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/proposals/(?P<proposal_id>[A-Za-z0-9_-]+)/commit-preflight',
			array(
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'commit_preflight' ),
					'permission_callback' => array( $this->auth, 'can_commit_preflight' ),
					'args'                => array(
						'proposal_id' => array(
							'type'              => 'string',
							'required'          => true,
							'sanitize_callback' => 'sanitize_text_field',
						),
						'verification_reads' => array(
							'type'     => 'array',
							'required' => false,
							'items'    => array(
								'type'       => 'object',
								'properties' => array(
									'ability_id' => array( 'type' => 'string' ),
									'input'      => array( 'type' => 'object' ),
								),
							),
						),
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/proposals/(?P<proposal_id>[A-Za-z0-9_-]+)/record-execution',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'get_execution_receipt' ),
					'permission_callback' => array( $this->auth, 'can_read_proposals' ),
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'record_execution' ),
					'permission_callback' => array( $this->auth, 'can_record_execution' ),
					'args'                => array(
						'proposal_id' => array(
							'type'              => 'string',
							'required'          => true,
							'sanitize_callback' => 'sanitize_text_field',
						),
						'execution_status' => array(
							'type'              => 'string',
							'required'          => true,
							'sanitize_callback' => 'sanitize_key',
						),
						'record_phase' => array(
							'type'              => 'string',
							'required'          => false,
							'default'           => 'final',
							'enum'              => array( 'final', 'provisional' ),
							'sanitize_callback' => 'sanitize_key',
						),
						'actions' => array(
							'type'     => 'array',
							'required' => false,
							'items'    => array(
								'type'       => 'object',
								'properties' => array(
									'ability_id' => array( 'type' => 'string' ),
									'input'      => array( 'type' => 'object' ),
									'result'     => array( 'type' => 'object' ),
								),
							),
						),
						'correlation_id' => array(
							'type'              => 'string',
							'required'          => true,
							'sanitize_callback' => 'sanitize_text_field',
						),
						'approved_input_hash' => array(
							'type'              => 'string',
							'required'          => true,
							'sanitize_callback' => 'sanitize_text_field',
						),
						'adapter_request_id' => array(
							'type'              => 'string',
							'default'           => '',
							'sanitize_callback' => 'sanitize_text_field',
						),
						'execution_mode' => array(
							'type'              => 'string',
							'default'           => '',
							'sanitize_callback' => 'sanitize_key',
						),
						'executed_count' => array(
							'type'              => 'integer',
							'default'           => 0,
							'sanitize_callback' => 'absint',
						),
						'failed_count' => array(
							'type'              => 'integer',
							'default'           => 0,
							'sanitize_callback' => 'absint',
						),
						'error_code' => array(
							'type'              => 'string',
							'default'           => '',
							'sanitize_callback' => 'sanitize_key',
						),
					),
				),
			)
		);
	}

	/**
	 * Lists proposals.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function list_proposals( WP_REST_Request $request ): WP_REST_Response {
		$this->service->expire_stale_pending();
		$limit           = max( 1, min( 200, (int) $request->get_param( 'limit' ) ) );
		$offset          = max( 0, (int) $request->get_param( 'offset' ) );
		$status          = sanitize_key( (string) $request->get_param( 'status' ) );
		$include_payload = (bool) $request->get_param( 'include_payload' );
		$items           = $include_payload
			? $this->repository->list_recent( $limit, $status, $offset )
			: $this->repository->list_recent_summaries( $limit, $status, $offset );
		$items           = Rest_Format::rows( $items, self::PROPOSAL_TIMESTAMP_FIELDS );
		$total           = '' !== $status ? $this->repository->count_by_statuses( array( $status ) ) : $this->repository->count_all();
		$this->service->record_listed( count( $items ) );

		$response = new WP_REST_Response(
			array(
				'items' => $items,
				'meta'  => array(
					'limit'            => $limit,
					'offset'           => $offset,
					'status'           => $status,
					'payload_included' => $include_payload,
					'total'            => $total,
				),
			),
			200
		);
		$response->header( 'X-WP-Total', (string) $total );

		return $response;
	}

	/**
	 * Gets one proposal.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|\WP_Error
	 */
	public function get_proposal( WP_REST_Request $request ) {
		$this->service->expire_stale_pending();
		$proposal_id = (string) $request->get_param( 'proposal_id' );
		$proposal    = $this->repository->find( $proposal_id );

		if ( null === $proposal ) {
			return $this->service->not_found_error();
		}

		$this->service->record_viewed( $proposal );
		$proposal['audit_timeline']       = Rest_Format::rows( $this->service->audit_timeline( $proposal_id ), array( 'created_at' ) );
		$proposal['audit_timeline_total'] = $this->service->audit_timeline_total( $proposal_id );
		$proposal                         = Rest_Format::row( $proposal, self::PROPOSAL_TIMESTAMP_FIELDS );

		return new WP_REST_Response( $proposal, 200 );
	}

	/**
	 * Creates proposal.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|\WP_Error
	 */
	public function create_proposal( WP_REST_Request $request ) {
		$started = microtime( true );
		$result = $this->service->create(
			array(
				'ability_id' => $request->get_param( 'ability_id' ),
				'title'      => $request->get_param( 'title' ),
				'summary'    => $request->get_param( 'summary' ),
				'input'      => $request->get_param( 'input' ),
				'preview'    => $request->get_param( 'preview' ),
				'caller'     => $request->get_param( 'caller' ),
			)
		);

		if ( is_wp_error( $result ) ) {
			$this->emit_operation_event( 'core.proposal.create', $started, $result, array( 'ability_id' => (string) $request->get_param( 'ability_id' ) ) );
			return $result;
		}

		$this->emit_operation_event(
			'core.proposal.create',
			$started,
			null,
			array(
				'ability_id'   => (string) ( $result['ability_id'] ?? $request->get_param( 'ability_id' ) ),
				'proposal_id'  => (string) ( $result['proposal_id'] ?? '' ),
				'deduplicated' => ! empty( $result['deduplicated'] ),
			)
		);

		return new WP_REST_Response( Rest_Format::row( $result, self::PROPOSAL_TIMESTAMP_FIELDS ), ! empty( $result['deduplicated'] ) ? 200 : 201 );
	}

	/**
	 * Creates proposals from a read-only plan output.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|\WP_Error
	 */
	public function create_proposals_from_plan( WP_REST_Request $request ) {
		$started = microtime( true );
		$result = $this->plan_proposals->create_from_plan(
			(string) $request->get_param( 'plan_ability_id' ),
			is_array( $request->get_param( 'plan' ) ) ? $request->get_param( 'plan' ) : array(),
			is_array( $request->get_param( 'plan_input' ) ) ? $request->get_param( 'plan_input' ) : array(),
			is_array( $request->get_param( 'caller' ) ) ? $request->get_param( 'caller' ) : array()
		);

		if ( is_wp_error( $result ) ) {
			$this->emit_operation_event( 'core.proposal.plan_ingest', $started, $result, array( 'ability_id' => (string) $request->get_param( 'plan_ability_id' ) ) );
			return $result;
		}

		$created_count  = is_array( $result['proposals'] ?? null ) ? count( $result['proposals'] ) : 0;
		$blocked_count  = is_array( $result['blocked_items'] ?? null ) ? count( $result['blocked_items'] ) : 0;

		$this->emit_operation_event(
			'core.proposal.plan_ingest',
			$started,
			null,
			array(
				'ability_id'     => (string) $request->get_param( 'plan_ability_id' ),
				'proposal_count' => $created_count,
				'blocked_count'  => $blocked_count,
			)
		);

		// 201 would claim resource creation; when every action was blocked
		// the body carries only blocked/needs-input details, so the intake
		// succeeds without creating anything and reports 200.
		$status = ( 0 === $created_count ) ? 200 : 201;

		if ( is_array( $result['proposals'] ?? null ) ) {
			$result['proposals'] = Rest_Format::rows( $result['proposals'], self::PROPOSAL_TIMESTAMP_FIELDS );
		}

		return new WP_REST_Response( $result, $status );
	}

	/**
	 * Approves proposal.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|\WP_Error
	 */
	public function approve_proposal( WP_REST_Request $request ) {
		$started = microtime( true );
		$result = $this->service->approve(
			(string) $request->get_param( 'proposal_id' ),
			array(
				'note' => (string) $request->get_param( 'note' ),
			)
		);

		if ( is_wp_error( $result ) ) {
			$this->emit_operation_event( 'core.proposal.approve', $started, $result, array( 'proposal_id' => (string) $request->get_param( 'proposal_id' ) ) );
			return $result;
		}

		$this->emit_operation_event(
			'core.proposal.approve',
			$started,
			null,
			array(
				'proposal_id' => (string) ( $result['proposal_id'] ?? $request->get_param( 'proposal_id' ) ),
				'ability_id'  => (string) ( $result['ability_id'] ?? '' ),
			)
		);

		return new WP_REST_Response( Rest_Format::row( $result, self::PROPOSAL_TIMESTAMP_FIELDS ), 200 );
	}

	/**
	 * Rejects proposal.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|\WP_Error
	 */
	public function reject_proposal( WP_REST_Request $request ) {
		$started = microtime( true );
		$result = $this->service->reject(
			(string) $request->get_param( 'proposal_id' ),
			array(
				'note' => (string) $request->get_param( 'note' ),
			)
		);

		if ( is_wp_error( $result ) ) {
			$this->emit_operation_event( 'core.proposal.reject', $started, $result, array( 'proposal_id' => (string) $request->get_param( 'proposal_id' ) ) );
			return $result;
		}

		$this->emit_operation_event(
			'core.proposal.reject',
			$started,
			null,
			array(
				'proposal_id' => (string) ( $result['proposal_id'] ?? $request->get_param( 'proposal_id' ) ),
				'ability_id'  => (string) ( $result['ability_id'] ?? '' ),
			)
		);

		return new WP_REST_Response( Rest_Format::row( $result, self::PROPOSAL_TIMESTAMP_FIELDS ), 200 );
	}

	/**
	 * Runs commit preflight.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|\WP_Error
	 */
	public function commit_preflight( WP_REST_Request $request ) {
		$started = microtime( true );
		$result = $this->preflight->preflight(
			(string) $request->get_param( 'proposal_id' ),
			$request->get_params()
		);

		if ( is_wp_error( $result ) ) {
			$this->emit_operation_event( 'core.commit.preflight', $started, $result, array( 'proposal_id' => (string) $request->get_param( 'proposal_id' ) ) );
			return $result;
		}

		$this->emit_operation_event(
			'core.commit.preflight',
			$started,
			null,
			array(
				'proposal_id'    => (string) ( $result['proposal_id'] ?? $request->get_param( 'proposal_id' ) ),
				'ability_id'     => (string) ( $result['proposal']['ability_id'] ?? '' ),
				'correlation_id' => (string) ( $result['correlation_id'] ?? '' ),
			)
		);

		if ( is_array( $result['proposal'] ?? null ) ) {
			$result['proposal'] = Rest_Format::row( $result['proposal'], self::PROPOSAL_TIMESTAMP_FIELDS );
		}
		if ( is_array( $result['approval_context'] ?? null ) && isset( $result['approval_context']['approval_updated_at'] ) ) {
			$result['approval_context']['approval_updated_at'] = Rest_Format::iso8601( (string) $result['approval_context']['approval_updated_at'] );
		}

		return new WP_REST_Response( $result, 200 );
	}

	/**
	 * Reads receipt evidence without accepting execution metadata.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|\WP_Error
	 */
	public function get_execution_receipt( WP_REST_Request $request ) {
		$result = $this->service->execution_receipt( (string) $request->get_url_params()['proposal_id'] );
		return is_wp_error( $result ) ? $result : new WP_REST_Response( $result, 200 );
	}

	/**
	 * Records Adapter execution result after Core commit preflight.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|\WP_Error
	 */
	public function record_execution( WP_REST_Request $request ) {
		$started = microtime( true );
		if ( 'provisional' === sanitize_key( (string) $request->get_param( 'record_phase' ) ) ) {
			$actions = $request->get_param( 'actions' );
			$result  = $this->service->record_provisional_execution(
				(string) $request->get_param( 'proposal_id' ),
				array(
					'correlation_id'      => $request->get_param( 'correlation_id' ),
					'approved_input_hash' => $request->get_param( 'approved_input_hash' ),
					'actions'             => is_array( $actions ) ? $actions : array(),
				),
				$this->preflight
			);

			if ( is_wp_error( $result ) ) {
				$this->emit_operation_event( 'core.proposal.record_execution_provisional', $started, $result, array( 'proposal_id' => (string) $request->get_param( 'proposal_id' ) ) );
				return $result;
			}

			$this->emit_operation_event(
				'core.proposal.record_execution_provisional',
				$started,
				null,
				array(
					'proposal_id' => (string) $request->get_param( 'proposal_id' ),
					'record_phase' => 'provisional',
				)
			);

			return new WP_REST_Response( $result, 200 );
		}
		$result  = $this->service->record_execution_result(
			(string) $request->get_param( 'proposal_id' ),
			array(
				'execution_status'    => $request->get_param( 'execution_status' ),
				'correlation_id'      => $request->get_param( 'correlation_id' ),
				'approved_input_hash' => $request->get_param( 'approved_input_hash' ),
				'adapter_request_id'  => $request->get_param( 'adapter_request_id' ),
				'execution_mode'      => $request->get_param( 'execution_mode' ),
				'executed_count'      => $request->get_param( 'executed_count' ),
				'failed_count'        => $request->get_param( 'failed_count' ),
				'error_code'          => $request->get_param( 'error_code' ),
			)
		);

		if ( is_wp_error( $result ) ) {
			$this->emit_operation_event( 'core.proposal.record_execution', $started, $result, array( 'proposal_id' => (string) $request->get_param( 'proposal_id' ) ) );
			return $result;
		}

		$this->emit_operation_event(
			'core.proposal.record_execution',
			$started,
			null,
			array(
				'proposal_id'    => (string) ( $result['proposal_id'] ?? $request->get_param( 'proposal_id' ) ),
				'ability_id'     => (string) ( $result['ability_id'] ?? '' ),
				'correlation_id' => (string) $request->get_param( 'correlation_id' ),
			)
		);

		return new WP_REST_Response( Rest_Format::row( $result, self::PROPOSAL_TIMESTAMP_FIELDS ), 200 );
	}

	/**
	 * Emits a metadata-only operation event.
	 *
	 * @param string          $event_kind Event kind.
	 * @param float           $started Start time.
	 * @param \WP_Error|null  $error Error result.
	 * @param array<string,mixed> $context Safe context fields.
	 * @return void
	 */
	private function emit_operation_event( string $event_kind, float $started, $error, array $context = array() ): void {
		$status = $this->operation_event_status( $event_kind, $error );
		$error_code = is_wp_error( $error ) ? (string) $error->get_error_code() : '';
		Observability::emit(
			$event_kind,
			array_merge(
				array(
					'status'     => $status,
					'event_id'   => $this->operation_event_id( $event_kind, $status, $error_code, $context ),
					'error_code' => $error_code,
					'latency_ms' => max( 0, (int) round( ( microtime( true ) - $started ) * 1000 ) ),
				),
				$context
			)
		);
	}

	/**
	 * Returns the observability status for one operation result.
	 *
	 * @param string         $event_kind Event kind.
	 * @param \WP_Error|null $error Error result.
	 * @return string
	 */
	private function operation_event_status( string $event_kind, $error ): string {
		if ( ! is_wp_error( $error ) ) {
			return 'ok';
		}

		if ( 'core.commit.preflight' !== $event_kind ) {
			return 'error';
		}

		$warning_codes = array(
			'npcink_governance_core_proposal_not_approved',
			'npcink_governance_core_proposal_items_blocked',
			'npcink_governance_core_commit_preflight_already_issued',
		);

		return in_array( (string) $error->get_error_code(), $warning_codes, true ) ? 'warning' : 'error';
	}

	/**
	 * Builds a stable metadata-only event id for operation dedupe.
	 *
	 * @param string              $event_kind Event kind.
	 * @param string              $status Event status.
	 * @param string              $error_code Error code, when present.
	 * @param array<string,mixed> $context Safe event context.
	 * @return string
	 */
	private function operation_event_id( string $event_kind, string $status, string $error_code, array $context ): string {
		$identity = array(
			'event_kind'     => $event_kind,
			'status'         => $status,
			'error_code'     => $error_code,
			'ability_id'     => (string) ( $context['ability_id'] ?? '' ),
			'proposal_id'    => (string) ( $context['proposal_id'] ?? '' ),
			'correlation_id' => (string) ( $context['correlation_id'] ?? '' ),
			'proposal_count' => (int) ( $context['proposal_count'] ?? 0 ),
			'blocked_count'  => (int) ( $context['blocked_count'] ?? 0 ),
			'deduplicated'   => ! empty( $context['deduplicated'] ),
		);
		$json     = function_exists( 'wp_json_encode' ) ? wp_json_encode( $identity ) : json_encode( $identity );
		$hash     = hash( 'sha256', is_string( $json ) ? $json : '' );
		$prefix   = sanitize_key( str_replace( '.', '_', $event_kind ) );

		return $prefix . '_' . substr( $hash, 0, 32 );
	}
}
