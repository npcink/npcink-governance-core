<?php
/** Approval policy cases test module. @package NpcinkGovernanceCore */

$cleanup_pattern = 'Core Plan Bridge Test Cleanup Candidate ' . $npcink_governance_core_smoke_run_id;
$cleanup_post_id = wp_insert_post(
	array(
		'post_title'   => $cleanup_pattern . ' A',
		'post_content' => 'This ' . $cleanup_pattern . ' A should be detected as test content for cleanup planning.',
		'post_status'  => 'draft',
		'post_type'    => 'post',
	),
	true
);
npcink_governance_core_smoke_assert( ! is_wp_error( $cleanup_post_id ) && (int) $cleanup_post_id > 0, 'plan bridge cleanup fixture post is created' );
npcink_governance_core_smoke_register_post_fixture( (int) $cleanup_post_id );
$cleanup_second_post_id = wp_insert_post(
	array(
		'post_title'   => $cleanup_pattern . ' B',
		'post_content' => 'This ' . $cleanup_pattern . ' B should be detected as test content for cleanup planning.',
		'post_status'  => 'draft',
		'post_type'    => 'post',
	),
	true
);
npcink_governance_core_smoke_assert( ! is_wp_error( $cleanup_second_post_id ) && (int) $cleanup_second_post_id > 0, 'second plan bridge cleanup fixture post is created' );
npcink_governance_core_smoke_register_post_fixture( (int) $cleanup_second_post_id );

$cleanup_plan_input = array(
	'patterns'    => array( $cleanup_pattern ),
	'max_actions' => 5,
);
$cleanup_plan       = npcink_governance_core_smoke_run_plan_ability( 'npcink-abilities-toolkit/build-nonproduction-content-cleanup-plan', $cleanup_plan_input );
npcink_governance_core_smoke_assert( ! in_array( 'npcink-abilities-toolkit/trash-post', array_column( (array) ( $cleanup_plan['data']['write_actions'] ?? array() ), 'target_ability_id' ), true ), 'Current cleanup planner previews articles without trash actions.' );
$cleanup_plan['data']['write_actions'][] = array( 'action_id' => 'old_trash_action', 'target_ability_id' => 'npcink-abilities-toolkit/trash-post', 'input' => array( 'post_id' => $cleanup_post_id ), 'requires_approval' => true, 'commit_execution' => false );
$cleanup_plan_result = npcink_governance_core_smoke_rest_result( 'POST', '/npcink-governance-core/v1/proposals/from-plan', array( 'plan_ability_id' => 'npcink-abilities-toolkit/build-nonproduction-content-cleanup-plan', 'plan' => $cleanup_plan, 'plan_input' => $cleanup_plan_input ) );
npcink_governance_core_smoke_assert( 403 === $cleanup_plan_result['status'] && 'npcink_governance_core_article_trash_batch_blocked' === ( $cleanup_plan_result['data']['code'] ?? '' ), 'Core rejects the article cleanup batch' );

$smart_guarded_app = npcink_governance_core_smoke_rest(
	'POST',
	'/npcink-governance-core/v1/apps',
	array(
		'app_label'           => 'Smart Guarded Approval Smoke ' . $npcink_governance_core_smoke_run_id,
		'caller_type'         => 'trusted_adapter',
		'scopes'              => array( 'capabilities:read', 'proposals:create', 'proposals:read', 'proposals:approve', 'commit:preflight', 'audit:read' ),
		'rate_limit'          => 20,
		'rate_window_seconds' => 3600,
	)
);
$smart_guarded_token = (string) ( $smart_guarded_app['token'] ?? '' );
npcink_governance_core_smoke_assert( '' !== $smart_guarded_token, 'smart guarded app key is created for auto approval smoke' );

update_option( \Npcink\GovernanceCore\Governance\Approval_Policy_Evaluator::OPTION_POLICY_MODE, \Npcink\GovernanceCore\Governance\Approval_Policy_Evaluator::MODE_SMART_GUARDED, false );
$article_trash = npcink_governance_core_smoke_rest_as_app(
	'POST',
	'/npcink-governance-core/v1/proposals',
	$smart_guarded_token,
	array(
		'ability_id' => 'npcink-abilities-toolkit/trash-post',
		'title'      => 'Review a single article for trash',
		'input'      => array( 'post_id' => $cleanup_post_id ),
		'preview'    => array( 'dry_run' => true, 'approval_required' => true ),
	)
);
npcink_governance_core_smoke_assert( 'pending' === $article_trash['status'], 'A single article remains pending under smart guarded policy.' );
$article_trash_route = '/npcink-governance-core/v1/proposals/' . rawurlencode( (string) $article_trash['proposal_id'] );
$article_app_approval = npcink_governance_core_smoke_rest_result_as_app( 'POST', $article_trash_route . '/approve', $smart_guarded_token );
npcink_governance_core_smoke_assert( 403 === $article_app_approval['status'], 'App approval scope cannot approve article trash.' );
$article_early_preflight = npcink_governance_core_smoke_rest_result_as_app( 'POST', $article_trash_route . '/commit-preflight', $smart_guarded_token );
npcink_governance_core_smoke_assert( 409 === $article_early_preflight['status'], 'Unapproved article cannot preflight.' );
$article_rest_approval = npcink_governance_core_smoke_rest_result( 'POST', $article_trash_route . '/approve' );
npcink_governance_core_smoke_assert( 403 === $article_rest_approval['status'], 'REST cannot approve article trash; the Core admin form is required.' );
$previous_screen = $GLOBALS['current_screen'] ?? null;
$GLOBALS['current_screen'] = new class() {
	public function in_admin(): bool {
		return true;
	}
};
try {
	$service = \Npcink\GovernanceCore\Plugin::instance()->proposal_service();
	$article_proposal_id = (string) $article_trash['proposal_id'];
	$article_nonce = wp_create_nonce( \Npcink\GovernanceCore\Governance\Article_Trash_Policy::review_nonce_action( $article_proposal_id, get_post( $cleanup_post_id ) ) );
	$missing_nonce = $service->approve( $article_proposal_id, array(), $cleanup_post_id );
	npcink_governance_core_smoke_assert( is_wp_error( $missing_nonce ), 'An article ID without valid form proof cannot approve the proposal.' );
	$wrong_target = $service->approve( $article_proposal_id, array(), $cleanup_second_post_id, $article_nonce );
	npcink_governance_core_smoke_assert( is_wp_error( $wrong_target ), 'Admin review for a different article cannot authorize the proposal.' );
	$proposal_repository = \Npcink\GovernanceCore\Plugin::instance()->proposal_repository();
	$proposal_repository->update_status_when( $article_proposal_id, 'pending', 'approved' );
	$reviewer_id = get_current_user_id();
	$legacy_preflight = npcink_governance_core_smoke_rest_result_as_app( 'POST', $article_trash_route . '/commit-preflight', $smart_guarded_token );
	\Npcink\GovernanceCore\Security\Request_Context::clear();
	wp_set_current_user( $reviewer_id );
	npcink_governance_core_smoke_assert( 403 === $legacy_preflight['status'] && 'npcink_governance_core_article_trash_manual_approval_required' === ( $legacy_preflight['data']['code'] ?? '' ), 'Legacy approved records without exact manual evidence cannot preflight.' );
	$proposal_repository->update_status_when( $article_proposal_id, 'approved', 'pending' );
	$approval = $service->approve( $article_proposal_id, array(), $cleanup_post_id, $article_nonce );
	npcink_governance_core_smoke_assert( ! is_wp_error( $approval ), 'Simulated Core admin review approves the exact article.' );
} finally {
	$GLOBALS['current_screen'] = $previous_screen;
}
$article_preflight = npcink_governance_core_smoke_rest_as_app( 'POST', $article_trash_route . '/commit-preflight', $smart_guarded_token );
npcink_governance_core_smoke_assert( $cleanup_post_id === ( $article_preflight['approval_context']['article_trash_post_id'] ?? null ), 'Preflight binds manual approval to the exact article.' );
npcink_governance_core_smoke_assert( 'draft' === get_post_status( $cleanup_post_id ) && 'draft' === get_post_status( $cleanup_second_post_id ), 'Core does not trash either article.' );

$smart_guarded_draft_title = 'Core Smart Guarded Draft ' . $npcink_governance_core_smoke_run_id;
$smart_guarded_draft = npcink_governance_core_smoke_rest_as_app(
	'POST',
	'/npcink-governance-core/v1/proposals',
	$smart_guarded_token,
	array(
		'ability_id' => 'npcink-abilities-toolkit/create-draft',
		'title'      => 'Smart guarded draft proposal ' . $npcink_governance_core_smoke_run_id,
		'summary'    => 'Created by smart guarded draft smoke test.',
		'input'      => array(
			'post_type'       => 'post',
			'status'          => 'draft',
			'title'           => $smart_guarded_draft_title,
			'content'         => '<p>Smart guarded draft content.</p>',
			'dry_run'         => true,
			'commit'          => false,
			'idempotency_key' => 'smart-guarded-draft-' . $npcink_governance_core_smoke_run_id,
		),
		'preview'    => array(
			'dry_run'          => true,
			'after_suggestion' => 'Smart guarded draft content.',
		),
		'caller'     => array(
			'source' => 'smart-guarded-draft-smoke:' . $npcink_governance_core_smoke_run_id,
		),
	)
);
$smart_guarded_draft_id = (string) ( $smart_guarded_draft['proposal_id'] ?? '' );
npcink_governance_core_smoke_assert( '' !== $smart_guarded_draft_id, 'smart guarded create-draft proposal is created' );
npcink_governance_core_smoke_assert( 'approved' === (string) ( $smart_guarded_draft['status'] ?? '' ), 'smart guarded create-draft is auto-approved' );
npcink_governance_core_smoke_assert( 'auto_approved' === (string) ( $smart_guarded_draft['policy_decision'] ?? '' ), 'smart guarded create-draft records auto-approved decision' );
npcink_governance_core_smoke_assert( 'trusted_local' === (string) ( $smart_guarded_draft['policy_profile'] ?? '' ), 'smart guarded create-draft records trusted_local profile' );
npcink_governance_core_smoke_assert( in_array( 'smart_guarded_create_draft_auto_approved', (array) ( $smart_guarded_draft['policy_reasons'] ?? array() ), true ), 'smart guarded create-draft records auto-approved reason' );
$smart_guarded_draft_preflight = npcink_governance_core_smoke_rest_as_app( 'POST', '/npcink-governance-core/v1/proposals/' . rawurlencode( $smart_guarded_draft_id ) . '/commit-preflight', $smart_guarded_token );
npcink_governance_core_smoke_assert( true === (bool) ( $smart_guarded_draft_preflight['approval_context']['approval_commit_authorized'] ?? false ), 'smart guarded create-draft preflight passes without manual approval' );
npcink_governance_core_smoke_assert( 0 === npcink_governance_core_smoke_find_post_id_by_title( $smart_guarded_draft_title, 'post' ), 'smart guarded create-draft preflight does not create the post draft' );

update_option( \Npcink\GovernanceCore\Governance\Approval_Policy_Evaluator::OPTION_POLICY_MODE, \Npcink\GovernanceCore\Governance\Approval_Policy_Evaluator::MODE_DEV_ALLOW_ALL, false );
$dev_allow_all_disabled = npcink_governance_core_smoke_rest_as_app(
	'POST',
	'/npcink-governance-core/v1/proposals',
	$smart_guarded_token,
	array(
		'ability_id' => 'npcink-abilities-toolkit/approve-comment',
		'title'      => 'Dev allow all disabled comment proposal ' . $npcink_governance_core_smoke_run_id,
		'summary'    => 'Created by disabled dev allow all smoke test.',
		'input'      => array(
			'comment_id'      => $pending_comment['comment_id'],
			'dry_run'         => true,
			'commit'          => false,
			'idempotency_key' => 'dev-allow-all-disabled-' . $npcink_governance_core_smoke_run_id,
		),
		'preview'    => array(
			'comment_id'       => $pending_comment['comment_id'],
			'target_action'    => 'approve',
			'dry_run'          => true,
			'commit_execution' => false,
		),
		'caller'     => array(
			'source' => 'dev-allow-all-disabled-smoke:' . $npcink_governance_core_smoke_run_id,
		),
	)
);
npcink_governance_core_smoke_assert( 'pending' === (string) ( $dev_allow_all_disabled['status'] ?? '' ), 'dev allow all remains pending when the constant is disabled' );
npcink_governance_core_smoke_assert( 'manual_required' === (string) ( $dev_allow_all_disabled['policy_decision'] ?? '' ), 'dev allow all disabled records manual decision' );
npcink_governance_core_smoke_assert( in_array( 'dev_allow_all_rejected_disabled', (array) ( $dev_allow_all_disabled['policy_reasons'] ?? array() ), true ), 'dev allow all disabled records disabled reason' );

if ( ! defined( 'NPCINK_GOVERNANCE_CORE_ENABLE_DEV_ALLOW_ALL' ) ) {
	define( 'NPCINK_GOVERNANCE_CORE_ENABLE_DEV_ALLOW_ALL', true );
}

$dev_allow_all_enabled = npcink_governance_core_smoke_rest_as_app(
	'POST',
	'/npcink-governance-core/v1/proposals',
	$smart_guarded_token,
	array(
		'ability_id' => 'npcink-abilities-toolkit/approve-comment',
		'title'      => 'Dev allow all enabled comment proposal ' . $npcink_governance_core_smoke_run_id,
		'summary'    => 'Created by enabled dev allow all smoke test.',
		'input'      => array(
			'comment_id'      => $pending_comment['comment_id'],
			'dry_run'         => true,
			'commit'          => false,
			'idempotency_key' => 'dev-allow-all-enabled-' . $npcink_governance_core_smoke_run_id,
		),
		'preview'    => array(
			'comment_id'       => $pending_comment['comment_id'],
			'target_action'    => 'approve',
			'dry_run'          => true,
			'commit_execution' => false,
		),
		'caller'     => array(
			'source' => 'dev-allow-all-enabled-smoke:' . $npcink_governance_core_smoke_run_id,
		),
	)
);
$dev_allow_all_enabled_id = (string) ( $dev_allow_all_enabled['proposal_id'] ?? '' );
npcink_governance_core_smoke_assert( 'approved' === (string) ( $dev_allow_all_enabled['status'] ?? '' ), 'dev allow all enabled auto-approves non-smart proposal' );
npcink_governance_core_smoke_assert( 'auto_approved' === (string) ( $dev_allow_all_enabled['policy_decision'] ?? '' ), 'dev allow all enabled records auto-approved decision' );
npcink_governance_core_smoke_assert( in_array( 'dev_allow_all_auto_approved', (array) ( $dev_allow_all_enabled['policy_reasons'] ?? array() ), true ), 'dev allow all enabled records auto approval reason' );
npcink_governance_core_smoke_assert( in_array( 'commit_preflight_still_required', (array) ( $dev_allow_all_enabled['policy_reasons'] ?? array() ), true ), 'dev allow all enabled records preflight requirement' );
$dev_allow_all_preflight = npcink_governance_core_smoke_rest_as_app( 'POST', '/npcink-governance-core/v1/proposals/' . rawurlencode( $dev_allow_all_enabled_id ) . '/commit-preflight', $smart_guarded_token );
npcink_governance_core_smoke_assert( true === (bool) ( $dev_allow_all_preflight['approval_context']['approval_commit_authorized'] ?? false ), 'dev allow all enabled still requires commit preflight' );
$comment_after_dev_allow_all = get_comment( $pending_comment['comment_id'] );
npcink_governance_core_smoke_assert( $comment_after_dev_allow_all instanceof WP_Comment && $pending_comment['current_status'] === (string) $comment_after_dev_allow_all->comment_approved, 'dev allow all preflight does not mutate comment status' );
update_option( \Npcink\GovernanceCore\Governance\Approval_Policy_Evaluator::OPTION_POLICY_MODE, \Npcink\GovernanceCore\Governance\Approval_Policy_Evaluator::MODE_MANUAL, false );

