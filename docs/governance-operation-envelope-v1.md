# Governance Operation Envelope v1

Status: **Archived, not an API.** The offline candidate and its dedicated tests
were retired after Phase 2 found no production consumer or validated target
binding. See the [decision and recovery point](governance-core-boundary-and-envelope-phase-0-2026-12-25.md#phase-2-decision-and-pre-removal-archive--2026-12-26).
The following describes the Phase 1 experiment at `674565c`, not current code.
 This document fixes the shape
and lifecycle semantics; it does not add a REST route, database table, execution
path, or migration of the existing `from-plan` compatibility adapter.

## Phase 1 change envelope

- **Scope**: Core only. Correct the static candidate contract documentation and
  verify its examples, receipt observations, and one source-derived Adapter
  settings request with offline tests. The candidate is not an intake path.
- **Files**: this document, the existing `Operation_Envelope` API comments,
  static/unit tests, and the current breadcrumb. No public contract changes:
  `GET /contract` does not advertise Envelope v1. No REST/DB/runtime changes,
  removal of legacy plan adapters, sibling edits, 119 access, or release action.
- **Verification and rollback**: `composer test:all` and PHPStan. No live smoke
  or cross-repository closeout gate for this offline correction. Revert the
  correction independently; it writes no runtime data. The next migration gate
  still requires a live joint regression.

## Runnable candidate example

The two JSON blocks below can be decoded as associative arrays in the Core
unit bootstrap, then passed to `Operation_Envelope::candidate($request, $context)`.
Values and identities are synthetic; no request is sent to WordPress.

### Request

```json
{
  "contract_version": "governance_operation_envelope.v1",
  "ability_id": "npcink-abilities-toolkit/patch-setting-value",
  "operation_kind": "write",
  "target": {"type": "option", "id": "fixture_option"},
  "input": {
    "target_type": "option",
    "target_name": "fixture_option",
    "operations": [{"op": "replace", "find": "old-value", "replace": "new-value"}],
    "dry_run": true,
    "commit": false
  },
  "preview": {"action": "patch_setting_value", "dry_run": true, "commit_execution": false},
  "evidence": [],
  "idempotency_key": "settings-review-1",
  "correlation_id": "settings-request-1"
}
```

### Trusted context

```json
{
  "capability": {
    "ability_id": "npcink-abilities-toolkit/patch-setting-value",
    "intake_status": "ready",
    "risk_level": "write",
    "governance_mode": "proposal_required"
  },
  "caller_binding": {"auth_type": "wp_user", "user_id": 42},
  "site_binding": {"site_url": "https://example.test", "home_url": "https://example.test", "blog_id": 1},
  "normalized_input": {
    "target_type": "option",
    "target_name": "fixture_option",
    "operations": [{"op": "replace", "find": "old-value", "replace": "new-value"}],
    "dry_run": true,
    "commit": false
  }
}
```

In a future runtime integration, **Core assembles the context separately**:
credentials and scopes have been checked, the capability comes from live
intake, site identity comes from the current WordPress site, and normalized
input comes from the existing normalization lane **for this exact request**.
The alternate `app_key` caller binding requires `app_id` and `key_id`, with an
optional `signed_client_fingerprint` from a trusted Adapter. Even well-shaped
context is not self-authenticating. The helper checks shape and capability
classification consistency; it does not perform those runtime checks itself.

The result contains these **top-level** keys: `contract_version`, `ability_id`,
`operation_kind`, `caller_binding`, `site_binding`, `target_binding`,
`normalized_input`, `input_hash`, `target_binding_hash`, `site_binding_hash`,
`preview`, `evidence`, `approval_requirement`, `idempotency_key`,
`correlation_id`, and `lifecycle_state`. There is no `core` object or
`policy_version`. This example returns `approval_requirement=proposal_required`
and `lifecycle_state=requested`. Core computes the hashes from canonicalized JSON
of the normalized ability/input pair, the target descriptor and the site
binding respectively. These are candidate hashes, not replacements for legacy
preflight receipt bindings. The caller's correlation ID is not the correlation
ID issued by Core for an authenticated handoff. The keys are shape-checked,
not reserved or deduplicated by this helper.

`target_binding` and `target_binding_hash` describe **unverified target intent**;
matching an input hash does not show that target and input agree. The helper
returns the same `requested` state for a well-shaped but mismatched target. A
future admission layer must resolve and compare the real target using trusted
provider/host evidence and reject mismatch before any approval or handoff. Do
not infer a domain target from arbitrary input keys inside Core. `preview` and
`evidence` remain untrusted data, not permission, safety, or current-state
proof. Top-level authority fields (for example `approved` or `risk`) are
rejected. There is no approval, persistence, execution, or redaction in this
helper; runtime admission must apply the existing policy and data protections.

`operation_kind` must match the capability's `risk_level`. `write` and
`destructive` require `proposal_required`: this selects the proposal lane,
not a decision about manual versus eligible policy approval. `read` is accepted
only with `core_read_authorization_required` and still needs the separate
sensitive-read lifecycle. Direct reads are not Envelope v1 candidates.

### Adapter settings source and limitations

The offline mapping uses `npcink-ai-client-adapter` at `420437026bb3a6b59decd9f8453a4fd7e4504a37`:
`tests/smoke-wp.php:4741–4767` constructs `POST /npcink-openclaw-adapter/v1/proposals`
for an allowlisted option; `includes/Rest/Controller.php:3051–3076` validates the
input and forwards `ability_id`, `title`, `summary`, `input`, `preview` and
Adapter-built `caller` to Core's existing proposal route. The offline test
transcribes the smoke request with a synthetic option name. It preserves the
actual `ability_id`, `input` and `preview` shape (including explicit `false`
and ordered `operations`). `title` and `summary` are legacy display fields
outside this candidate; neither those fields nor legacy `caller` establish
authentication. The test adds the candidate version, requested kind and target,
empty evidence, and synthetic idempotency/correlation IDs. Trusted context is
supplied as a test fixture, not taken from that request. Current scope,
allowlist, exact target/current value, permission checks, and established
preflight/receipt bindings must still be verified in the existing owners' lanes.
This proves representability of one sourced request shape, not deployed traffic,
Adapter/Toolbox adoption, authorization, or an execution/readback result.

## Lifecycle semantics

The state graph is declarative, not a storage or authorization API:

```text
requested -> approved | rejected | expired | revoked
approved -> handoff_issued | expired | revoked
handoff_issued -> execution_succeeded | execution_failed | execution_unknown
```

`requested` is intent only. `approved` is a recorded decision for the reviewed
operation, not execution. `handoff_issued` requires an approved operation and
records one bounded handoff, not an execution token. `rejected`, `expired` and
`revoked` stop authorization before handoff; expiry/revocation after issuance
blocks further use but cannot prove the executor never started. All states with
no outgoing transition are terminal for this contract.

| Observation for an open, already issued handoff | Candidate transition |
| --- | --- |
| `bound_success` / `bound_failure` | `execution_succeeded` / `execution_failed`, only for a verified external receipt |
| `confirmed_missing_late` | `execution_unknown` after the receipt deadline and a successful authoritative lookup confirms absence |
| `confirmed_contradiction` | `execution_unknown` when authoritative evidence conflicts and no reliable outcome can be proved |
| `query_failed` | No transition; report lookup failure, not a confirmed miss |
| Early or unconfirmed absence, replay, or unrecognized observation | No transition; never another handoff |

The reader must verify the receipt against the recorded proposal, approved
input, handoff correlation and applicable site, caller, target and validity
bindings before classifying it. A mismatched incoming receipt is rejected; it
is not by itself a confirmed contradiction in authoritative records. A repeated
preflight must not issue another handoff, and a receipt replay must not advance
a terminal operation. A null transition does not authorize a retry. Reconcile an
unknown outcome (including external side effects) before considering any new
reviewed operation with a fresh idempotency key. This contract neither schedules
reconciliation nor implements runtime replay enforcement.

## Compatibility with the current Core lifecycle

| Envelope v1 | Current Core proposal evidence |
| --- | --- |
| `requested` | `pending` plus `proposal.created` |
| `approved` | `approved` plus `proposal.approved` or the existing policy auto-approval event |
| `rejected` | `rejected` plus `proposal.rejected` |
| `handoff_issued` | `approved` plus `commit.preflighted` and its correlation ID |
| `execution_succeeded` | `executed` plus `proposal.executed` |
| `execution_failed` | `execution_failed` plus `proposal.execution_failed` |
| `execution_unknown` / `revoked` | Contract states only; not persisted as proposal statuses by this change |
| `expired` | `expired` plus `proposal.expired` where current proposal expiry applies |

## Ownership and migration gate

- Core owns the proposal, approval, handoff, receipt, and audit truth.
- Adapter/host owns execution through WordPress Abilities API after Core
  preflight.
- Toolkit owns reusable ability definitions and domain plan generation.
- Toolbox owns product UX and domain planning.
- Cloud/Addon owns Cloud execution and Site Knowledge/index lifecycle.

The old `POST /proposals/from-plan` route remains a compatibility adapter. It is
not an implementation of Envelope v1 and must not gain additional domain
branches. Removing its domain validator/service is blocked until Adapter and
Toolbox send a real, redacted request shape that can be normalized by the
Envelope, and the joint regression proves create → review → preflight → external
execution → receipt for ordinary, destructive, read-authorization, replay,
missing-receipt, and query-failure cases.
