<?php
/** Plan intake cases test module. @package NpcinkGovernanceCore */

// Exercise both manual-only branches through intake without any real deletion.
require_once dirname( __DIR__ ) . '/flagged-media-plan-fixture.php';
$planner_id = 'npcink-abilities-toolkit/build-flagged-media-removal-plan';
$delete_id  = 'npcink-abilities-toolkit/delete-attachment';
foreach ( array( 'governed_with_backup', 'illegal_content_no_backup' ) as $branch ) {
	$wpdb = npcink_governance_core_fail_closed_reset_db();
	$registry = npcink_abilities_toolkit_get_registered();
	$registry[ $planner_id ] = array_replace( $registry['npcink-abilities-toolkit/build-media-rename-plan'], array( 'ability_id' => $planner_id ) );
	$registry[ $delete_id ] = array_replace( $registry['npcink-abilities-toolkit/trash-post'], array( 'ability_id' => $delete_id, 'required_scopes' => array( 'media.write' ) ) );
	$GLOBALS['npcink_governance_core_fail_closed_abilities'] = $registry;
	$stack = npcink_governance_core_fail_closed_plan_stack();
	$plan = npcink_governance_core_flagged_media_plan( $branch );
	$plan['write_actions'] = array_slice( $plan['write_actions'], 0, 2 );
	$result = $stack['service']->create_from_plan( $planner_id, $plan );
	$proposal = is_array( $result ) ? $result['proposals'][0] : array();
	npcink_governance_core_fail_closed_assert( 'pending' === ( $proposal['status'] ?? '' ) && 1 === count( $wpdb->rows( $stack['proposals']->table_name() ) ), 'Removal requires one pending proposal: ' . $branch );
	$context = $proposal['preview']['flagged_media_removal'] ?? array();
	$events = $wpdb->rows( $stack['audit']->table_name() );
	$event = end( $events );
	$description = json_decode( $event['metadata_json'], true )['flagged_media_removal'] ?? array();
	$backup = 'governed_with_backup' === $branch;
	npcink_governance_core_fail_closed_assert( $branch === $context['deletion_policy_branch'] && false !== strpos( $proposal['summary'], $branch ) && 1 === $context['post_reference_patches'], 'Branch and patch count agree with the summary: ' . $branch );
	npcink_governance_core_fail_closed_assert( 'proposal.plan_ingested' === $event['event_name'] && array(
		'attachment_id'                   => 42,
		'deletion_policy_branch'          => $branch,
		'reason'                          => $context['reason'],
		'reference_patch_count'           => 1,
		'backup_evidence_present'         => $backup,
		'no_backup_attestation_confirmed' => ! $backup,
	) === $description, 'Audit carries only the deletion description and proof flags: ' . $branch );
}

$wpdb  = npcink_governance_core_fail_closed_reset_db();
$stack = npcink_governance_core_fail_closed_plan_stack();
$article_plan = npcink_governance_core_fail_closed_article_write_plan();
$unavailable = $stack['service']->create_from_plan( 'npcink-toolbox/build-article-write-plan', $article_plan );
npcink_governance_core_fail_closed_assert( is_wp_error( $unavailable ) && 'npcink_governance_core_plan_review_unavailable' === $unavailable->get_error_code() && 409 === $unavailable->get_error_data()['status'] && ! $wpdb->rows( $stack['proposals']->table_name() ), 'Missing Toolbox evidence blocks new plans before persistence.' );
require __DIR__ . '/toolbox-review-provider.php';
$article_result = $stack['service']->create_from_plan( 'npcink-toolbox/build-article-write-plan', $article_plan, array(), array( 'source' => 'toolbox_article_workflow' ) );
npcink_governance_core_fail_closed_assert( ! is_wp_error( $article_result ), 'Valid Toolbox article write plan creates a Core proposal.' );
npcink_governance_core_fail_closed_assert( 1 === (int) ( $article_result['proposal_count'] ?? 0 ), 'Valid Toolbox article write plan creates exactly one proposal.' );
npcink_governance_core_fail_closed_assert( 'npcink-abilities-toolkit/create-draft' === (string) ( $article_result['proposals'][0]['ability_id'] ?? '' ), 'Valid Toolbox article write plan targets create-draft.' );
npcink_governance_core_fail_closed_assert( is_array( $article_result['proposals'][0]['preview']['article_workflow'] ?? null ), 'Valid Toolbox article write plan preserves article workflow preview.' );

$before_rows = $wpdb->rows( $proposal_table );
$wpdb->fail_insert_event_names[] = 'proposal.plan_ingested';
$duplicate_error = $stack['service']->create_from_plan( 'npcink-toolbox/build-article-write-plan', $article_plan );
npcink_governance_core_fail_closed_assert( is_wp_error( $duplicate_error ) && $before_rows === $wpdb->rows( $proposal_table ), 'Aggregate audit failure preserves the original pending proposal.' );
$wpdb->fail_insert_event_names = array();
$wpdb->fail_lookup = 'pending';
$plan_controller = npcink_governance_core_fail_closed_proposals_controller_stack()['controller'];
$unreadable = $plan_controller->create_proposals_from_plan( new WP_REST_Request( array( 'plan_ability_id' => 'npcink-toolbox/build-article-write-plan', 'plan' => $article_plan ) ) );
npcink_governance_core_fail_closed_assert( is_wp_error( $unreadable ) && 503 === npcink_governance_core_fail_closed_error_http_status( $unreadable ) && $before_rows === $wpdb->rows( $proposal_table ), 'From-plan propagates unreadable pending evidence instead of returning HTTP 200.' );
$wpdb->fail_lookup = '';
$generic = 'npcink-abilities-toolkit/build-content-inventory-fix-plan';
$registry = npcink_abilities_toolkit_get_registered();
$registry[ $generic ] = array_replace( $registry['npcink-abilities-toolkit/build-media-rename-plan'], array( 'ability_id' => $generic ) );
$GLOBALS['npcink_governance_core_fail_closed_abilities'] = $registry;
$mixed = $article_plan;
foreach ( array( 1, 2 ) as $index ) {
	$action = $article_plan['write_actions'][0];
	$action['action_id'] = 'another_' . $index;
	$action['input']['title'] = 'Additional draft ' . $index;
	$mixed['write_actions'][] = $action;
}
$stack = npcink_governance_core_fail_closed_plan_stack();
$wpdb->fail_insert_event_names[] = 'proposal.plan_ingested';
$wpdb->before_event_insert['proposal.plan_ingested'] = static function () use ( $wpdb, $proposal_table ) {
	$rows = $wpdb->rows( $proposal_table );
	if ( 3 === count( $rows ) ) {
		$wpdb->update( $proposal_table, array( 'status' => 'approved' ), array( 'proposal_id' => $rows[1]['proposal_id'] ) );
	}
};
$failure = $stack['service']->create_from_plan( $generic, $mixed );
$remaining = $wpdb->rows( $proposal_table );
npcink_governance_core_fail_closed_assert( is_wp_error( $failure ) && 2 === count( $remaining ) && $before_rows[0] === $remaining[0] && 'approved' === $remaining[1]['status'], 'Mixed rollback deletes only a new pending row, never reused or advanced rows.' );
$wpdb = npcink_governance_core_fail_closed_reset_db();
$GLOBALS['npcink_governance_core_fail_closed_abilities'] = $registry;
$wpdb->fail_on_pending_read = 2;
$partial = $stack['service']->create_from_plan( $generic, $mixed );
$processed = $wpdb->rows( $proposal_table );
npcink_governance_core_fail_closed_assert( is_wp_error( $partial ) && 503 === npcink_governance_core_fail_closed_error_http_status( $partial ) && 1 === count( $processed ) && array_column( $processed, 'proposal_id' ) === $partial->get_error_data()['processed_proposal_ids'] && false === $partial->get_error_data()['retry_safe'], 'Partial intake reports known IDs and stops before the next action.' );

// Reuse the previous row, insert one new row, then fail both lookup and audit.
$wpdb->fail_on_pending_read = 3;
$wpdb->fail_insert_event_names[] = 'proposal.plan_ingested';
$before_rollback = array();
$wpdb->before_event_insert['proposal.plan_ingested'] = static function () use ( &$before_rollback, $wpdb, $proposal_table ) {
	$before_rollback = array_column( $wpdb->rows( $proposal_table ), 'proposal_id' );
};
$combined = $stack['service']->create_from_plan( $generic, $mixed );
$data = is_wp_error( $combined ) ? $combined->get_error_data() : array();
npcink_governance_core_fail_closed_assert(
	is_wp_error( $combined ) && 'npcink_governance_core_plan_ingest_audit_failed' === $combined->get_error_code()
	&& 500 === $data['status'] && 2 === count( $before_rollback ) && $before_rollback === ( $data['processed_proposal_ids'] ?? null )
	&& array_column( $processed, 'proposal_id' ) === $data['reused_proposal_ids'] && 2 === $data['interrupted_index']
	&& false === $data['retry_safe'] && $processed === $wpdb->rows( $proposal_table ),
	'Combined lookup and audit failure preserves pre-rollback IDs and removes only the new pending row.'
);
unset( $GLOBALS['npcink_governance_core_fail_closed_abilities'] );

$wpdb  = npcink_governance_core_fail_closed_reset_db();
$stack = npcink_governance_core_fail_closed_plan_stack();
$wpdb->fail_insert_event_names[] = 'proposal.plan_ingested';
$plan_ingest_audit_failure = $stack['service']->create_from_plan( 'npcink-toolbox/build-article-write-plan', npcink_governance_core_fail_closed_article_write_plan(), array(), array( 'source' => 'toolbox_article_workflow' ) );
npcink_governance_core_fail_closed_assert( is_wp_error( $plan_ingest_audit_failure ), 'Plan intake fails closed when aggregate plan_ingested audit cannot be stored.' );
npcink_governance_core_fail_closed_assert( 'npcink_governance_core_plan_ingest_audit_failed' === $plan_ingest_audit_failure->get_error_code(), 'Plan ingest audit failure uses stable error code.' );
npcink_governance_core_fail_closed_assert( 0 === count( $wpdb->rows( $proposal_table ) ), 'Plan ingest audit failure deletes created proposal rows.' );

$wpdb  = npcink_governance_core_fail_closed_reset_db();
$stack = npcink_governance_core_fail_closed_plan_stack();
$oversized_payload_plan = npcink_governance_core_fail_closed_article_write_plan();
$oversized_payload_plan['intake_padding'] = str_repeat( 'x', 263000 );
$oversized_payload_result = $stack['service']->create_from_plan( 'npcink-toolbox/build-article-write-plan', $oversized_payload_plan );
npcink_governance_core_fail_closed_assert( is_wp_error( $oversized_payload_result ), 'Oversized plan payload is rejected.' );
npcink_governance_core_fail_closed_assert( 'npcink_governance_core_plan_payload_too_large' === $oversized_payload_result->get_error_code(), 'Oversized plan payload rejection uses stable error code.' );
npcink_governance_core_fail_closed_assert( 0 === count( $wpdb->rows( $proposal_table ) ), 'Oversized plan payload stores no proposal row.' );

$wpdb  = npcink_governance_core_fail_closed_reset_db();
$stack = npcink_governance_core_fail_closed_plan_stack();
$oversized_proposal_payload = npcink_governance_core_fail_closed_payload();
$oversized_proposal_payload['preview']['padding'] = str_repeat( 'x', 263000 );
$oversized_proposal_result = $stack['proposal_service']->create( $oversized_proposal_payload );
npcink_governance_core_fail_closed_assert( is_wp_error( $oversized_proposal_result ), 'Oversized direct proposal payload is rejected.' );
npcink_governance_core_fail_closed_assert( 'npcink_governance_core_proposal_payload_too_large' === $oversized_proposal_result->get_error_code(), 'Oversized direct proposal payload uses stable error code.' );
npcink_governance_core_fail_closed_assert( 0 === count( $wpdb->rows( $proposal_table ) ), 'Oversized direct proposal stores no proposal row.' );

$wpdb  = npcink_governance_core_fail_closed_reset_db();
$stack = npcink_governance_core_fail_closed_plan_stack();
$publish_plan = npcink_governance_core_fail_closed_article_write_plan();
$publish_plan['write_actions'][0]['input']['status'] = 'publish';
$publish_result = $stack['service']->create_from_plan( 'npcink-toolbox/build-article-write-plan', $publish_plan );
npcink_governance_core_fail_closed_assert( is_wp_error( $publish_result ), 'Article write plan requesting publish is rejected.' );
npcink_governance_core_fail_closed_assert( 'npcink_governance_core_article_plan_publish_rejected' === $publish_result->get_error_code(), 'Article publish rejection uses stable error code.' );
npcink_governance_core_fail_closed_assert( 0 === count( $wpdb->rows( $proposal_table ) ), 'Rejected publish article plan stores no proposal row.' );

$wpdb  = npcink_governance_core_fail_closed_reset_db();
$stack = npcink_governance_core_fail_closed_plan_stack();
$blocked_claims_plan = npcink_governance_core_fail_closed_article_write_plan();
$blocked_claims_plan['article_risk_report']['blocked_claims'] = array( 'Unverified ranking guarantee.' );
$blocked_claims_result = $stack['service']->create_from_plan( 'npcink-toolbox/build-article-write-plan', $blocked_claims_plan );
npcink_governance_core_fail_closed_assert( is_wp_error( $blocked_claims_result ), 'Article write plan with blocked claims is rejected.' );
npcink_governance_core_fail_closed_assert( 'npcink_governance_core_article_plan_blocked_claims' === $blocked_claims_result->get_error_code(), 'Article blocked-claims rejection uses stable error code.' );
npcink_governance_core_fail_closed_assert( 0 === count( $wpdb->rows( $proposal_table ) ), 'Rejected blocked-claims article plan stores no proposal row.' );

$wpdb  = npcink_governance_core_fail_closed_reset_db();
$stack = npcink_governance_core_fail_closed_plan_stack();
$high_risk_plan = npcink_governance_core_fail_closed_article_write_plan();
$high_risk_plan['article_risk_report']['risk_level'] = 'high';
$high_risk_result = $stack['service']->create_from_plan( 'npcink-toolbox/build-article-write-plan', $high_risk_plan );
npcink_governance_core_fail_closed_assert( is_wp_error( $high_risk_result ), 'High-risk article write plan is rejected.' );
npcink_governance_core_fail_closed_assert( 'npcink_governance_core_article_plan_risk_blocked' === $high_risk_result->get_error_code(), 'Article high-risk rejection uses stable error code.' );
npcink_governance_core_fail_closed_assert( 0 === count( $wpdb->rows( $proposal_table ) ), 'Rejected high-risk article plan stores no proposal row.' );

$wpdb  = npcink_governance_core_fail_closed_reset_db();
$stack = npcink_governance_core_fail_closed_plan_stack();
$article_batch_plan = npcink_governance_core_fail_closed_article_batch_write_plan();
$article_batch_result = $stack['service']->create_from_plan( 'npcink-toolbox/build-article-batch-write-plan', $article_batch_plan, array(), array( 'source' => 'toolbox_article_batch_workflow' ) );
npcink_governance_core_fail_closed_assert( ! is_wp_error( $article_batch_result ), 'Valid Toolbox article batch write plan creates a Core proposal.' );
npcink_governance_core_fail_closed_assert( 1 === (int) ( $article_batch_result['proposal_count'] ?? 0 ), 'Valid Toolbox article batch write plan creates one batch proposal.' );
$article_batch_proposal = is_array( $article_batch_result['proposals'][0] ?? null ) ? $article_batch_result['proposals'][0] : array();
npcink_governance_core_fail_closed_assert( 'plan_to_proposal_batch' === (string) ( $article_batch_proposal['preview']['source']['type'] ?? '' ), 'Article batch write plan stores batch proposal source.' );
npcink_governance_core_fail_closed_assert( 3 === count( (array) ( $article_batch_proposal['input']['write_actions'] ?? array() ) ), 'Article batch proposal stores all draft write actions.' );
npcink_governance_core_fail_closed_assert( is_array( $article_batch_proposal['preview']['article_batch_workflow'] ?? null ), 'Article batch proposal preserves batch workflow preview.' );

$wpdb  = npcink_governance_core_fail_closed_reset_db();
$stack = npcink_governance_core_fail_closed_plan_stack();
$article_batch_without_flag = npcink_governance_core_fail_closed_article_batch_write_plan();
$article_batch_without_flag['batch_approval'] = false;
$article_batch_without_flag['proposal_mode'] = 'single';
$article_batch_without_flag_result = $stack['service']->create_from_plan( 'npcink-toolbox/build-article-batch-write-plan', $article_batch_without_flag );
npcink_governance_core_fail_closed_assert( is_wp_error( $article_batch_without_flag_result ), 'Article batch write plan without explicit batch mode is rejected.' );
npcink_governance_core_fail_closed_assert( 'npcink_governance_core_article_batch_mode_required' === $article_batch_without_flag_result->get_error_code(), 'Article batch mode rejection uses stable error code.' );

$wpdb  = npcink_governance_core_fail_closed_reset_db();
$stack = npcink_governance_core_fail_closed_plan_stack();
$article_batch_publish_plan = npcink_governance_core_fail_closed_article_batch_write_plan();
$article_batch_publish_plan['write_actions'][1]['input']['status'] = 'publish';
$article_batch_publish_result = $stack['service']->create_from_plan( 'npcink-toolbox/build-article-batch-write-plan', $article_batch_publish_plan );
npcink_governance_core_fail_closed_assert( is_wp_error( $article_batch_publish_result ), 'Article batch write plan requesting publish is rejected.' );
npcink_governance_core_fail_closed_assert( 'npcink_governance_core_article_batch_publish_rejected' === $article_batch_publish_result->get_error_code(), 'Article batch publish rejection uses stable error code.' );

$wpdb  = npcink_governance_core_fail_closed_reset_db();
$stack = npcink_governance_core_fail_closed_plan_stack();
$article_media_batch_plan = npcink_governance_core_fail_closed_article_media_batch_write_plan();
$article_media_batch_result = $stack['service']->create_from_plan( 'npcink-toolbox/build-article-media-batch-write-plan', $article_media_batch_plan, array(), array( 'source' => 'toolbox_article_media_batch_workflow' ) );
npcink_governance_core_fail_closed_assert( ! is_wp_error( $article_media_batch_result ), 'Valid Toolbox article media batch write plan creates a Core proposal.' );
npcink_governance_core_fail_closed_assert( 1 === (int) ( $article_media_batch_result['proposal_count'] ?? 0 ), 'Valid Toolbox article media batch write plan creates one batch proposal.' );
$article_media_batch_proposal = is_array( $article_media_batch_result['proposals'][0] ?? null ) ? $article_media_batch_result['proposals'][0] : array();
npcink_governance_core_fail_closed_assert( 'plan_to_proposal_batch' === (string) ( $article_media_batch_proposal['preview']['source']['type'] ?? '' ), 'Article media batch write plan stores batch proposal source.' );
npcink_governance_core_fail_closed_assert( 4 === count( (array) ( $article_media_batch_proposal['input']['write_actions'] ?? array() ) ), 'Article media batch proposal stores draft and media write actions.' );
npcink_governance_core_fail_closed_assert( is_array( $article_media_batch_proposal['preview']['article_media_batch_workflow'] ?? null ), 'Article media batch proposal preserves media workflow preview.' );

$wpdb  = npcink_governance_core_fail_closed_reset_db();
$stack = npcink_governance_core_fail_closed_plan_stack();
$article_media_missing_candidate = npcink_governance_core_fail_closed_article_media_batch_write_plan();
unset( $article_media_missing_candidate['articles'][0]['featured_image_candidate'] );
$article_media_missing_candidate_result = $stack['service']->create_from_plan( 'npcink-toolbox/build-article-media-batch-write-plan', $article_media_missing_candidate );
npcink_governance_core_fail_closed_assert( is_wp_error( $article_media_missing_candidate_result ), 'Article media batch write plan without image candidate evidence is rejected.' );
npcink_governance_core_fail_closed_assert( 'npcink_governance_core_article_media_batch_candidate_missing' === $article_media_missing_candidate_result->get_error_code(), 'Article media candidate rejection uses stable error code.' );

$wpdb  = npcink_governance_core_fail_closed_reset_db();
$stack = npcink_governance_core_fail_closed_plan_stack();
$article_media_missing_featured = npcink_governance_core_fail_closed_article_media_batch_write_plan();
array_pop( $article_media_missing_featured['write_actions'] );
$article_media_missing_featured_result = $stack['service']->create_from_plan( 'npcink-toolbox/build-article-media-batch-write-plan', $article_media_missing_featured );
npcink_governance_core_fail_closed_assert( is_wp_error( $article_media_missing_featured_result ), 'Article media batch write plan without featured-image action is rejected.' );
npcink_governance_core_fail_closed_assert( 'npcink_governance_core_article_media_batch_actions_missing' === $article_media_missing_featured_result->get_error_code(), 'Article media missing featured action rejection uses stable error code.' );

$wpdb  = npcink_governance_core_fail_closed_reset_db();
$stack = npcink_governance_core_fail_closed_plan_stack();
$media_alt_plan = array(
	'artifact_type'          => 'media_alt_apply_plan',
	'contract_version'       => 'media_alt_apply_plan.v1',
	'proposal_mode'          => 'single',
	'requires_approval'      => true,
	'dry_run'                => true,
	'commit_execution'       => false,
	'direct_wordpress_write' => false,
	'authorization'          => array( 'classification' => 'core_proposal_required', 'authority' => 'npcink-governance-core' ),
	'write_actions'          => array(
		array(
			'action_id'         => 'update_media_alt_321',
			'target_ability_id' => 'npcink-abilities-toolkit/update-media-details',
			'input'             => array(
				'attachment_id'                     => 321,
				'alt'                               => 'Small orange cat sitting beside a window',
				'expected_current_alt'              => '',
				'operator_visual_review_confirmed' => true,
				'dry_run'                           => true,
				'commit'                            => false,
				'idempotency_key'                   => 'media-alt-missing-321-abcdef',
			),
			'requires_approval' => true,
			'commit_execution'  => false,
			'proposal_ready'    => true,
			'required_scopes'   => array( 'media.write' ),
			'risk'              => 'medium',
			'preview'           => array(
				'artifact_type'                     => 'media_alt_apply_plan_item',
				'contract_version'                 => 'media_alt_apply_plan.v1',
				'review_set_contract'              => 'media_alt_caption_review_set.v1',
				'source_item_id'                   => 'media-alt-caption:321',
				'attachment_id'                    => 321,
				'mime_type'                        => 'image/jpeg',
				'current_alt_status'               => 'missing',
				'expected_current_alt'             => '',
				'proposed_alt'                     => 'Small orange cat sitting beside a window',
				'operator_reviewed'                => true,
				'operator_visual_review_confirmed' => true,
				'evidence_refs'                    => array( 'image-context:321' ),
			),
		),
	),
);
$media_alt_result = $stack['service']->create_from_plan( 'npcink-abilities-toolkit/build-media-alt-apply-plan', $media_alt_plan, array(), array( 'source' => 'toolbox_media_alt_review' ) );
npcink_governance_core_fail_closed_assert( ! is_wp_error( $media_alt_result ), 'Valid media ALT apply plan creates one Core proposal.' );
npcink_governance_core_fail_closed_assert( 1 === (int) ( $media_alt_result['proposal_count'] ?? 0 ), 'Media ALT apply plan creates exactly one proposal.' );
$media_alt_proposal = is_array( $media_alt_result['proposals'][0] ?? null ) ? $media_alt_result['proposals'][0] : array();
npcink_governance_core_fail_closed_assert( '' === (string) ( $media_alt_proposal['input']['expected_current_alt'] ?? 'missing' ), 'Media ALT proposal preserves the expected empty old value.' );
npcink_governance_core_fail_closed_assert( true === ( $media_alt_proposal['input']['operator_visual_review_confirmed'] ?? false ), 'Media ALT proposal preserves visual confirmation.' );
npcink_governance_core_fail_closed_assert( 'media_alt_apply_plan_item' === (string) ( $media_alt_proposal['preview']['media_alt_apply']['artifact_type'] ?? '' ), 'Media ALT proposal preserves reviewed plan evidence.' );
npcink_governance_core_fail_closed_assert( 'core_proposal_required' === (string) ( $media_alt_proposal['preview']['operation_classification']['classification'] ?? '' ), 'Media ALT proposal stores Core proposal classification evidence.' );

$media_alt_unconfirmed = $media_alt_plan;
$media_alt_unconfirmed['write_actions'][0]['input']['operator_visual_review_confirmed'] = false;
$media_alt_unconfirmed_result = $stack['service']->create_from_plan( 'npcink-abilities-toolkit/build-media-alt-apply-plan', $media_alt_unconfirmed );
npcink_governance_core_fail_closed_assert( is_wp_error( $media_alt_unconfirmed_result ), 'Media ALT apply plan rejects missing visual confirmation.' );
npcink_governance_core_fail_closed_assert( 'npcink_governance_core_media_alt_visual_confirmation_required' === $media_alt_unconfirmed_result->get_error_code(), 'Media ALT visual confirmation rejection uses a stable code.' );

$media_alt_overwrite = $media_alt_plan;
$media_alt_overwrite['write_actions'][0]['input']['expected_current_alt'] = 'Existing ALT';
$media_alt_overwrite_result = $stack['service']->create_from_plan( 'npcink-abilities-toolkit/build-media-alt-apply-plan', $media_alt_overwrite );
npcink_governance_core_fail_closed_assert( is_wp_error( $media_alt_overwrite_result ), 'Media ALT apply plan rejects overwriting a non-empty ALT.' );
npcink_governance_core_fail_closed_assert( 'npcink_governance_core_media_alt_missing_only' === $media_alt_overwrite_result->get_error_code(), 'Media ALT overwrite rejection uses a stable code.' );

$wpdb  = npcink_governance_core_fail_closed_reset_db();
$stack = npcink_governance_core_fail_closed_plan_stack();
$media_optimization_plan = npcink_governance_core_fail_closed_media_optimization_plan();
$unavailable = $stack['service']->create_from_plan( 'npcink-abilities-toolkit/build-media-optimization-plan', $media_optimization_plan );
npcink_governance_core_fail_closed_assert( is_wp_error( $unavailable ) && 'npcink_governance_core_plan_review_unavailable' === $unavailable->get_error_code() && ! $wpdb->rows( $stack['proposals']->table_name() ), 'Missing review provider must not degrade into generic intake.' );
require __DIR__ . '/plan-review-provider.php';
foreach ( array( null, 'media.write', array( 1 ), array( array() ), array( 'key' => 'media.write' ), array( '' ), array( 'media write' ), array( '<b>media.write</b>' ) ) as $bad_scopes ) {
	$invalid_plan = $media_optimization_plan;
	$invalid_plan['write_actions'][1]['required_scopes'] = $bad_scopes;
	$error = $stack['service']->create_from_plan( 'npcink-abilities-toolkit/build-media-optimization-plan', $invalid_plan );
	npcink_governance_core_fail_closed_assert( is_wp_error( $error ) && 'npcink_governance_core_plan_scopes_invalid' === $error->get_error_code() && 422 === $error->get_error_data()['status'] && ! $wpdb->rows( $stack['proposals']->table_name() ), 'Malformed scope hints reject the entire plan before persistence.' );
}
$media_optimization_plan['write_actions'][0]['required_scopes'] = array( 'media.write' );
$media_optimization_plan['direct_wordpress_write'] = true;
$media_optimization_plan['final_write_path'] = 'execute';
$media_optimization_result = $stack['service']->create_from_plan( 'npcink-abilities-toolkit/build-media-optimization-plan', $media_optimization_plan, array(), array( 'source' => 'toolbox_media_optimization' ) );
npcink_governance_core_fail_closed_assert( ! is_wp_error( $media_optimization_result ), 'Valid media optimization plan creates a Core proposal.' );
npcink_governance_core_fail_closed_assert( 1 === (int) ( $media_optimization_result['proposal_count'] ?? 0 ), 'Valid media optimization plan creates one batch proposal.' );
$media_optimization_proposal = is_array( $media_optimization_result['proposals'][0] ?? null ) ? $media_optimization_result['proposals'][0] : array();
npcink_governance_core_fail_closed_assert( array( 'media.write' ) === $media_optimization_proposal['input']['write_actions'][0]['required_scopes'] && array( 'media.write' ) === $media_optimization_proposal['preview']['actions'][0]['preview']['required_scopes'], 'Batch input and preview preserve dotted scope identifiers.' );
npcink_governance_core_fail_closed_assert( 'plan_to_proposal_batch' === (string) ( $media_optimization_proposal['preview']['source']['type'] ?? '' ), 'Media optimization plan stores batch proposal source.' );
npcink_governance_core_fail_closed_assert( 2 === count( (array) ( $media_optimization_proposal['input']['write_actions'] ?? array() ) ), 'Media optimization proposal stores metadata and derivative actions.' );
npcink_governance_core_fail_closed_assert( is_array( $media_optimization_proposal['preview']['media_optimization'] ?? null ), 'Media optimization proposal preserves optimization preview.' );
npcink_governance_core_fail_closed_assert( 'core-batch-review-summary-v1' === (string) ( $media_optimization_proposal['preview']['batch_review_summary']['summary_version'] ?? '' ), 'Media optimization proposal stores a stable batch review summary.' );
npcink_governance_core_fail_closed_assert( 2 === (int) ( $media_optimization_proposal['preview']['batch_review_summary']['action_count'] ?? 0 ), 'Media optimization batch review summary counts actions.' );
npcink_governance_core_fail_closed_assert( 'review_and_approve_or_reject' === (string) ( $media_optimization_proposal['preview']['batch_review_summary']['operator_next_action'] ?? '' ), 'Ready media optimization batch tells the operator to review and decide.' );
npcink_governance_core_fail_closed_assert( false === (bool) ( $media_optimization_proposal['preview']['batch_review_summary']['core_execution'] ?? true ), 'Media optimization batch review summary keeps Core execution disabled.' );

$review = $media_optimization_proposal['preview']['media_optimization'] ?? array();
npcink_governance_core_fail_closed_assert( false === ( $review['direct_wordpress_write'] ?? true ) && 'core_batch_proposal_required' === ( $review['final_write_path'] ?? null ), 'Only Core supplies write restrictions.' );
foreach ( $media_optimization_proposal['preview']['actions'] as $action ) {
	npcink_governance_core_fail_closed_assert( $review === $action['preview']['media_optimization'], 'Action and batch agree on review facts.' );
}
if ( ! getenv( 'NPCINK_TEST_TOOLKIT_DIR' ) ) {
	npcink_governance_core_fail_closed_assert( 1 === $GLOBALS['plan_review_count'], 'One projection for the complete multi-action plan.' );
}

$wpdb  = npcink_governance_core_fail_closed_reset_db();
$stack = npcink_governance_core_fail_closed_plan_stack();
$multi_media_optimization_plan = npcink_governance_core_fail_closed_media_optimization_plan();
$multi_media_optimization_plan['attachment_ids'] = array( 1493, 1494 );
$multi_media_optimization_plan['write_actions'][] = array(
	'action_id'         => 'update_media_details_1494',
	'target_ability_id' => 'npcink-abilities-toolkit/update-media-details',
	'input'             => array(
		'attachment_id'   => 1494,
		'title'           => 'Second optimized AI image',
		'alt'             => 'Second AI generated product image',
		'source_type'     => 'ai_generated',
		'dry_run'         => true,
		'commit'          => false,
		'idempotency_key' => 'media-optimize-metadata-1494',
	),
	'risk'              => 'medium',
	'requires_approval' => true,
	'commit_execution'  => false,
	'proposal_ready'    => true,
);
$multi_media_optimization_plan['write_actions'][] = array(
	'action_id'         => 'adopt_webp_derivative_1494',
	'target_ability_id' => 'npcink-abilities-toolkit/adopt-cloud-media-derivative',
	'input'             => array(
		'attachment_id'                  => 1494,
		'derivative_artifact'            => npcink_governance_core_fail_closed_media_derivative_artifact(
			array(
				'artifact_id'        => 'art_00000000000000000000000000001494',
				'suggested_filename' => 'optimized-1494.webp',
			)
		),
		'expected_current_mime_type'     => 'image/png',
		'expected_derivative_mime_type'  => 'image/webp',
		'dry_run'                        => true,
		'commit'                         => false,
		'idempotency_key'                => 'media-optimize-derivative-1494',
	),
	'risk'              => 'medium',
	'requires_approval' => true,
	'commit_execution'  => false,
	'proposal_ready'    => true,
);
$multi_media_optimization_result = $stack['service']->create_from_plan( 'npcink-abilities-toolkit/build-media-optimization-plan', $multi_media_optimization_plan, array(), array( 'source' => 'toolbox_media_optimization' ) );
npcink_governance_core_fail_closed_assert( ! is_wp_error( $multi_media_optimization_result ), 'Valid multi-attachment media optimization plan creates a Core proposal.' );
npcink_governance_core_fail_closed_assert( 1 === (int) ( $multi_media_optimization_result['proposal_count'] ?? 0 ), 'Valid multi-attachment media optimization plan creates one batch proposal.' );
$multi_media_optimization_proposal = is_array( $multi_media_optimization_result['proposals'][0] ?? null ) ? $multi_media_optimization_result['proposals'][0] : array();
npcink_governance_core_fail_closed_assert( 4 === count( (array) ( $multi_media_optimization_proposal['input']['write_actions'] ?? array() ) ), 'Multi-attachment media optimization proposal stores all metadata and derivative actions.' );

$wpdb  = npcink_governance_core_fail_closed_reset_db();
$stack = npcink_governance_core_fail_closed_plan_stack();
$too_many_media_actions = npcink_governance_core_fail_closed_media_optimization_plan();
$base_media_actions = $too_many_media_actions['write_actions'];
$too_many_media_actions['attachment_ids'] = array();
$too_many_media_actions['write_actions'] = array();
for ( $i = 0; $i < 6; $i++ ) {
	$attachment_id = 2000 + $i;
	$metadata_action = $base_media_actions[0];
	$derivative_action = $base_media_actions[1];
	$metadata_action['action_id'] = 'update_media_details_' . $attachment_id;
	$metadata_action['input']['attachment_id'] = $attachment_id;
	$metadata_action['input']['idempotency_key'] = 'media-optimize-metadata-' . $attachment_id;
	$derivative_action['action_id'] = 'adopt_webp_derivative_' . $attachment_id;
	$derivative_action['input']['attachment_id'] = $attachment_id;
	$derivative_action['input']['derivative_artifact'] = npcink_governance_core_fail_closed_media_derivative_artifact(
		array(
			'artifact_id'        => 'art_' . str_pad( dechex( $attachment_id ), 32, '0', STR_PAD_LEFT ),
			'suggested_filename' => 'optimized-' . $attachment_id . '.webp',
		)
	);
	$derivative_action['input']['idempotency_key'] = 'media-optimize-derivative-' . $attachment_id;
	$too_many_media_actions['attachment_ids'][] = $attachment_id;
	$too_many_media_actions['write_actions'][] = $metadata_action;
	$too_many_media_actions['write_actions'][] = $derivative_action;
}
$too_many_media_actions_result = $stack['service']->create_from_plan( 'npcink-abilities-toolkit/build-media-optimization-plan', $too_many_media_actions );
npcink_governance_core_fail_closed_assert( is_wp_error( $too_many_media_actions_result ), 'Media optimization plan with too many actions is rejected.' );
npcink_governance_core_fail_closed_assert( 'npcink_governance_core_media_optimization_actions_rejected' === $too_many_media_actions_result->get_error_code(), 'Media optimization action limit rejection uses stable error code.' );
npcink_governance_core_fail_closed_assert( 0 === count( $wpdb->rows( $proposal_table ) ), 'Oversized media optimization plan stores no proposal row.' );

$wpdb  = npcink_governance_core_fail_closed_reset_db();
$stack = npcink_governance_core_fail_closed_plan_stack();
$media_optimization_missing_derivative = npcink_governance_core_fail_closed_media_optimization_plan();
array_pop( $media_optimization_missing_derivative['write_actions'] );
$media_optimization_missing_result = $stack['service']->create_from_plan( 'npcink-abilities-toolkit/build-media-optimization-plan', $media_optimization_missing_derivative );
npcink_governance_core_fail_closed_assert( is_wp_error( $media_optimization_missing_result ), 'Media optimization plan without derivative adoption is rejected.' );
npcink_governance_core_fail_closed_assert( 'npcink_governance_core_media_optimization_actions_missing' === $media_optimization_missing_result->get_error_code(), 'Media optimization missing action rejection uses stable error code.' );

$wpdb  = npcink_governance_core_fail_closed_reset_db();
$stack = npcink_governance_core_fail_closed_plan_stack();
$media_optimization_mismatch = npcink_governance_core_fail_closed_media_optimization_plan();
$media_optimization_mismatch['write_actions'][1]['input']['attachment_id'] = 1494;
$media_optimization_mismatch_result = $stack['service']->create_from_plan( 'npcink-abilities-toolkit/build-media-optimization-plan', $media_optimization_mismatch );
npcink_governance_core_fail_closed_assert( is_wp_error( $media_optimization_mismatch_result ), 'Media optimization plan with unpaired attachment actions is rejected.' );
npcink_governance_core_fail_closed_assert( 'npcink_governance_core_media_optimization_attachment_mismatch' === $media_optimization_mismatch_result->get_error_code(), 'Media optimization attachment mismatch uses stable error code.' );

$wpdb  = npcink_governance_core_fail_closed_reset_db();
$stack = npcink_governance_core_fail_closed_plan_stack();
$media_optimization_split_repair = npcink_governance_core_fail_closed_media_optimization_plan();
$media_optimization_split_repair['write_actions'][] = array(
	'action_id'         => 'repair_inline_media_reference',
	'target_ability_id' => 'npcink-abilities-toolkit/patch-post-content',
	'input'             => array(
		'post_id'          => 8842,
		'operations'       => array(
			array(
				'op'      => 'replace',
				'find'    => 'https://example.test/wp-content/uploads/2026/06/workflow-diagram-image-300x162.jpg',
				'replace' => 'https://example.test/wp-content/uploads/2026/06/customer-approved-diagram.webp',
				'limit'   => 1,
			),
		),
		'dry_run'          => true,
		'commit'           => false,
		'idempotency_key'  => 'media-optimize-reference-repair-1493',
	),
	'risk'              => 'medium',
	'requires_approval' => true,
	'commit_execution'  => false,
	'proposal_ready'    => true,
);
$media_optimization_split_repair_result = $stack['service']->create_from_plan( 'npcink-abilities-toolkit/build-media-optimization-plan', $media_optimization_split_repair );
npcink_governance_core_fail_closed_assert( is_wp_error( $media_optimization_split_repair_result ), 'Media optimization plan with separate post-content repair action is rejected.' );
npcink_governance_core_fail_closed_assert( 'npcink_governance_core_media_optimization_reference_repair_split' === $media_optimization_split_repair_result->get_error_code(), 'Media optimization split repair rejection uses stable error code.' );

$wpdb  = npcink_governance_core_fail_closed_reset_db();
$stack = npcink_governance_core_fail_closed_plan_stack();
$media_adoption_enhancement_plan = npcink_governance_core_fail_closed_media_adoption_enhancement_plan();
$media_adoption_enhancement_result = $stack['service']->create_from_plan( 'npcink-abilities-toolkit/build-media-adoption-enhancement-plan', $media_adoption_enhancement_plan, array(), array( 'source' => 'abilities_media_adoption_enhancement' ) );
npcink_governance_core_fail_closed_assert( ! is_wp_error( $media_adoption_enhancement_result ), 'Valid media adoption enhancement plan creates a Core proposal.' );
npcink_governance_core_fail_closed_assert( 1 === (int) ( $media_adoption_enhancement_result['proposal_count'] ?? 0 ), 'Valid media adoption enhancement plan creates one batch proposal.' );
$media_adoption_enhancement_proposal = is_array( $media_adoption_enhancement_result['proposals'][0] ?? null ) ? $media_adoption_enhancement_result['proposals'][0] : array();
npcink_governance_core_fail_closed_assert( 'plan_to_proposal_batch' === (string) ( $media_adoption_enhancement_proposal['preview']['source']['type'] ?? '' ), 'Media adoption enhancement plan stores batch proposal source.' );
npcink_governance_core_fail_closed_assert( 3 === count( (array) ( $media_adoption_enhancement_proposal['input']['write_actions'] ?? array() ) ), 'Media adoption enhancement proposal stores upload, optimize, and repair actions.' );
npcink_governance_core_fail_closed_assert( is_array( $media_adoption_enhancement_proposal['preview']['media_adoption_enhancement'] ?? null ), 'Media adoption enhancement proposal preserves enhancement preview.' );
npcink_governance_core_fail_closed_assert( 'https://images.example.test/generated-dashboard.png' === (string) ( $media_adoption_enhancement_proposal['preview']['media_adoption_enhancement']['source_url'] ?? '' ), 'Media adoption enhancement preview preserves nested media source URL.' );
npcink_governance_core_fail_closed_assert( 'https://example.test/wp-content/uploads/2026/06/old-dashboard.png' === (string) ( $media_adoption_enhancement_proposal['preview']['media_adoption_enhancement']['old_url'] ?? '' ), 'Media adoption enhancement preview preserves nested old URL.' );
npcink_governance_core_fail_closed_assert( 3 === (int) ( $media_adoption_enhancement_proposal['preview']['media_adoption_enhancement']['action_count'] ?? 0 ), 'Media adoption enhancement preview preserves top-level action count.' );
npcink_governance_core_fail_closed_assert( '$outputs.upload-media-asset.attachment_id' === (string) ( $media_adoption_enhancement_proposal['input']['write_actions'][1]['input']['attachment_id'] ?? '' ), 'Media adoption enhancement optimize action preserves upload output reference.' );
npcink_governance_core_fail_closed_assert( '$outputs.optimize-media-asset.derivative_url' === (string) ( $media_adoption_enhancement_proposal['input']['write_actions'][2]['input']['operations'][0]['replace'] ?? '' ), 'Media adoption enhancement repair action preserves derivative URL output reference.' );

$wpdb  = npcink_governance_core_fail_closed_reset_db();
$stack = npcink_governance_core_fail_closed_plan_stack();
$media_adoption_missing_optimize = npcink_governance_core_fail_closed_media_adoption_enhancement_plan();
array_splice( $media_adoption_missing_optimize['write_actions'], 1, 1 );
$media_adoption_missing_optimize_result = $stack['service']->create_from_plan( 'npcink-abilities-toolkit/build-media-adoption-enhancement-plan', $media_adoption_missing_optimize );
npcink_governance_core_fail_closed_assert( is_wp_error( $media_adoption_missing_optimize_result ), 'Media adoption enhancement plan without optimize action is rejected.' );
npcink_governance_core_fail_closed_assert( 'npcink_governance_core_media_adoption_enhancement_actions_missing' === $media_adoption_missing_optimize_result->get_error_code(), 'Media adoption enhancement missing optimize rejection uses stable error code.' );

$wpdb  = npcink_governance_core_fail_closed_reset_db();
$stack = npcink_governance_core_fail_closed_plan_stack();
$media_adoption_bad_repair = npcink_governance_core_fail_closed_media_adoption_enhancement_plan();
$media_adoption_bad_repair['write_actions'][2]['input']['operations'][0]['replace'] = 'https://example.test/wp-content/uploads/2026/06/unreviewed.webp';
$media_adoption_bad_repair_result = $stack['service']->create_from_plan( 'npcink-abilities-toolkit/build-media-adoption-enhancement-plan', $media_adoption_bad_repair );
npcink_governance_core_fail_closed_assert( is_wp_error( $media_adoption_bad_repair_result ), 'Media adoption enhancement plan with literal repair replacement URL is rejected.' );
npcink_governance_core_fail_closed_assert( 'npcink_governance_core_media_adoption_enhancement_patch_invalid' === $media_adoption_bad_repair_result->get_error_code(), 'Media adoption enhancement repair validation uses stable error code.' );

$wpdb  = npcink_governance_core_fail_closed_reset_db();
$stack = npcink_governance_core_fail_closed_plan_stack();
$media_rename_plan = npcink_governance_core_fail_closed_media_rename_plan();
$media_rename_plan['write_actions'][0]['required_scopes'] = array( 'media.write' );
$media_rename_result = $stack['service']->create_from_plan( 'npcink-abilities-toolkit/build-media-rename-plan', $media_rename_plan, array(), array( 'source' => 'abilities_media_rename' ) );
npcink_governance_core_fail_closed_assert( ! is_wp_error( $media_rename_result ), 'Valid media rename plan creates a Core proposal.' );
npcink_governance_core_fail_closed_assert( 1 === (int) ( $media_rename_result['proposal_count'] ?? 0 ), 'Valid media rename plan creates one proposal.' );
$media_rename_proposal = is_array( $media_rename_result['proposals'][0] ?? null ) ? $media_rename_result['proposals'][0] : array();
npcink_governance_core_fail_closed_assert( array( 'media.write' ) === $media_rename_proposal['preview']['required_scopes'], 'Single action review preserves dotted scope identifiers.' );
npcink_governance_core_fail_closed_assert( 'npcink-abilities-toolkit/rename-media-file' === (string) ( $media_rename_proposal['ability_id'] ?? '' ), 'Media rename plan creates a rename-media-file proposal.' );
npcink_governance_core_fail_closed_assert( is_array( $media_rename_proposal['preview']['media_rename'] ?? null ), 'Media rename proposal preserves rename preview.' );

$wpdb  = npcink_governance_core_fail_closed_reset_db();
$stack = npcink_governance_core_fail_closed_plan_stack();
$media_rename_missing_target = npcink_governance_core_fail_closed_media_rename_plan();
unset( $media_rename_missing_target['write_actions'][0]['input']['target_file_name'] );
$media_rename_missing_target_result = $stack['service']->create_from_plan( 'npcink-abilities-toolkit/build-media-rename-plan', $media_rename_missing_target );
npcink_governance_core_fail_closed_assert( is_wp_error( $media_rename_missing_target_result ), 'Media rename plan without target file name is rejected.' );
npcink_governance_core_fail_closed_assert( 'npcink_governance_core_media_rename_target_file_missing' === $media_rename_missing_target_result->get_error_code(), 'Media rename missing target file rejection uses stable error code.' );

$wpdb  = npcink_governance_core_fail_closed_reset_db();
$stack = npcink_governance_core_fail_closed_plan_stack();
$media_rename_mismatch = npcink_governance_core_fail_closed_media_rename_plan();
$media_rename_mismatch['write_actions'][0]['input']['attachment_id'] = 1494;
$media_rename_mismatch_result = $stack['service']->create_from_plan( 'npcink-abilities-toolkit/build-media-rename-plan', $media_rename_mismatch );
npcink_governance_core_fail_closed_assert( is_wp_error( $media_rename_mismatch_result ), 'Media rename plan spanning multiple attachments is rejected.' );
npcink_governance_core_fail_closed_assert( 'npcink_governance_core_media_rename_attachment_mismatch' === $media_rename_mismatch_result->get_error_code(), 'Media rename attachment mismatch uses stable error code.' );

$wpdb  = npcink_governance_core_fail_closed_reset_db();
$stack = npcink_governance_core_fail_closed_plan_stack();
$pattern_page_plan = npcink_governance_core_fail_closed_pattern_page_plan();
$pattern_id = 'npcink-abilities-toolkit/build-pattern-page-plan';
$missing_contract = $stack['service']->create_from_plan( $pattern_id, $pattern_page_plan );
npcink_governance_core_fail_closed_assert( is_wp_error( $missing_contract ) && 'npcink_governance_core_plan_review_unavailable' === $missing_contract->get_error_code() && 409 === $missing_contract->get_error_data()['status'] && ! $wpdb->rows( $stack['proposals']->table_name() ), 'Missing draft contract cannot create a generic proposal.' );
// These must fail in Core even before the provider is available.
foreach ( array( 'commit' => true, 'post_id' => 42 ) as $field => $value ) {
	$changed = $pattern_page_plan;
	$changed['write_actions'][1]['input'][ $field ] = $value;
	$denied = $stack['service']->create_from_plan( $pattern_id, $changed );
	$reason = 'commit' === $field ? 'commit_rejected' : 'output_reference_required';
	npcink_governance_core_fail_closed_assert( is_wp_error( $denied ) && 'npcink_governance_core_pattern_page_' . $reason === $denied->get_error_code() && ! $wpdb->rows( $stack['proposals']->table_name() ), 'Core independently binds draft action: ' . $field );
}
require __DIR__ . '/draft-block-provider.php';
$changed = $pattern_page_plan;
$changed['write_actions'][1]['input']['blocks'][0]['attrs']['class.Name'] = 'unlisted';
$denied = $stack['service']->create_from_plan( $pattern_id, $changed );
npcink_governance_core_fail_closed_assert( is_wp_error( $denied ) && 'npcink_governance_core_block_key_invalid' === $denied->get_error_code() && ! $wpdb->rows( $stack['proposals']->table_name() ), 'Storage may not turn a different key into an approved className.' );
$changed = $pattern_page_plan;
$changed['allowed_classes'][] = 'unlisted';
$changed['write_actions'][1]['input']['blocks'][0]['innerBlocks'][0]['attrs']['className'] = 'unlisted';
$denied = $stack['service']->create_from_plan( $pattern_id, $changed );
npcink_governance_core_fail_closed_assert( is_wp_error( $denied ) && 'npcink_governance_core_pattern_page_class_rejected' === $denied->get_error_code() && ! $wpdb->rows( $stack['proposals']->table_name() ), 'Self-declared nested classes cannot expand the installed pattern list.' );
$pattern_page_result = $stack['service']->create_from_plan( 'npcink-abilities-toolkit/build-pattern-page-plan', $pattern_page_plan, array(), array( 'source' => 'abilities_pattern_page' ) );
npcink_governance_core_fail_closed_assert( ! is_wp_error( $pattern_page_result ), 'Valid pattern page plan creates a Core proposal.' );
npcink_governance_core_fail_closed_assert( 1 === (int) ( $pattern_page_result['proposal_count'] ?? 0 ), 'Valid pattern page plan creates one batch proposal.' );
$pattern_page_proposal = is_array( $pattern_page_result['proposals'][0] ?? null ) ? $pattern_page_result['proposals'][0] : array();
npcink_governance_core_fail_closed_assert( 'plan_to_proposal_batch' === (string) ( $pattern_page_proposal['preview']['source']['type'] ?? '' ), 'Pattern page plan stores batch proposal source.' );
npcink_governance_core_fail_closed_assert( is_array( $pattern_page_proposal['preview']['pattern_page'] ?? null ), 'Pattern page proposal preserves pattern page preview.' );
npcink_governance_core_fail_closed_assert( 'openai-style-landing' === (string) ( $pattern_page_proposal['preview']['pattern_page']['pattern_id'] ?? '' ), 'Pattern page preview preserves pattern id.' );
npcink_governance_core_fail_closed_assert( 2 === count( (array) ( $pattern_page_proposal['input']['write_actions'] ?? array() ) ), 'Pattern page proposal stores create and block update actions.' );
npcink_governance_core_fail_closed_assert( '$outputs.create-pattern-page.post_id' === (string) ( $pattern_page_proposal['input']['write_actions'][1]['input']['post_id'] ?? '' ), 'Pattern page update action preserves output reference.' );
$pattern_page_block = $pattern_page_proposal['input']['write_actions'][1]['input']['blocks'][0] ?? array();
npcink_governance_core_fail_closed_assert( is_array( $pattern_page_block ) && isset( $pattern_page_block['blockName'] ) && ! isset( $pattern_page_block['blockname'] ), 'Pattern page proposal preserves Gutenberg blockName key case.' );
npcink_governance_core_fail_closed_assert( isset( $pattern_page_block['innerBlocks'] ) && ! isset( $pattern_page_block['innerblocks'] ), 'Pattern page proposal preserves Gutenberg innerBlocks key case.' );

$wpdb  = npcink_governance_core_fail_closed_reset_db();
$stack = npcink_governance_core_fail_closed_plan_stack();
$pattern_page_bad_class = npcink_governance_core_fail_closed_pattern_page_plan();
$pattern_page_bad_class['write_actions'][1]['input']['blocks'][0]['attrs']['className'] = 'npcink-ai-page rogue-class';
$pattern_page_bad_class_result = $stack['service']->create_from_plan( 'npcink-abilities-toolkit/build-pattern-page-plan', $pattern_page_bad_class );
npcink_governance_core_fail_closed_assert( is_wp_error( $pattern_page_bad_class_result ), 'Pattern page plan with non-allowlisted block class is rejected.' );
npcink_governance_core_fail_closed_assert( 'npcink_governance_core_pattern_page_class_rejected' === $pattern_page_bad_class_result->get_error_code(), 'Pattern page class rejection uses stable error code.' );

$wpdb  = npcink_governance_core_fail_closed_reset_db();
$stack = npcink_governance_core_fail_closed_plan_stack();
$block_theme_site_plan = npcink_governance_core_fail_closed_block_theme_site_plan();
$block_theme_site_result = $stack['service']->create_from_plan( 'npcink-abilities-toolkit/build-block-theme-site-plan', $block_theme_site_plan, array(), array( 'source' => 'abilities_block_theme_site' ) );
npcink_governance_core_fail_closed_assert( ! is_wp_error( $block_theme_site_result ), 'Valid block theme site plan creates a Core proposal.' );
npcink_governance_core_fail_closed_assert( 1 === (int) ( $block_theme_site_result['proposal_count'] ?? 0 ), 'Valid block theme site plan creates one batch proposal.' );
$block_theme_site_proposal = is_array( $block_theme_site_result['proposals'][0] ?? null ) ? $block_theme_site_result['proposals'][0] : array();
npcink_governance_core_fail_closed_assert( 'plan_to_proposal_batch' === (string) ( $block_theme_site_proposal['preview']['source']['type'] ?? '' ), 'Block theme site plan stores batch proposal source.' );
npcink_governance_core_fail_closed_assert( is_array( $block_theme_site_proposal['preview']['block_theme_site'] ?? null ), 'Block theme site proposal preserves block theme preview.' );
npcink_governance_core_fail_closed_assert( 'create_wp_template_override' === (string) ( $block_theme_site_proposal['preview']['block_theme_site']['file_template_write_mode'] ?? '' ), 'Block theme site preview records file-template override mode.' );
npcink_governance_core_fail_closed_assert( 1 === count( (array) ( $block_theme_site_proposal['input']['write_actions'] ?? array() ) ), 'Block theme site proposal stores the template write action.' );
npcink_governance_core_fail_closed_assert( 'npcink-abilities-toolkit/upsert-template-blocks' === (string) ( $block_theme_site_proposal['input']['write_actions'][0]['target_ability_id'] ?? '' ), 'Block theme site proposal stores template override upsert action.' );
$block_theme_site_block = $block_theme_site_proposal['input']['write_actions'][0]['input']['blocks'][0] ?? array();
npcink_governance_core_fail_closed_assert( is_array( $block_theme_site_block ) && isset( $block_theme_site_block['blockName'] ) && ! isset( $block_theme_site_block['blockname'] ), 'Block theme site proposal preserves Gutenberg blockName key case.' );
npcink_governance_core_fail_closed_assert( isset( $block_theme_site_block['innerBlocks'] ) && ! isset( $block_theme_site_block['innerblocks'] ), 'Block theme site proposal preserves Gutenberg innerBlocks key case.' );

$wpdb  = npcink_governance_core_fail_closed_reset_db();
$stack = npcink_governance_core_fail_closed_plan_stack();
$block_theme_layout_plan = npcink_governance_core_fail_closed_block_theme_layout_plan();
$block_theme_layout_result = $stack['service']->create_from_plan( 'npcink-abilities-toolkit/build-block-theme-site-plan', $block_theme_layout_plan, array(), array( 'source' => 'abilities_block_theme_layout' ) );
npcink_governance_core_fail_closed_assert( ! is_wp_error( $block_theme_layout_result ), 'Valid block theme template layout plan creates a Core proposal.' );
npcink_governance_core_fail_closed_assert( 1 === (int) ( $block_theme_layout_result['proposal_count'] ?? 0 ), 'Valid block theme template layout plan creates one batch proposal.' );
$block_theme_layout_proposal = is_array( $block_theme_layout_result['proposals'][0] ?? null ) ? $block_theme_layout_result['proposals'][0] : array();
npcink_governance_core_fail_closed_assert( 'customize_template_layout' === (string) ( $block_theme_layout_proposal['preview']['block_theme_site']['intent'] ?? '' ), 'Block theme layout proposal preserves layout intent.' );
npcink_governance_core_fail_closed_assert( 'article_standard' === (string) ( $block_theme_layout_proposal['preview']['block_theme_site']['layout_profile'] ?? '' ), 'Block theme layout proposal preserves layout profile.' );
npcink_governance_core_fail_closed_assert( 'pass' === (string) ( $block_theme_layout_proposal['preview']['block_theme_site']['template_layout_contract']['contract_status'] ?? '' ), 'Block theme layout proposal preserves passing layout contract.' );

$wpdb  = npcink_governance_core_fail_closed_reset_db();
$stack = npcink_governance_core_fail_closed_plan_stack();
$block_theme_homepage_layout_plan = npcink_governance_core_fail_closed_block_theme_homepage_layout_plan();
$block_theme_homepage_layout_result = $stack['service']->create_from_plan( 'npcink-abilities-toolkit/build-block-theme-site-plan', $block_theme_homepage_layout_plan, array(), array( 'source' => 'abilities_block_theme_homepage_layout' ) );
npcink_governance_core_fail_closed_assert( ! is_wp_error( $block_theme_homepage_layout_result ), 'Valid block theme homepage layout plan with categories creates a Core proposal.' );
npcink_governance_core_fail_closed_assert( 1 === (int) ( $block_theme_homepage_layout_result['proposal_count'] ?? 0 ), 'Valid block theme homepage layout plan creates one batch proposal.' );
$block_theme_homepage_layout_proposal = is_array( $block_theme_homepage_layout_result['proposals'][0] ?? null ) ? $block_theme_homepage_layout_result['proposals'][0] : array();
npcink_governance_core_fail_closed_assert( 'homepage_landing' === (string) ( $block_theme_homepage_layout_proposal['preview']['block_theme_site']['layout_profile'] ?? '' ), 'Block theme homepage layout proposal preserves homepage layout profile.' );
$block_theme_homepage_blocks_json = wp_json_encode( $block_theme_homepage_layout_proposal['input']['write_actions'][0]['input']['blocks'] ?? array() );
npcink_governance_core_fail_closed_assert( is_string( $block_theme_homepage_blocks_json ) && false !== strpos( $block_theme_homepage_blocks_json, 'core\/categories' ), 'Block theme homepage layout proposal accepts core categories blocks.' );

$wpdb  = npcink_governance_core_fail_closed_reset_db();
$stack = npcink_governance_core_fail_closed_plan_stack();
$block_theme_layout_bad_profile = npcink_governance_core_fail_closed_block_theme_layout_plan();
$block_theme_layout_bad_profile['template_layout_contract']['profiles'][0]['layout_profile'] = 'arbitrary_layout';
$block_theme_layout_bad_profile_result = $stack['service']->create_from_plan( 'npcink-abilities-toolkit/build-block-theme-site-plan', $block_theme_layout_bad_profile );
npcink_governance_core_fail_closed_assert( is_wp_error( $block_theme_layout_bad_profile_result ), 'Block theme layout plan with unaccepted profile is rejected.' );
npcink_governance_core_fail_closed_assert( 'npcink_governance_core_block_theme_site_layout_profile_rejected' === $block_theme_layout_bad_profile_result->get_error_code(), 'Block theme layout profile rejection uses stable error code.' );

$wpdb  = npcink_governance_core_fail_closed_reset_db();
$stack = npcink_governance_core_fail_closed_plan_stack();
$block_theme_layout_missing_contract = npcink_governance_core_fail_closed_block_theme_layout_plan();
unset( $block_theme_layout_missing_contract['template_layout_contract'] );
$block_theme_layout_missing_contract_result = $stack['service']->create_from_plan( 'npcink-abilities-toolkit/build-block-theme-site-plan', $block_theme_layout_missing_contract );
npcink_governance_core_fail_closed_assert( is_wp_error( $block_theme_layout_missing_contract_result ), 'Block theme layout plan without a passing layout contract is rejected.' );
npcink_governance_core_fail_closed_assert( 'npcink_governance_core_block_theme_site_layout_contract_rejected' === $block_theme_layout_missing_contract_result->get_error_code(), 'Block theme layout contract rejection uses stable error code.' );

$wpdb  = npcink_governance_core_fail_closed_reset_db();
$stack = npcink_governance_core_fail_closed_plan_stack();
$block_theme_missing_roundtrip = npcink_governance_core_fail_closed_block_theme_layout_plan();
unset( $block_theme_missing_roundtrip['write_actions'][0]['input']['validate_roundtrip'] );
$block_theme_missing_roundtrip_result = $stack['service']->create_from_plan( 'npcink-abilities-toolkit/build-block-theme-site-plan', $block_theme_missing_roundtrip );
npcink_governance_core_fail_closed_assert( is_wp_error( $block_theme_missing_roundtrip_result ), 'Block theme layout plan without roundtrip validation evidence is rejected.' );
npcink_governance_core_fail_closed_assert( 'npcink_governance_core_block_theme_site_roundtrip_required' === $block_theme_missing_roundtrip_result->get_error_code(), 'Block theme layout roundtrip rejection uses stable error code.' );
npcink_governance_core_fail_closed_assert( 0 === count( $wpdb->rows( $proposal_table ) ), 'Block theme layout missing roundtrip stores no proposal row.' );

$wpdb  = npcink_governance_core_fail_closed_reset_db();
$stack = npcink_governance_core_fail_closed_plan_stack();
$block_theme_bad_block = npcink_governance_core_fail_closed_block_theme_layout_plan();
$block_theme_bad_block['write_actions'][0]['input']['blocks'][1]['innerBlocks'][] = array(
	'blockName'    => 'core/html',
	'attrs'        => array(),
	'innerBlocks'  => array(),
	'innerHTML'    => '<script>alert("blocked")</script>',
	'innerContent' => array( '<script>alert("blocked")</script>' ),
);
$block_theme_bad_block_result = $stack['service']->create_from_plan( 'npcink-abilities-toolkit/build-block-theme-site-plan', $block_theme_bad_block );
npcink_governance_core_fail_closed_assert( is_wp_error( $block_theme_bad_block_result ), 'Block theme layout plan with raw HTML block is rejected.' );
npcink_governance_core_fail_closed_assert( 'npcink_governance_core_block_theme_site_block_rejected' === $block_theme_bad_block_result->get_error_code(), 'Block theme raw HTML block rejection uses stable error code.' );
npcink_governance_core_fail_closed_assert( 0 === count( $wpdb->rows( $proposal_table ) ), 'Block theme raw HTML block stores no proposal row.' );

$wpdb  = npcink_governance_core_fail_closed_reset_db();
$stack = npcink_governance_core_fail_closed_plan_stack();
$block_theme_navigation_block = npcink_governance_core_fail_closed_block_theme_layout_plan();
$block_theme_navigation_block['write_actions'][0]['input']['blocks'][1]['innerBlocks'][] = array(
	'blockName'    => 'core/navigation',
	'attrs'        => array( 'ref' => 1 ),
	'innerBlocks'  => array(),
	'innerHTML'    => '',
	'innerContent' => array(),
);
$block_theme_navigation_block_result = $stack['service']->create_from_plan( 'npcink-abilities-toolkit/build-block-theme-site-plan', $block_theme_navigation_block );
npcink_governance_core_fail_closed_assert( is_wp_error( $block_theme_navigation_block_result ), 'Block theme layout plan with navigation block is rejected.' );
npcink_governance_core_fail_closed_assert( 'npcink_governance_core_block_theme_site_block_rejected' === $block_theme_navigation_block_result->get_error_code(), 'Block theme navigation block rejection uses stable error code.' );
npcink_governance_core_fail_closed_assert( 0 === count( $wpdb->rows( $proposal_table ) ), 'Block theme navigation block stores no proposal row.' );

$wpdb  = npcink_governance_core_fail_closed_reset_db();
$stack = npcink_governance_core_fail_closed_plan_stack();
$block_theme_script_html = npcink_governance_core_fail_closed_block_theme_layout_plan();
$block_theme_script_html['write_actions'][0]['input']['blocks'][1]['innerHTML'] = '<main><iframe src="https://example.com"></iframe></main>';
$block_theme_script_html['write_actions'][0]['input']['blocks'][1]['innerContent'] = array( '<main><iframe src="https://example.com"></iframe></main>' );
$block_theme_script_html_result = $stack['service']->create_from_plan( 'npcink-abilities-toolkit/build-block-theme-site-plan', $block_theme_script_html );
npcink_governance_core_fail_closed_assert( is_wp_error( $block_theme_script_html_result ), 'Block theme layout plan with embedded HTML is rejected.' );
npcink_governance_core_fail_closed_assert( 'npcink_governance_core_block_theme_site_block_rejected' === $block_theme_script_html_result->get_error_code(), 'Block theme embedded HTML rejection uses stable error code.' );
npcink_governance_core_fail_closed_assert( 0 === count( $wpdb->rows( $proposal_table ) ), 'Block theme embedded HTML stores no proposal row.' );

$wpdb  = npcink_governance_core_fail_closed_reset_db();
$stack = npcink_governance_core_fail_closed_plan_stack();
$block_theme_bad_slug = npcink_governance_core_fail_closed_block_theme_layout_plan();
$block_theme_bad_slug['write_actions'][0]['input']['slug'] = 'archive-product';
$block_theme_bad_slug_result = $stack['service']->create_from_plan( 'npcink-abilities-toolkit/build-block-theme-site-plan', $block_theme_bad_slug );
npcink_governance_core_fail_closed_assert( is_wp_error( $block_theme_bad_slug_result ), 'Block theme layout plan for a non-allowlisted template slug is rejected.' );
npcink_governance_core_fail_closed_assert( 'npcink_governance_core_block_theme_site_template_rejected' === $block_theme_bad_slug_result->get_error_code(), 'Block theme template slug rejection uses stable error code.' );
npcink_governance_core_fail_closed_assert( 0 === count( $wpdb->rows( $proposal_table ) ), 'Block theme bad slug stores no proposal row.' );

$wpdb  = npcink_governance_core_fail_closed_reset_db();
$stack = npcink_governance_core_fail_closed_plan_stack();
$too_many_global_actions = npcink_governance_core_fail_closed_block_theme_site_plan();
$base_block_theme_action = $too_many_global_actions['write_actions'][0];
$too_many_global_actions['write_actions'] = array();
for ( $i = 0; $i < 26; $i++ ) {
	$action = $base_block_theme_action;
	$action['action_id'] = 'upsert-template-global-limit-' . $i;
	$action['input']['slug'] = 'single-global-limit-' . $i;
	$action['input']['source_template_id'] = 'twentytwentyfive//single-global-limit-' . $i;
	$action['input']['idempotency_key'] = 'block-theme-site-global-limit-' . $i;
	$too_many_global_actions['write_actions'][] = $action;
}
$too_many_global_actions_result = $stack['service']->create_from_plan( 'npcink-abilities-toolkit/build-block-theme-site-plan', $too_many_global_actions );
npcink_governance_core_fail_closed_assert( is_wp_error( $too_many_global_actions_result ), 'Plan with too many write actions is rejected before proposal creation.' );
npcink_governance_core_fail_closed_assert( 'npcink_governance_core_plan_too_many_actions' === $too_many_global_actions_result->get_error_code(), 'Global plan action limit rejection uses stable error code.' );
npcink_governance_core_fail_closed_assert( 0 === count( $wpdb->rows( $proposal_table ) ), 'Plan over global action limit stores no proposal row.' );

$wpdb  = npcink_governance_core_fail_closed_reset_db();
$stack = npcink_governance_core_fail_closed_plan_stack();
$too_many_block_theme_actions = npcink_governance_core_fail_closed_block_theme_site_plan();
$base_block_theme_action = $too_many_block_theme_actions['write_actions'][0];
$too_many_block_theme_actions['write_actions'] = array();
for ( $i = 0; $i < 11; $i++ ) {
	$action = $base_block_theme_action;
	$action['action_id'] = 'upsert-template-block-limit-' . $i;
	$action['input']['slug'] = 'single-block-limit-' . $i;
	$action['input']['source_template_id'] = 'twentytwentyfive//single-block-limit-' . $i;
	$action['input']['idempotency_key'] = 'block-theme-site-block-limit-' . $i;
	$too_many_block_theme_actions['write_actions'][] = $action;
}
$too_many_block_theme_actions_result = $stack['service']->create_from_plan( 'npcink-abilities-toolkit/build-block-theme-site-plan', $too_many_block_theme_actions );
npcink_governance_core_fail_closed_assert( is_wp_error( $too_many_block_theme_actions_result ), 'Block theme site plan with too many template actions is rejected.' );
npcink_governance_core_fail_closed_assert( 'npcink_governance_core_block_theme_site_actions_rejected' === $too_many_block_theme_actions_result->get_error_code(), 'Block theme site action limit rejection uses stable error code.' );
npcink_governance_core_fail_closed_assert( 0 === count( $wpdb->rows( $proposal_table ) ), 'Oversized block theme site plan stores no proposal row.' );

$wpdb  = npcink_governance_core_fail_closed_reset_db();
$stack = npcink_governance_core_fail_closed_plan_stack();
$block_theme_site_bad_target = npcink_governance_core_fail_closed_block_theme_site_plan();
$block_theme_site_bad_target['write_actions'][0]['target_ability_id'] = 'npcink-abilities-toolkit/update-post-blocks';
$block_theme_site_bad_target_result = $stack['service']->create_from_plan( 'npcink-abilities-toolkit/build-block-theme-site-plan', $block_theme_site_bad_target );
npcink_governance_core_fail_closed_assert( is_wp_error( $block_theme_site_bad_target_result ), 'Block theme site plan with non-template target is rejected.' );
npcink_governance_core_fail_closed_assert( 'npcink_governance_core_block_theme_site_target_rejected' === $block_theme_site_bad_target_result->get_error_code(), 'Block theme site target rejection uses stable error code.' );

$wpdb  = npcink_governance_core_fail_closed_reset_db();
$stack = npcink_governance_core_fail_closed_plan_stack();
$block_theme_site_missing_slug = npcink_governance_core_fail_closed_block_theme_site_plan();
unset( $block_theme_site_missing_slug['write_actions'][0]['input']['slug'] );
$block_theme_site_missing_slug_result = $stack['service']->create_from_plan( 'npcink-abilities-toolkit/build-block-theme-site-plan', $block_theme_site_missing_slug );
npcink_governance_core_fail_closed_assert( is_wp_error( $block_theme_site_missing_slug_result ), 'Block theme site template override without slug is rejected.' );
npcink_governance_core_fail_closed_assert( 'npcink_governance_core_block_theme_site_upsert_target_missing' === $block_theme_site_missing_slug_result->get_error_code(), 'Block theme site missing slug rejection uses stable error code.' );

$wpdb  = npcink_governance_core_fail_closed_reset_db();
$stack = npcink_governance_core_fail_closed_plan_stack();
$article_block_plan = npcink_governance_core_fail_closed_article_block_plan();
$article_block_result = $stack['service']->create_from_plan( 'npcink-abilities-toolkit/build-article-block-plan', $article_block_plan, array(), array( 'source' => 'abilities_article_block' ) );
npcink_governance_core_fail_closed_assert( ! is_wp_error( $article_block_result ), 'Valid article block plan creates a Core proposal.' );
npcink_governance_core_fail_closed_assert( 1 === (int) ( $article_block_result['proposal_count'] ?? 0 ), 'Valid article block plan creates one batch proposal.' );
$article_block_proposal = is_array( $article_block_result['proposals'][0] ?? null ) ? $article_block_result['proposals'][0] : array();
npcink_governance_core_fail_closed_assert( 'plan_to_proposal_batch' === (string) ( $article_block_proposal['preview']['source']['type'] ?? '' ), 'Article block plan stores batch proposal source.' );
npcink_governance_core_fail_closed_assert( is_array( $article_block_proposal['preview']['article_block'] ?? null ), 'Article block proposal preserves article block preview.' );
npcink_governance_core_fail_closed_assert( 'comparison-review' === (string) ( $article_block_proposal['preview']['article_block']['article_template'] ?? '' ), 'Article block preview preserves article template.' );
npcink_governance_core_fail_closed_assert( 2 === count( (array) ( $article_block_proposal['input']['write_actions'] ?? array() ) ), 'Article block proposal stores create and block update actions.' );
npcink_governance_core_fail_closed_assert( '$outputs.create-article-draft.post_id' === (string) ( $article_block_proposal['input']['write_actions'][1]['input']['post_id'] ?? '' ), 'Article block update action preserves output reference.' );
$article_block = $article_block_proposal['input']['write_actions'][1]['input']['blocks'][0] ?? array();
npcink_governance_core_fail_closed_assert( is_array( $article_block ) && isset( $article_block['blockName'] ) && ! isset( $article_block['blockname'] ), 'Article block proposal preserves Gutenberg blockName key case.' );

$wpdb  = npcink_governance_core_fail_closed_reset_db();
$stack = npcink_governance_core_fail_closed_plan_stack();
$article_block_bad_class = npcink_governance_core_fail_closed_article_block_plan();
$article_block_bad_class['write_actions'][1]['input']['blocks'][0]['attrs']['className'] = 'rogue-class';
$article_block_bad_class_result = $stack['service']->create_from_plan( 'npcink-abilities-toolkit/build-article-block-plan', $article_block_bad_class );
npcink_governance_core_fail_closed_assert( is_wp_error( $article_block_bad_class_result ), 'Article block plan with custom block class is rejected.' );
npcink_governance_core_fail_closed_assert( 'npcink_governance_core_article_block_class_rejected' === $article_block_bad_class_result->get_error_code(), 'Article block class rejection uses stable error code.' );

$wpdb  = npcink_governance_core_fail_closed_reset_db();
$stack = npcink_governance_core_fail_closed_plan_stack();
$image_candidate_plan = npcink_governance_core_fail_closed_image_candidate_adoption_plan();
$image_candidate_result = $stack['service']->create_from_plan( 'npcink-abilities-toolkit/build-image-candidate-adoption-plan', $image_candidate_plan, array(), array( 'source' => 'toolbox_image_candidate_adoption' ) );
npcink_governance_core_fail_closed_assert( ! is_wp_error( $image_candidate_result ), 'Valid image candidate adoption plan creates a Core proposal.' );
npcink_governance_core_fail_closed_assert( 1 === (int) ( $image_candidate_result['proposal_count'] ?? 0 ), 'Valid image candidate adoption plan creates one batch proposal.' );
$image_candidate_proposal = is_array( $image_candidate_result['proposals'][0] ?? null ) ? $image_candidate_result['proposals'][0] : array();
npcink_governance_core_fail_closed_assert( 'plan_to_proposal_batch' === (string) ( $image_candidate_proposal['preview']['source']['type'] ?? '' ), 'Image candidate adoption plan stores batch proposal source.' );
npcink_governance_core_fail_closed_assert( 3 === count( (array) ( $image_candidate_proposal['input']['write_actions'] ?? array() ) ), 'Image candidate adoption proposal stores media import, metadata, and featured-image actions.' );

$wpdb  = npcink_governance_core_fail_closed_reset_db();
$stack = npcink_governance_core_fail_closed_plan_stack();
$image_candidate_missing_contract = npcink_governance_core_fail_closed_image_candidate_adoption_plan();
unset( $image_candidate_missing_contract['candidate_contract_version'] );
unset( $image_candidate_missing_contract['selected_image_candidate']['contract_version'] );
$image_candidate_missing_contract_result = $stack['service']->create_from_plan( 'npcink-abilities-toolkit/build-image-candidate-adoption-plan', $image_candidate_missing_contract );
npcink_governance_core_fail_closed_assert( is_wp_error( $image_candidate_missing_contract_result ), 'Image candidate adoption plan without candidate contract is rejected.' );
npcink_governance_core_fail_closed_assert( 'npcink_governance_core_image_candidate_contract_missing' === $image_candidate_missing_contract_result->get_error_code(), 'Image candidate missing contract rejection uses stable error code.' );

$wpdb  = npcink_governance_core_fail_closed_reset_db();
$stack = npcink_governance_core_fail_closed_plan_stack();
$image_candidate_bad_source = npcink_governance_core_fail_closed_image_candidate_adoption_plan();
$image_candidate_bad_source['write_actions'][0]['input']['source_type'] = 'unsupported';
$image_candidate_bad_source_result = $stack['service']->create_from_plan( 'npcink-abilities-toolkit/build-image-candidate-adoption-plan', $image_candidate_bad_source );
npcink_governance_core_fail_closed_assert( is_wp_error( $image_candidate_bad_source_result ), 'Image candidate adoption plan with invalid source_type is rejected.' );
npcink_governance_core_fail_closed_assert( 'npcink_governance_core_image_candidate_source_type_invalid' === $image_candidate_bad_source_result->get_error_code(), 'Image candidate invalid source type rejection uses stable error code.' );

$wpdb  = npcink_governance_core_fail_closed_reset_db();
$stack = npcink_governance_core_fail_closed_plan_stack();
$site_knowledge_plan = npcink_governance_core_fail_closed_site_knowledge_review_plan();
$site_knowledge_result = $stack['service']->create_from_plan( 'npcink-toolbox/build-site-knowledge-review-plan', $site_knowledge_plan, array(), array( 'source' => 'toolbox_site_knowledge_review' ) );
npcink_governance_core_fail_closed_assert( ! is_wp_error( $site_knowledge_result ), 'Valid Site Knowledge review plan creates a Core proposal.' );
npcink_governance_core_fail_closed_assert( 1 === (int) ( $site_knowledge_result['proposal_count'] ?? 0 ), 'Valid Site Knowledge review plan creates one blocked proposal.' );
npcink_governance_core_fail_closed_assert( 0 === (int) ( $site_knowledge_result['proposal_ready_count'] ?? 0 ), 'Site Knowledge review proposal is not proposal-ready before human draft input.' );
$site_knowledge_proposal = is_array( $site_knowledge_result['proposals'][0] ?? null ) ? $site_knowledge_result['proposals'][0] : array();
npcink_governance_core_fail_closed_assert( 'npcink-abilities-toolkit/create-draft' === (string) ( $site_knowledge_proposal['ability_id'] ?? '' ), 'Site Knowledge review plan targets the governed create-draft ability.' );
npcink_governance_core_fail_closed_assert( false === (bool) ( $site_knowledge_proposal['preview']['proposal_ready'] ?? true ), 'Site Knowledge review proposal stores proposal_ready=false.' );
npcink_governance_core_fail_closed_assert( in_array( 'title', (array) ( $site_knowledge_proposal['preview']['needs_input'] ?? array() ), true ), 'Site Knowledge review proposal requires title input.' );
npcink_governance_core_fail_closed_assert( isset( $site_knowledge_proposal['preview']['site_knowledge_review'] ), 'Site Knowledge review preview is preserved in the proposal.' );

$wpdb  = npcink_governance_core_fail_closed_reset_db();
$stack = npcink_governance_core_fail_closed_plan_stack();
$site_knowledge_ready = npcink_governance_core_fail_closed_site_knowledge_review_plan();
$site_knowledge_ready['write_actions'][0]['proposal_ready'] = true;
$site_knowledge_ready_result = $stack['service']->create_from_plan( 'npcink-toolbox/build-site-knowledge-review-plan', $site_knowledge_ready );
npcink_governance_core_fail_closed_assert( is_wp_error( $site_knowledge_ready_result ), 'Site Knowledge review plan marked ready is rejected.' );
npcink_governance_core_fail_closed_assert( 'npcink_governance_core_site_knowledge_ready_rejected' === $site_knowledge_ready_result->get_error_code(), 'Site Knowledge ready rejection uses stable error code.' );

$wpdb  = npcink_governance_core_fail_closed_reset_db();
$stack = npcink_governance_core_fail_closed_plan_stack();
$site_knowledge_missing_evidence = npcink_governance_core_fail_closed_site_knowledge_review_plan();
$site_knowledge_missing_evidence['evidence_refs'] = array();
$site_knowledge_missing_evidence_result = $stack['service']->create_from_plan( 'npcink-toolbox/build-site-knowledge-review-plan', $site_knowledge_missing_evidence );
npcink_governance_core_fail_closed_assert( is_wp_error( $site_knowledge_missing_evidence_result ), 'Site Knowledge review plan without evidence is rejected.' );
npcink_governance_core_fail_closed_assert( 'npcink_governance_core_site_knowledge_evidence_missing' === $site_knowledge_missing_evidence_result->get_error_code(), 'Site Knowledge missing evidence rejection uses stable error code.' );

$wpdb  = npcink_governance_core_fail_closed_reset_db();
$stack = npcink_governance_core_fail_closed_plan_stack();
$nightly_inspection_plan = npcink_governance_core_fail_closed_nightly_inspection_review_plan();
$nightly_inspection_result = $stack['service']->create_from_plan( 'npcink-toolbox/build-nightly-inspection-review-plan', $nightly_inspection_plan, array(), array( 'source' => 'cloud_nightly_inspection' ) );
npcink_governance_core_fail_closed_assert( is_wp_error( $nightly_inspection_result ) && 'npcink_governance_core_plan_ability_not_allowed' === $nightly_inspection_result->get_error_code(), 'Even a registered retired planner cannot create proposals.' );
npcink_governance_core_fail_closed_assert( empty( $wpdb->tables[ $wpdb->prefix . 'npcink_governance_core_proposals' ] ), 'Retired plan creates zero proposals.' );

$wpdb  = npcink_governance_core_fail_closed_reset_db();
$stack = npcink_governance_core_fail_closed_plan_stack();
$content_metadata_plan = npcink_governance_core_fail_closed_content_metadata_apply_plan();
$content_metadata_result = $stack['service']->create_from_plan( 'npcink-abilities-toolkit/build-content-metadata-apply-plan', $content_metadata_plan, array(), array( 'source' => 'toolbox_content_metadata_apply' ) );
npcink_governance_core_fail_closed_assert( ! is_wp_error( $content_metadata_result ), 'Valid content metadata apply plan creates a Core proposal.' );
npcink_governance_core_fail_closed_assert( 1 === (int) ( $content_metadata_result['proposal_count'] ?? 0 ), 'Valid content metadata apply plan creates one batch proposal.' );
$content_metadata_proposal = is_array( $content_metadata_result['proposals'][0] ?? null ) ? $content_metadata_result['proposals'][0] : array();
npcink_governance_core_fail_closed_assert( 'plan_to_proposal_batch' === (string) ( $content_metadata_proposal['preview']['source']['type'] ?? '' ), 'Content metadata apply plan stores batch proposal source.' );
npcink_governance_core_fail_closed_assert( 3 === count( (array) ( $content_metadata_proposal['input']['write_actions'] ?? array() ) ), 'Content metadata apply proposal stores excerpt, category, and tag actions.' );
npcink_governance_core_fail_closed_assert( isset( $content_metadata_proposal['preview']['content_metadata_apply'] ), 'Content metadata apply preview is preserved in the proposal.' );
npcink_governance_core_fail_closed_assert( 'core_proposal_required' === (string) ( $content_metadata_proposal['preview']['content_metadata_apply']['classification_evidence']['decision_envelope']['classification'] ?? '' ), 'Content metadata apply proposal preserves classifier decision evidence.' );

$wpdb  = npcink_governance_core_fail_closed_reset_db();
$stack = npcink_governance_core_fail_closed_plan_stack();
$content_metadata_local_consent = npcink_governance_core_fail_closed_content_metadata_apply_plan();
$content_metadata_local_consent['authorization']['classification'] = 'local_admin_consent';
$content_metadata_local_consent['authorization']['decision_envelope']['classification'] = 'local_admin_consent';
$content_metadata_local_consent_result = $stack['service']->create_from_plan( 'npcink-abilities-toolkit/build-content-metadata-apply-plan', $content_metadata_local_consent );
npcink_governance_core_fail_closed_assert( is_wp_error( $content_metadata_local_consent_result ), 'Content metadata apply plan with local-admin-consent classification is rejected from Core intake.' );
npcink_governance_core_fail_closed_assert( 'npcink_governance_core_content_metadata_authorization_rejected' === $content_metadata_local_consent_result->get_error_code(), 'Content metadata authorization mismatch rejection uses stable error code.' );

$wpdb  = npcink_governance_core_fail_closed_reset_db();
$stack = npcink_governance_core_fail_closed_plan_stack();
$content_metadata_title_update = npcink_governance_core_fail_closed_content_metadata_apply_plan();
$content_metadata_title_update['write_actions'][0]['input']['title'] = 'Unexpected title write';
$content_metadata_title_result = $stack['service']->create_from_plan( 'npcink-abilities-toolkit/build-content-metadata-apply-plan', $content_metadata_title_update );
npcink_governance_core_fail_closed_assert( is_wp_error( $content_metadata_title_result ), 'Content metadata apply plan with title update is rejected.' );
npcink_governance_core_fail_closed_assert( 'npcink_governance_core_content_metadata_update_field_rejected' === $content_metadata_title_result->get_error_code(), 'Content metadata title update rejection uses stable error code.' );

$wpdb  = npcink_governance_core_fail_closed_reset_db();
$stack = npcink_governance_core_fail_closed_plan_stack();
$content_metadata_create_missing = npcink_governance_core_fail_closed_content_metadata_apply_plan();
$content_metadata_create_missing['write_actions'][2]['input']['create_missing'] = true;
$content_metadata_create_missing['write_actions'][2]['input']['terms'] = array( 'New Review Term' );
$content_metadata_create_missing_result = $stack['service']->create_from_plan( 'npcink-abilities-toolkit/build-content-metadata-apply-plan', $content_metadata_create_missing );
npcink_governance_core_fail_closed_assert( is_wp_error( $content_metadata_create_missing_result ), 'Content metadata apply plan with create_missing terms is rejected.' );
npcink_governance_core_fail_closed_assert( 'npcink_governance_core_content_metadata_create_missing_rejected' === $content_metadata_create_missing_result->get_error_code(), 'Content metadata create_missing rejection uses stable error code.' );

$wpdb  = npcink_governance_core_fail_closed_reset_db();
$stack = npcink_governance_core_fail_closed_plan_stack();
$content_metadata_taxonomy = npcink_governance_core_fail_closed_content_metadata_apply_plan();
$content_metadata_taxonomy['write_actions'][1]['input']['taxonomy'] = 'product_cat';
$content_metadata_taxonomy_result = $stack['service']->create_from_plan( 'npcink-abilities-toolkit/build-content-metadata-apply-plan', $content_metadata_taxonomy );
npcink_governance_core_fail_closed_assert( is_wp_error( $content_metadata_taxonomy_result ), 'Content metadata apply plan with unsupported taxonomy is rejected.' );
npcink_governance_core_fail_closed_assert( 'npcink_governance_core_content_metadata_taxonomy_rejected' === $content_metadata_taxonomy_result->get_error_code(), 'Content metadata taxonomy rejection uses stable error code.' );

$wpdb  = npcink_governance_core_fail_closed_reset_db();
$stack = npcink_governance_core_fail_closed_plan_stack();
$content_metadata_missing_controls = npcink_governance_core_fail_closed_content_metadata_apply_plan();
unset( $content_metadata_missing_controls['write_actions'][1]['input']['dry_run'], $content_metadata_missing_controls['write_actions'][1]['input']['commit'] );
$content_metadata_missing_controls_result = $stack['service']->create_from_plan( 'npcink-abilities-toolkit/build-content-metadata-apply-plan', $content_metadata_missing_controls );
npcink_governance_core_fail_closed_assert( is_wp_error( $content_metadata_missing_controls_result ), 'Content metadata apply plan without explicit dry_run/commit controls is rejected.' );
npcink_governance_core_fail_closed_assert( 'npcink_governance_core_content_metadata_commit_rejected' === $content_metadata_missing_controls_result->get_error_code(), 'Content metadata missing control rejection uses stable error code.' );

$wpdb  = npcink_governance_core_fail_closed_reset_db();
$stack = npcink_governance_core_fail_closed_plan_stack();
$content_metadata_term_extra = npcink_governance_core_fail_closed_content_metadata_apply_plan();
$content_metadata_term_extra['write_actions'][1]['input']['status'] = 'publish';
$content_metadata_term_extra_result = $stack['service']->create_from_plan( 'npcink-abilities-toolkit/build-content-metadata-apply-plan', $content_metadata_term_extra );
npcink_governance_core_fail_closed_assert( is_wp_error( $content_metadata_term_extra_result ), 'Content metadata apply plan with extra term action fields is rejected.' );
npcink_governance_core_fail_closed_assert( 'npcink_governance_core_content_metadata_term_field_rejected' === $content_metadata_term_extra_result->get_error_code(), 'Content metadata term field rejection uses stable error code.' );

$wpdb  = npcink_governance_core_fail_closed_reset_db();
$stack = npcink_governance_core_fail_closed_plan_stack();
$content_metadata_term_ids_string = npcink_governance_core_fail_closed_content_metadata_apply_plan();
$content_metadata_term_ids_string['write_actions'][2]['input']['term_ids'] = '41,42';
$content_metadata_term_ids_string_result = $stack['service']->create_from_plan( 'npcink-abilities-toolkit/build-content-metadata-apply-plan', $content_metadata_term_ids_string );
npcink_governance_core_fail_closed_assert( is_wp_error( $content_metadata_term_ids_string_result ), 'Content metadata apply plan with non-array term_ids is rejected.' );
npcink_governance_core_fail_closed_assert( 'npcink_governance_core_content_metadata_term_ids_missing' === $content_metadata_term_ids_string_result->get_error_code(), 'Content metadata term_ids type rejection uses stable error code.' );

$wpdb  = npcink_governance_core_fail_closed_reset_db();
$stack = npcink_governance_core_fail_closed_plan_stack();
$content_metadata_duplicate_excerpt = npcink_governance_core_fail_closed_content_metadata_apply_plan();
$content_metadata_duplicate_excerpt['write_actions'][1] = $content_metadata_duplicate_excerpt['write_actions'][0];
$content_metadata_duplicate_excerpt['write_actions'][1]['action_id'] = 'apply_second_selected_excerpt';
$content_metadata_duplicate_excerpt_result = $stack['service']->create_from_plan( 'npcink-abilities-toolkit/build-content-metadata-apply-plan', $content_metadata_duplicate_excerpt );
npcink_governance_core_fail_closed_assert( is_wp_error( $content_metadata_duplicate_excerpt_result ), 'Content metadata apply plan with duplicate excerpt actions is rejected.' );
npcink_governance_core_fail_closed_assert( 'npcink_governance_core_content_metadata_duplicate_action_rejected' === $content_metadata_duplicate_excerpt_result->get_error_code(), 'Content metadata duplicate excerpt rejection uses stable error code.' );

$wpdb  = npcink_governance_core_fail_closed_reset_db();
$stack = npcink_governance_core_fail_closed_plan_stack();
$content_metadata_duplicate_taxonomy = npcink_governance_core_fail_closed_content_metadata_apply_plan();
$content_metadata_duplicate_taxonomy['write_actions'][2] = $content_metadata_duplicate_taxonomy['write_actions'][1];
$content_metadata_duplicate_taxonomy['write_actions'][2]['action_id'] = 'assign_existing_categories_again';
$content_metadata_duplicate_taxonomy_result = $stack['service']->create_from_plan( 'npcink-abilities-toolkit/build-content-metadata-apply-plan', $content_metadata_duplicate_taxonomy );
npcink_governance_core_fail_closed_assert( is_wp_error( $content_metadata_duplicate_taxonomy_result ), 'Content metadata apply plan with duplicate taxonomy actions is rejected.' );
npcink_governance_core_fail_closed_assert( 'npcink_governance_core_content_metadata_duplicate_action_rejected' === $content_metadata_duplicate_taxonomy_result->get_error_code(), 'Content metadata duplicate taxonomy rejection uses stable error code.' );

// Pure media replacement plans create one manual batch proposal and never
// accept metadata, execution flags, or output references from the caller.
$wpdb  = npcink_governance_core_fail_closed_reset_db();
$stack = npcink_governance_core_fail_closed_plan_stack();
$media_replacement_plan = npcink_governance_core_fail_closed_media_replacement_plan();
$absent = $stack['service']->create_from_plan( 'npcink-abilities-toolkit/build-media-replacement-plan', $media_replacement_plan );
npcink_governance_core_fail_closed_assert( is_wp_error( $absent ) && ! $wpdb->rows( $stack['proposals']->table_name() ), 'Registered planner without review provider cannot use generic intake.' );
require __DIR__ . '/replacement-provider.php';
foreach ( $media_replacement_plan['write_actions'] as $fixture_action ) {
	$fixture_input = $fixture_action['input'];
	$GLOBALS['core_review_fixture'][] = array(
		'input' => $fixture_input,
		'row' => array(
			'attachment_id' => $fixture_input['attachment_id'],
			'artifact_id' => $fixture_input['derivative_artifact']['artifact_id'],
			'reference_posts' => $fixture_input['expected_content_reference_post_ids'],
			'reference_count' => $fixture_input['expected_content_reference_replacement_count'],
		),
	);
}
$direct = npcink_governance_core_fail_closed_proposals_controller_stack()['controller'];
$stripped = $fixture_input;
unset( $stripped['expected_content_reference_counting'] );
foreach ( array( $fixture_input, $stripped, array( 'write_actions' => $media_replacement_plan['write_actions'] ) ) as $direct_input ) {
	$request = new WP_REST_Request( array(
		'ability_id' => 'npcink-abilities-toolkit/adopt-cloud-media-derivative',
		'input' => $direct_input,
		'validated_planner' => 'npcink-abilities-toolkit/build-media-replacement-plan',
		'caller' => array( 'plan_ability_id' => 'npcink-abilities-toolkit/build-media-replacement-plan' ),
	) );
	$denied = $direct->create_proposal( $request );
	npcink_governance_core_fail_closed_assert( is_wp_error( $denied ) && 'npcink_governance_core_media_replacement_plan_invalid' === $denied->get_error_code() && ! $wpdb->rows( $stack['proposals']->table_name() ), 'Direct REST cannot manufacture replacement plan provenance.' );
}
$aliases = array_change_key_case( $fixture_input, CASE_UPPER );
foreach ( array( array( 'input' => $aliases ), array( 'input' => array( 'Write_Actions' => array( array( 'Input' => $aliases ) ) ) ), array( 'preview' => array( 'Source' => array( 'Plan_Ability_Id' => 'npcink-abilities-toolkit/build-media-replacement-plan' ) ) ) ) as $alias ) {
	$denied = $direct->create_proposal( new WP_REST_Request( $alias + array( 'ability_id' => 'npcink-abilities-toolkit/adopt-cloud-media-derivative' ) ) );
	npcink_governance_core_fail_closed_assert( is_wp_error( $denied ) && 'npcink_governance_core_media_replacement_plan_invalid' === $denied->get_error_code() && ! $wpdb->rows( $proposal_table ), 'Normalized aliases cannot manufacture reviewed replacement provenance.' );
}
$wpdb->fail_lookup = 'pending';
$blocked_batch = $direct->create_proposals_from_plan( new WP_REST_Request( array( 'plan_ability_id' => 'npcink-abilities-toolkit/build-media-replacement-plan', 'plan' => $media_replacement_plan ) ) );
npcink_governance_core_fail_closed_assert( is_wp_error( $blocked_batch ) && 503 === npcink_governance_core_fail_closed_error_http_status( $blocked_batch ) && ! $wpdb->rows( $proposal_table ), 'Batch plan propagates the pending query failure.' );
$wpdb->fail_lookup = '';
$media_replacement_result = $stack['service']->create_from_plan(
	'npcink-abilities-toolkit/build-media-replacement-plan',
	$media_replacement_plan,
	array(),
	array( 'source' => 'smart_ask_media_replacement' )
);
npcink_governance_core_fail_closed_assert( ! is_wp_error( $media_replacement_result ), 'Pure media replacement plan creates a proposal.' );
npcink_governance_core_fail_closed_assert( ! is_wp_error( $media_replacement_result ) && 1 === (int) ( $media_replacement_result['proposal_count'] ?? 0 ), 'Pure media replacement plan creates one batch proposal.' );
$media_replacement_proposal = is_array( $media_replacement_result['proposals'][0] ?? null ) ? $media_replacement_result['proposals'][0] : array();
npcink_governance_core_fail_closed_assert( 'pending' === (string) ( $media_replacement_proposal['status'] ?? '' ), 'Pure media replacement proposal remains pending.' );
npcink_governance_core_fail_closed_assert( 'manual_required' === (string) ( $media_replacement_proposal['policy_decision'] ?? '' ), 'Pure media replacement proposal requires manual approval.' );
npcink_governance_core_fail_closed_assert( 2 === count( (array) ( $media_replacement_proposal['input']['write_actions'] ?? array() ) ), 'Pure media replacement proposal binds both replacement actions.' );
npcink_governance_core_fail_closed_assert( 2 === count( (array) ( $media_replacement_proposal['preview']['media_replacement'] ?? array() ) ), 'Pure media replacement preview is derived for both actions.' );
foreach ( $media_replacement_plan['write_actions'] as $index => $reviewed ) {
	$stored = $media_replacement_proposal['input']['write_actions'][ $index ] ?? array();
	$row    = $media_replacement_proposal['preview']['media_replacement'][ $index ] ?? array();
	npcink_governance_core_fail_closed_assert( $reviewed['required_scopes'] === ( $stored['required_scopes'] ?? null ) && $reviewed['input'] === ( $stored['input'] ?? null ) && $reviewed['target_ability_id'] === ( $stored['target_ability_id'] ?? null ), 'Pure media replacement stores the exact reviewed action.' );
	npcink_governance_core_fail_closed_assert(
		$reviewed['input']['attachment_id'] === ( $row['attachment_id'] ?? null )
		&& $reviewed['input']['derivative_artifact']['artifact_id'] === ( $row['artifact_id'] ?? null )
		&& $reviewed['input']['expected_content_reference_post_ids'] === ( $row['reference_posts'] ?? null )
		&& $reviewed['input']['expected_content_reference_replacement_count'] === ( $row['reference_count'] ?? null ),
		'Pure media replacement review rows match both stored actions.'
	);
}
$proposal_id = (string) ( $media_replacement_proposal['proposal_id'] ?? '' );
$pending = $stack['preflight']->preflight( $proposal_id );
npcink_governance_core_fail_closed_assert( is_wp_error( $pending ) && 'npcink_governance_core_proposal_not_approved' === $pending->get_error_code(), 'Pending media replacement cannot receive an execution handoff.' );
$approved = $stack['proposal_service']->approve( $proposal_id, array( 'note' => 'Fixture review; no execution.' ) );
$registered = npcink_abilities_toolkit_get_registered();
unset( $registered['npcink-abilities-toolkit/build-media-replacement-plan'] );
$GLOBALS['npcink_governance_core_fail_closed_abilities'] = $registered;
$revoked = $stack['preflight']->preflight( $proposal_id );
unset( $GLOBALS['npcink_governance_core_fail_closed_abilities'] );
npcink_governance_core_fail_closed_assert( is_wp_error( $revoked ) && ! npcink_governance_core_fail_closed_audit_rows( $proposal_id, 'commit.preflighted' ), 'Removing planner after review blocks handoff.' );
$clean = $wpdb->tables;
$wpdb->update( $stack['audit']->table_name(), array( 'metadata_json' => '{}' ), array( 'proposal_id' => $proposal_id, 'event_name' => 'proposal.created' ) );
$unbound = $stack['preflight']->preflight( $proposal_id );
npcink_governance_core_fail_closed_assert( is_wp_error( $unbound ) && ! npcink_governance_core_fail_closed_audit_rows( $proposal_id, 'commit.preflighted' ), 'Approval and preview alone cannot authorize an old unbound replacement.' );
$wpdb->tables = $clean;
foreach ( array( 'expired', 'swapped', 'preview', 'rebound' ) as $mutation ) {
	$input = $approved['input'];
	$preview = $approved['preview'];
	if ( 'expired' === $mutation ) {
		$input['write_actions'][0]['input']['derivative_artifact']['expires_at'] = gmdate( 'c', time() - 60 );
	} elseif ( 'swapped' === $mutation ) {
		$input['write_actions'][0]['target_ability_id'] = 'npcink-abilities-toolkit/update-post';
	} elseif ( 'preview' === $mutation ) {
		$preview['media_replacement'][0]['attachment_id'] = 1;
	} else {
		$input['write_actions'] = array_reverse( $input['write_actions'] );
		$preview['media_replacement'] = array_reverse( $preview['media_replacement'] );
	}
	$wpdb->update( $stack['proposals']->table_name(), array( 'input_json' => wp_json_encode( $input ), 'preview_json' => wp_json_encode( $preview ) ), array( 'proposal_id' => $proposal_id ) );
	$denied = $stack['preflight']->preflight( $proposal_id );
	npcink_governance_core_fail_closed_assert( is_wp_error( $denied ) && ! npcink_governance_core_fail_closed_audit_rows( $proposal_id, 'commit.preflighted' ), $mutation . ' replacement evidence blocks handoff.' );
	$wpdb->tables = $clean;
}
$preflight = $stack['preflight']->preflight( $proposal_id );
npcink_governance_core_fail_closed_assert( is_array( $approved ) && 'approved' === ( $approved['status'] ?? '' ) && is_array( $preflight ) && false === ( $preflight['commit_execution'] ?? null ) && ! empty( $preflight['approval_context']['approved_input_hash'] ), 'Manual approval permits hash-bound preflight only, without Core execution.' );

$replay = $stack['preflight']->preflight( $proposal_id );
npcink_governance_core_fail_closed_assert( is_wp_error( $replay ) && 1 === count( npcink_governance_core_fail_closed_audit_rows( $proposal_id, 'commit.preflighted' ) ), 'One replacement handoff despite lost response.' );

$wpdb  = npcink_governance_core_fail_closed_reset_db();
$stack = npcink_governance_core_fail_closed_plan_stack();
$registered = npcink_abilities_toolkit_get_registered();
unset( $registered['npcink-abilities-toolkit/build-media-replacement-plan'] );
$GLOBALS['npcink_governance_core_fail_closed_abilities'] = $registered;
$missing = $stack['service']->create_from_plan( 'npcink-abilities-toolkit/build-media-replacement-plan', $media_replacement_plan );
unset( $GLOBALS['npcink_governance_core_fail_closed_abilities'] );
npcink_governance_core_fail_closed_assert( is_wp_error( $missing ) && 'npcink_governance_core_plan_ability_unavailable' === $missing->get_error_code() && array() === $wpdb->rows( $stack['proposals']->table_name() ), 'Missing Toolkit planner does not create a proposal.' );

foreach (
	array(
		'duplicate attachment' => static function ( array $plan ): array {
			$plan['write_actions'][1]['input']['attachment_id'] = $plan['write_actions'][0]['input']['attachment_id'];
			$plan['write_actions'][1]['action_id'] = 'replace_media_1493';
			return $plan;
		},
		'duplicate artifact' => static function ( array $plan ): array {
			$plan['write_actions'][1]['input']['derivative_artifact']['artifact_id'] = $plan['write_actions'][0]['input']['derivative_artifact']['artifact_id'];
			return $plan;
		},
		'wrong output checksum' => static function ( array $plan ): array {
			$plan['write_actions'][0]['input']['derivative_artifact']['sha256'] = str_repeat( 'f', 64 );
			return $plan;
		},
		'wrong reference count' => static function ( array $plan ): array {
			$plan['write_actions'][0]['input']['expected_content_reference_post_count'] = 2;
			return $plan;
		},
		'nested descriptor payload' => static function ( array $plan ): array {
			$plan['write_actions'][0]['input']['derivative_artifact']['transform_facts']['alt'] = 'must reject';
			return $plan;
		},
		'wrong source checksum' => static function ( array $plan ): array {
			$plan['write_actions'][0]['input']['expected_current_media_fingerprint'] = 'sha256:' . str_repeat( 'f', 64 );
			return $plan;
		},
		'missing exact reference counting' => static function ( array $plan ): array {
			unset( $plan['write_actions'][0]['input']['expected_content_reference_counting'] );
			return $plan;
		},
		'expired artifact' => static function ( array $plan ): array {
			$plan['write_actions'][0]['input']['derivative_artifact']['expires_at'] = gmdate( 'Y-m-d\TH:i:s\Z', time() - 60 );
			return $plan;
		},
		'extra metadata field' => static function ( array $plan ): array {
			$plan['write_actions'][0]['input']['metadata'] = array( 'alt' => 'must reject' );
			return $plan;
		},
		'content patch action' => static function ( array $plan ): array {
			$plan['write_actions'][1]['target_ability_id'] = 'npcink-abilities-toolkit/patch-post-content';
			return $plan;
		},
		'commit enabled in action' => static function ( array $plan ): array {
			$plan['write_actions'][1]['input']['commit'] = true;
			return $plan;
		},
		'output reference' => static function ( array $plan ): array {
			$plan['write_actions'][0]['input']['derivative_artifact']['suggested_filename'] = '$outputs.artifact';
			return $plan;
		},
		'commit enabled' => static function ( array $plan ): array {
			$plan['commit_execution'] = true;
			return $plan;
		},
	) as $case => $mutate
) {
	$wpdb  = npcink_governance_core_fail_closed_reset_db();
	$stack = npcink_governance_core_fail_closed_plan_stack();
	$invalid_plan = $mutate( npcink_governance_core_fail_closed_media_replacement_plan() );
	$result = $stack['service']->create_from_plan( 'npcink-abilities-toolkit/build-media-replacement-plan', $invalid_plan );
	$expected_error = 'commit enabled' === $case ? 'npcink_governance_core_plan_commit_execution_rejected' : 'npcink_governance_core_media_replacement_plan_invalid';
	npcink_governance_core_fail_closed_assert( is_wp_error( $result ) && $expected_error === $result->get_error_code(), 'Pure media replacement rejects ' . $case . '.' );
	npcink_governance_core_fail_closed_assert( array() === $wpdb->rows( $stack['proposals']->table_name() ), 'Pure media replacement does not persist proposal for ' . $case . '.' );
}
