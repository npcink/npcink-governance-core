<?php
/** Static boundary checks; executable examples live in OperationEnvelopeTest. @package NpcinkGovernanceCore */

$envelope = npcink_governance_core_read( $root . '/includes/Governance/Operation_Envelope.php' );
$envelope_doc = npcink_governance_core_read( $root . '/docs/governance-operation-envelope-v1.md' );
$runtime_contract = npcink_governance_core_read( $root . '/includes/Rest/Contract_Controller.php' );

npcink_governance_core_assert( false !== strpos( $envelope_doc, 'unverified target intent' ), 'Operation envelope documents that a candidate target is not verified.' );
npcink_governance_core_assert( false !== strpos( $envelope_doc, 'compatibility adapter' ), 'Operation envelope documents that the legacy adapter is retained.' );
npcink_governance_core_assert( false === strpos( $runtime_contract, 'Operation_Envelope' ) && false === strpos( $runtime_contract, 'operation_envelope' ), 'An offline contract is not advertised as a runtime capability.' );
npcink_governance_core_assert( false === strpos( $envelope, 'register_rest_route' ), 'Operation envelope adds no route.' );
npcink_governance_core_assert( false === strpos( $envelope, 'wp_remote_' ), 'Operation envelope does not perform network I/O.' );
npcink_governance_core_assert( false === strpos( $envelope, 'do_action' ), 'Operation envelope does not emit lifecycle side effects.' );
