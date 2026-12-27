# Governance Core Boundary and Envelope — Phase 0 Baseline (2026-12-25)

## Status

- **Phase**: 0 — read-only inventory, change envelope, and removal archive.
- **Decision state**: baseline and proposed direction; no implementation removal is
  authorized by this document.
- **Repository evidence**: `master` at `859911340ece1efe09f945af72d4f78a2a90fa1e`,
  clean at the start of this phase, with `origin/master` at the same commit.
- **WordPress check**: `wp119 option get home` returned
  `http://127.0.0.1:18020`. No site write, database cleanup, paid call, deployment,
  or index rebuild was performed.

This document is the first archive point for the proposed Core simplification. It
records the current implementation and its consumers before any deletion or
replacement. It must not be read as evidence that the planned replacement already
exists.

## Change envelope

### Target repositories

- Primary: `/Users/muze/gitee/npcink-governance-core`.
- Consumer evidence only: `npcink-ai-client-adapter`, `npcink-abilities-toolkit`,
  `npcink-workflow-toolbox`, `npcink-cloud-addon`, and `npcink-ai-cloud`.
- No sibling repository is modified in Phase 0. Existing sibling worktrees and
  uncommitted changes remain outside this change.

### Focused module

Reduce Governance Core toward a generic governance operation layer. The next
implementation phase, if separately authorized, may introduce a generic
`Governance Operation Envelope v1` and move domain-specific plan interpretation
out of Core behind an explicitly temporary compatibility adapter.

### Intended change

Core should own the reusable governance facts and transitions needed by a host or
Adapter to safely perform an operation:

1. ability intake and capability discovery;
2. proposal creation and review state;
3. approval/rejection and policy evidence;
4. bounded commit/read preflight handoff;
5. external execution receipt recording;
6. append-only audit evidence;
7. sensitive-read authorization and its bounded receipt.

The future envelope must bind the operation identity, target ability, reviewed
input hash, caller/site identity, approval state, preflight handoff, and external
receipt without making Core the executor.

### Explicit non-goals

Core will not own:

- domain plan definitions or domain-specific plan validators;
- article, media, comment, SEO, Site Knowledge, or other product workflows;
- WordPress ability execution, retries, queues, schedulers, or batch execution;
- model routing, provider credentials, Cloud billing, or MCP/Agent Gateway runtime;
- Site Knowledge ingestion, chunking, embeddings, vector indexes, Qdrant/Zilliz,
  or search-index rebuilds.

The current `POST /proposals/from-plan` route is not removed in Phase 0. Until a
replacement is proven, it is treated as a marked compatibility adapter only. No
new domain branch should be added to it.

### Public contracts touched

Phase 0 documents the current contracts but does not change them:

- `GET /contract` and the Core REST namespace
  `/wp-json/npcink-governance-core/v1`;
- proposal intake, review, commit-preflight, and execution-receipt routes;
- sensitive read authorization routes;
- audit and app-key management routes;
- internal plan-to-proposal classes listed in the archive below.

### Expected files in a later implementation phase

The exact file list is intentionally not frozen before the generic envelope is
specified. Likely Core files are the proposal/REST contract, proposal service,
preflight service, and static contract tests. Any domain class removal must be a
separate, evidence-backed change after consumer migration.

### Files and areas that must not change in this workstream

- `npcink-ai-cloud` Site Knowledge storage, embedding, vector backend, or jobs;
- Cloud Addon knowledge/index transport and retention behavior;
- sibling shared roots with dirty work or active worktrees;
- WordPress 119 data, plugin activation state, database rows, or content;
- provider credentials, billing configuration, release tags, or production paths.

### Required gates

For implementation phases:

- static contracts in `tests/run.php` and affected contract modules;
- `composer test:all` for every code change;
- `composer smoke:wp` when activation, tables, REST routing, or Toolkit
  integration is affected;
- cross-repository matrix verification before a multi-repository closeout;
- independent review for a high-risk boundary or lifecycle change.

Phase 0 itself is documentation-only; its validation is link/path consistency,
source-state recheck, and the repository's documentation/static test suite.

### Rollback plan

The Phase 0 commit is independently revertible and introduces no runtime state.
For a later implementation, preserve the pre-change commit and keep the old
compatibility route until Adapter and Toolbox consumers have passed the joint
matrix. If an unknown state, missing receipt, replay, or query failure cannot be
resolved from authoritative evidence, fail closed and keep the proposal pending
or execution outcome unknown; never silently mark it approved or succeeded.

## Current public REST inventory

The current Core controllers register the following public routes. This is an
inventory of source contracts, not a claim that every route has a live external
consumer.

| Surface | Routes | Core meaning |
| --- | --- | --- |
| Contract | `GET /contract` | Version and runtime-boundary discovery. |
| Capabilities | `GET /capabilities` | Read-only ability discovery/intake surface. |
| Proposals | `GET /proposals`, `POST /proposals`, `GET /proposals/{proposal_id}` | Proposal truth and review reads/creation. |
| Plan compatibility | `POST /proposals/from-plan` | Existing domain-plan adapter; temporary compatibility only. |
| Decisions | `POST /proposals/{proposal_id}/approve`, `POST /proposals/{proposal_id}/reject` | Approval/rejection lifecycle. |
| Handoff/receipt | `POST /proposals/{proposal_id}/commit-preflight`, `POST /proposals/{proposal_id}/record-execution` | Core-issued bounded handoff and Adapter-owned outcome receipt. |
| Sensitive reads | `GET/POST /read-requests`, `GET /read-requests/{request_id}`, `POST /read-requests/{request_id}/approve`, `POST /read-requests/{request_id}/reject`, `POST /read-requests/{request_id}/read-preflight` | Read authorization lifecycle; Core does not proxy the read result. |
| Audit | `GET /audit` | Append-only governance evidence and bounded filters. |
| App identity | `GET/POST /apps`, `POST /apps/{key_id}/rotate` | Scoped app identity and key lifecycle. |

Source anchors: `includes/Rest/Contract_Controller.php:55-64`,
`Capabilities_Controller.php:65-73`, `Proposals_Controller.php:99-306`,
`Read_Requests_Controller.php:73-171`, `Audit_Controller.php:56-64`, and
`Apps_Controller.php:73-143`.

## Internal module inventory and disposition

| Module | Current responsibility | Evidence of runtime use | Phase 0 disposition |
| --- | --- | --- | --- |
| `Plugin` and REST controllers | Bootstrap, route registration, dependency wiring | `includes/Plugin.php:437-452,556-571` and controller route registrations | **Retain**; later narrow contracts, not a workflow runtime. |
| `Ability_Registry_Adapter` | Read-only WordPress Abilities API intake | Constructed by Core and used by proposal/capability services | **Retain** as generic intake. |
| `Proposal_Repository` / `Proposal_Service` | Proposal persistence, lifecycle, audit coordination | Used by proposal routes and services | **Retain** as governance truth. |
| `Commit_Preflight_Service` | Approval-bound readiness and handoff, no execution | Used by proposal commit-preflight route | **Retain/rewrite** around generic envelope; remove domain branches only after their authority is relocated. |
| `Read_Request_Repository` / `Read_Request_Service` | Sensitive read authorization and bounded preflight | Used by read-request routes and Adapter | **Retain** as generic read governance. |
| `Audit_Log_Repository` | Append-only events and query filters | Used across proposal/read/app/capability controllers | **Retain**. Its local indexed columns are query optimization, not a product search index. |
| `Plan_Contract_Validator` | Closed allowlist plus many domain-specific plan schemas | Called from `Plan_Proposal_Service`, `Approval_Policy_Evaluator`, and `Commit_Preflight_Service`; covered by contract/fail-closed/smoke tests | **Archive now; rewrite/remove later** after generic intake exists and consumers move. |
| `Plan_Proposal_Service` | Converts domain plan outputs into proposal rows/previews | Constructed in `Plugin`; called by `Proposals_Controller::create_proposals_from_plan` | **Keep temporarily as compatibility adapter**; no new domain branches. |
| `Article_Trash_Policy` | Article-trash-specific input/review guard and approval evidence | Called by `Proposal_Service`, `Commit_Preflight_Service`, `Approval_Policy_Evaluator`, and `Admin_Proposal_Detail_View` | **Archive now; relocate later** to owning ability/Adapter policy while keeping Core generic safety facts. |
| `Media_Replacement_Plan_Contract` | WebP replacement plan validation and manual-review classification | Called through `Plan_Contract_Validator`; manual policy branch in `Approval_Policy_Evaluator` | **Archive now; relocate later** to media ability/provider boundary. |
| Admin views | Minimal operator review/audit presentation | Core-owned admin screen | **Retain**, but do not grow into workflow/task console. |

## Cross-repository runtime consumer matrix

The matrix distinguishes source-level runtime evidence from documentation or test
references. A static mention alone is not treated as an executing consumer.

| Repository | Runtime evidence found | Actual dependency on Core | Disposition |
| --- | --- | --- | --- |
| Governance Core | REST controllers, proposal/read/audit repositories, preflight and plan services | Owns the current governance implementation and compatibility route | **Retain generic core; archive domain coupling before removal.** |
| AI Client Adapter | `includes/Rest/Controller.php:2067,2168-2265,3076,3131,3215,3438,4219,5036,5384,5823`; `Upstream_Dispatch.php:128-152,384`; `Dependency_Status.php`; `Contract_Metadata.php`; `Preflight_Handoffs.php` | Direct runtime caller of capabilities, proposals, from-plan, approve, preflight, execution receipt, and read authorization routes | **Primary migration consumer.** Move to Envelope v1 and preserve fail-closed handoff/receipt semantics before removing domain logic. |
| Workflow Toolbox | `includes/Provider_Workflow_Plans_Service.php:141,270,536,806,942,1205`; `Publish_Preflight_Service.php:117`; `assets/editor-content-support.js:1094,1146,1171`; `assets/admin.js:3521,3559`; editor/admin REST bootstrap | Produces domain plans, calls Adapter/Core proposal routes, and directly reads Core read-authorization decisions in the admin UI | **Toolbox owns domain planning and UX; keep compatibility until it submits the generic envelope.** |
| Abilities Toolkit | Runtime packages build WordPress abilities and read-only/domain plan outputs; no direct Core REST route literal found in the inspected `includes` runtime paths | Supplies abilities and plan producers; final ability execution remains WordPress/Toolkit, not Core | **Own ability definitions and domain plan generation; no Core plan-validator copy.** |
| Cloud Addon | `class-cloud-media-plan-projection.php` produces reviewed media-plan projections; `class-cloud-observability-collector.php` is an optional observation bridge | Provides/relays Cloud result evidence; does not own Core approval truth | **Keep Cloud/Addon transport and artifact evidence outside Core.** |
| AI Cloud | Site Knowledge inventory documents the site-knowledge subsystem with storage, embeddings, and vector backends; no Core runtime source is in this checkout | Cloud owns knowledge ingestion/search/index lifecycle; Core is not an index owner | **Separate follow-up only; no Core deletion/rebuild.** |

The Adapter and Toolbox rows are direct runtime evidence. Toolkit, Addon, and
Cloud rows deliberately call out the limits of the search: no direct Core REST
caller was found in the inspected runtime paths for Toolkit; Cloud ownership is
supported by its own Site Knowledge inventory and current product boundary, not by
an assumption that every textual reference is a live call.

## Index ownership finding

The word “index” refers to two different things and must not be collapsed:

1. **Core-owned audit query columns.** `Audit_Log_Repository` copies a small,
   sanitized set of metadata values into `ability_id`, `app_id`, `key_id`,
   `caller_type`, and `correlation_id` columns and uses them for prefix/equality
   audit filters. This is local relational query support for Core's own audit
   truth. It is not Site Knowledge, embedding, Qdrant, or a general search
   subsystem. Any future rewrite must preserve redaction and audit truth while
   proving the query contract.
2. **Site Knowledge/search indexes.** Site Knowledge ingestion, chunks,
   embeddings, vector backend, search intent, retention, and rebuild behavior
   belong to AI Cloud/Cloud Addon. Core has no authority to delete or reimplement
   them. A future index change must be planned and verified in the owning Cloud /
   Addon workstream with its own backup, cost, authorization, and recovery gates.

## Removal archive records

These are archive records, not deletion approvals. Each record preserves the
current entry point, evidence, reason for considering removal, replacement
entry, retained boundary, verification, rollback, and re-open condition.

### `Plan_Contract_Validator`

- **Current entry and implementation**: `POST /proposals/from-plan` reaches
  `Proposals_Controller`, which calls `Plan_Proposal_Service`; the service calls
  `Plan_Contract_Validator::supports()` and `validate()`. The validator currently
  contains a large closed allowlist and separate schemas for article, media,
  Site Knowledge review, nightly inspection, block/theme, and other domain plans.
- **Observed callers**: `Plan_Proposal_Service`; `Approval_Policy_Evaluator`
  for flagged-media policy; `Commit_Preflight_Service` for flagged-media
  evidence; static/fail-closed/smoke tests.
- **Removal reason**: the validator is domain-plan interpretation inside a
  governance core. It creates a maintenance and ownership collision whenever a
  new product plan needs a Core branch.
- **Replacement entry**: a generic Governance Operation Envelope submitted by
  Adapter/host, carrying already-reviewed target ability, input, evidence,
  policy requirements, and idempotency/replay binding. Domain plan validation
  moves to the owning product/ability provider.
- **Retained boundary**: Core still validates generic shape, ability availability,
  authorization binding, approved input hash, site/caller binding, risk/policy
  facts, and receipt/preflight transitions. Core must not execute or interpret a
  product workflow.
- **Verification scene**: replay one ordinary proposal, one destructive proposal,
  one sensitive read authorization, one batch receipt with an intermediate
  output reference, and one unknown/query-failure case. Confirm proposal/audit
  counts, exact hashes, permission boundaries, and no WordPress write in Core.
- **Rollback/re-open**: keep the current validator and route until all Adapter and
  Toolbox consumers pass the joint matrix. Re-open only for a documented generic
  contract gap with a concrete failing consumer; do not re-open for feature-count
  parity or a new isolated product plan.

### `Plan_Proposal_Service`

- **Current entry and implementation**: `Plugin::plan_proposal_service()` wires
  the service; `Proposals_Controller` exposes `POST /proposals/from-plan`; the
  service creates one or more Core proposal rows and previews from a plan.
- **Observed callers**: Adapter direct dispatch; Toolbox plan producers and
  editor handoff flows; Core smoke/fail-closed tests.
- **Removal reason**: it couples the proposal boundary to the producer's domain
  plan vocabulary and makes Core a second plan runtime.
- **Replacement entry**: a compatibility adapter that normalizes a reviewed
  Envelope v1 into `Proposal_Service`; its only job is transition/validation,
  not domain branches. New callers should use the generic envelope route once
  proven.
- **Retained boundary**: proposal persistence, approval, preflight, audit, and
  receipt semantics remain in Core; domain preview assembly and plan generation
  remain outside Core.
- **Verification scene**: Adapter `create -> approve/reject -> preflight ->
  record-execution`, including duplicate/replay, missing receipt, and external
  execution failure; compare proposal/audit lifecycle and no Core execution.
- **Rollback/re-open**: revert to the pre-envelope commit while retaining the
  current route. Re-open only if a real consumer cannot express a generic
  reviewed operation without adding a domain branch.

### `Article_Trash_Policy`

- **Current entry and implementation**: `Commit_Preflight_Service` invokes
  `Article_Trash_Policy::rejection()` and binds the reviewed post id for the
  `npcink-abilities-toolkit/trash-post` ability; `Approval_Policy_Evaluator`
  forces manual review for that target.
- **Observed callers**: `Proposal_Service` intake/review guards,
  `Commit_Preflight_Service`, `Approval_Policy_Evaluator`, and
  `Admin_Proposal_Detail_View`; related static/fail-closed/smoke tests; Toolkit
  provides the actual trash ability.
- **Removal reason**: article-trash policy is a domain-specific safety rule in
  the generic governance package. Its existence encourages adding one policy
  class per product operation.
- **Replacement entry**: the owning Toolkit ability/Adapter supplies a signed,
  reviewed policy/evidence descriptor; Core enforces generic manual-approval,
  binding, expiry, and receipt rules.
- **Retained boundary**: Core must not weaken destructive-operation approval or
  permit an unbound target. The target, current-state evidence, and policy
  version remain visible in the proposal/preflight evidence.
- **Verification scene**: ordinary trash, permanent delete/restore rejection,
  stale post id, non-admin approval, replayed preflight, and missing execution
  receipt. Confirm no post mutation by Core.
- **Rollback/re-open**: keep the current guard until Toolkit/Adapter proves the
  replacement policy is authoritative. Re-open only for a demonstrated generic
  destructive-operation gap, not for a new article feature.

### `Media_Replacement_Plan_Contract`

- **Current entry and implementation**: the media replacement planner is in the
  validator allowlist and calls `Media_Replacement_Plan_Contract::validate()`;
  the approval evaluator forces manual review when the proposal source is the
  media replacement planner. The contract checks exact artifact and transform
  evidence for a reviewed WebP replacement.
- **Observed callers**: `Plan_Contract_Validator`,
  `Approval_Policy_Evaluator`, and Core plan-contract/fail-closed/smoke tests;
  media projections are produced by Cloud Addon/Toolbox outside Core.
- **Removal reason**: artifact/transform semantics are media-domain contract
  logic, not the generic proposal/approval/audit layer.
- **Replacement entry**: Cloud Addon/Toolkit/Adapter provides a versioned,
  sanitized artifact-evidence descriptor in Envelope v1; Core verifies the
  generic evidence binding and manual-approval requirement without owning media
  transformation or delivery.
- **Retained boundary**: Core keeps source/output checksum binding, approved
  input hash, expiry, manual review, and receipt/audit facts where they are
  necessary for governance. It must not download, transform, adopt, or write
  media.
- **Verification scene**: exact WebP artifact, checksum/mime mismatch, expired
  artifact, missing evidence, replay, failed external execution, and successful
  receipt. Confirm Core performs no media write or network fetch.
- **Rollback/re-open**: preserve this validator until the Addon/Toolkit/Adapter
  evidence contract is deployed and jointly tested. Re-open only when a
  real-world artifact contract cannot be expressed generically; do not recreate
  media planner logic in Core.

## Phase 1 gate (not started)

Phase 1 may start only after this Phase 0 document is reviewed against the live
repository state and the owner explicitly accepts the boundary. Its first
implementation deliverable is static contract/test coverage for a minimal
Governance Operation Envelope v1 and lifecycle semantics:

- `unknown`, `receipt missing`, `replay`, and `query failure` fail closed;
- approval is not execution;
- preflight is a bounded one-time handoff, not an execution token;
- external execution is recorded only with matching proposal, input hash,
  correlation, and preflight evidence;
- missing or contradictory evidence remains pending/unknown and is never
  converted into success by retry or UI inference;
- `from-plan` remains a clearly labeled compatibility adapter with no new
  domain-specific branches.

No code deletion, route removal, cross-repository migration, or index operation
is part of this Phase 0 document.

## Phase 2 decision and pre-removal archive — 2026-12-26

Baseline Core `674565c`, Adapter `4204370`, Toolbox `07dcb14f`, Toolkit
`3844c895` (local refs). Scope: one governance handoff, its receipt and
retired intake dependencies. No new endpoint, table, executor or Cloud work.

* Smart Ask `posts_per_page` uses Adapter `Site_Setting_Action` → `/proposals`
  → `approve-and-execute` → Core preflight → Toolkit `Site_Settings` → Core
  `record-execution` and local readback. A setting matching the requested value
  cannot prove an execution receipt. Audit SELECT errors must stop preflight and
  receipt transitions, not look like misses. Preserve locks, TTL, user checks,
  stale-value checks, terminal replay denial and sensitive-read authorization.
* `Operation_Envelope` is referenced only by its own tests. The offline
  `patch-setting-value` sample is not this setting route. It provides no trusted
  target validation or replacement for any of the above. Retire this unused
  candidate and its dedicated tests, keep the example in its archived document;
  use the existing proposal lifecycle. Reopen only on a demonstrated consumer
  gap, not as a prerequisite to cleaning up unused plans.
* Toolbox ADR-023 removed the Nightly Inspection producer. No matching provider
  in Toolbox mainline includes/assets. Adapter `Supported_Plan_Abilities` and
  Core `Plan_Contract_Validator` still admit its ID; `Plan_Proposal_Service`
  assembles its Morning Brief preview. Retire this intake only, reject even if
  re-registered. Manual Site Check replaces the product entry. Preserve stored
  reviews and their detail presentation until historical dependencies are ruled
  out. Other plans, including Site Knowledge, remain supported. Reopen only
  with an approved producer and renewed safety contract.

Expected changes: audit repository, preflight and proposal receipt services,
plan intake, dedicated tests and contract docs; Adapter changes isolated.
Validate query failure vs miss, replay, no duplicate handoff, failed receipts,
retired plan denial and retained plans; run both suites and central matrix.
WordPress smoke requires an authorized 119 window. Revert scoped commits in
reverse order to the above Git baselines; no data migration or replay.

Admin scope clarification before removal: the historical detail renderer's
`Required next step` directs users to a removed Toolbox screen or to execute
an old draft. Remove these obsolete instructions and associated strings only;
keep selected evidence, review history and approval controls. Check the original
renderer in `684729a` for rollback. Reopen directions only with a working UI.

## Review-only loading (baseline `77834fe`)

`Admin_Page::render` counts and lists pending proposals before routing, but
only `Admin_Review_View::render_review_workbench` consumes these rows. Move
both queries there for normal queue and failed lookup only. Preserve expiration,
access checks, pagination, filters, selected detail, audit, history and settings;
no public API change. Verify two call sites and no eager lookup via static tests
and both repository gates; PC checks still needed. Restore the two view files
from this baseline only if a verified non-review consumer requires those rows.

## Local outcome (2026-12-26)

Core `684729a` implements checked reads for handoff and provisional/final
receipts. `77834fe` removes the candidate, retired plan intake and obsolete
instructions, retaining historical review evidence. `46fa8e1` defers queue
queries to review views and reuses the unfiltered count. Adapter `547eb11`
removes retired admission and verifies settings receipts. The scoped Toolbox
matrix with `--fail-on-dirty` passed both code heads. Core test:all (61/226
plus fault cases), PHPStan, Adapter test:all, analysis and standards passed.

Offline production AJAX handlers with stub REST: both setting types dispatched
one create and one approve-and-execute on success, failed readback or receipt
failure; zero calls on permission denial. No retry. Independent in-memory
bridge check (synthetic setting capability and transport, real Core proposal,
approval, handoff and receipt service + Adapter receipt mapper): success
confirmed, duplicate denied, failed outcome recorded as execution_failed,
proposal/audit lookup errors and empty 200 responses not confirmed. No actual
setting writes, external calls or charges in these fixtures. This does not
establish deployed counters. No persistence of new states, late-receipt repair,
removal of other planners or change of destructive-operation safeguards.

119 smoke, PC review, real Toolkit side effects and deployed request/receipt
counts remain unverified. No remote publication, CI or production acceptance.
Revert individual code commits for rollback; do not replay uncertain operations.

## Receipt reconciliation and plan callers — 2026-12-26

`63bf091` adds a checked GET on the existing receipt path; no new truth store,
retry, authorization or state transition. Adapter archive `2e6e13c` and fix
`54215ae` compare the original attempt on ambiguous acknowledgment and later
detail reads. In-memory joint probe using the Adapter transport and Core REST
handlers with simulated response loss: per case one proposal, approval,
handoff, one attempted final POST and one GET. Both recorded outcomes matched;
audit query failure and expired missing evidence stayed unconfirmed. No actual
ability execution, site write, Cloud request or charge in this probe. A late
read is supported, not a late write. A crashed executor with no local record
still requires external inspection. Roll back Adapter then Core; do not replay.

119 read-only baseline: home matched, five plugins active, only POST on the
receipt path. Toolkit image-candidate adoption registered, deployed Adapter
rejected its ID and accepted the unregistered Toolbox ID. Local sets now match:
18 Toolkit and four Toolbox plans in Core and Adapter, all registered on 119.
The extra registered derivative batch planner is not admitted. No alias added.
Toolbox `07dcb14f` Smart_Ask_Media_Preview::propose_replacement actually POSTs
via Adapter; Provider_Workflow_Plans_Service supplies article and Site Knowledge
handoff shapes and delegates to Toolkit. Registration and advertised request
shapes do not establish use of every plan. No other plan or destructive policy
removed. No live write window: 119 candidate smoke, live execution counts,
real adoption flow and PC acceptance outstanding. No production claim.

## Architecture before presentation — 2026-12-26 (decision, not migration)

This supersedes prioritizing the resident UI switch after #208. Keep its
merged work, freeze further layout changes and defer shared-site rollout.
Scope now: Core boundary inventory and exit gates only, in this file and
breadcrumb. No runtime, REST, schema, policy, sibling or site changes. Verify
against actual producers, routes and static contracts. Revert this note to
undo planning only. Baselines inspected: Core `394f89c`, Adapter `64f7430`,
Toolkit `3844c89`, Toolbox `8b990633` (remote-tracking snapshot).

1. Establish lifecycle evidence first. Approval is a decision, not a result.
   Distinguish no handoff, issued/unconfirmed, expired missing receipt,
   inconsistent evidence, recorded success/failure and failed reads using
   existing proposal/audit facts and `Proposal_Service::execution_receipt`.
   No second status store, retry, backfill or age-based success inference.
   Check direct proposals, plan intake and sensitive reads separately. Do not
   expose a new bypass via the direct route or a client-supplied policy flag.
2. First vertical migration: Toolbox `Smart_Ask_Media_Preview::propose_replacement`
   calls Toolkit's replacement planner and sends the artifact to Adapter.
   Adapter `Rest/Controller` skips generic batch metadata for this exact ID,
   then forwards to Core `/proposals/from-plan`. Core `Plan_Contract_Validator`
   calls `Media_Replacement_Plan_Contract`; `Approval_Policy_Evaluator` binds
   manual review. These are live code paths, not permission to delete them.
   Move artifact shape, source facts, filename and media preview semantics to
   the owning trusted installed provider, not user-supplied evidence. Reuse
   the existing ability and proposal contracts first. Core must independently
   enforce admission, actor, site, exact targets/inputs, strictest risk and
   approval, expiry, preflight and receipt binding. Missing provider, drift or
   unsupported operations must stop, never fall back to generic approval.
   Test direct, forwarded, stale, swapped target, missing provider, revoked,
   replay and lost response sequences before retiring dedicated branches.
3. Reconcile all 22 admitted planners across producers, actual clients,
   preview consumers, execution profiles and in-flight evidence. Registration
   is not use; absence in one site's history is not proof of dead code.
   For each keep/migrate/retire decision use the existing removal sections.
   Include domain-specific input persistence in Proposal_Repository, policy
   exceptions, preflight, and historical presentation, not just the two plan
   classes. Preserve single-target human-only trash, native-only restore and
   permanent deletion, sensitive-read grants and attached verification reads.
   Do not retire from-plan until the last real caller and advertised route move.
4. Exit gate before UI: exercise an ordinary provider change without changing
   Core domain switches, validators, persistence or preview assembly. Prove a
   destructive operation cannot bypass human review. Demonstrate one write at
   most per authorized attempt and zero on denial/replay, including missing
   receipts and query faults. Run per-repo gates and Toolbox clean matrix,
   isolated WordPress regression and rollback checks. Revert matched consumer
   and provider versions together; preserve all outstanding evidence. Any
   unverified path stays open, never counted as a completed migration.

### Step 1 change envelope / retirement record (before implementation)

Core only, proposal lifecycle, runtime baseline `394f89c`. Commit_Preflight_Service
looks at one latest hash; Proposal_Service filters by caller correlation on
POST (including provisional verification) but checks duplicates on GET. A
conflicting row can thus look absent or usable. Replace these independent
selectors with one bounded audit reader for all three paths, including orphan
provisional/final evidence. Keep existing proposal and audit tables, expiry,
permissions, deterministic issuance, Adapter receipt fields and GET observations.
Inconsistent evidence must stop writes (409); storage faults remain errors.
No domain migration, UI, sibling edits, schema, new route, retries or site writes.
Files: governance services/reader, fail-closed fixtures, contracts and docs.
Gate: test:all, PHPStan, drift/duplicate/late/replay and read failures; isolated
119 smoke and Toolbox matrix before integrated closeout. Revert code as a unit,
never erase evidence. Reopen separate selectors only for a proven distinct
lifecycle, not for a different client.

Step 1 local result: one reader now checks the persisted input and ability,
issued handoff, provisional evidence and terminal events. Fault injection
covers orphan, duplicate, drift, malformed expiry, late lookup, query error,
sequential provisional replay and valid finalization. Conflicts made no
fixture mutations. `composer test:all` (64/244 plus fault/contract suites)
and PHPStan passed. Not a concurrency proof or an external execution test.

### Step 2 change envelope / retirement record (before implementation)

Core `5e02761` + Toolkit `3844c89` only. From-plan replacement currently
reimplements the provider's Cloud_Derivative_Artifact checks and projects
review rows in Plan_Proposal_Service. Adapter rechecks the planner before
execution. Replace Core's per-image validation/projection with a fixed
installed Toolkit review helper, not a caller callback. Keep Core action,
scope, uniqueness, manual policy, exact input and preview binding. Reject
replacement-specific direct requests and recheck before handoff. Preserve
other adoption, history, receipt, read and trash paths. No changes to Adapter,
Toolbox, Cloud, UI, schema, execution, files on site or public plan shape.
Change governance intake/preflight, tests, stubs, docs. Test isolated absence,
paired real provider, expiry, substituted targets and replay. Require both
repo gates, matrix and isolated WP before rollout. Install Toolkit first;
rollback Core before provider. Reopen local parsing only if installed provider
cannot supply safe evidence; no automatic fallback.

Step 2 local result: Toolkit `7b8b787` normalizes descriptors and projects
review rows, replacing Core's descriptor, filename, transformation and expiry
parser and preview assembly. No second live planner invocation at intake.
Core retains the replacement envelope, ID/target binding and manual policy.
A dot in `media.write` was being lost during action assembly; preserve the
validated scope for this path. Unissued old malformed reviews fail closed.
Existing issued receipts do not consult the provider. Reproduce paired test:
`NPCINK_TEST_TOOLKIT_DIR=/absolute/toolkit php tests/fail-closed.php`.
Without the variable CI uses fixed fixture responses, not provider validation.
Both modes passed, including absence, direct spoof, stale evidence, switched
target, preview drift, planner removal and one handoff on replay. No external
write, charge, real Adapter request or production acceptance is established.
Toolkit test:all, PHPStan and level-4 ratchet passed. Core test:all (64/244
plus contract/fault suites) and PHPStan passed. Rollback: Core `5e02761`
then Toolkit `3844c89`; leave proposals and audit untouched.

### Step 3 source reconciliation (not usage or deletion authority)

Compared Core's admitted keys with Adapter `64f7430` Supported_Plan_Abilities:
22/22 equal. Toolkit `7b8b787` defines 18, Toolbox `d85f1171` defines four.
Below are literal references in includes/assets, omitting `build-` and `-plan`.
Keep all advertised routes until target profiles and outstanding receipts are
verified. No new runtime or registry is proposed.

- Toolkit `media-replacement`: Smart_Ask_Media_Preview and Adapter Controller;
  first provider split above. `media-optimization`: Provider_Workflow_Plans_Service,
  Controller and a distinct guarded policy. Do not treat them as equivalent.
- Toolkit `media-reference-repair`, `media-settings-reference-repair`: Toolbox
  admin.js names both planners and submits their IDs. `image-candidate-adoption`,
  `article-audio-adoption`, `content-metadata-apply`: Toolbox provider service
  plus editor references. Keep until client-level migration.
- Toolbox `article-write`, `article-batch-write`, `article-media-batch-write`,
  `site-knowledge-review`: Abilities and Provider_Workflow_Plans_Service;
  editor/admin also reference the first and last. Preserve batch semantics.
- Toolkit `media-inventory-fix`, `media-rename`, `article-optimization-apply`:
  Workflow_Definition_Provider also references these; definitions are not runs.
- Toolkit `content-inventory-fix`, `nonproduction-content-cleanup`,
  `media-adoption-enhancement`, `article-block`, `pattern-page`,
  `block-theme-site`, `media-alt-apply`, `flagged-media-removal`: no literal
  Toolbox caller in this scan. Generic forwarding is still possible. Keep
  especially the ALT and destructive guards. No retirement based on this scan.

2026-12-26 13:27 UTC: Toolbox central `quality:matrix:run --fail-on-dirty`
passed for Core `c7b370e`, Toolkit `7b8b787` (worktree override) and Adapter
`64f7430`, with the paired Toolkit test path set. This is three clean local
source gates, not a live client-to-site test. No push, merge, shared-site
switch, model call, index job or business-data write. Pending: confirm
isolated 119 window; use disposable fixtures only, check in-flight receipts
before rollback and discard only authorized test resources. The remaining
planner decisions require call and permission evidence before retirement.

### Step 4 — review facts, change envelope and removal archive

Before implementation: Core `ee55135` Plan_Proposal_Service assembles the same
plan evidence independently for each action and again for the batch. Nine
Toolkit projections mix product field selection with host write-path labels:
media optimization, adoption enhancement, rename, article optimization,
article blocks, pattern page, block theme, content metadata and audio adoption.
The existing `/proposals/from-plan` route, review clients, policy evaluator,
Adapter and stored history consume these shapes. Captured 11 old projections
(including three theme variants) before removing the private builders.

Move field selection to an installed Toolkit `7b8b787` Support helper. Reuse
one projection per validated plan; preserve action-only contexts, redaction,
policy, host-controlled write labels and per-action ALT evidence. No dynamic
callback from requests. Missing provider must stop new affected intake; no
fallback, backfill, schema, UI, execution, site or other repo changes. Files:
plan intake, provider helper, analysis stubs, docs and tests. Verify old/new
fixtures, missing provider, denial, single/batch, both repo gates and clean
matrix. Upgrade Toolkit first. Roll back Core to `ee55135` before reverting
Toolkit. Reopen host projection only for demonstrated governance requirements.

Step 4 local result: Toolkit `6722c5f`, Core on `4473753`. Removed nine
private projection functions and duplicate action/batch dispatch. The existing
admission map now binds sections; no second allowlist. Eleven paired projection
comparisons matched the old snapshots, including two synthetic editorial/audio
projection inputs (not route tests). Standalone double counted one call for
two actions plus batch; missing provider created zero proposals. Real Toolkit
paired fault suite, both test:all and PHPStan gates and Toolkit level-4 ratchet
passed. No live execution. Discovered a separate contract gap: Toolkit's rename
fixture also emits a reference patch; Core intentionally accepts one rename
only. Keep multi-action denial until execution and rollback are proven.

### Step 5 — remove divergent scope handling and repeated binding code

Baseline Core `cfb5a01`, Toolkit `6722c5f`. Toolkit build_plan_action and Core
per-action AND batch assembly apply sanitize_key to dotted scope evidence,
while replacement has a special repair loop. Use text-preserving scope values
from the planner; validate supplied lists before creating any proposals and
reuse once in batch. Scope hints never grant authority. Remove the special
repair loop only after checking replacement and ordinary cases. Separately,
Proposal_Service and Commit_Preflight_Service have byte-identical ability
fingerprints and share identical canonicalization with Read_Request_Service.
Consolidate these methods in one pure helper; preserve persisted values,
read grant semantics and the distinct order-sensitive Adapter handoff hash.
No change to risk, routes, UI, schema, execution, site or other repositories.
Gate: compare existing capability bindings, malformed scopes, unchanged read,
replay, destructive and paired gates, matrix. Revert both code changes as a
pair; don't rewrite old records. Reopen separate logic only for distinct
contract semantics.

Step 5 local result (2026-12-26): Core `4b80146` (Step 4 code `cfb5a01`),
Toolkit `54847bc`, unchanged Adapter `64f7430`. All 31 fixture ability hashes
matched both previous producers. Eight malformed second-action scope inputs
returned 422 with zero proposals. Single, batch and replacement scope tests
passed. Replaying a Toolkit planner test output (rename + patch-post-content)
returned `npcink_governance_core_media_rename_actions_missing` with zero rows;
this is not a site capture. Both plugin autoloaders resolved the new classes.
22 admitted IDs still match Adapter declarations, not proof of actual usage.
Standalone and paired fault tests, PHPStan in both changed repos, Toolkit
ratchet and clean three-repo Toolbox matrix (`test:all`) passed. No live
writes, paid calls, WordPress smoke, GitHub publication or deployment.
Roll back Steps 4–5 to Core `ee55135` first, then Toolkit `7b8b787`.
Next: trace Toolbox article and knowledge review consumers and the remaining
media summaries, specialized validators and persisted fields. Do not remove
admission checks or start UI work before the architecture exit gate above.

### Step 6 — Toolbox review fields (pre-change envelope)

Core `8d35368` assembles four Toolbox sections in Plan_Proposal_Service after
Plan_Contract_Validator admission. Toolbox `8b990633` still registers and builds
all four; Adapter advertises them and Admin_Proposal_Detail_View consumes
stored article evidence. Keep those shapes and routes. Replace the four host
builders with a single projection on the installed Provider_Workflow_Plans_Service;
no request callbacks or generic fallback. Core supplies and enforces limits,
write posture, sanitization, validation and approval. Fail before persistence
when unavailable. Compare all four old snapshots and producer fixtures, check
missing provider and both standalone/paired gates, run clean four-repo matrix.
Scope: provider, plan intake, analysis stub, tests and docs only. No UI, data,
authorization, runtime, Adapter, Toolkit, Cloud or site changes. Install Toolbox
first; roll back Core first to the above baseline. Reopen host field selection
only for proven governance requirements, not for missing installations.

Step 6 local result: Core `0025cb4`, Toolbox `59f64ca4`, Toolkit `54847bc`,
Adapter `64f7430` passed the clean four-repo matrix. All four snapshots match
including key order. Two Toolbox producer test outputs (single and two-article
batch) each created one stub proposal. Missing projector: 409, zero rows.
Core and Toolbox PHPStan passed. Toolbox origin advanced to `51bde9e2` during
checks; results are for the pinned candidate only, not the new upstream tree.

### Step 7 — one bounded deletion description (before implementation)

Core `0025cb4`: flagged_media_removal_preview currently scans validated actions
three times: review, batch summary and plan_ingested audit. Reuse the one
host-created review context for the latter two; no submitted preview override.
Keep description-only audit, separate backup and no-backup proof, manual
approval and independent preflight checks. No change to public fields, policy,
providers, storage, execution, translations, UI or live data. Scope: plan
service, shared test fixture, static and fault cases. Compare both branches
with and without references, check pending and audit redaction, run Core gates
and matrix. Revert this Core change alone on drift. Reopen separate extraction
only if a consumer requires independently sourced evidence.

Step 7 local result: Core `2032256`, Toolbox `59f64ca4`, Toolkit `54847bc`,
Adapter `64f7430` passed the clean four-repo matrix again. One deletion
projection instead of three. Both proof branches with zero or two reference
patches matched all 12 old preview, summary and audit outputs. Intake with
one reference patch created a single pending record per branch; the audit
description contained exactly the six expected fields. No external execution.
Core test:all and PHPStan passed. Additional local producer replay with stub
WordPress services: one pending row each for article, batch, media batch and
site knowledge; the knowledge proposal remained not ready. These are service
calls, not Adapter HTTP, live Cloud, actual writes or site acceptance.

For Steps 6–7 revert Core to `8d35368` before reverting Toolbox to `8b990633`
(candidate baselines only, never reset shared branches). Reconcile Toolbox
upstream and rerun before publication. Remaining: optimization summary,
provider-specific validators, storage, caller/receipt checks and isolated WP
acceptance. No PR, deployment, resident switch or layout changes here.

### Step 8 — draft block contracts (before implementation)

Core `89ab6dd`, Toolkit `54847bc`. Both planners still emit two-action draft
plans and both producer fixtures created one pending stub proposal. Core's
article and pattern validators duplicate the schema/producer choices and accept
a nested class list supplied by the requester as authority: adding rogue-class
to the block and allowed_classes passed validation. Replace host template,
style, editorial quality and class selection with the installed Toolkit's
pure draft block contract. Reuse its constants in schemas and producers. A
submitted class list may narrow the producer list, never expand it. No provider
or unknown outcome: deny before persistence. Core retains artifact, batch,
direct-write, actor, target, type/status, action sequence, output binding,
dry-run and approval checks, localized rejection codes and audit. Scope: these
two validators, provider, traits, schema sources, stubs, docs and tests. No
UI, routes, data, execution, site, Toolbox or Adapter changes. Verify valid
producer replay and prior errors, nested and self-listed classes, missing
provider, independent host denials, PHPStan/ratchet and clean four-repo matrix.
Install Toolkit first; revert Core then Toolkit only with affected intake
paused if the old acceptance flaw would return. Reopen on real contract drift.

Step 8 scope addendum before host edits: on `7e5d67d` a fixture containing
attrs.class.Name alongside className passed and stored the former as className.
Use Proposal_Repository's existing block-key canonicalization to reject unstable
keys in reviewed draft blocks before projection. No changes to stored data or
normalization behavior. Check alias rejection before insert and producer parity.

Step 8 local result: Core `46e38ff` with Toolkit `622edfb` (contract
`de0c59c`), Toolbox `59f64ca4` and Adapter `64f7430` passed the clean four-repo
matrix. First run stopped Toolkit at its article trait ceiling; used qualified
references without raising the ceiling, pinned the smaller page trait and new
contract, reran all four. Both PHPStan checks and Toolkit level 4 ratchet passed.
The two generated test envelopes matched pre-change bytes; one pending stub
proposal each. Sixteen mutated producer cases (target/status/direct write/order/
reference/alias/quality or style/classes) denied with zero proposal rows. The
self-declared class regression now rejects, as does a missing contract. In a
temporary provider-only simulation a new test template changed from denial to
one pending record with identical Core code; not an actual new template or
live integration. Structured className checks are not HTML validation.

No WP smoke, live execution, paid call, index, deployment or PR. This is not
architecture acceptance. Next compare the duplicated theme layout version map
against production of profile rows; leave forbidden output policy, compiler
compatibility, write targets and bounds independently enforced. Reconcile
Toolbox upstream before publishing. Rollback baselines: Core `89ab6dd`, then
Toolkit `54847bc`, with affected intake suspended as above.

## Post-step 8 decision — stop automatic plan-by-plan migration

This supersedes the proposed theme-map follow-up above. Baselines: Core
`286fc22`, Toolkit `622edfb`, Toolbox `59f64ca4`, Adapter `64f7430`. Source
inventory only; no runtime deletion, rollout or usage measurement.

### Which tasks warrant Core work?

- **Keep** one decision and audit trail for delegated changes: caller, target,
  scope, input, expiry, duplicate/quota checks, approval or rejection, preflight,
  external execution and receipt lookup/recording. Approval is not execution.
  Keep separate read authorization, revocation, capabilities, application
  credentials and rate limits. Manual and guarded policies remain; development
  allow-all requires its explicit constant, not an internal-stage default.
- **Reuse** WordPress editor state and manual save for suggested content, not
  another Core publishing workflow. A local consent audit is not transferable
  write permission. Keep the existing review, records and settings tabs; audit
  details and keys are secondary. Keep bounded bulk rejection, archive/reopen,
  history retention/cleanup and multisite storage. No new dashboard.
- **Consolidate** shared history options in `History_Cleanup_Service` and use
  the existing lightweight pending query, not two parallel readers. Do not
  merge direct proposals (including Adapter site settings/timezone) into plan
  intake or fold read grants into writes. Six REST controllers register 17
  paths and 21 method bindings (contract, capabilities, apps, audit, reads,
  proposals); `/record-execution` supports GET as well as POST.
- **Move only on demonstrated duplication**: product previews, templates and
  review descriptions belong with their Toolkit/Toolbox producer; execution
  profiles belong to Adapter. No next migration without a real divergent change
  or blocked task. Keep independent validation of permitted targets and effects.

### All 22 allowed plan IDs, grouped by strongest Toolbox evidence

Core `Plan_Contract_Validator` and Adapter `Supported_Plan_Abilities` agree on
18 Toolkit and four Toolbox IDs. Below, omit the namespace and `build-…-plan`.
The four Toolbox IDs are the three article write variants and site knowledge.

| Evidence | IDs | Disposition |
| --- | --- | --- |
| Toolbox `assets/admin.js` posts to Adapter from-plan | `site-knowledge-review`, `media-reference-repair`, `media-settings-reference-repair` | Preserve submissions. |
| `assets/editor-content-support.js` posts to the same route | `content-metadata-apply`, `article-audio-adoption`, `article-write` | Preserve explicit handoff; do not require it for native manual save. |
| `Smart_Ask_Media_Preview::propose_replacement` builds the REST request | `media-replacement` | Keep pilot gated; requires the switch, preview support and artifact receiver. |
| `Provider_Workflow_Plans_Service` produces artifacts or delegates; media optimization request displayed in admin, editor media also has local consent paths | `article-batch-write`, `article-media-batch-write`, `media-optimization`, `image-candidate-adoption` | Keep existing contracts; no new Core batch runtime. Output or route hints do not prove submission. |
| Toolkit `Workflow_Definition_Provider` references, no literal Toolbox ID found | `media-inventory-fix`, `media-rename`, `article-optimization-apply` | Freeze expansion; workflow metadata does not prove execution. |
| Other Toolkit definitions/planners, no literal Toolbox ID found | `content-inventory-fix`, `nonproduction-content-cleanup`, `media-adoption-enhancement`, `article-block`, `pattern-page`, `block-theme-site`, `media-alt-apply`, `flagged-media-removal` | No speculative port or removal. Check generic clients, intent routing and affected execution profiles before retiring any ID. |

Scope: production PHP/JS in `includes` and `assets`. Seven request builders
are not seven live tasks. Generic Adapter forwarding can carry IDs without
literal references. Retiring Core admission is distinct from deleting a provider
ability. Require a verified replacement or confirmed product withdrawal, check
outstanding decisions/receipts and reject unsupported new requests explicitly.

### Priorities and removal baseline

1. **Correctness first.** `Proposal_Repository::list_pending_guardrail_summaries`
   normalizes non-array results to an empty list and does not check the DB error.
   `Proposal_Service` then counts zero and can reach create. This is a source
   finding, not an observed duplicate. Test failed SELECT (including empty rows
   with an error) versus confirmed empty: no new proposal on failure, one on
   success, no extra row on equivalent replay or at quota. Check duplicate
   detail lookup failure separately. Do not add a fallback query.
2. **Remove six unused private helpers in one later cleanup.** Four-repo tracked
   PHP search found definitions but no callers. In `Admin_Page`, replace tests
   pinning `history_retention_day_options` and `sanitize_history_retention_days`
   with checks of actual service calls (settings render/save); retire both and
   `stored_history_retention_days`. `Admin_Review_View` already renders
   `pending_proposal_trace_parts` directly instead of `proposal_source_label`;
   enqueue already uses `plugins_url` instead of `admin_stylesheet_url`.
   `Admin_Audit_View::has_active_audit_filters` has no caller; preserve request
   parsing and filter behavior. Check retention bounds, source, CSS and filtered
   audit views, plus `composer test:all` before accepting the cleanup.
3. **Conditional only:** public `Proposal_Repository::list_pending_for_guardrail`
   has only a string assertion in `tests/contracts/rest-and-persistence.php`
   outside its definition in the four PHP trees. Check integrations/scripts
   beyond those trees before retiring it; preserve the summary query and test
   the service path rather than a declaration. No compatibility shim by default.

For subsequent removals restore affected files from the immediate pre-removal
commit if a caller or regression surfaces; do not restore data or replay writes.
Reopen frozen scope only for a concrete task, security defect or demonstrated
maintenance cost. This decision changes no API, data, policy, UI or deployment.

### Implementation after inventory `4e4240d`

- Before `c14927d`, injected pending-list and duplicate-detail database errors
  both failed the new assertions. Now each returns 503 without inserting;
  a vanished duplicate returns 409. Confirmed empty creates one, equivalent
  replay returns the same full record, and a distinct request at quota returns
  429 without increasing the count. These are sequential stub cases, not a
  guarantee against concurrent inserts. No external execution in this test.
- Removed the six private helpers above and the full pending reader. An expanded
  search across local npcink repositories (including scripts) found only its
  declaration, old test and this archive. No old helper references in Core
  implementation/tests. Retention and pending assertions now target live calls.
  Both Core test:all runs and PHPStan passed; no browser or live WP claim.
- Toolbox `8ee4ebe8` incorporates upstream `adb77912`; only its original three
  governance files differ from upstream. Pair it and Toolkit `622edfb` before
  Core; Adapter `64f7430` unchanged. Independent review, merge and 119 remain
  separate gates. Revert cleanup alone to `c14927d`; do not re-enable creation
  on unreadable evidence. No schema migration or data recovery required.

### Independent review follow-up (candidate `0e62c22` held)

Core only: protect intake, preflight and receipt evidence. No schema, provider,
UI or execution changes. Retire the provisional event's post-mint aggregate
counts: no code consumer found; recording them after grants left the receipt
unprotected against concurrent submissions. The existing unique event ID now
commits the provisional fact first. Use the existing response and read records
for grant outcomes. Do not retry issuance on lost responses. Revisit only if
a consumer needs durable aggregate counts independent of read records.

Injected tests cover normalized direct aliases and missing creation provenance,
failed and interleaved provisional inserts followed by a final receipt, mixed
rollback (reused, advanced and new pending), batch and single lookup failure,
and interruption after one result. These are not live SQL concurrency tests.
Keep issued receipts resolvable; replace unissued stale reviews with a fresh
plan after rejecting stale pending rows. Restore the prior source only with
affected intake and issuance paused. Never delete or replay live records.

### 2026-12-27 — development mainline and isolated 119 acceptance

Supersedes the review hold above. Independent review of `394f89c..d3dd8af`
closed the combined audit/interruption progress and one-grant regression
findings. Core #209 `77f7bde`, Toolkit #332 `a7f4cf5`, Toolbox #551
`33c48bac` plus whitespace-only #552 `9532d3c4`, Adapter `64f7430`.
The three changed repositories' final master CI and four local gates passed.
No release or permanent deployment. If rollback is needed, pause affected
intake, reconcile outstanding receipts, undo Core first (baseline `394f89c`),
then providers if needed. Preserve records and never replay unknown outcomes.

119, 16:44–16:49 Asia/Shanghai, isolated WordPress 7.2 + MySQL, 301 seconds.
All 528 staged plugin files matched the selected Git exports. Four plugins
activated and five Core tables appeared. The temporary administrator opened
Core over HTTP (200). Toolbox produced two synthetic article plans via the
WordPress Abilities API. Real HTTP requests through Adapter and Core showed:

- Anonymous intake: 401. Two authenticated submissions of the same plan:
  one pending proposal, one deduplication, no draft. Pending execution: 409.
  Approval and preflight produced no draft. Execution created one draft;
  replay returned 409. One successful preflight and one executed audit event.
  Adapter reread: succeeded, Core receipt recorded, no cached handoff, not
  executable. A second proposal was rejected; execution returned 409 and
  the first draft and its audit history remained available.
- One sensitive block-read request and one approval. Unapproved and changed
  target preflights returned 409. Direct matching preflight and Adapter's own
  preflight account for two successful preflight events, not two reads.
  Missing grant returned 403; one authorized Adapter read returned the draft's
  single block. No external model calls, billing or public publication.
- Removed this project's containers, network, private files, notice and local
  listener. No project volumes. 13 permanent containers, budget and home URL
  rechecked. No changes to permanent site plugins or shared configuration.

This was targeted integration, not the LocalWP symlink-based smoke wrapper,
production acceptance, human UI approval or a live database fault/race test.
Combined failures and interleaved provisional grants remain fixture evidence.
No new architecture work indicated; keep UI work separate.
