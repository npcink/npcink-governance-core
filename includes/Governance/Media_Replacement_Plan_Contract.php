<?php
/**
 * Intake for one human-reviewed WebP replacement list.
 *
 * @package NpcinkGovernanceCore
 */

namespace Npcink\GovernanceCore\Governance;

use Npcink_Abilities_Toolkit\Support\Media_Replacement_Review;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Media_Replacement_Plan_Contract {
	public const PLANNER = 'npcink-abilities-toolkit/build-media-replacement-plan';
	private const ADOPT = 'npcink-abilities-toolkit/adopt-cloud-media-derivative';

	/** @param array<string,mixed> $plan Plan submitted through existing proposal intake. @return array<int,array<string,mixed>>|WP_Error */
	public static function validate( array $plan ) {
		$actions = $plan['write_actions'] ?? null;
		if ( ! self::exact_keys( $plan, array( 'artifact_type', 'version', 'batch_id', 'proposal_mode', 'batch_approval', 'requires_approval', 'dry_run', 'commit_execution', 'write_actions' ) )
			|| 'media_replacement_plan' !== $plan['artifact_type'] || 1 !== $plan['version']
			|| ! self::matches( $plan['batch_id'], '/\A[a-z0-9_-]{1,80}\z/' ) || 'batch' !== $plan['proposal_mode'] || true !== $plan['batch_approval']
			|| true !== $plan['requires_approval'] || true !== $plan['dry_run'] || false !== $plan['commit_execution']
			|| ! is_array( $actions ) || count( $actions ) < 1 || count( $actions ) > 5 || array_keys( $actions ) !== range( 0, count( $actions ) - 1 ) ) {
			return self::invalid();
		}
		$encoded = wp_json_encode( $plan );
		if ( ! is_string( $encoded ) || false !== strpos( $encoded, '$outputs.' ) ) {
			return self::invalid();
		}

		foreach ( $actions as $action ) {
			if ( ! is_array( $action ) || ! self::exact_keys( $action, array( 'action_id', 'target_ability_id', 'input', 'required_scopes', 'requires_approval', 'commit_execution' ) ) ) {
				return self::invalid();
			}
		}
		return self::review( $actions );
	}

	/**
	 * Bind the trusted provider's rows to the same targets, never to caller previews.
	 *
	 * @param array<int,mixed> $actions Submitted or persisted actions.
	 * @return array<int,array<string,mixed>>|WP_Error
	 */
	public static function review( array $actions ) {
		if ( ! is_callable( array( Media_Replacement_Review::class, 'row' ) ) || ! $actions || count( $actions ) > 5 || array_values( $actions ) !== $actions ) {
			return self::invalid();
		}
		$rows        = array();
		$attachments = array();
		$artifacts   = array();
		foreach ( $actions as $action ) {
			$input = $action['input'] ?? null;
			if ( ! is_array( $input ) || self::ADOPT !== ( $action['target_ability_id'] ?? null ) || ! empty( $action['depends_on'] )
				|| array( 'media.write' ) !== ( $action['required_scopes'] ?? null )
				|| true !== ( $action['requires_approval'] ?? null ) || false !== ( $action['commit_execution'] ?? null )
				|| true !== ( $input['dry_run'] ?? null ) || false !== ( $input['commit'] ?? null ) ) {
				return self::invalid();
			}
			$row      = Media_Replacement_Review::row( $input );
			$id       = $input['attachment_id'] ?? null;
			$artifact = $input['derivative_artifact']['artifact_id'] ?? null;
			if ( ! is_int( $id ) || $id <= 0 || ! is_string( $artifact ) || '' === $artifact
				|| $id !== ( $row['attachment_id'] ?? null ) || $artifact !== ( $row['artifact_id'] ?? null )
				|| 'replace_media_' . $id !== ( $action['action_id'] ?? null ) || isset( $attachments[ $id ] ) || isset( $artifacts[ $artifact ] ) ) {
				return self::invalid();
			}
			$attachments[ $id ]    = true;
			$artifacts[ $artifact ] = true;
			$rows[]                 = $row;
		}
		return $rows;
	}

	/** @param array<string,mixed> $input Single or batch input. */
	public static function requires_plan( array $input ): bool {
		if ( array_key_exists( 'expected_content_reference_counting', $input ) || array_key_exists( 'backup_lifecycle', $input ) ) {
			return true;
		}
		foreach ( (array) ( $input['write_actions'] ?? array() ) as $action ) {
			if ( is_array( $action['input'] ?? null ) && ( array_key_exists( 'expected_content_reference_counting', $action['input'] ) || array_key_exists( 'backup_lifecycle', $action['input'] ) ) ) {
				return true;
			}
		}
		return false;
	}

	/** @param mixed $value Evidence value. */
	private static function matches( $value, string $pattern ): bool {
		return is_string( $value ) && 1 === preg_match( $pattern, $value );
	}

	/** @param array<string,mixed> $object Object. @param array<int,string> $keys Expected keys. */
	private static function exact_keys( array $object, array $keys ): bool {
		return count( $object ) === count( $keys ) && ! array_diff( $keys, array_keys( $object ) );
	}

	public static function invalid(): WP_Error {
		return new WP_Error( 'npcink_governance_core_media_replacement_plan_invalid', __( 'Review one exact WebP replacement list with current source, output, and reference evidence for every image.', 'npcink-governance-core' ), array( 'status' => 422 ) );
	}
}
