<?php
/** Generic operation envelope contract test module. @package NpcinkGovernanceCore */

$envelope = npcink_governance_core_read( $root . '/includes/Governance/Operation_Envelope.php' );
$envelope_doc = npcink_governance_core_read( $root . '/docs/governance-operation-envelope-v1.md' );

foreach (
	array(
		'CONTRACT_VERSION = \'governance_operation_envelope.v1\'',
		'candidate( array $request, array $context )',
		'caller_binding',
		'site_binding',
		'target_binding',
		'normalized_input',
		'approval_requirement',
		'idempotency_key',
		'correlation_id',
		'input_hash',
		'core_read_authorization_required',
		'proposal_required',
		'confirmed_missing_late',
		'execution_unknown',
		'from-plan',
		'does not add a REST route',
		'database table',
		'no WordPress execution',
	) as $required
) {
	npcink_governance_core_assert( false !== strpos( $envelope . "\n" . $envelope_doc, $required ), 'Operation envelope contract contains: ' . $required );
}

foreach (
	array(
		'unknown',
		'a receipt is missing',
		'replay',
		'authoritative query failed',
		'AI-generated `risk`',
		'new reviewed operation',
		'Core owns the proposal, approval, handoff, receipt, and audit truth',
		'Cloud/Addon owns Cloud execution and Site Knowledge/index lifecycle',
	) as $required
) {
	npcink_governance_core_assert( false !== strpos( $envelope_doc, $required ), 'Operation envelope lifecycle doc contains: ' . $required );
}

npcink_governance_core_assert( false === strpos( $envelope, 'register_rest_route' ), 'Operation envelope remains an internal static contract and adds no route.' );
npcink_governance_core_assert( false === strpos( $envelope, 'wp_remote_' ), 'Operation envelope does not perform network I/O.' );
npcink_governance_core_assert( false === strpos( $envelope, 'do_action' ), 'Operation envelope does not emit lifecycle side effects.' );
