<?php
/** Non-overridable article removal policy. @package NpcinkGovernanceCore */

namespace Npcink\GovernanceCore\Governance;

use Npcink\GovernanceCore\Security\Request_Context;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Article_Trash_Policy {
	const TRASH = 'npcink-abilities-toolkit/trash-post';
	const MANUAL_ONLY = array( 'npcink-abilities-toolkit/delete-post-permanently', 'npcink-abilities-toolkit/restore-post' );

	/** @param array<string,mixed> $input Proposed input. */
	public static function rejection( string $ability_id, array $input ): ?WP_Error {
		if ( in_array( $ability_id, self::MANUAL_ONLY, true ) ) {
			return new WP_Error( 'npcink_governance_core_article_removal_native_only', __( 'Restore or permanently delete articles in the WordPress Trash.', 'npcink-governance-core' ), array( 'status' => 403 ) );
		}
		foreach ( (array) ( $input['write_actions'] ?? array() ) as $action ) {
			if ( ! is_array( $action ) ) {
				continue;
			}
			$target = is_string( $action['target_ability_id'] ?? null ) ? sanitize_text_field( $action['target_ability_id'] ) : '';
			if ( self::TRASH === $target || in_array( $target, self::MANUAL_ONLY, true ) ) {
				return self::plan_rejection();
			}
		}
		if ( self::TRASH === $ability_id ) {
			if ( array_key_exists( 'write_actions', $input ) ) {
				return self::plan_rejection();
			}
			if ( ! is_int( $input['post_id'] ?? null ) || $input['post_id'] <= 0 ) {
				return new WP_Error( 'npcink_governance_core_article_trash_target_required', __( 'Select one article using a positive integer post ID.', 'npcink-governance-core' ), array( 'status' => 400 ) );
			}
		}
		return null;
	}

	public static function plan_rejection(): WP_Error {
		return new WP_Error( 'npcink_governance_core_article_trash_batch_blocked', __( 'Request article trash as one direct proposal, not through a plan.', 'npcink-governance-core' ), array( 'status' => 403 ) );
	}

	public static function has_approval_actor(): bool {
		return ! Request_Context::is_app()
			&& ! did_action( 'application_password_did_authenticate' )
			&& ! wp_doing_cron()
			&& is_admin()
			&& get_current_user_id() > 0
			&& current_user_can( 'manage_options' );
	}

	public static function target( int $post_id ): ?\WP_Post {
		$post = $post_id > 0 ? get_post( $post_id ) : null;
		return $post instanceof \WP_Post && 'post' === $post->post_type && 'trash' !== $post->post_status
			&& current_user_can( 'edit_post', $post_id ) && current_user_can( 'delete_post', $post_id ) ? $post : null;
	}

	public static function review_nonce_action( string $proposal_id, \WP_Post $post ): string {
		return 'npcink_article_trash_review_' . $proposal_id . '_' . $post->ID . '_' . hash( 'sha256', serialize( array( $post->post_title, $post->post_status ) ) );
	}
}
