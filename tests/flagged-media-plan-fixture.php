<?php
/** Shared validator and proposal-intake fixture. @package NpcinkGovernanceCore */

use Npcink\GovernanceCore\Governance\Plan_Contract_Validator;

/**
 * Returns a flagged media removal plan that satisfies the contract.
 *
 * @param string $branch Deletion policy branch.
 * @return array<string,mixed>
 */
function npcink_governance_core_flagged_media_plan( string $branch = Plan_Contract_Validator::DELETION_POLICY_BRANCH_GOVERNED_WITH_BACKUP ): array {
	$reason          = 'Flagged for illegal content by operator review.';
	$idempotency_key = 'flagged-delete-42-20261011';

	$deletion = array(
		'attachment_id'          => 42,
		'deletion_policy_branch' => $branch,
		'reason'                 => $reason,
		'idempotency_key'        => $idempotency_key,
	);
	if ( Plan_Contract_Validator::DELETION_POLICY_BRANCH_GOVERNED_WITH_BACKUP === $branch ) {
		$deletion['backup_evidence'] = array(
			'location'                => 'toolkit-backups/2026/10/attachment-42',
			'retention_window'        => '30 days',
			'restore_ability_contract'  => 'npcink-abilities-toolkit/restore-media-backup',
		);
	} else {
		$deletion['no_backup_attestation'] = array(
			'confirmed' => true,
			'statement' => 'No backup, local copy, or Cloud artifact will be created for this deletion.',
		);
	}

	return array(
		'requires_approval'     => true,
		'commit_execution'      => false,
		'dry_run'               => true,
		'artifact_type'         => 'flagged_media_removal_plan',
		'proposal_mode'         => 'batch',
		'batch_approval'        => true,
		'batch_id'              => 'flagged-batch-1',
		'flagged_media_removal' => $deletion,
		'write_actions'         => array(
			array(
				'action_id'         => 'delete_attachment_42',
				'target_ability_id' => 'npcink-abilities-toolkit/delete-attachment',
				'requires_approval' => true,
				'commit_execution'  => false,
				'input'             => array(
					'attachment_id'          => 42,
					'deletion_policy_branch' => $branch,
					'reason'                 => $reason,
					'idempotency_key'        => $idempotency_key,
					'dry_run'                => true,
					'commit'                 => false,
				),
			),
			array(
				'action_id'         => 'patch_post_7',
				'target_ability_id' => 'npcink-abilities-toolkit/patch-post-content',
				'requires_approval' => true,
				'commit_execution'  => false,
				'input'             => array(
					'post_id'    => 7,
					'operations' => array(
						array(
							'op'      => 'replace',
							'find'    => 'https://example.test/wp-content/uploads/2026/09/flagged.png',
							'replace' => '',
						),
					),
					'dry_run'    => true,
					'commit'     => false,
				),
			),
			array(
				'action_id'         => 'patch_option_1',
				'target_ability_id' => 'npcink-abilities-toolkit/patch-setting-value',
				'requires_approval' => true,
				'commit_execution'  => false,
				'input'             => array(
					'target_type' => 'option',
					'target_name' => 'theme_media_cache',
					'operations'  => array(
						array(
							'op'      => 'replace',
							'find'    => 'https://example.test/wp-content/uploads/2026/09/flagged.png',
							'replace' => '',
						),
					),
					'dry_run'    => true,
					'commit'     => false,
				),
			),
		),
	);
}
