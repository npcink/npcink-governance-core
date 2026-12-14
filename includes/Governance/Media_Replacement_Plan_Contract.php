<?php
/**
 * Intake for one human-reviewed WebP replacement list.
 *
 * @package NpcinkGovernanceCore
 */

namespace Npcink\GovernanceCore\Governance;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Media_Replacement_Plan_Contract {
	public const PLANNER = 'npcink-abilities-toolkit/build-media-replacement-plan';
	private const ADOPT = 'npcink-abilities-toolkit/adopt-cloud-media-derivative';

	/** @param array<string,mixed> $plan Plan submitted through existing proposal intake. @return true|WP_Error */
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

		$attachments = array();
		$artifacts    = array();
		foreach ( $actions as $action ) {
			if ( ! is_array( $action ) || ! self::exact_keys( $action, array( 'action_id', 'target_ability_id', 'input', 'required_scopes', 'requires_approval', 'commit_execution' ) )
				|| self::ADOPT !== $action['target_ability_id'] || array( 'media.write' ) !== $action['required_scopes']
				|| true !== $action['requires_approval'] || false !== $action['commit_execution']
				|| ! is_array( $action['input'] ) || ! self::valid_input( $action['input'] ) ) {
				return self::invalid();
			}
			$id       = $action['input']['attachment_id'];
			$artifact = $action['input']['derivative_artifact']['artifact_id'];
			if ( 'replace_media_' . $id !== $action['action_id'] || isset( $attachments[ $id ] ) || isset( $artifacts[ $artifact ] ) ) {
				return self::invalid();
			}
			$attachments[ $id ]     = true;
			$artifacts[ $artifact ]  = true;
		}
		return true;
	}

	/** @param array<string,mixed> $input Exact Toolkit adoption input for this plan. */
	private static function valid_input( array $input ): bool {
		$keys = array( 'attachment_id', 'derivative_artifact', 'expected_current_media_fingerprint', 'expected_derivative_mime_type', 'expected_content_reference_post_ids', 'expected_content_reference_post_count', 'expected_content_reference_replacement_count', 'expected_content_reference_counting', 'backup_lifecycle', 'dry_run', 'commit' );
		if ( ! self::exact_keys( $input, $keys ) || ! is_int( $input['attachment_id'] ) || $input['attachment_id'] < 1
			|| ! self::matches( $input['expected_current_media_fingerprint'], '/\Asha256:[0-9a-f]{64}\z/' ) || 'image/webp' !== $input['expected_derivative_mime_type']
			|| 'exact.v1' !== $input['expected_content_reference_counting']
			|| 'temporary_7_days.v1' !== $input['backup_lifecycle'] || true !== $input['dry_run'] || false !== $input['commit'] ) {
			return false;
		}
		$ids          = $input['expected_content_reference_post_ids'];
		$replacements = $input['expected_content_reference_replacement_count'];
		if ( ! is_array( $ids ) || array_values( $ids ) !== $ids || count( $ids ) > 50
			|| count( $ids ) !== $input['expected_content_reference_post_count']
			|| ! is_int( $replacements ) || $replacements < count( $ids ) || $replacements > 1000 || ( empty( $ids ) && 0 !== $replacements ) ) {
			return false;
		}
		$previous = 0;
		foreach ( $ids as $id ) {
			if ( ! is_int( $id ) || $id <= $previous ) {
				return false;
			}
			$previous = $id;
		}
		return self::valid_artifact( $input['derivative_artifact'], $input['expected_current_media_fingerprint'] );
	}

	/** Validate the evidence bound to approval, not delivery or the Toolkit write schema. @param mixed $artifact Descriptor. */
	private static function valid_artifact( $artifact, string $source ): bool {
		$keys = array( 'artifact_id', 'expires_at', 'mime_type', 'format', 'width', 'height', 'filesize_bytes', 'sha256', 'suggested_filename', 'filename_basis', 'processing_warnings', 'transform_facts' );
		if ( ! is_array( $artifact ) || ! self::exact_keys( $artifact, $keys )
			|| ! self::matches( $artifact['artifact_id'], '/\Aart_[0-9a-f]{32}\z/' ) || ! self::matches( $artifact['sha256'], '/\A[0-9a-f]{64}\z/' )
			|| ! self::matches( $artifact['suggested_filename'], '/\A[^\x00-\x1f\x7f<>\/\\\\]{1,120}\z/' )
			|| ! self::valid_filename_basis( $artifact['filename_basis'] )
			|| ! self::valid_warnings( $artifact['processing_warnings'] )
			|| 'image/webp' !== $artifact['mime_type'] || 'webp' !== $artifact['format'] || ! self::has_live_expiry( $artifact['expires_at'] ) ) {
			return false;
		}
		$width = $artifact['width'];
		$height = $artifact['height'];
		$bytes = $artifact['filesize_bytes'];
		$facts = $artifact['transform_facts'];
		return is_int( $width ) && $width > 0 && $width <= 8192 && is_int( $height ) && $height > 0 && $height <= 8192 && $width * $height <= 16777216
			&& is_int( $bytes ) && $bytes > 0 && $bytes <= 26214400 && self::valid_facts_shape( $facts )
			&& $source === ( $facts['source_checksum'] ?? null ) && 'sha256:' . $artifact['sha256'] === ( $facts['output_checksum'] ?? null )
			&& 'webp' === ( $facts['output_format'] ?? null ) && 'image/webp' === ( $facts['output_mime_type'] ?? null ) && true === ( $facts['decodable'] ?? null )
			&& $width === ( $facts['output_width'] ?? null ) && $height === ( $facts['output_height'] ?? null ) && $bytes === ( $facts['output_filesize_bytes'] ?? null );
	}

	/**
	 * Limit persisted descriptor fields to the existing Cloud v3 fact shape.
	 * Toolkit still validates the complete media semantics and delivered bytes.
	 *
	 * @param mixed $facts Transformation facts.
	 * @phpstan-assert-if-true array<string,mixed> $facts
	 */
	private static function valid_facts_shape( $facts ): bool {
		$strings = array( 'source_checksum', 'output_checksum', 'source_format', 'output_format', 'source_mime_type', 'output_mime_type', 'encoding_mode', 'optimization_profile', 'source_class', 'quality_metric' );
		$integers = array( 'source_width', 'source_height', 'output_width', 'output_height', 'source_filesize_bytes', 'output_filesize_bytes', 'source_frame_count', 'output_frame_count', 'savings_basis_points' );
		$booleans = array( 'source_has_alpha', 'output_has_alpha', 'alpha_preserved', 'decodable', 'crop_applied', 'watermark_applied', 'resize_applied', 'color_profile_normalized', 'qualified' );
		if ( ! is_array( $facts ) || ! self::exact_keys( $facts, array_merge( $strings, $integers, $booleans, array( 'effective_quality', 'quality_score', 'quality_threshold', 'decision_reasons' ) ) ) ) {
			return false;
		}
		foreach ( $strings as $key ) {
			if ( ! self::matches( $facts[ $key ], '/\A[a-z0-9_.:\/-]{1,80}\z/' ) ) {
				return false;
			}
		}
		foreach ( $integers as $key ) {
			if ( ! is_int( $facts[ $key ] ) ) {
				return false;
			}
		}
		foreach ( $booleans as $key ) {
			if ( ! is_bool( $facts[ $key ] ) ) {
				return false;
			}
		}
		if ( null !== $facts['effective_quality'] && ! is_int( $facts['effective_quality'] ) ) {
			return false;
		}
		foreach ( array( 'quality_score', 'quality_threshold' ) as $key ) {
			if ( null !== $facts[ $key ] && ! is_int( $facts[ $key ] ) && ! is_float( $facts[ $key ] ) ) {
				return false;
			}
		}
		$reasons = $facts['decision_reasons'];
		if ( ! is_array( $reasons ) || empty( $reasons ) || count( $reasons ) > 20 || array_values( $reasons ) !== $reasons ) {
			return false;
		}
		foreach ( $reasons as $reason ) {
			if ( ! self::matches( $reason, '/\A[a-z0-9_-]{1,80}\z/' ) ) {
				return false;
			}
		}
		return true;
	}

	/** @param mixed $value Filename authority descriptor. */
	private static function valid_filename_basis( $value ): bool {
		return is_array( $value )
			&& self::exact_keys( $value, array( 'owner', 'strategy', 'final_sanitize_unique_required' ) )
			&& 'wordpress_write_ability_final' === $value['owner']
			&& 'format_checksum' === $value['strategy']
			&& true === $value['final_sanitize_unique_required'];
	}

	/** @param mixed $value Processing warnings. */
	private static function valid_warnings( $value ): bool {
		if ( ! is_array( $value ) || count( $value ) > 20 || array_values( $value ) !== $value ) {
			return false;
		}
		foreach ( $value as $warning ) {
			if ( ! is_string( $warning ) || '' === $warning || strlen( $warning ) > 200 ) {
				return false;
			}
		}
		return true;
	}

	/** @param mixed $value Expiry as emitted by Cloud (UTC only). */
	private static function has_live_expiry( $value ): bool {
		if ( ! self::matches( $value, '/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|\+00:00)\z/' ) ) {
			return false;
		}
		try {
			$date   = new \DateTimeImmutable( $value );
			$errors = \DateTimeImmutable::getLastErrors();
			return ( false === $errors || ( 0 === $errors['warning_count'] && 0 === $errors['error_count'] ) ) && $date->getTimestamp() > time();
		} catch ( \Exception $e ) {
			return false;
		}
	}

	/** @param mixed $value Evidence value. */
	private static function matches( $value, string $pattern ): bool {
		return is_string( $value ) && 1 === preg_match( $pattern, $value );
	}

	/** @param array<string,mixed> $object Object. @param array<int,string> $keys Expected keys. */
	private static function exact_keys( array $object, array $keys ): bool {
		return count( $object ) === count( $keys ) && ! array_diff( $keys, array_keys( $object ) );
	}

	private static function invalid(): WP_Error {
		return new WP_Error( 'npcink_governance_core_media_replacement_plan_invalid', __( 'Review one exact WebP replacement list with current source, output, and reference evidence for every image.', 'npcink-governance-core' ), array( 'status' => 422 ) );
	}
}
