<?php
/**
 * Behavioral tests for the generic governance operation envelope contract.
 *
 * @package NpcinkGovernanceCore
 */

namespace NpcinkGovernanceCore\Tests\Unit;

use Npcink\GovernanceCore\Governance\Operation_Envelope;
use PHPUnit\Framework\TestCase;

/**
 * Tests the pure shape and lifecycle contract without WordPress I/O.
 */
final class OperationEnvelopeTest extends TestCase {
	/**
	 * Returns a valid write envelope and trusted Core context.
	 *
	 * @return array{request:array<string,mixed>,context:array<string,mixed>}
	 */
	private function write_case(): array {
		return array(
			'request' => array(
				'contract_version' => Operation_Envelope::CONTRACT_VERSION,
				'ability_id' => 'npcink-abilities-toolkit/update-media-details',
				'operation_kind' => 'write',
				'target' => array( 'type' => 'wordpress_attachment', 'id' => '123', 'version' => 'revision-4' ),
				'input' => array( 'attachment_id' => 123, 'alt_text' => 'Reviewed alt text' ),
				'preview' => array( 'before' => array( 'alt_text' => '' ), 'after' => array( 'alt_text' => 'Reviewed alt text' ) ),
				'evidence' => array( 'source' => 'toolkit-reviewed-preview' ),
				'idempotency_key' => 'media-alt-123-revision-4',
				'correlation_id' => 'corr:media-alt-123',
			),
			'context' => array(
				'capability' => array(
					'ability_id' => 'npcink-abilities-toolkit/update-media-details',
					'intake_status' => 'ready',
					'risk_level' => 'write',
					'governance_mode' => 'proposal_required',
				),
				'caller_binding' => array( 'auth_type' => 'app_key', 'app_id' => 'adapter', 'key_id' => 'key-1' ),
				'site_binding' => array( 'site_url' => 'https://example.test', 'home_url' => 'https://example.test', 'blog_id' => 1 ),
				'normalized_input' => array( 'alt_text' => 'Reviewed alt text', 'attachment_id' => 123 ),
			),
		);
	}

	public function testCandidateContainsCoreBindingsAndNoCallerAuthority(): void {
		$case = $this->write_case();
		$result = Operation_Envelope::candidate( $case['request'], $case['context'] );

		$this->assertIsArray( $result );
		$this->assertSame( Operation_Envelope::CONTRACT_VERSION, $result['contract_version'] );
		$this->assertSame( 'proposal_required', $result['approval_requirement'] );
		$this->assertSame( 'requested', $result['lifecycle_state'] );
		$this->assertMatchesRegularExpression( '/\A[a-f0-9]{64}\z/', $result['input_hash'] );
		$this->assertMatchesRegularExpression( '/\A[a-f0-9]{64}\z/', $result['target_binding_hash'] );
		$this->assertMatchesRegularExpression( '/\A[a-f0-9]{64}\z/', $result['site_binding_hash'] );
		$this->assertSame( 'adapter', $result['caller_binding']['app_id'] );
		$this->assertSame( 1, $result['site_binding']['blog_id'] );
	}

	public function testCallerCannotSelfReportApprovalOrRisk(): void {
		$case = $this->write_case();
		$case['request']['approved'] = true;
		$result = Operation_Envelope::candidate( $case['request'], $case['context'] );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'npcink_governance_core_operation_envelope_invalid_intent', $result->get_error_code() );
	}

	public function testCoreRejectsUnverifiedAbilityContext(): void {
		$case = $this->write_case();
		$case['context']['capability']['risk_level'] = 'destructive';
		$result = Operation_Envelope::candidate( $case['request'], $case['context'] );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'npcink_governance_core_operation_envelope_unverified_context', $result->get_error_code() );
	}

	public function testReadUsesSeparateAuthorizationRequirement(): void {
		$case = $this->write_case();
		$case['request']['ability_id'] = 'npcink-abilities-toolkit/get-post';
		$case['request']['operation_kind'] = 'read';
		$case['context']['capability'] = array(
			'ability_id' => 'npcink-abilities-toolkit/get-post',
			'intake_status' => 'ready',
			'risk_level' => 'read',
			'governance_mode' => 'core_read_authorization_required',
		);
		$result = Operation_Envelope::candidate( $case['request'], $case['context'] );

		$this->assertIsArray( $result );
		$this->assertSame( 'core_read_authorization_required', $result['approval_requirement'] );
	}

	public function testLifecycleDoesNotRetryUnknownOrTerminalStates(): void {
		$transitions = Operation_Envelope::transitions();
		$this->assertContains( 'handoff_issued', $transitions['approved'] );
		$this->assertContains( 'execution_unknown', $transitions['handoff_issued'] );
		$this->assertSame( array(), $transitions['execution_unknown'] );
		$this->assertSame( 'execution_unknown', Operation_Envelope::receipt_transition( 'confirmed_missing_late' ) );
		$this->assertNull( Operation_Envelope::receipt_transition( 'query_failed' ) );
	}
}
