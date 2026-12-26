<?php
/**
 * Behavioral tests for the generic governance operation envelope contract.
 *
 * @package NpcinkGovernanceCore
 */

namespace NpcinkGovernanceCore\Tests\Unit;

use Npcink\GovernanceCore\Governance\Operation_Envelope;
use PHPUnit\Framework\TestCase;

/** Tests the pure shape and lifecycle contract without WordPress I/O. */
final class OperationEnvelopeTest extends TestCase {
	/** @return array{request:array<string,mixed>,context:array<string,mixed>} */
	private function documented_case(): array {
		$doc = file_get_contents( dirname( __DIR__, 2 ) . '/docs/governance-operation-envelope-v1.md' );
		self::assertIsString( $doc );
		$case = array();
		foreach ( array( 'request' => 'Request', 'context' => 'Trusted context' ) as $key => $heading ) {
			self::assertSame( 1, preg_match( '/^### ' . $heading . '\n\n```json\n(.*?)\n```$/ms', $doc, $matches ), $heading );
			$case[ $key ] = json_decode( $matches[1], true, 32, JSON_THROW_ON_ERROR );
			self::assertIsArray( $case[ $key ] );
		}
		return $case;
	}

	public function testDocumentedExampleReturnsTheCandidateAndNoGrant(): void {
		$case    = $this->documented_case();
		$request = $case['request'];
		$context = $case['context'];
		$result  = Operation_Envelope::candidate( $request, $context );
		$this->assertIsArray( $result );

		// Pin the documented flat shape, including the three canonical digest inputs.
		$input_json = '{"ability_id":"npcink-abilities-toolkit\\/patch-setting-value","input":{"commit":false,"dry_run":true,"operations":[{"find":"old-value","op":"replace","replace":"new-value"}],"target_name":"fixture_option","target_type":"option"}}';
		$this->assertSame(
			array(
				'contract_version'     => Operation_Envelope::CONTRACT_VERSION,
				'ability_id'           => $request['ability_id'],
				'operation_kind'       => 'write',
				'caller_binding'       => $context['caller_binding'],
				'site_binding'         => $context['site_binding'],
				'target_binding'       => $request['target'],
				'normalized_input'     => $context['normalized_input'],
				'input_hash'           => hash( 'sha256', $input_json ),
				'target_binding_hash'  => hash( 'sha256', '{"id":"fixture_option","type":"option"}' ),
				'site_binding_hash'    => hash( 'sha256', '{"blog_id":1,"home_url":"https:\/\/example.test","site_url":"https:\/\/example.test"}' ),
				'preview'              => $request['preview'],
				'evidence'             => array(),
				'approval_requirement' => 'proposal_required',
				'idempotency_key'      => 'settings-review-1',
				'correlation_id'       => 'settings-request-1',
				'lifecycle_state'      => 'requested',
			),
			$result
		);
	}

	public function testAdapterSettingsProposalShapeMapsOffline(): void {
		// Source: Adapter 420437026bb3a6b59decd9f8453a4fd7e4504a37,
		// tests/smoke-wp.php:4741-4767. Substitute only the synthetic option name;
		// no sibling checkout or WordPress is required to replay this shape.
		$proposal = array(
			'ability_id' => 'npcink-abilities-toolkit/patch-setting-value',
			'title'      => 'Adapter allowlisted setting target smoke',
			'summary'    => 'Adapter executes a reviewed non-sensitive setting target after Core approval.',
			'input'      => array(
				'target_type' => 'option',
				'target_name' => 'fixture_option',
				'operations'  => array( array( 'op' => 'replace', 'find' => 'old-value', 'replace' => 'new-value' ) ),
				'dry_run'     => true,
				'commit'      => false,
			),
			'preview'    => array( 'action' => 'patch_setting_value', 'dry_run' => true, 'commit_execution' => false ),
		);
		// Hypothetical mapping in the fixture only, not a second request path.
		$request = array(
			'contract_version' => Operation_Envelope::CONTRACT_VERSION,
			'ability_id'       => $proposal['ability_id'],
			'operation_kind'   => 'write',
			'target'           => array( 'type' => $proposal['input']['target_type'], 'id' => $proposal['input']['target_name'] ),
			'input'            => $proposal['input'],
			'preview'          => $proposal['preview'],
			'evidence'         => array(),
			'idempotency_key'  => 'settings-review-1',
			'correlation_id'   => 'settings-request-1',
		);
		$case = $this->documented_case();
		$this->assertSame( $case['request'], $request );
		$result = Operation_Envelope::candidate( $request, $case['context'] );
		$this->assertIsArray( $result );
		$this->assertSame( $proposal['input'], $result['normalized_input'] );
		$this->assertSame( $proposal['preview'], $result['preview'] );
		$this->assertSame( 'requested', $result['lifecycle_state'] );
	}

	public function testTargetMismatchRemainsUnverifiedIntent(): void {
		$case = $this->documented_case();
		$baseline = Operation_Envelope::candidate( $case['request'], $case['context'] );
		$case['request']['target']['id'] = 'other_option';
		$mismatch = Operation_Envelope::candidate( $case['request'], $case['context'] );
		$this->assertIsArray( $baseline );
		$this->assertIsArray( $mismatch );
		$this->assertSame( 'other_option', $mismatch['target_binding']['id'] );
		$this->assertSame( 'fixture_option', $mismatch['normalized_input']['target_name'] );
		$this->assertSame( $baseline['input_hash'], $mismatch['input_hash'] );
		$this->assertNotSame( $baseline['target_binding_hash'], $mismatch['target_binding_hash'] );
		$this->assertSame( 'requested', $mismatch['lifecycle_state'] );
	}

	public function testCallerCannotSelfReportApprovalOrRisk(): void {
		$case = $this->documented_case();
		foreach ( array( 'approved' => true, 'risk' => 'read', 'input_hash' => str_repeat( 'a', 64 ) ) as $key => $value ) {
			$result = Operation_Envelope::candidate( $case['request'] + array( $key => $value ), $case['context'] );
			$this->assertInstanceOf( \WP_Error::class, $result );
			$this->assertSame( 'npcink_governance_core_operation_envelope_invalid_intent', $result->get_error_code() );
		}
	}

	public function testCoreRejectsUnverifiedAbilityContext(): void {
		$case = $this->documented_case();
		$case['context']['capability']['risk_level'] = 'destructive';
		$result = Operation_Envelope::candidate( $case['request'], $case['context'] );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'npcink_governance_core_operation_envelope_unverified_context', $result->get_error_code() );
	}

	public function testReadUsesSeparateAuthorizationRequirement(): void {
		$case = $this->documented_case();
		$case['request']['ability_id'] = 'fixture/sensitive-read';
		$case['request']['operation_kind'] = 'read';
		$case['request']['input'] = $case['context']['normalized_input'] = array();
		$case['context']['capability'] = array(
			'ability_id'      => 'fixture/sensitive-read',
			'intake_status'   => 'ready',
			'risk_level'      => 'read',
			'governance_mode' => 'core_read_authorization_required',
		);
		$result = Operation_Envelope::candidate( $case['request'], $case['context'] );
		$this->assertIsArray( $result );
		$this->assertSame( 'core_read_authorization_required', $result['approval_requirement'] );
		$this->assertSame( 'requested', $result['lifecycle_state'] );

		$case['context']['capability']['governance_mode'] = 'direct_read';
		$result = Operation_Envelope::candidate( $case['request'], $case['context'] );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'npcink_governance_core_operation_envelope_unverified_context', $result->get_error_code() );
	}

	public function testReceiptObservationsAndTerminalStates(): void {
		$transitions = Operation_Envelope::transitions();
		$this->assertSame( array( 'handoff_issued', 'expired', 'revoked' ), $transitions['approved'] );
		$this->assertSame( array( 'execution_succeeded', 'execution_failed', 'execution_unknown' ), $transitions['handoff_issued'] );
		foreach ( $transitions['handoff_issued'] as $terminal ) {
			$this->assertSame( array(), $transitions[ $terminal ] );
		}
		foreach (
			array(
				'bound_success'            => 'execution_succeeded',
				'bound_failure'            => 'execution_failed',
				'confirmed_missing_late'   => 'execution_unknown',
				'confirmed_contradiction'  => 'execution_unknown',
				'query_failed'             => null,
				'receipt_missing_early'    => null,
				'unverified_receipt'      => null,
				'replay'                   => null,
			) as $observation => $expected
		) {
			$this->assertSame( $expected, Operation_Envelope::receipt_transition( $observation ), $observation );
		}
	}
}
