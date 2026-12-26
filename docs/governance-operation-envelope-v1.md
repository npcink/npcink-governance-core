# Governance Operation Envelope v1

Status: static contract introduced in Phase 1. This document fixes the shape
and lifecycle semantics; it does not add a REST route, database table, execution
path, or migration of the existing `from-plan` compatibility adapter.

## Phase 1 change envelope

- **Target repository**: `/Users/muze/gitee/npcink-governance-core` only.
- **Focused module**: generic operation intake and lifecycle contract.
- **Intended change**: add a Core-owned value object and normalizer for a
  reviewed operation envelope, expose its version through the existing
  `GET /contract` metadata, and add static/unit coverage.
- **Non-goals**: no removal of `Plan_Contract_Validator`,
  `Plan_Proposal_Service`, `Article_Trash_Policy`, or
  `Media_Replacement_Plan_Contract`; no new domain branch; no new route; no
  proposal-table migration; no WordPress execution; no sibling changes; no 119
  write; no index operation.
- **Public contract touched**: only the existing `GET /contract` response gains
  `operation_envelope_version` and `operation_envelope_available`. Existing
  proposal/read routes remain unchanged.
- **Expected files**: `Operation_Envelope`, `Operation_Envelope_Validator`,
  contract metadata/docs, static contract tests, and unit tests.
- **Required gates**: `composer test:all`; `composer validate --no-check-publish`
  if Composer metadata is touched. WordPress smoke is not required because this
  phase does not change activation, tables, REST routing, or Toolkit behavior.
- **Rollback**: revert the single Phase 1 commit. The old proposal lifecycle and
  `from-plan` route remain intact because this phase adds no runtime migration.

## Envelope shape

The caller submits intent and review evidence. Core supplies the authenticated
caller/site context separately and computes governance facts. A caller, model,
or product plugin cannot self-report an approval, authorization, policy result,
or risk result as authoritative.

```json
{
  "contract_version": "governance_operation_envelope.v1",
  "ability_id": "npcink-abilities-toolkit/update-media-details",
  "operation_kind": "write",
  "target": {
    "type": "wordpress_attachment",
    "id": "123",
    "version": "current-state-hash-or-revision"
  },
  "input": {
    "...": "normalized operation input"
  },
  "preview": {
    "...": "review display only"
  },
  "evidence": {
    "...": "untrusted evidence references and facts to verify"
  },
  "idempotency_key": "caller-operation-key",
  "correlation_id": "request-correlation-id"
}
```

Core binds the request to the authenticated context:

```json
{
  "caller": {
    "caller_type": "external_adapter",
    "app_id": "app-id",
    "key_id": "key-id",
    "client_key_fingerprint": "sha256:..."
  },
  "site": {
    "site_url": "https://example.test",
    "home_url": "https://example.test",
    "blog_id": 1
  }
}
```

The normalized envelope returned by the value object contains:

- `caller_binding` and `site_binding`;
- `target_binding`;
- `normalized_input`, `preview`, and `evidence`;
- Core-computed `approval_requirement`;
- caller-provided `idempotency_key` and `correlation_id`;
- `core.input_hash`, `core.target_binding_hash`, and
  `core.site_binding_hash`;
- `core.policy_version` and initial `core.lifecycle_state=requested`.

Input and binding hashes are computed by Core from canonicalized JSON. The
provided `preview` and `evidence` are not authority: Core must independently
verify any safety, permission, current-state, or artifact claim before issuing a
handoff. AI-generated `risk`, `approved`, `authorized`, `policy_decision`, and
similar authority fields are rejected as top-level envelope fields.

`operation_kind` is an intent classification, not a permission grant. The v1
static policy requires no approval for `read` and manual approval for `write`
and `destructive`; a future intake integration must still reconcile this with
the discovered ability contract and Core policy before accepting a write.

## Lifecycle semantics

The generic lifecycle states are:

| State | Meaning | Terminal |
| --- | --- | --- |
| `requested` | Envelope accepted as a reviewable intent; no approval or execution exists. | no |
| `approved` | Core recorded an approval decision bound to the reviewed input and target. | no |
| `rejected` | Core recorded a rejection. | yes |
| `handoff_issued` | Core issued one bounded preflight handoff after approval. | no |
| `execution_succeeded` | Core recorded a matching external success receipt. | yes |
| `execution_failed` | Core recorded a matching external failure receipt. | yes |
| `execution_unknown` | Core cannot prove success or failure because a receipt is missing, contradictory, expired, or its authoritative query failed. | yes |
| `expired` | The review or handoff validity window ended before the required transition. | yes |
| `revoked` | A previously usable authorization/handoff was explicitly invalidated. | yes |

Allowed transitions are deliberately narrow:

```text
requested -> approved | rejected | expired | revoked
approved -> handoff_issued | expired | revoked
handoff_issued -> execution_succeeded | execution_failed | execution_unknown | expired | revoked
```

Terminal states never transition to success, approval, or another execution
outcome. `execution_unknown` is not a retry invitation. A new attempt requires
a new reviewed operation and a new idempotency binding.

### Fail-closed rules

- **Unknown**: retain `execution_unknown`; never infer success from a UI message,
  timeout, HTTP 2xx without a bound receipt, or a later unrelated readback.
- **Receipt missing**: after the handoff's receipt window, record unknown (or
  retain the existing approved/handoff state until the authoritative timeout
  job/reader records it). Never mark success because the executor did not report
  failure.
- **Replay**: reject a reused idempotency key or a second terminal receipt for
  the same proposal/input/handoff. A repeated preflight may return the original
  audited handoff where the current compatibility contract explicitly permits
  lost-response recovery; it must not issue a second handoff.
- **Query failure**: if Core cannot read the proposal, approval, handoff, or
  receipt truth, return a failure and do not advance lifecycle state. A query
  failure is not a not-found success, not an empty result, and not permission to
  retry a paid or mutating action.
- **Contradiction**: if hashes, site binding, target binding, policy version,
  correlation id, or execution counters disagree, fail closed and keep the
  operation non-successful.

## Compatibility with the current Core lifecycle

This phase does not migrate the existing proposal table. The current mapping is:

| Envelope v1 | Current Core compatibility record |
| --- | --- |
| `requested` | proposal `pending` plus `proposal.created` |
| `approved` | proposal `approved` plus `proposal.approved` |
| `rejected` | proposal `rejected` plus `proposal.rejected` |
| `handoff_issued` | proposal remains `approved` plus `commit.preflighted` and its correlation id |
| `execution_succeeded` | proposal `executed` plus `proposal.executed` |
| `execution_failed` | proposal `execution_failed` plus `proposal.execution_failed` |
| `execution_unknown` | **not persisted by the current MVP table; migration required before claiming support** |
| `expired` | proposal `expired` plus `proposal.expired` where current expiry applies |
| `revoked` | **generic envelope state only in this phase; no current proposal-table migration** |

The absence of a current `execution_unknown` column is an explicit uncovered
migration gap, not permission to overload `execution_failed` or `executed`.
Future lifecycle storage must preserve the distinction between failure proven by
the executor and outcome unknown because evidence is absent.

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
