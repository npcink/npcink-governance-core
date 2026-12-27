# Core Admin Surface Standard

Status: active for `Npcink AI -> Core`.

## Purpose

The Core admin page is the local governance workbench for WordPress ability
proposals. It helps an administrator review pending proposals, make approval
decisions, inspect commit-preflight readiness, and trace Core audit evidence.
The page title should use the fixed product name `Npcink Governance Core`
rather than a translated module label or the plugin slug.

## Default View

The page is split into focused admin tabs:

- `Review Queue`;
- `Operation records` (proposals and Activity Log);
- `Settings`.

The default `Review Queue` tab must stay focused on the current governance
queue:

- show pending sensitive reads and execution failures only when present.
  Count and page pending reads with the same UTC cutoff before pagination;
  use the separate creation history for investigation, not as a live inbox.
  Display metadata only and leave authorization with the originating task;
- distinguish requests with stored draft titles, target IDs or action counts.
  Do not fetch each live object in the queue. Distinguish no work, no matches
  and query failure; do not infer success from a missing record;
- filter waiting time within the review TTL (one or twelve hours);
- paginated pending request list with 10 proposals per page, user-facing request
  labels, compact source summary, compact status, compact age/expiry, and a
  clear review entry;
- review queue pagination and bulk selection should use a WordPress-style table navigation row:
  bulk action controls on the left, item count and square
  first/previous/next/last page buttons on the right;
- default pending rows use a dedicated `Source` column for compact caller/app
  attribution and a stable display id such as `P-1234ABCD-EF90`; full proposal
  id, ability id, app id, and source trace stay behind technical details;
- default pending rows should keep request identity, source attribution, status,
  created time, details, and action columns left-aligned except the final action
  column; display ids should remain single-line and should not repeat a
  `Display ID:` label in the row; source attribution should default to the actor only,
  with app id and source context kept in the details table or title text instead
  of the main row;
- default pending rows must not place the technical detail disclosure inside
  the request column. Use a dedicated `Details` column that toggles an inline full-width key-value details table below the row;
- default pending rows do not render an undeclared-risk badge. Risk appears in
  the list only when the proposal declares risk metadata;
- default pending rows should show remaining time compactly and avoid spelling
  the fixed 24-hour TTL as dominant repeated text on every row;
- in Operation records, read-only lookup that accepts either display id or full `Proposal ID` and
  opens the existing Core proposal detail route without adding Adapter
  execution actions;
- display id visible in each default row as the governance lookup handle;
- full proposal id, ability id, raw source, caller/app attribution, created
  and updated time, and policy fields preserved behind the per-row inline
  technical details table for Adapter/OpenClaw handoff lookup;
- per-row technical details should render as a two-column grouped inspector on
  desktop, with identity/source fields separated from time/policy fields;
  Source should show the raw source value only, while caller type and app id
  remain separate fields to avoid duplicate trace text;
- bounded bulk rejection for selected pending proposals. Because it is a
  low-frequency destructive action, the default JavaScript-enabled view should
  hide it until one or more rows are selected, then show a compact contextual action bar
  with selected count, clear selection, optional rejection note, and
  reject selected action. Keep a collapsed disclosure fallback for no-JavaScript
  admin sessions;
- stale proposals available from the combined expired/archived filter;
- useful empty state linking to Operation records, without a bulk form;
- `Settings` tab for low-frequency approval policy and trusted client
  access, keeping these controls out of the default review queue;
- `Approval Policy` as a directly visible Settings section for the lightweight
  require approval for all, smart guarded approval, and local-development
  allow-all modes. Do not wrap this primary setting in a disclosure;
- stale or invalid stored approval policy option values must show an inline
  warning that Core is treating the value as require approval for all until a
  supported mode is saved;
- `History retention` as a bounded Settings option for the intended historical
  proposal retention window: 90 days, 180 days, 365 days, or no automatic
  deletion. Core runs one bounded daily cleanup pass for expired or archived
  proposal history and revoked client access tokens older than the selected
  retention window. The Settings page must also expose a manual `Run cleanup
  now` action as the manual cleanup action. The cleanup is audited and must not
  introduce workflow runtime, task queue, final execution, or product workflow
  behavior;
- `Client access tokens` as a directly visible Settings section for
  low-frequency trusted client token management. It should show active token
  count, last-used time, and a `Manage access tokens` action. Use
  operator-facing token language rather than leading with the internal app-key
  implementation name.

## Shared Tab Visual Standard

Npcink admin surfaces should use one shared tab visual style across Core,
Adapter, Abilities Toolkit, Workflow Toolbox, and Cloud Addon. Core keeps this
standard as the source of truth for the plugin family.

Use the underline tab style for first-level and product-level tabs:

- tab group class: `npcink-ai-tabs`;
- tab item class: `npcink-ai-tab`;
- active tab class: `npcink-ai-tab-active`;
- active tab attribute: `aria-current="page"`;
- active state: Gutenberg blue text with a 3px to 4px `#3858e9` bottom border;
- inactive state: muted text, no filled gray block, no boxed border;
- hover state: Gutenberg blue text with a subtle bottom affordance;
- tab group bottom edge: one light divider line;
- mobile behavior: horizontal scrolling with no cramped wrapping;
- focus behavior: preserve visible keyboard focus outlines.

Do not globally restyle WordPress core `.nav-tab` or `.nav-tab-wrapper`
selectors. Each plugin should opt in through the shared `npcink-ai-*` classes
so third-party WordPress admin pages keep their native behavior.

Avoid the old boxed WordPress tab look for Npcink-owned product surfaces:

- no gray rectangular inactive tabs;
- no raised tab borders;
- no oversized button-like tab blocks;
- no nested card treatment around the tab group.

Migration order should be Core, Abilities Toolkit, Cloud Addon, Workflow
Toolbox, then Adapter when Adapter adds or exposes product tabs. Each migration
should keep existing URLs, query parameters, capabilities, and tab semantics
stable; only the visual treatment should change.

## Shared Switch Control Standard

Npcink admin surfaces should use one shared switch visual style for independent
boolean controls that behave like immediate on/off settings. Core keeps this
standard as the source of truth for the plugin family, but each plugin should
ship its own scoped CSS copy so standalone activation and WordPress.org packages
do not depend on another plugin's runtime assets.

The shared `npcink-ai-switch*` class names are a visual contract, not a runtime
dependency on Core. A plugin that renders one of these switches must enqueue its
own admin stylesheet containing the switch rules on the screens that use it. For
example, Cloud Addon must keep the switch styling available when installed and
activated by itself, without Core active.

Use the WordPress `ToggleControl` visual language for PHP-rendered switches:

- switch wrapper class: `npcink-ai-switch`;
- input class: `npcink-ai-switch__input`;
- track class: `npcink-ai-switch__track`;
- thumb class: `npcink-ai-switch__thumb`;
- enabled state: Gutenberg blue `#3858e9` track with a white circular thumb;
- disabled state: neutral gray track with the same thumb size and motion;
- focus behavior: preserve a visible keyboard focus ring on the switch track;
- mobile behavior: keep the switch dimension stable and let copy wrap beside or
  below it.

Use switches only for independent enable/disable settings where the user's
mental model is "on" or "off". Prefer normal checkboxes for bulk selection,
multi-select filters, confirmation checkboxes, scoped access lists, and
secondary options inside a larger saved form. Auto-save should be reserved for
single setting switches whose side effects are clear and bounded; complex forms
should keep an explicit save action.

Do not globally restyle WordPress core checkbox selectors. Each plugin should
opt in through the shared `npcink-ai-switch*` classes while keeping
business-specific row, copy, and state classes local to that plugin.

## Detail Views

Proposal detail should be a focused review surface:

- the proposal summary panel keeps visual status badges, batch action count
  and warning/blocker counts in one column. Show source, object and change before the
  decision. Show declared risk separately from additional warnings, missing
  inputs and blockers. Do not infer original content or query the live site
  for a comparison. Keep full draft text read-only and expandable;
- pending requests have one decision form with optional notes, continuous
  review, explicit rejection confirmation and existing trash safeguards.
  Approval records the decision, not the write;
- approved and terminal requests use proposal-bound `Handoff_Evidence`
  for receipt guidance, never the latest timeline page. Missing, conflicting
  and unavailable evidence do not prompt a retry. Only the evidence tab
  loads the timeline and its count;
- proposal detail tabs after the summary:
  `Overview`, `Action plan`, `Audit evidence`, and `Technical info`. The
  default overview tab keeps the decision context short; action, audit, and
  troubleshooting data move out of the first scan;
- explicit non-pending outcome notice for approved, executed, rejected,
  expired, archived, or execution-failed proposals so the page explains why
  approve/reject controls are absent;
- batch action table in the `Action plan` tab for plan-to-proposal or other
  multi-action proposal rows, showing ordered action id, target ability,
  readiness, and dependencies while keeping final execution outside Core;
- review basis from ability intake and preview metadata rendered in the
  overview tab as a grouped `Ability and policy` inspector. `Preview signals`
  should appear only when a reason, warning, blocked item, required input, or
  preflight blocker exists; otherwise show one concise no-issues line. Keep
  this basis close to the decision bar so the reviewer sees the basis, but it
  must not push the primary approval action below the first screen;
- collapsed technical identity inspector in the `Technical info` tab with
  display id, full proposal id, target ability, created/updated time, source
  trace, caller/app attribution, and policy fields without repeating the same
  summary fields as a second linear table;
- proposal audit evidence in the `Audit evidence` tab, with a compact lifecycle
  summary visible by default and the full audit timeline collapsed for
  technical attribution. The tab should first show a current governance
  outcome summary with outcome, next step, and evidence trail so operators do
  not need to infer the proposal state from raw event rows. Keep audit evidence
  before raw payload in the information architecture even when the two surfaces
  live in separate tabs; in short, keep audit evidence before raw payload;
- raw proposal payload behind a troubleshooting disclosure in the `Technical
  info` tab with bounded code blocks;
- expired or archived proposals should be presented as historical records, not
  as active review work.
- Proposal list rows (including `History`) should stay compact and read-only: 10 rows per page,
  user-facing proposal label plus display id in the proposal column, status,
  source and one updated timestamp column, and a dedicated row `Details` disclosure for
  full proposal id, ability id, source, time, and policy fields. Do not show
  row selection, bulk actions, archive actions, or reopen actions on this page.
  Existing `archived` rows may still appear for backward compatibility, but the
  admin surface should not ask operators to choose between expired and
  archived records.

Full `Activity Log` and proposal history belong under Operation records, not
inline on the default workbench. Long lists in `Review Queue`, `Activity Log`,
`History`, and advanced client access token management must be paginated with
the same WordPress-style top and bottom table navigation: current result range
on the left, item count plus square first/previous/next/last page buttons on
the right. Selection checkboxes and bulk action controls should appear only on
lists with real bulk lifecycle actions, such as bounded Review Queue rejection.

The `Activity Log` tab opens with a read-only AI activity overview strip:
grouped counters for requests created, approved, rejected, commit preflights,
executed, and execution failures within the current filter scope, where each
counter links to that event's filtered activity list. The overview changes no
approval or execution state, adds no bulk actions, and counts Core audit
events only; Adapter bridge state and provider logs stay out of the overview.

Client access token creation is a low-frequency fallback action backed by
Core's app-key contract. It should be reachable from a directly visible
`Client access tokens` section in Settings, and once an administrator opens the
client access token page the default subtab should be `Access tokens`, not
issuance. The token page should use three subtabs: `Access tokens` for the
active token list, `Revoked tokens` for read-only audit lookup, and
`Issue token` for creating a new token. Token issuance should lead with client
label, caller type, and a purpose preset; raw scope checkboxes and rate-limit fields
belong in an advanced disclosure for custom clients. It must not appear
as a first-level Core tab.
The default token table should show active tokens only and lead with client
label, localized status, permission summary, last-used time, and a revoke
action. Revoked tokens should be hidden from the default active-token list but
available from the `Revoked tokens` subtab for audit attribution until a
history retention cleanup removes old revoked records. The revoked-token table
is read-only and must not expose restore, reopen, or reissue actions. Full App ID,
Key ID, caller type, rate limit, expiry, revoked time, and complete scope
strings belong behind a row `Details` disclosure so long machine identifiers do
not dominate the page.

The review queue must not remove proposal identity from the page, but the
default row should lead with the user-facing request label. Keep `Proposal ID`
visible as the row's governance lookup handle. Keep ability id and source
metadata behind per-row technical details so operators can still match
Adapter/OpenClaw task status, provider request logs, audit filters, and
proposal detail links. OpenClaw onboarding, client export, and single
approve-and-execute product flow still belong in Npcink AI Client Adapter.

The full activity table should suppress low-value read/list events by default,
use user-facing activity labels instead of raw event names in the main column,
and must not render placeholder-only columns such as `- / -`. Optional actor,
ability, app, scope, and correlation metadata belongs in a compact context cell
or technical filter disclosure and should appear only when it exists. The table
should use the same WordPress-style top and bottom table navigation as the
review queue: item count and square first/previous/next/last controls on the
right, with the current result range visible on the left.

Activity rows should lead with the short governance display id for linked
proposals, not the full UUID. Full proposal id, raw event name, actor id,
ability id, app id, caller type, scope decision, and correlation id stay behind
a per-row `Details` disclosure so the first scan stays compact while technical
handoff remains available.

The activity filter surface should default to one compact toolbar with a broad
search field, event-type dropdown, time-range dropdown, read-noise toggle, per
page control, and apply/reset actions. Exact proposal, ability, app, caller,
and correlation filters belong in an `Advanced filters` disclosure that opens
only when those technical filters are active. Active filters should be shown as
clearable chips above the table.

Admin tab, pagination, detail, archive, and filter links are read-only GET
navigation and must not append a nonce to the URL. Nonces belong on POST forms
that change state, such as approval, rejection, lifecycle actions, policy
updates, client access token creation, and client access token revocation.

## Time Display

Core stores governance proposal, audit, app-key, and rate-limit timestamps as
UTC machine values. Keep those stored values and REST response fields stable.

Any timestamp shown in the Core wp-admin page must be formatted through the
WordPress site timezone as `Y-m-d H:i:s`. Do not print raw UTC strings or
database datetime values directly in the human-facing admin UI unless the label
explicitly describes a machine/debug value.

## Do Not Add

Core admin must not add:

- OpenClaw onboarding or client handoff copy;
- ability definitions or callback test controls;
- cloud connection settings or entitlement controls;
- a general policy rules UI or workflow-style approval configuration center;
- workflow runtime, queue, batch, MCP, or Agent Gateway control panels;
- provider credentials, prompt/preset settings, or final write execution.

## Verification

Static contracts should keep the page aligned with this standard and preserve
the boundary that Core owns governance records, approval/rejection,
commit-preflight, audit, and fallback client access token management only.

## Review-first removal decision and change envelope — 2026-12-26

Baseline `7faba34`, Core admin only. Before removal: Admin_Page routes to
Admin_Review_View::render_review_workbench → queue_summary (approved, failed,
expired, sensitive reads and audit totals), toolbar (lookup and five audit
rows), filters, bulk form and table even for zero requests. The empty branch
counts expiry again. The supplied PC screenshot shows 0 pending below five
cards and repeated UUIDs. No external consumer of these fragments in Adapter,
Toolkit or Toolbox includes/assets. Audit and token summary styles are shared.

Read-only development check: approvals with preflight events and expired
proposals with matching audit evidence exist. Preflight is not completion.
Never repair, replay or remove these rows based on UI totals.

Decision: remove queue cards, duplicated recent-event query, redundant expired
counts and empty bulk form. Retain sensitive-read and execution-failure links.
Reuse history's status queries for one row per non-pending proposal; preserve
expired/archived access and ID lookup. Nest the full audit log under records;
reads and system events remain events, never synthesized proposal outcomes.
Keep settings, authorization, detail, bulk safeguards, TTL, archive restrictions,
REST, database, in-flight work, domain plans and other repositories unchanged.
No new store, external call, deployment or business write. Files: admin views,
assets, translations, related tests and docs. Verify empty/filtered/active,
query failures, notices, pagination, links, translations, composer test:all,
PHPStan and PC rendering. No cross-repo contract change or matrix migration.
Restore admin files/assets/translations together from the baseline via revert
if access or review breaks. Reopen dashboard only for demonstrated missing
operator tasks. This decision precedes implementation, not acceptance evidence.

Filter addendum before implementation: review_age only offers 24h/7d/30d
although Proposal_Service expires waiting requests at 24h. Bounded expiry can
leave stale rows but they are not valid decisions. Replace these UI-only
choices with 1h/12h within TTL, preserving the existing UTC cutoff, redirects
and expiry checks. No sibling includes reference review_age. Revert with the
queue if legitimate monitoring of stale backlogs is required.

PC fixture addendum (after the functional change): one-page tables render two disabled pagers;
`render_archive_view` pairs Updated with creation age via its private, sole-use
`proposal_age_label`. Omit one-page controls only on review and records, retain
bulk selection and multi-page navigation. Drop the misleading age and helper;
keep Updated and both exact timestamps in details. Restore from the pre-change baseline
if navigation or time context is lost; test one-page and page two separately.

Validation: the empty review renderer now uses three repository reads instead
of ten (excludes common menu/expiry work), no recent-event list, filters or
bulk form. Unit tests cover zero, warnings and query error. Isolated WP-CLI
view rendering with synthetic dependencies and browser checks at 1200/390 px
covered empty, active, read/failure notices, filtered miss, proposal statuses,
history page two and a failed count. Row expansion and bulk selection only;
no form submission, deployed site, authenticated browser or activation claim.

## Quiet review detail — decision before implementation, 2026-12-27

Baseline `77f7bde`. Core only: `Admin_Page` → `Admin_Proposal_Detail_View`
→ summary, decision form and four tabs; `Admin_Audit_View` describes outcomes.
The five-column header puts the decision before the change, treats a lack of
warnings as no risk, and the evidence tab infers authorization from only 50
recent events. Replace that presentation, not the underlying features. Show
request, source, impact and declared risk first, then one decision form. Keep
notes and governance internals expandable, preserve the action/evidence/technical
URLs and all safeguards. Use the existing checked handoff evidence for status;
load timeline and count only for evidence. No new state, write, REST, policy,
queue, bulk control, business editor, external call or sibling change.

Scope: detail presentation in the three files above, admin CSS, translations,
contracts and unit tests. Check pending draft, changes, trash, refusal, receipt
uncertainty, deep links, escaping and narrow layout. Run test:all and PHPStan;
119 isolated runtime and human review remain separate. No cross-repo matrix
unless a shared contract changes. Revert the implementation commit without
replaying decisions if evidence, access or review context regresses. Restore
additional first-screen detail only for a demonstrated review failure.

Local implementation follows the `e0bb9ee` decision. The static PHP summary
fixture was exercised in Chromium at 1280 and 390 px with scripts off: draft,
post edit, batch and rejection, including keyboard disclosure of notes and
rejection confirmation. No form was submitted. The in-memory receipt sequence
checks no changes to stored rows while rendering; no execution, preflight or
provider call is added by the detail renderer. This is not authenticated WP
acceptance: verify the four deep links, translated layout, permissions, trash
object review, redirects and actual submissions on an isolated 119 site before
release. Nested previews still use the action inspector for full detail.

### Quiet review copy — 119 finding and follow-up decision, 2026-12-27

`8d41abb` + Toolkit `a7f4cf5`, isolated WordPress 7.2: authenticated
1366/390 checks of draft, edit and trash and all four tabs succeeded. No
submission. On a draft, `render_change_brief` wrongly promised visitor
access would end. Registry fallback called the action “垃圾帖”; object
confirmation remained English. `render_risk_badge` printed `write` and
`destructive` next to a redundant no-warning conclusion. The site was removed.

Core presentation only: drop that conclusion and unconditional visibility
claim. Use the existing permission-checked trash target at confirmation, never
an extra lookup on historical views. Use plain localized shared labels; keep
unknown origins, declared risk, all blockers, review ID, notes, object nonce,
rejection, four tabs and technical evidence. No policy, API, data, execution,
queue behavior or sibling migration. Check synthetic statuses and unavailable
targets, translations, browser layouts, test:all and PHPStan. Revert this
follow-up independently for lost safety context; reopen only on new evidence.

Follow-up to `1dd6f9f`: the direct draft title now appears once, shared
source and risk labels are localized, and the trash confirmation describes
only the authorized current target. The synthetic permission/status cases
observed one target read per pending trash view, no approval control for a
trashed or unauthorized target, and no public visibility claim for drafts or
private posts. No submission or execution. Local test:all (71 tests / 315
assertions), PHPStan, msgfmt and Chromium fixture checks passed (five Chinese
cases at 1366/390, four no-script cases at 1280/390). The prior 119 evidence
is for `8d41abb` only; translated WordPress interaction and submission still
need an isolated recheck. Stop expanding detail UI; queue behavior unchanged.

### Queue correction — pre-change record (32ccecb)

`Admin_Review_View` labels every draft alike despite the existing proposal
input. Its unexpired read count links to `read_request.created` audit history,
which also includes resolved and expired requests. Replace that destination
with an on-demand, paginated, read-only projection from Read_Request_Repository;
keep history explicitly separate. Reuse proposal labels and stored targets,
not per-row object queries. No new menu, database, grant, execution, public
REST change or sibling work. Preserve filters, bulk rejection, evidence and
failure links. Check empty cost, expiry before pagination, errors, escaping,
translations and local Core gates. Revert the implementation commit alone if
review context or access boundaries regress; reopen only for observed gaps.

Follow-up to `fe770ee`: the queue now shows draft titles, stored numeric
targets or batch size. Pending reads open a read-only list with a separate
creation-history link. The empty default path retains three counts and no
list or filter lookup. No grant, result read, proposal submission or execution.
Local SQLite fixture: 11 live requests, one at cutoff, one older pending and
one approved; the last page showed only the oldest live request. Errors and
inconsistent empty lists did not report success. Core test:all (73/342),
PHPStan, msgfmt and no-script Chromium fixtures (1280/390, both lists) passed.
No WordPress interaction or remote validation for this revision.

### 119 review follow-up — c944348, before label correction

Isolated WP 7.2 with Toolkit a7f4cf5 showed literal `medium` in the queue
and detail while `high` was translated. Plan_Proposal_Service emits low,
medium and high. Complete just the common Admin_Page badge translations
and test the lookup; preserve unknown values, CSS classes, policy, forms,
REST and storage. Recheck the same fixture, local gates and catalog; revert
this label-only change independently if codes or policy behavior change.
At 390px the queue scrolls internally (860px); no page overflow. Keep the
existing table pending a demonstrated need for a mobile redesign.

Follow-up to `5206f03`: added low/medium translations and tested stable
codes and unknown fallback. Local test:all 74/348, PHPStan and msgfmt passed.
119 isolated WP 7.2, Toolkit a7f4cf5, Core c944348: empty state, four
synthetic proposals, 11 live reads (10+1) versus 12 creation events, editor
403 on queue and reads. Rechecked after verified label-only file update:
Chinese medium in queue/detail, high on draft trash, draft status warning,
update target, four detail routes, live pages and filtered history. No
approval, grant, execution, or paid call. Router checks and synthetic data
are not end-to-end intake, decision submission, production or user acceptance.
Private relay, containers, network and private files reclaimed; regular home
unchanged. No LocalWP smoke or deployment.

### Continuous review — before form correction (3357271, 2026-12-28)

`Admin_Proposal_Detail_View::render_decision_controls` omits an unchecked
`open_next`; `Admin_Page::handle_decision` interprets omission as true. A
no-script Chromium FormData fixture parsed by PHP reproduced true for both
checked and unchecked approve/reject buttons. Send an explicit zero before
the checkbox. Keep the checked default, existing omission behavior for other
callers, nonce, permission checks and decision handlers. No new navigation,
public contract, storage, or sibling changes. Pin field order in AdminReviewTest;
check both buttons and states, local gates and 119 if reachable. Revert the
form and test together for a redirect regression. Never replay a decision.

Follow-up to `471d102`: Chromium generated the two submitters' form data
with scripting off. PHP parsing yielded true/false for checked/unchecked
on both actions, with the matching proposal ID and action. This checks the
request shape, not WordPress POST, nonce validation or redirects. The 119
SSH connection timed out before a new session; no fallback site was used.

## 2026-12-28 · 审核体验收尾与重开条件

本节取代 `72e18ac` 的待实施清单，不把建议全部视为承诺。入口仍由
`Admin_Page` 在 Npcink AI 或工具下注册，要求 `manage_options`。从产品直达
提案也应看懂目标、影响和批准后果。队列只处理待办，批量操作仅拒绝；
操作记录按提案查结果，活动记录按事件查证据。设置、清理与客户端令牌
留在低频入口。没有可靠来源时不拼接任务链接，不在 Core 补建业务流程。

- **已落实**：单列审核、草稿标题和对象编号、声明风险和实际影响分开、
  保留四个深链。批准只记录决定。回执以提案绑定证据为准，不以最近事件
  猜执行结果。查询失败、证据冲突或未知结果不得诱导重试。
- **保留取舍**：连续审核仍默认开启，取消后应回队列。暂不推断外部直达
  的跳转偏好。读取申请不是写入提案，不显示原始数据。窄屏表格保留内部
  滚动；仅在实际任务受阻时重开，不为统一外观增加另一套界面。
- **验证分层**：`6a7ed7e` 的四插件 HTTP 证据已并入[架构记录](governance-core-boundary-and-envelope-phase-0-2026-12-25.md)，
  对应 #209，不代表本版表单提交。`c944348` 与 `3357271` 的页面验收见上。
  下次具备隔离环境时，用两条合成提案分别检查批准、拒绝和返回路径，
  确认无额外预检、执行或收费。不可用常驻站或历史回执代替新版本验收。
