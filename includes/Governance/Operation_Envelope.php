<?php
/**
 * Internal Governance Operation Envelope v1 contract (not runtime intake).
 *
 * @package NpcinkGovernanceCore
 */

namespace Npcink\GovernanceCore\Governance;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Builds a review candidate and describes lifecycle transitions, without I/O. */
final class Operation_Envelope {
	public const CONTRACT_VERSION = 'governance_operation_envelope.v1';

	/**
	 * Validates shape only. Never pass a request body as the trusted context.
	 * The context is assembled after credential/scope checks, live ability
	 * lookup, and input normalization for this exact request. Target, preview,
	 * and evidence remain unverified intent. No admission or grant is issued.
	 *
	 * @param array<string,mixed> $request Caller intent, not governance evidence.
	 * @param array<string,mixed> $context  Trusted Core context.
	 * @return array<string,mixed>|WP_Error
	 */
	public static function candidate( array $request, array $context ) {
		if ( ! self::has_keys( $request, array( 'contract_version', 'ability_id', 'operation_kind', 'target', 'input', 'preview', 'evidence', 'idempotency_key', 'correlation_id' ) )
			|| self::CONTRACT_VERSION !== $request['contract_version']
			|| ! self::identifier( $request['ability_id'], 190 )
			|| ! self::identifier( $request['idempotency_key'], 128 )
			|| ! self::identifier( $request['correlation_id'], 64 )
			|| ! self::target( $request['target'] )
			|| ! is_array( $request['input'] ) || ! is_array( $request['preview'] ) || ! is_array( $request['evidence'] ) ) {
			return self::error( 'invalid_intent' );
		}

		$capability = $context['capability'] ?? null;
		$caller     = $context['caller_binding'] ?? null;
		$site       = $context['site_binding'] ?? null;
		$kind       = $request['operation_kind'];
		$mode       = 'read' === $kind ? 'core_read_authorization_required' : 'proposal_required';
		if ( ! in_array( $kind, array( 'read', 'write', 'destructive' ), true ) || ! is_array( $capability )
			|| $request['ability_id'] !== ( $capability['ability_id'] ?? null )
			|| 'ready' !== ( $capability['intake_status'] ?? null ) || $kind !== ( $capability['risk_level'] ?? null )
			|| $mode !== ( $capability['governance_mode'] ?? null )
			|| ! self::caller( $caller ) || ! self::site( $site ) ) {
			return self::error( 'unverified_context' );
		}

		// Use only normalized input supplied by the existing Core lane. Core computes
		// all hashes here; a caller-supplied digest is never trusted.
		$input = $context['normalized_input'] ?? null;
		if ( ! is_array( $input ) ) {
			return self::error( 'unverified_context' );
		}

		$payload = array( $request['input'], $input, $request['preview'], $request['evidence'] );
		if ( ! self::valid_values( $payload, 0 ) ) {
			return self::error( 'invalid_intent' );
		}
		$input_hash_payload = array(
			'ability_id' => $request['ability_id'],
			'input'      => self::canonicalize( $input ),
		);
		$input_json  = wp_json_encode( $input_hash_payload );
		$target_json = wp_json_encode( self::canonicalize( $request['target'] ) );
		$site_json   = wp_json_encode( self::canonicalize( $site ) );
		$encoded     = wp_json_encode( $payload );
		if ( ! is_string( $input_json ) || ! is_string( $target_json ) || ! is_string( $site_json ) || ! is_string( $encoded ) || strlen( $encoded ) > 262144 ) {
			return self::error( 'invalid_intent' );
		}

		return array(
			'contract_version'     => self::CONTRACT_VERSION,
			'ability_id'           => $request['ability_id'],
			'operation_kind'       => $kind,
			'caller_binding'       => $caller,
			'site_binding'         => $site,
			'target_binding'       => $request['target'],
			'normalized_input'     => $input,
			'input_hash'           => hash( 'sha256', $input_json ),
			'target_binding_hash'  => hash( 'sha256', $target_json ),
			'site_binding_hash'    => hash( 'sha256', $site_json ),
			'preview'              => $request['preview'],
			'evidence'             => $request['evidence'],
			'approval_requirement' => $mode,
			'idempotency_key'      => $request['idempotency_key'],
			'correlation_id'       => $request['correlation_id'],
			'lifecycle_state'      => 'requested',
		);
	}

	/**
	 * Declarative state graph, not an authorization or storage API.
	 * Only independently confirmed events may select a transition.
	 *
	 * @return array<string,list<string>>
	 */
	public static function transitions(): array {
		return array(
			'requested'           => array( 'approved', 'rejected', 'expired', 'revoked' ),
			'approved'            => array( 'handoff_issued', 'expired', 'revoked' ),
			'handoff_issued'      => array( 'execution_succeeded', 'execution_failed', 'execution_unknown' ),
			'rejected'            => array(),
			'execution_succeeded' => array(),
			'execution_failed'    => array(),
			'execution_unknown'   => array(),
			'expired'             => array(),
			'revoked'             => array(),
		);
	}

	/**
	 * Contract mapping for an already checked, not yet terminal handoff.
	 * The reader must verify the receipt binding, query health and deadline.
	 * A null result makes no transition and never permits another handoff.
	 *
	 * @param string $observation Classified observation from the authoritative reader.
	 * @return string|null Outcome transition or none.
	 */
	public static function receipt_transition( string $observation ): ?string {
		return array(
			'bound_success'            => 'execution_succeeded',
			'bound_failure'            => 'execution_failed',
			'confirmed_missing_late'  => 'execution_unknown',
			'confirmed_contradiction' => 'execution_unknown',
		)[ $observation ] ?? null;
	}

	/** @param array<array-key,mixed> $value Object representation. @param list<string> $required Required keys. @param list<string> $optional Optional keys. */
	private static function has_keys( array $value, array $required, array $optional = array() ): bool {
		$keys = array_keys( $value );
		return ! array_diff( $required, $keys ) && ! array_diff( $keys, array_merge( $required, $optional ) );
	}

	/** @param mixed $value Opaque identifier. @param int $max Maximum byte length. */
	private static function identifier( $value, int $max ): bool {
		return is_string( $value ) && strlen( $value ) <= $max && 1 === preg_match( '/\A[A-Za-z0-9][A-Za-z0-9_.:\/-]*\z/', $value );
	}

	/** @param mixed $value Candidate target, not proof of target access. */
	private static function target( $value ): bool {
		return is_array( $value ) && self::has_keys( $value, array( 'type', 'id' ), array( 'version' ) )
			&& self::identifier( $value['type'], 64 ) && self::identifier( $value['id'], 190 )
			&& ( ! array_key_exists( 'version', $value ) || self::identifier( $value['version'], 190 ) );
	}

	/** @param mixed $value Caller binding from WordPress or app authentication. */
	private static function caller( $value ): bool {
		if ( ! is_array( $value ) ) {
			return false;
		}
		if ( 'wp_user' === ( $value['auth_type'] ?? null ) ) {
			return self::has_keys( $value, array( 'auth_type', 'user_id' ) ) && is_int( $value['user_id'] ) && $value['user_id'] > 0;
		}
		return 'app_key' === ( $value['auth_type'] ?? null )
			&& self::has_keys( $value, array( 'auth_type', 'app_id', 'key_id' ), array( 'signed_client_fingerprint' ) )
			&& self::identifier( $value['app_id'], 64 ) && self::identifier( $value['key_id'], 64 )
			&& ( ! array_key_exists( 'signed_client_fingerprint', $value )
				|| ( is_string( $value['signed_client_fingerprint'] ) && 1 === preg_match( '/\Asha256:[a-f0-9]{64}\z/', $value['signed_client_fingerprint'] ) ) );
	}

	/** @param mixed $value Current WordPress site binding. */
	private static function site( $value ): bool {
		if ( ! is_array( $value ) || ! self::has_keys( $value, array( 'site_url', 'home_url', 'blog_id' ) )
			|| ! is_int( $value['blog_id'] ) || $value['blog_id'] < 1 ) {
			return false;
		}
		foreach ( array( $value['site_url'], $value['home_url'] ) as $url ) {
			if ( ! is_string( $url ) || strlen( $url ) > 2048 || false === filter_var( $url, FILTER_VALIDATE_URL ) ) {
				return false;
			}
			$parts = parse_url( $url );
			if ( false === $parts || ! in_array( $parts['scheme'] ?? '', array( 'https', 'http' ), true )
				|| isset( $parts['user'], $parts['pass'] ) || isset( $parts['user'] ) || isset( $parts['query'] ) || isset( $parts['fragment'] ) ) {
				return false;
			}
		}
		return true;
	}


	/**
	 * Canonicalizes associative objects while preserving list order.
	 *
	 * @param mixed $value JSON-compatible value.
	 * @return mixed
	 */
	private static function canonicalize( $value ) {
		if ( ! is_array( $value ) ) {
			return $value;
		}

		$is_list = empty( $value ) || array_keys( $value ) === range( 0, count( $value ) - 1 );
		if ( ! $is_list ) {
			ksort( $value );
		}
		foreach ( $value as $key => $item ) {
			$value[ $key ] = self::canonicalize( $item );
		}
		return $value;
	}

	/** @param mixed $value JSON payload value. @param int $depth Depth bound. */
	private static function valid_values( $value, int $depth ): bool {
		if ( $depth > 12 ) {
			return false;
		}
		if ( ! is_array( $value ) ) {
			return null === $value || is_scalar( $value );
		}
		foreach ( $value as $item ) {
			if ( ! self::valid_values( $item, $depth + 1 ) ) {
				return false;
			}
		}
		return true;
	}

	/** @param string $reason Stable error suffix. */
	private static function error( string $reason ): WP_Error {
		return new WP_Error( 'npcink_governance_core_operation_envelope_' . $reason );
	}
}
