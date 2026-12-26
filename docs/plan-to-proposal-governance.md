# Plan To Proposal Governance

Status: active.

Core can now consume read-only planning ability output and turn the plan's
`write_actions` into ordinary Core proposals. This is a governance bridge, not
an execution bridge.

## Supported Plan Abilities

- `npcink-abilities-toolkit/build-content-inventory-fix-plan`
- `npcink-abilities-toolkit/build-nonproduction-content-cleanup-plan`
- `npcink-abilities-toolkit/build-media-inventory-fix-plan`
- `npcink-abilities-toolkit/build-media-reference-repair-plan`
- `npcink-abilities-toolkit/build-media-settings-reference-repair-plan`
- `npcink-abilities-toolkit/build-media-optimization-plan`
- `npcink-abilities-toolkit/build-media-adoption-enhancement-plan`
- `npcink-abilities-toolkit/build-media-rename-plan`
- `npcink-abilities-toolkit/build-article-optimization-apply-plan`
- `npcink-abilities-toolkit/build-article-block-plan`
- `npcink-abilities-toolkit/build-pattern-page-plan`
- `npcink-abilities-toolkit/build-block-theme-site-plan`
- `npcink-toolbox/build-article-write-plan`
- `npcink-toolbox/build-article-batch-write-plan`
- `npcink-toolbox/build-article-media-batch-write-plan`
- `npcink-abilities-toolkit/build-image-candidate-adoption-plan`
- `npcink-abilities-toolkit/build-article-audio-adoption-plan`
- `npcink-toolbox/build-site-knowledge-review-plan`
- `npcink-abilities-toolkit/build-content-metadata-apply-plan`
- `npcink-abilities-toolkit/build-media-alt-apply-plan`

The `npcink-abilities-toolkit/*` planning abilities belong to
`npcink-abilities-toolkit`; the Toolbox article and site-knowledge handoffs
belong to `npcink-toolbox`. They are executed through the WordPress Abilities
API by the host or adapter. Core only receives their output. The Toolbox plans
are included here because Core can govern their write plans without owning
Toolbox workflow UX, content generation, site-knowledge runtime, or Cloud
writing.

`npcink-toolbox/build-site-knowledge-review-plan` is a narrow bridge from the
Cloud Site Knowledge agent handoff into local Core review. The plan must carry
evidence refs and create only a blocked draft-review proposal with human
`title` and `content` input still required. It is not an autonomous article
writer, Cloud write path, or approval/preflight bypass.

`npcink-abilities-toolkit/build-content-metadata-apply-plan` is the reviewed metadata
choice handoff from the Abilities Toolkit. Product surfaces such as the Toolbox
editor may submit it after an operator accepts excerpt, existing category, and
existing tag choices. The plan may package those choices into dry-run
`write_actions`, but it must not create terms, mutate SEO fields, rewrite
content, or claim direct write authority.

`npcink-abilities-toolkit/build-media-alt-apply-plan` is the single-attachment
missing-ALT handoff. Core accepts only `media_alt_apply_plan.v1`, one
`update-media-details` action, an explicitly empty `expected_current_alt`, an
ALT-only field set, visual-review confirmation, matching review evidence, and
an idempotency key. Core preserves the evidence and stops at proposal,
approval, and commit preflight; Adapter and Toolkit own the live-value dry run
and final execution.

## Plan Handoff Admission Checklist

New plan handoffs are frozen for the release-candidate boundary unless they
pass this checklist and update the implementation, contract docs, and static
contract tests in the same change:

- the plan has a fixed external owner such as `npcink-abilities-toolkit` or
  `npcink-toolbox`;
- the plan ability id is explicit and allowlisted; Core must not accept generic
  workflow names, channel tool names, or arbitrary caller-supplied ability ids;
- the target write ability ids are explicit, discoverable WordPress ability
  ids, and proposal-governed;
- the proposal mode is explicit, including whether the plan creates individual
  proposals or one bounded `plan_to_proposal_batch`;
- the maximum action count and any narrower per-family cap are documented;
- the required review evidence, preview namespace, blocked context, and
  operator next-action fields are documented;
- `requires_approval=true`, `dry_run=true`, `commit=false`,
  `commit_execution=false`, and `direct_wordpress_write=false` remain part of
  the accepted handoff shape where applicable;
- the final execution owner is Adapter or host after Core approval and commit
  preflight;
- the handoff is not a generic workflow runtime, task queue, scheduler, retry
  store, MCP runtime, Agent Gateway catalog, Cloud control plane, or product UX.

## Boundary

Core owns:

- accepting plan output;
- validating the plan ability is allowed and direct-read;
- validating each `target_ability_id` is discoverable and proposal-governed;
- converting accepted `write_actions` into pending proposals;
- preserving preview, risk, warning, blocked, and needs-input context;
- approval, rejection, commit preflight, and audit.

Core does not own:

- running the planning abilities;
- generating content, SEO, media, or cleanup recommendations;
- executing final WordPress mutations;
- workflow runtime, MCP runtime, queueing, or batch execution.

## REST Flow

1. Adapter or host runs a supported read-only plan ability through
   `/wp-json/wp-abilities/v1/abilities/{ability_id}/run`.
2. Adapter posts the plan output to
   `POST /wp-json/npcink-governance-core/v1/proposals/from-plan`.
3. Core creates one pending proposal per accepted independent `write_action` by
   default. If the plan declares `batch_approval=true` or
   `proposal_mode=batch`, or if actions use `depends_on` or
   `$outputs.<prior_action_id>.<field>`, Core creates one ordered batch
   proposal so the Adapter can review and execute the approved group through
   its batch resolver. Core preserves `depends_on` for review and audit; the
   batch proposal's first `ability_id` is only a Core availability/preflight
   anchor, not a per-action execution safety endorsement.
4. Admin or trusted policy approves or rejects proposals through the existing
   proposal routes.
5. Adapter calls
   `POST /wp-json/npcink-governance-core/v1/proposals/{proposal_id}/commit-preflight`.
6. Only after approval and successful preflight may the host call the real write
   ability outside Core.

Core still returns `commit_execution=false`; there is no Core write execution
route.

## Article Writing Handoff

`npcink-toolbox/build-article-write-plan` is the P0 AI-assisted writing
handoff. It must return `artifact_type=article_write_plan`, `version>=1`,
`requires_approval=true`, `dry_run=true`, `commit_execution=false`, and the
standard article artifacts documented by the owning product or ability
repository. Core no longer keeps the article workflow contract locally.

Core accepts that plan only when `article_risk_report.ready_for_proposal=true`,
`article_risk_report.risk_level` is not `high`,
`article_risk_report.blocked_claims` is empty, and the plan contains exactly
one draft-only `npcink-abilities-toolkit/create-draft` write action. The generated proposal
preserves `preview.article_workflow` for review. Core does not generate the
article, run Toolbox tools, call Cloud, approve the proposal, or execute the
draft write.

`npcink-abilities-toolkit/build-article-optimization-apply-plan` is the bounded
local handoff for the user intent "optimize this existing article" after a
reviewed article optimization report already exists. It must return
`artifact_type=article_optimization_apply_plan`, `requires_approval=true`,
`dry_run=true`, `commit_execution=false`, `direct_wordpress_write=false`, and a
small set of reviewed `write_actions` for the same target post. Core currently
accepts only allowlisted post update targets such as
`npcink-abilities-toolkit/update-post`, `npcink-abilities-toolkit/set-post-seo-meta`,
`npcink-abilities-toolkit/patch-post-content`, and
`npcink-abilities-toolkit/update-post-blocks`; each action must keep
`dry_run=true`, `commit=false`, and the same `post_id` as the plan.
For update-post-blocks actions, Core preserves the case-sensitive Gutenberg
block tree under `input.blocks` through proposal persistence, including
`blockName`, `innerBlocks`, `innerHTML`, `innerContent`, and attrs camelCase.

The generated proposal preserves `preview.article_optimization` with the source
recipe ref, safe apply summary, advisory sections, and
`direct_wordpress_write=false`. Core does not produce optimization
recommendations, rewrite article content, approve the proposal, or execute the
post update. Adapter or the local host still performs final per-action
allowlist, schema, idempotency, and execution checks after Core approval and
commit preflight.

`npcink-abilities-toolkit/build-pattern-page-plan` is the bounded local handoff
for creating a draft page from an allowlisted Gutenberg page pattern. It must
return `artifact_type=pattern_page_plan`, `pattern_id=openai-style-landing`,
`style_preset=minimal-dark-light`, `proposal_mode=batch`,
`requires_approval=true`, `dry_run=true`, `commit_execution=false`, and
`direct_wordpress_write=false`. Core accepts exactly two ordered actions:
`npcink-abilities-toolkit/create-draft` for a draft `page`, followed by
`npcink-abilities-toolkit/update-post-blocks` that uses
`$outputs.create-pattern-page.post_id` and a non-empty Gutenberg `blocks` tree.

The submitted `allowed_classes` must be a nonempty list drawn from the
installed Toolkit pattern contract. It may narrow, never extend, the producer
list. Nested `attrs.className` tokens must be in that submitted subset. The generated batch proposal preserves
`preview.pattern_page` with the pattern id, style preset, block count, action
count, and allowed class list. Core does not render the pattern, create the
draft page, approve the proposal, execute the block update, or provide a
generic final write path.

`npcink-abilities-toolkit/build-article-block-plan` is the bounded local
handoff for creating a draft post from whitelisted Gutenberg-native editorial
article structures. It must return `artifact_type=article_block_plan`,
`article_template` in `editorial-longform`, `how-to-guide`, or
`comparison-review`, `responsive_profile=article_standard`,
`proposal_mode=batch`, `requires_approval=true`, `dry_run=true`,
`commit_execution=false`, and `direct_wordpress_write=false`. Core accepts
exactly two ordered actions: `npcink-abilities-toolkit/create-draft` for a
draft `post`, followed by `npcink-abilities-toolkit/update-post-blocks` that
uses `$outputs.create-article-draft.post_id` and a non-empty Gutenberg `blocks`
tree.

For both draft planners Core checks the two ordered targets and output binding
before consulting Toolkit `Draft_Block_Contract`. Missing or unsupported
validation returns 409 `npcink_governance_core_plan_review_unavailable`. Install
Toolkit first. Core rejects block keys that change under storage normalization
(422 `npcink_governance_core_block_key_invalid`) before creating a proposal.
These checks cover structured attributes, not arbitrary rendered HTML.

The article plan must report boolean native editorial and responsive quality, including
`editorial_quality.uses_native_blocks=true` and
`custom_css_required=false`. Core rejects custom block `className` values for
this article plan because article visual structure should come from core
blocks and native attrs, not arbitrary CSS. The generated batch proposal
preserves `preview.article_block` with the article template, responsive
profile, media strategy, block count, and quality summaries. Core does not
generate the article, render the blocks, create the draft post, approve the
proposal, execute the block update, or provide a generic final write path.

`npcink-abilities-toolkit/build-block-theme-site-plan` is the bounded local
handoff for modifying reviewed templates in the active block theme. It must
return `artifact_type=block_theme_site_plan`, `intent=add_breadcrumbs` or
`intent=customize_template_layout`, `proposal_mode=batch`,
`requires_approval=true`, `dry_run=true`, `commit_execution=false`, and
`direct_wordpress_write=false`. Core accepts only template block write actions targeting
`npcink-abilities-toolkit/update-template-blocks` or
`npcink-abilities-toolkit/upsert-template-blocks`, with `mode=replace` and a
non-empty Gutenberg `blocks` tree.
For `customize_template_layout`, Core also requires a passing bounded
`template_layout_contract` with accepted profile rows. The contract must include
the accepted compiler and forbidden policy versions
(`block_theme_profile_compiler@0.3` and `block_theme_safe_core_blocks@0.2`),
accepted versioned profiles such as `page_standard@0.2` and
`homepage_landing@0.3`, and profile rows
with matching profile version, operation, modules, and forbidden-output policy.
Template upserts are limited to accepted template slugs (`front-page`, `home`,
`index`, `page`, and `single`). The reviewed block tree must declare parser
roundtrip validation, use only Core's safe block allowlist, stay within bounded
block count/depth/attribute-size limits, and must not contain scriptable or
embedded raw HTML such as `script`, `iframe`, `object`, `embed`, `style`,
`link`, or `meta`. Core rejects navigation blocks, custom HTML/freeform blocks,
shortcode blocks, embed blocks, unknown blocks, and any plan that tries to
touch navigation entities, global styles, theme files, or `theme.json`.
Homepage layout proposals may include safe dynamic reader blocks such as
`core/latest-posts` and `core/categories` for latest post and category entry
sections.

File-backed templates are represented as reviewed
`npcink-abilities-toolkit/upsert-template-blocks` actions that create a
`wp_template` Site Editor override after approval and external execution. The
generated batch proposal preserves `preview.block_theme_site` with active theme
evidence, affected template slugs, action count, and
`file_template_write_mode=create_wp_template_override`. Core does not edit
theme files, navigation entities, global styles, approve the proposal, execute
the write, or provide a generic final write path.

`npcink-abilities-toolkit/build-content-metadata-apply-plan` is the bounded local handoff
for the user intent "apply these reviewed article metadata choices" after a
product surface has produced a `content_metadata_delta` and the operator has
accepted specific choices. It must return `artifact_type=content_metadata_apply_plan`,
`proposal_mode=batch`, `batch_approval=true`, `requires_approval=true`,
`dry_run=true`, `commit_execution=false`, `direct_wordpress_write=false`, and a
small set of reviewed actions for one target post. Core accepts only
`npcink-abilities-toolkit/update-post` actions that update `excerpt`, and
`npcink-abilities-toolkit/set-post-terms` actions that target `category` or
`post_tag` with existing `term_ids`, `create_missing=false`, `dry_run=true`, and
`commit=false`. The batch may contain at most one excerpt action, at most one
category assignment action, and at most one post-tag assignment action. Core
rejects duplicate metadata action slots, title/content updates, SEO writes,
missing-term creation, named `terms`, unsupported taxonomies, and remove-mode
term changes. If the plan carries an operation classification envelope, it must
classify the submitted handoff as `core_proposal_required`; a
`local_admin_consent` classification belongs to a present-admin product path
and is rejected from Core plan intake.

The generated batch proposal preserves `preview.content_metadata_apply` with the
target post id, accepted choices, evidence refs, classification decision
evidence, new-term candidate count, and `direct_wordpress_write=false`. Core
does not generate metadata suggestions, approve the proposal, execute the
write, create taxonomy terms, store feedback, or maintain a learning loop.

Article writing is a local Ability recipe, not a Cloud writing feature. Cloud
must not produce article drafts, `article_write_plan` candidates, or bulk
article artifacts for Core intake. If a local host runs the
`article_draft_v1` recipe, Core still receives only the same
`npcink-toolbox/build-article-write-plan` output and applies the same
single-draft acceptance rules. Recipe orchestration and Cloud-writing
prohibition details belong in the owning product or ability repository; Core
keeps only this governance intake boundary.

`npcink-toolbox/build-article-batch-write-plan` is the bounded local batch
draft handoff for the same Article Assistant Workbench. It is not a Cloud
writing feature. Core accepts it only when it declares
`artifact_type=article_batch_write_plan`, `proposal_mode=batch`,
`batch_approval=true`, includes 2 to 5 draft-only
`npcink-abilities-toolkit/create-draft` actions, and carries one reviewed article artifact set
per action. Publish requests, high-risk article artifacts, blocked claims,
`commit=true`, `dry_run=false`, or missing per-article review artifacts are
rejected before proposal creation. Core stores one `plan_to_proposal_batch`
proposal so the user can approve the related draft writes once, while Adapter
still performs per-action allowlist, schema, idempotency, and execution checks
outside Core.

`npcink-toolbox/build-article-media-batch-write-plan` is the media-enabled
local batch handoff for reviewed drafts with reviewed image-source candidates.
It is not a Cloud writing feature and not an image generation/import runtime.
Core accepts it only when it declares
`artifact_type=article_media_batch_write_plan`, `proposal_mode=batch`,
`batch_approval=true`, includes 1 to 5 reviewed article artifact sets,
preserves selected image-source candidate evidence, and uses only allowlisted
draft/media actions such as `npcink-abilities-toolkit/create-draft`,
`npcink-abilities-toolkit/upload-media-from-url`, `npcink-abilities-toolkit/update-media-details`, and
`npcink-abilities-toolkit/set-post-featured-image`.

## Image Candidate Adoption Handoff

`npcink-abilities-toolkit/build-image-candidate-adoption-plan` is the bounded Toolkit
handoff for adopting one reviewed image candidate from stock, AI-generated,
owned, external, or manual-upload sources. It is not a Cloud image registry,
not an image generation runtime, and not a media import executor.

Core accepts it only when it declares
`artifact_type=image_candidate_adoption_plan`, carries
`candidate_contract_version=image_candidate.v1` or a selected candidate with
`contract_version=image_candidate.v1`, and contains dry-run write actions for:

- exactly one `npcink-abilities-toolkit/upload-media-from-url` action;
- exactly one `npcink-abilities-toolkit/update-media-details` action;
- at most one `npcink-abilities-toolkit/set-post-featured-image` action.

Each action must keep `dry_run=true` and `commit=false`. Core stores one
`plan_to_proposal_batch` proposal so the user can approve the reviewed import,
metadata, and optional featured-image update together. Adapter or the local
host still performs per-action allowlist, schema, idempotency, and execution
checks after Core approval and commit preflight. Core does not download the
image, upload media, set featured images, or persist provider candidate truth.

## Media Optimization Handoff

`npcink-abilities-toolkit/build-media-optimization-plan` is the bounded local plan for the user
intent "optimize these reviewed media items." It must declare
`artifact_type=media_optimization_plan`, `proposal_mode=batch`,
`batch_approval=true`, and include paired metadata and derivative actions for
each attachment in the plan.

The plan must include:

- one `npcink-abilities-toolkit/update-media-details` action for title, alt, caption,
  description, or source metadata;
- one derivative adoption action, currently
  `npcink-abilities-toolkit/adopt-cloud-media-derivative` or `npcink-abilities-toolkit/replace-media-file`;
- dry-run preview evidence for the metadata change and derivative change.

If derivative adoption will also update old inline media URLs in post content,
that repair evidence must stay inside the derivative action preview as
`content_reference_repairs`. A media optimization plan must not add a separate
`npcink-abilities-toolkit/patch-post-content`, `npcink-abilities-toolkit/update-post`, or
`npcink-abilities-toolkit/update-post-blocks` write action for the same user intent.
For review, Core turns this plan into a human-readable proposal summary that
highlights the attachment id, MIME/file replacement, reviewed derivative
filename or dimensions when present, metadata update intent, expected inline
reference repairs, one Core approval for the ordered actions, and local backup
rollback availability. The summary is review copy only; final writes and
verification still belong to Adapter and the local write abilities.

Cloud may create or return a derivative artifact, checksum, mime type, size
preview, or processing diagnostics through the local Cloud Addon path, but
final proposal, approval, adoption, and WordPress writes stay local. Core does
not optimize images, execute media writes, or approve the proposal
automatically.

## Media Adoption Enhancement Handoff

`npcink-abilities-toolkit/build-media-adoption-enhancement-plan` is the bounded
local plan for the user intent "adopt this reviewed remote image into a page."
It is the governed bridge for images selected through cloud search, cloud image
generation, or another reviewed source. It is not a search runtime, generation
runtime, media library executor, or direct page writer.

Core accepts it only when it declares
`artifact_type=media_adoption_enhancement_plan`, `proposal_mode=batch`,
`batch_approval=true`, `requires_approval=true`, `dry_run=true`,
`commit_execution=false`, and `direct_wordpress_write=false`. The write actions
must contain:

- exactly one `npcink-abilities-toolkit/upload-media-from-url` action with a
  reviewed absolute URL;
- exactly one `npcink-abilities-toolkit/optimize-media-asset` action that uses
  the upload output reference or a reviewed attachment id;
- at most one `npcink-abilities-toolkit/patch-post-content` action that replaces
  one reviewed old URL with `$outputs.optimize-media-asset.derivative_url`.

The generated batch proposal preserves `preview.media_adoption_enhancement`
with source URL, old URL, post attachment context, reference-repair evidence,
and `direct_wordpress_write=false`. Adapter or the local host still performs
per-action allowlist, schema, idempotency, output-reference resolution, and
execution checks after Core approval and commit preflight. Core does not fetch
the image, optimize files, repair post content, approve the proposal, or execute
WordPress writes.

## Media Rename Handoff

`npcink-abilities-toolkit/build-media-rename-plan` is the bounded local plan for renaming one
attachment main file after the operator has reviewed the filename. It is not a
filename policy engine and does not compute hashes inside Core.

Core accepts it only when it declares `artifact_type=media_rename_plan`, targets
exactly one `attachment_id`, and contains exactly one dry-run
`npcink-abilities-toolkit/rename-media-file` action with a non-empty `target_file_name`.
Optional expected current path, MIME type, MD5, SHA256, conflict mode, and
backup suffix guards may be preserved in action input for Adapter/host
execution after Core approval and commit preflight.

## Flagged Media Removal Handoff

`npcink-abilities-toolkit/build-flagged-media-removal-plan` is the bounded plan
for deleting one operator-confirmed flagged attachment. It is not a content
classifier, not a bulk deletion loop, and not a backup or restore engine. The
deletion callback, backup, lineage, and restore machinery stay in
`npcink-abilities-toolkit`; flagged-media review sets stay suggestion-only in
`npcink-workflow-toolbox`; content classification stays in the Cloud runtime.

Core accepts it only when it declares `artifact_type=flagged_media_removal_plan`,
`proposal_mode=batch`, and `batch_approval=true`, so one reviewed intent becomes
one Core batch proposal. The plan must carry a `flagged_media_removal` review
context for exactly one attachment:

- `attachment_id` (one existing attachment);
- `deletion_policy_branch`: `governed_with_backup` or `illegal_content_no_backup`;
- `reason`: the operator review reason, bounded length;
- `idempotency_key`: unique per requested deletion;
- branch evidence, exclusive to the declared branch:
  - `governed_with_backup` requires `backup_evidence` with `location`,
    `retention_window`, and `restore_ability_contract` copied from the Toolkit
    dry-run preview, and must not carry a no-backup attestation;
  - `illegal_content_no_backup` requires a confirmed `no_backup_attestation`
    (`confirmed=true` plus the operator-confirmed statement) copied from the
    ability dry-run preview, and must not declare any backup evidence.

The action set must contain exactly one dry-run
`npcink-abilities-toolkit/delete-attachment` action whose `attachment_id`,
`deletion_policy_branch`, `reason`, and `idempotency_key` match the review
context, plus at most 10 reference removal patches:
`npcink-abilities-toolkit/patch-post-content` actions with a static `post_id`
and `npcink-abilities-toolkit/patch-setting-value` actions with a reviewed
`target_type`/`target_name`. Every patch operation must be `op=replace` on one
reviewed absolute media URL with `replace=""` — empty or fuzzy reference
patches are rejected, not widened. Reference patches may be absent when the
attachment has an empty bounded reference set.

Governance rules:

- flagged media removal is destructive and stays `manual_required` in every
  approval policy mode, including `smart_guarded` and `dev_allow_all`;
- the same exclusion covers direct proposals whose `ability_id` is
  `npcink-abilities-toolkit/delete-attachment`: they stay manual in every
  mode and must carry the branch evidence as flat proposal input
  (`deletion_policy_branch` plus `backup_evidence` or
  `no_backup_attestation`), because commit preflight applies the same
  branch-consistency check to both shapes;
- approving an `illegal_content_no_backup` plan requires the recorded no-backup
  attestation; missing or unconfirmed attestations block the approval
  transition;
- commit preflight revalidates the branch-consistent evidence (backup evidence
  fields for `governed_with_backup`, confirmed attestation plus no declared
  backup artifacts for `illegal_content_no_backup`) before any Adapter
  handoff;
- audit events record the deletion description (attachment id, branch, reason,
  operator, correlation id) without retaining the deleted content or reference
  URL lists.

Core stores proposal truth and `preview.flagged_media_removal` only. It never
classifies content, creates backups, deletes attachments, restores media, or
executes WordPress writes. The Adapter still needs an explicit execution
profile for `npcink-abilities-toolkit/delete-attachment` before any client may
execute an approved plan.

## Proposal Preview Contract

Generated proposal previews preserve:

- `source.type=plan_to_proposal`;
- `source.plan_ability_id`;
- `source.batch_id`;
- `source.issue_types`;
- `action_id`;
- `action_index`;
- `target_ability_id`;
- `before`;
- `after_suggestion`;
- `reason`;
- `risk.level`;
- `risk.plan_level`;
- `risk.target_risk_level`;
- `required_scopes`: optional on incoming actions unless the specific planner
  requires it. Supply a list of nonempty text identifiers without whitespace.
  Core rejects malformed lists with `npcink_governance_core_plan_scopes_invalid`
  (422) before persistence. Dots in identifiers such as `media.write` survive
  single and batch review. These hints never grant permissions;
- `requires_approval=true`;
- `dry_run=true`;
- `commit=false`;
- `commit_execution=false`;
- `proposal_ready`;
- `needs_input`;
- `warnings.manual_review`;
- `warnings.skipped_destructive_candidates`;
- `blocked_items.manual_review`;
- `blocked_items.skipped_destructive_candidates`;
- `preflight_blockers`.

For block-editor plan families, Core also preserves plan-level review evidence
such as `block_editor_quality_gate`, `block_editor_review`, and
`block_editor_reviews` in proposal `preview`. These fields are review metadata
only; they do not grant execution authority or bypass approval/preflight.

The target ability input is stored in proposal `input` with `dry_run=true` and
`commit=false` forced by Core.

## Safety Rules

Plan intake fails closed when:

- the planning ability id is not supported;
- the planning ability is not discoverable;
- the planning ability is not read-risk, is write-approval gated, lacks the
  WordPress Abilities REST surface, or has a governance mode other than
  `direct_read` / `core_read_authorization_required`;
- the plan does not include `requires_approval=true`;
- the plan does not include `dry_run=true`;
- the plan includes `commit_execution=true`;
- the plan lacks a `write_actions` array;
- the encoded plan payload exceeds Core's plan intake byte limit;
- the plan contains more than 25 `write_actions`;
- a target ability is not discoverable;
- a target ability is not proposal-governed;
- a target ability unexpectedly enables Core proxy or commit execution;
- an action input sets `dry_run=false` or `commit=true`.

Some batch review shapes have narrower caps than the global plan limit. Media
optimization plans and block theme site plans currently accept at most 10
actions each, and flagged media removal plans accept at most 10 reference
removal patches beyond the single delete action, so a single approval remains
reviewable and the intake path stays bounded.

`manual_review` and `skipped_destructive_candidates` are never dropped. They
are copied into generated proposal warnings and blocked item context.

Permanent media deletion is stricter: `npcink-abilities-toolkit/delete-media-permanently`
actions are blocked unless the submitted `plan_input` explicitly contains
`include_delete_candidates=true`. The media planning ability still decides
whether a delete action can be emitted at all; current destructive-media plans
also require a narrow source-side flag such as
`include_unattached_nonproduction_media=true` or `include_trash_parent_media=true`.
Allowed delete proposals remain high risk.

## Batch Approval

Planning abilities may request a single approval for a bounded group of related
actions by returning `batch_approval=true` or `proposal_mode=batch` at the plan
data level. This is intended for one-plan, many-action cleanup cases where
separate proposals would create review fatigue without improving governance.
It is also the required shape for article batch draft and media optimization
plans, where the proposal represents one user intent and `write_actions[]`
records the per-ability execution units.

Batch approval does not let Core execute writes. The proposal stores the
ordered `input.write_actions[]`, records `source.type=plan_to_proposal_batch`,
and still requires normal approval and commit preflight. The Adapter execution
path must continue to enforce its per-action allowlist, schema validation,
dependency/output reference rules, and batch size limits before any WordPress
mutation happens.

Grouped proposals also store `preview.batch_review_summary` with
`summary_version=core-batch-review-summary-v1`, action and blocked counts,
target ability ids, `operator_next_action`, and `final_execution_owner`. This
summary is for human review, Adapter recovery guidance, and commit-preflight
visibility only. It is not a queue record, lease, retry job, execution token, or
Core-owned runtime state.

## Commit Preflight

Commit preflight now evaluates proposal item readiness:

- `proposal_ready=true`, no `needs_input`, and no `preflight_blockers` can pass
  after approval.
- `proposal_ready=false` or non-empty `needs_input`/`preflight_blockers` returns
  `npcink_governance_core_proposal_items_blocked` with HTTP `409`.
- if the proposal carries `preview.batch_review_summary`, commit preflight
  returns a bounded summary shape inside
  `proposal_item_preflight.batch_review_summary` so operators and adapters can
  show the blocked reason and next action without inferring a hidden execution
  queue.

This means a human may review an incomplete plan action, but the host cannot
treat it as committable until the required input is resolved in a later
proposal.

## Audit

Plan intake records:

- `proposal.plan_ingested`

Each generated proposal also records the normal proposal lifecycle events:

- `proposal.created`
- `proposal.approved`
- `proposal.rejected`
- `commit.preflighted`

Use `proposal_id`, `ability_id`, and `correlation_id` filters in Core
Governance Audit to trace the plan-to-proposal lifecycle.

## Installed review facts (2026-12-26)

For media optimization, adoption enhancement, rename, article optimization,
article blocks, pattern page, block theme, content metadata and audio adoption,
the existing admission list selects a fixed Toolkit `Plan_Review_Facts` section.
After validation, Core reads that projection once, sanitizes it and sets the
write restrictions. Absent or unsupported projection rejects new intake with
409 `npcink_governance_core_plan_review_unavailable`. This does not re-run the
planner, confer a permission, change already stored previews, or participate
in receipt reads. Install the matching Toolkit before Core. Keep the current
single-action rename boundary even though a provider may offer a multi-action
reference repair; never silently drop the additional actions.

For article write, article batch, article/media batch and site knowledge review,
install Toolbox with `Provider_Workflow_Plans_Service::review_facts` before
upgrading Core. The same 409 applies if a registered Toolbox planner lacks
that method. Core supplies and reapplies batch bounds and write restrictions;
Toolbox selects only review fields from the validated artifact. Neither
provider is called to display previously saved proposals. For paired tests set
`NPCINK_TEST_TOOLBOX_DIR` and `NPCINK_TEST_TOOLKIT_DIR` to the candidate roots
before running `php tests/fail-closed.php`.
