

## Batch 5g TEST# Phase 5 — WordPress admin screens (batch 1)

## What is in this batch
- `src/Presentation/Admin/AdminGuard.php`: one gate for every screen and form.
  - The workspace comes from the user's session (`WpSession::workspaceId()`), never from the request; a posted `workspace_id` is ignored.
  - It must be a workspace the user is a member of, and active.
  - The VENDRE role must allow the action (`Roles::allows`) and the WP user must hold the capability (`WpPermissionRepository::can`).
  - Every POST needs a nonce made for that exact form action (`wp_verify_nonce`); a delete nonce cannot create.
- `src/Presentation/Admin/Html.php`: output escaping (same as esc_html/esc_attr); only http(s) URLs become links.
- `src/Presentation/Admin/OrganizationsPage.php`: list, search, pagination, create, delete for the active workspace.
  - Forms are shown only to roles that may use them.
  - Fields are length-limited; the website must be http(s).
  - Notices come from a fixed list, so nothing from the URL is echoed.
  - A delete blocked by RESTRICT shows "blocked".
- `vendre-crm.php`:
  - Adds the "Organizations" submenu (cap `vendre_read`) and the `admin_post_vendre_org` handler.
  - The handler checks the capability, then the user, then the nonce, workspace and role, and redirects with `wp_safe_redirect`.
  - Request values are read as plain strings only (arrays are dropped), with `sanitize_text_field(wp_unslash())`.

## Tests
- `tests/Unit/Admin/AdminGuardTest.php` (11 tests): no workspace, non-member, forged id, inactive workspace, role without the action, sales cannot delete, nonce missing/array/wrong, nonce bound to the action.
- `tests/Integration/OrganizationsAdminPageTest.php` (15 tests, SQLite):
  - Rendering: XSS escaping, cross-workspace rows hidden, view_only sees no forms, notices whitelisted.
  - Form security: forged nonce creates nothing, a delete nonce cannot create, a posted workspace_id is ignored.
  - Permissions: view_only cannot create, sales cannot delete, another workspace's id returns not_found and the row stays.
  - Validation: invalid input is rejected, and unknown operations are denied.

## Batch 2: Contacts
- `src/Presentation/Admin/ContactsPage.php`: list, search, create, delete on AdminGuard, same pattern as Organizations.
  - The organization select lists only the active workspace's organizations; a posted organization_id from another workspace is refused (`invalid_org`).
  - Strings go through `I18n` (`__()` with the `vendre-crm` text domain).
- `vendre-crm.php`: "Contacts" submenu (cap `vendre_read`) and the `admin_post_vendre_contact` handler, same checks as Organizations.
- `OrganizationRepository::deleteInWorkspace` refuses to delete an organization that contacts, leads or deals still reference (DeletionBlockedException with counts, fixed safe message).
- Tests: `tests/Integration/ContactsAdminPageTest.php` (incl. foreign organization_id), `tests/Integration/OrganizationDeletionGuardTest.php`, and a MySQL smoke section in `tests/ci/wp-mysql-smoke.php` (delete refused, organization and contact remain, message safe).

## Batch 3: Leads
- `src/Presentation/Admin/LeadsPage.php`: list, search, create, delete on AdminGuard, same pattern as Contacts.
  - Organization and contact selects list only the active workspace; a posted organization_id or contact_id from another workspace is refused (`invalid_org`, `invalid_contact`).
  - A new lead may start as new, researching, contacted, qualified or unqualified; `converted` is only set by converting to a deal.
  - Website must be http(s), email must be valid, lengths are limited.
  - Deleting a converted lead is refused (`blocked`) instead of failing.
- `vendre-crm.php`: "Leads" submenu (cap `vendre_read`) and the `admin_post_vendre_lead` handler, same checks as Contacts.
- Tests: `tests/Integration/LeadsAdminPageTest.php` (17 tests).

## Batch 3b: Leads security gate
- Owner: `LeadService::createLead` makes the authenticated user (`$userId`) the owner and author; `owner_id`, `created_by` and `updated_by` in the input are ignored. `updateLead` keeps the existing owner and author. Reassigning a lead is not possible through input; a future reassignment must be its own server-side action with a permission check.
- Relationships: `LeadRepository` refuses a lead whose contact belongs to a different organization than the lead (`InvalidRelationshipException`); a contact with no organization may go with any organization of the workspace. Foreign organization/contact ids were already refused by `BaseRepository` (`CrossWorkspaceAccessException`).
- `LeadsPage` checks the same before saving and shows the fixed notice `invalid_relation`.
- Tests: `tests/Integration/LeadsSecurityTest.php` (16 tests: owner/author from input ignored on create and update, foreign organization and contact at the service layer, mismatched organization and contact on create and update, matching or unassigned contact accepted, foreign lead read/update/delete through the service, posted owner_id/created_by/workspace_id ignored, invalid_relation and invalid_org through the screen, array values dropped, non-member workspace denied) and a MySQL smoke section (mismatched and cross-workspace contact refused, nothing written, matching lead saved).
- `LeadService::convertToDeal` used to accept `owner_id` in its deal data; fixed in batch 5b.

## Batch 4: Deals
- `src/Presentation/Admin/DealsPage.php`: list, create, delete on AdminGuard, same pattern as Leads.
  - Pipeline stage (required), organization, contact and lead must all be in the session workspace; foreign ids are refused (`invalid_stage`, `invalid_org`, `invalid_contact`, `invalid_lead`).
  - Value is a non-negative number with up to 2 decimals, currency is 3 letters, probability 0-100, expected close date a real YYYY-MM-DD date.
  - When the workspace has no pipeline stages, the create form is not shown.
- `vendre-crm.php`: "Deals" submenu (cap `vendre_read`) and the `admin_post_vendre_deal` handler, same checks as Leads.
- Tests: `tests/Integration/DealsAdminPageTest.php` (14 tests).

## Batch 5: Pipeline (kanban)
- `src/Presentation/Admin/PipelinePage.php`: one column per stage of the session workspace, sorted by `sort_order`, up to 50 deals per stage.
  - Each deal has a "move to stage" form (role needs `edit`, nonce `vendre_pipeline_move`).
  - The target stage and the deal must both be in the session workspace: a foreign stage gives `invalid_stage`, and a foreign deal gives `not_found`. In both cases nothing changes.
  - "Create default stages" appears only when the workspace has none. It needs `manage_stages`, which only owner/admin hold (cap `vendre_manage_workspaces`), and its own nonce `vendre_pipeline_seed`. A second seed answers `exists`.
  - The stage colour is printed only if it is `#RRGGBB`.
- `vendre-crm.php`: "Pipeline" submenu (cap `vendre_read`) and the `admin_post_vendre_pipeline` handler, same checks as the other screens.
- Tests: `tests/Integration/PipelineAdminPageTest.php` (14 tests).
  - Rendering: escaping, cross-workspace stages and deals hidden, view_only sees no move form, notices whitelisted.
  - Moving: a move within the workspace works, a foreign stage is refused, a foreign deal is not_found, view_only cannot move, a forged or seed nonce is denied.
  - Seeding: seeding happens once and only in the session workspace, a manager cannot seed, and the seed button shows to admins only.
  - Unknown operations are denied.

## Batch 5b: Lead-to-Deal ownership
- Only caller of `LeadService::convertToDeal`: `LeadController::convert` (`POST /leads/{id}/convert`), which passes the whole request and the session user. No WordPress screen converts yet.
- Before: deal `owner_id` = posted `owner_id` ?? lead owner; `created_by` = passed `$userId` (could be null); no membership check; empty stage allowed; the lead was marked converted before the deal was saved.
- After (service and repositories, not only a form handler):
  - The actor must be an active member of the workspace (`LeadRepository::isActiveMember`), else `CrossWorkspaceAccessException` and nothing is written.
  - `created_by`/`updated_by` = actor; `owner_id`, `created_by`, `updated_by`, `workspace_id` in the input are ignored.
  - Owner rule: the deal keeps the lead's owner while that owner is an active member, else the actor. Conversion never assigns anyone else; reassignment stays a future, separate, permission-checked action.
  - Stage required. `DealRepository` refuses a deal without a stage or whose contact belongs to another organization (`InvalidRelationshipException`); foreign ids were already refused by `BaseRepository`.
  - The deal is saved first, so a refused conversion leaves the lead unchanged.
- Tests: `tests/Integration/LeadConversionSecurityTest.php` (13 tests).

### Legacy leads whose contact and organization do not match
- Checked: test fixtures (`schema.sqlite.sql`, `IntegrationTestCase`) seed only workspaces, users and memberships; migrations seed no leads; no other non-production data is in the repository. No production data was read or changed.
- Such leads now fail to save or convert (`invalid_relation`) instead of producing an inconsistent deal.
- Remediation, later, only with approval, on a backup and first on staging:
  1. Read-only report: `SELECT l.id, l.workspace_id, l.organization_id, c.organization_id AS contact_org FROM leads l JOIN contacts c ON c.id = l.contact_id AND c.workspace_id = l.workspace_id WHERE l.organization_id IS NOT NULL AND c.organization_id IS NOT NULL AND c.organization_id <> l.organization_id`; same for deals, plus links into another workspace.
  2. A workspace owner decides per row: clear the contact, or move the lead to the contact's organization. No automatic guess.
  3. Apply through the service layer (repository checks and audit log), one workspace at a time, never as a bulk UPDATE migration.
  4. Re-run the report; expect zero rows.

## Batch 6: Activities
- Security fix in the service and repository, not only the screen (the old `ActivityController::store` passes the whole request to `ActivityService::createActivity`):
  - Before: `related_id` was never checked, so an activity could point at an organization, contact, lead or deal of another workspace (or at nothing), and a posted `owner_id`/`created_by` was stored as given.
  - After: `ActivityRepository` refuses on save, for any caller, an unknown `related_type` (`InvalidRelationshipException`) and a `related_id` that is not a record of that type in the same workspace (`CrossWorkspaceAccessException`). `ActivityService` drops posted `owner_id`, `created_by` and `workspace_id`; owner and author are the acting user. Non-string input and an unreadable date give `InvalidArgumentException`.
- `src/Presentation/Admin/ActivitiesPage.php`: list (25 per page), log and delete on AdminGuard, same pattern as Deals.
  - Create needs `create` (nonce `vendre_activity_create`), delete needs `delete` (nonce `vendre_activity_delete`); sales can log but not delete, view_only only reads.
  - The linked-record select lists only the session workspace's organizations, contacts, leads and deals; a foreign or unknown record gives `invalid_related` and nothing is written.
  - Type is one of call, meeting, followup, email, note, other; the date is a real `YYYY-MM-DDTHH:MM` (empty means now); outcome up to 255, notes up to 2000 characters.
- `vendre-crm.php`: "Activities" submenu (cap `vendre_read`) and the `admin_post_vendre_activity` handler, same checks as the other screens.
- Tests: `tests/Integration/ActivitiesAdminPageTest.php` (15 tests: escaping and workspace-only list, view_only, non-member, own contact and deal accepted with acting user as owner/author, foreign related record refused at the screen and at the service, missing record refused, posted owner/author ignored, unknown related type, invalid type/date/length, forged nonce, delete nonce used for create, sales cannot delete, foreign activity not deletable, admin delete, unknown operation).

## Batch 7: Research screen
- Security fix in `src/Infrastructure/Persistence/Repositories/ResearchRecordRepository.php` and `src/Application/Services/ResearchService.php`.
  - Before: a research record could point (`related_type`/`related_id`) at a record of another workspace or at nothing, the reviewer could be any user id, and a posted `created_by` was stored as given.
  - After: the repository refuses on save, for any caller, an unknown `related_type` (`InvalidRelationshipException`), a `related_id` that is not an organization, contact, lead or deal of the same workspace (`CrossWorkspaceAccessException`), and a reviewer who is not an active member of the workspace (`InvalidRelationshipException`). The service drops posted `created_by`, `updated_by` and `workspace_id`; the author is the acting user. Dates must be real `YYYY-MM-DD`, confidence 0 to 100, the reference URL http(s) only.
- `src/Presentation/Admin/ResearchPage.php`: list (25 per page), add and delete on AdminGuard, same pattern as Activities.
  - Create needs `create` (nonce `vendre_research_create`), delete needs `delete` (nonce `vendre_research_delete`); sales can add but not delete, view_only only reads.
  - The linked-record select lists only the session workspace's organizations, contacts, leads and deals; a foreign or unknown record gives `invalid_related` and nothing is written.
  - Source is required (up to 255); status is researched, partially_verified or verified; evidence up to 2000; the reference link is printed only for http(s) URLs, with `rel="noopener noreferrer nofollow"`. The screen sets no reviewer (only the service accepts one, and only a member).
- `vendre-crm.php`: "Research" submenu (cap `vendre_read`) and the `admin_post_vendre_research` handler, same checks as the other screens.
- Tests: `tests/Integration/ResearchAdminPageTest.php` (15 tests: escaping, http(s)-only links and workspace-only list, view_only, non-member, own contact accepted with the acting user as author and posted author/reviewer/workspace ignored, foreign related record refused at the screen and at the service, missing record refused, non-member reviewer refused, unknown related type, invalid URL/date/confidence/status/length, forged nonce, delete nonce used for create, sales cannot delete, foreign record not deletable, admin delete, unknown operation).
- MySQL smoke (`tests/ci/wp-mysql-smoke.php`): on real MySQL a contact of another workspace, a missing record, an unknown type and a non-member reviewer are refused, nothing is written, and the saved record is not visible from the other workspace.
- Tasks: the Tasks work in `2240182` (TaskService) and `f2b7951` (TaskServiceSecurityTest) belongs to another agent and was left untouched. Research does not depend on it.

## Batch 5c: Pipeline stage management
- `PipelineStageRepository::deleteInWorkspace` counts the deals that point at the stage (on the stage id alone, so a legacy deal of another workspace counts too) and throws `DeletionBlockedException` (`['deals' => n]`) instead of deleting. `countDeals()` is public for the screen and the smoke test.
- `PipelineStageService`: name 1..100 characters, colour `#RRGGBB` or empty, never closed-won and closed-lost together (`InvalidArgumentException`); a new stage goes to the end (max sort_order + 1); names without latin letters get a `stage-xxxxxxxx` slug; `reorderStage(ws, id, 'up'|'down')` renumbers the workspace's stages 1..n with the two neighbours swapped and throws `DomainException` for an id that is not in the workspace.
- `PipelinePage` (same screen, same order: board first, then "Manage stages" for owner/admin): ops `create_stage`, `update_stage`, `reorder_stage`, `delete_stage`, each with its own nonce action and the `manage_stages` permission. Notices: `stage_created`, `stage_updated`, `stage_reordered`, `stage_deleted`, `stage_not_found`, `blocked`, `invalid`. The stage id is looked up in the session workspace only.
- Cross-workspace stage assignment stays blocked at the repository (`DealRepository` workspace references, Batch 5b) and the screen (`invalid_stage`).
- `vendre-crm.php`: the pipeline POST whitelist now also reads `name`, `color`, `direction`, `is_closed_won`, `is_closed_lost`.
- Tests: `tests/Integration/PipelineStagesAdminTest.php`.

## Batch 5d final verification (stage deletion order, MySQL)
- Run #19 (commit d071ee0): failed. Run #20 (commit 923800d, run 41488322532): Success, lint and phpunit jobs green; PHPUnit OK (264 tests, 757 assertions); the MySQL smoke step passed with every Batch 5d check, but its cross-workspace stage check accepted either a refusal or a blocked-delete exception.
- Fix: `PipelineStageRepository::deleteInWorkspace` now confirms the stage belongs to the workspace first (returns false, no exception, no Deal count for a foreign or missing stage); only then are Deals counted (same-workspace stage with Deals: `DeletionBlockedException`) and an unused stage deleted. The service already looked the stage up in the workspace first; the admin screen keeps the owner/admin permission check.
- Tests: `tests/Integration/StageDeletionOrderTest.php` (4 tests: same-workspace stage with Deals rejected with count, foreign stage with Deals returns false and changes nothing, foreign unused/missing stage not deleted, unused stage deleted and neighbours stay). The MySQL smoke now requires `false` and no exception for the foreign stage, and checks the foreign stage and its Deal are unchanged.
- Run #21 (commit 03eb6b0, run 41490805161): Success. Lint passed. PHPUnit OK (268 tests, 771 assertions). MySQL smoke step passed on the real CI MySQL service with 0 FAIL lines: stage with Deal rejected, stage and Deal unchanged, foreign stage rejected without Deal count, foreign stage and its Deal unchanged, unused stage deleted, conversion rollback on injected failure (no Deal left, Lead not converted), View Only denied at service level with nothing written.
- Remaining risks: the smoke covers the repository and LeadService layers on MySQL, not the browser screens on MySQL; the page-level permission check for stage deletion is covered by SQLite PHPUnit only; the CI log viewer lazy-loads lines, so the PASS lines were read from the rendered log, not from a downloaded log file.

## Batch 5e: Duplicate Management

Gaps found before this batch (all in plugins/vendre-crm):
- src/Application/Services/DuplicateDetectionService.php found matches for one record but had no workspace-wide list of candidate pairs, and resolveDuplicate accepted any status string.
- src/Presentation/Api/DuplicateController.php (REST) could only mark a match reviewed or dismissed; nothing merged two records, so a duplicate could only be deleted by hand, leaving its leads, deals, activities, tasks, notes and research pointing at nothing.
- There was no Duplicates admin screen and no admin-post handler.

What was added:
- DuplicateMergeService (+ DuplicateMergeException): candidates() lists pairs of the active workspace only, built from the existing approved rules (normalised email, phone/WhatsApp, website domain, organization name, contact full name), reading at most 500 records of a type. merge() runs in one Database::transactional call on the WordPress adapter.
- DuplicatesPage + menu, render and admin_post_vendre_duplicate handler in vendre-crm.php.

Merge policy:
- The user picks the surviving record explicitly (Keep A / Keep B); nothing is chosen automatically.
- Types: contact and organization only. The workspace comes from the trusted session, never from the form. Both ids are loaded with workspace_id = ? (FOR UPDATE on MySQL, in sorted id order); a missing id and an id of another workspace give the same not_found answer, so a foreign id is never confirmed.
- Survivor values always win. An empty survivor field is filled from the merged record; a field where both have different values keeps the survivor value and the dropped value is listed in the audit entry as a conflict. Notes are appended, tags are unioned.
- Reassigned in the same transaction: contact -> leads.contact_id, deals.contact_id; organization -> contacts, leads, deals .organization_id; both -> activities, tasks, notes, research_records (related_type + related_id). Open duplicate_matches between the two are closed as merged (a status users cannot set by hand). The merged record is deleted (must delete exactly 1 row) and one audit_logs entry with action merge is written.
- Any failure, including the audit write, rolls the whole merge back. A repeated merge finds the merged id gone and is refused with nothing changed; merging a record with itself is refused.
- Permission: merge is owner/admin only (Roles has no merge action, so manager, sales and view_only are denied by the service); the admin-post handler also needs vendre_manage_workspaces and the merge-specific nonce vendre_duplicate_merge. View Only (and manager, sales) see the list with no forms and no nonce.

Tests:
- tests/Integration/DuplicateMergeTest.php: contact and organization merge with every related table, conflicts, rollback on injected audit failure (connection reusable afterwards), foreign and missing ids, workspace-scoped candidates, repeated merge both ways, self merge, unknown type, role matrix, non-members/anonymous, merged status not settable by hand.
- tests/Integration/DuplicatesAdminPageTest.php: escaping and workspace scoping, read-only list for view_only/sales/manager, denied workspace, missing/wrong nonce, role denial on post, session workspace beats a form field, cross-workspace ids, repeated post, same record, bad type, unknown operation.
- tests/ci/wp-mysql-smoke.php: Batch 5e block on the real MySQL service (15 checks): workspace-scoped candidates, injected failure rolls back merged contact, lead, deal, activity, note and survivor fields; cross-workspace ids refused with the foreign contact and lead untouched; view_only and manager refused; commit moves all related records and fills the empty field; one audit entry; repeated merge refused both ways with nothing changed.

CI (vendre-crm plugin checks):
- Run #23 (41495107686, 15e83ba): failure. PHP fatal: the test helper count() overrode PHPUnit's final TestCase::count(). Renamed to countRows().
- Run #24 (41495353850, 74e30d2): failure. 289 tests, 875 assertions, 1 failure: DuplicatesAdminPageTest::testRepeatedPostSameRecordAndBadTypeGiveNotices got not_found for a bad type, because the test form helper used defaults + extras, so the default type contact won. Fixed the helper to extras + defaults (test bug, not a code bug).
- Run #25 (41498910687, c9f86e4): success. Lint passed; PHPUnit OK (289 tests, 876 assertions); MySQL smoke 84 PASS, 0 FAIL, including the 15 Batch 5e merge checks. The PASS lines were read from the job's raw log.
- Remaining risks: the admin screen itself is covered by SQLite PHPUnit only, not on MySQL; candidates read at most 500 records per type; organization merge is covered on SQLite, the MySQL smoke merges contacts.

## Not yet done (next batches)
Screens for Search, CSV import and Reports, each built on AdminGuard in the same pattern. The Tasks screen is in progress with another agent and was not touched in Batch 5e. Recommended next: Search (read-only, workspace-scoped, no writes).


## Batch 5f - Search

- New CrmSearchService (src/Application/Services) and read-only SearchPage (src/Presentation/Admin, slug vendre-crm-search, action vendre_search). Legacy GlobalSearchService/SearchController left untouched and unused.
- Entities: contacts, leads, organizations, deals, activities, tasks, notes.
- Workspace comes only from trusted server context. All queries are prepared and workspace-scoped; related-label lookups are workspace-scoped too.
- The view action is enforced in the service. Non-members and inactive workspaces are refused, and foreign records never appear in results, counts or snippets.
- Input: trimmed, 2-100 characters, at most 5 words, LIKE wildcards escaped (ESCAPE '!'), utf8mb4/Arabic supported.
- Pagination: 5 per entity in overview; single-type default 10, max 50, page max 200. One count and one row query per entity (no N+1).
- Admin screen: GET form, action-specific nonce, escaped output, translation helpers, responsive grid, no mutation controls.
- Tests: CrmSearchServiceTest, SearchAdminPageTest (SQLite) and a Batch 5f block (about 16 checks) in tests/ci/wp-mysql-smoke.php.
- CI: run #26 (41506707137) failed on a test user id clash with seeded user-admin; fixed. Run #27 (41506983776, SHA 3a6dbbf) passed: lint OK, PHPUnit OK (319 tests, 1058 assertions), MySQL step succeeded (per-check log lines not read).
- Risks: screen wiring not run in real WordPress; LIKE '%term%' is unindexed; legacy search scaffold still present.
- Remaining: CSV Import, Reports (Tasks owned by another agent).


## Batch 5g - CSV Import (technical plan, not implemented)

Audit findings (read from branch HEAD 3df122b):
- Legacy CsvService / CsvController (/csv/import) exist and are NOT wired to an admin screen or AdminGuard. CsvService::sanitizeCell (prefixes = + - @ TAB ESC get a TAB) protects export only. parse() reads the whole file, with no size or row limit and no encoding or delimiter handling. validateImport() supports organization, contact, lead, deal; its duplicate check is exact-match findByEmail only; importRows() loops row by row with no transaction and returns raw exception messages. The controller builds the column map from the file's own headers and checks only CSRF, no capability.
- Duplicate rules (DuplicateDetectionService): organizations match on business_email, phone, website domain, normalized name; contacts on email, phone, whatsapp, name. The normalizers are private there: email = trim + lowercase; phone = keep digits and +; name = lowercase, collapsed spaces; domain = host without www. Merge and candidate pairs live in DuplicateMergeService.
- Audit: audit_logs table (workspace_id, user_id, action incl. import/export, entity_type, entity_id, old/new JSON, ip, created_at). Services already log create.
- Schema: 16 migrations, no import-history table yet. Foreign keys are RESTRICT.
- Admin pattern: Presentation/Admin pages on AdminGuard (workspace from session, capability check, action-specific nonce).

Plan:
1. Upload and parsing: new ImportPage (slug vendre-crm-import) on the same AdminGuard pattern as Search and Duplicates. .csv only (extension and finfo MIME), max 2 MB, max 1000 data rows, max 50 columns, max 2000 chars per cell, UTF-8 only (strip BOM, reject invalid UTF-8), stream with fgetcsv. Original file name is never trusted.
2. Column mapping: fixed whitelist of target fields per entity (organization, contact, lead, deal first; activities, tasks and notes out of scope). Unknown or duplicate targets rejected. workspace_id, id, created_by, created_at and converted_deal_id are never mappable.
3. Required fields: organization name; contact first_name + last_name; lead name; deal name plus the stage and value rules DealService already enforces. Reuse the Service validate methods so import cannot bypass them. Row errors are short fixed messages.
4. Normalization: move the private normalizers into one shared helper used by DuplicateDetectionService, merge and import (email trim + lowercase + FILTER_VALIDATE_EMAIL; phone digits and +, length 7-15; website domain; collapsed name). DuplicateNormalizationTest must stay green.
5. Duplicate detection before insert: run the same rules against existing workspace records and against other rows in the same file. Per-row choice in preview: skip (default) or import anyway (creates a pending duplicate_matches entry). No silent overwrite or merge in 5g.
6. Preview before commit: upload creates a dry-run batch (nothing written to CRM tables) showing counts for valid, errors, duplicates and the first 20 rows. Commit needs its own nonce and the batch id, and re-validates every row.
7. Workspace isolation: workspace only from the session through AdminGuard, never from the file. owner_id, organization_id and contact_id from the file are resolved inside the active workspace (membership check for owner, ReferenceGuard for references); a foreign or missing reference gives the same row error. Batch lookup is scoped by workspace_id and user_id.
8. Permissions and nonces: capability and create permission on the target entity checked in ImportService (service layer) and in the page handler. Separate nonces: vendre_import_upload, vendre_import_commit, vendre_import_cancel, vendre_export. view_only, non-members and inactive workspaces refused.
9. History and row errors: migration 17 adds import_batches (id, workspace_id, user_id, entity_type, status dry_run/committed/cancelled/failed, counts, sanitized file_name, created_at, committed_at) and import_batch_rows (batch_id, row_number, status, error_code, safe message, capped mapped-data JSON). RESTRICT foreign keys. Exceptions are logged server-side only (no SQL, table or ids shown). One audit_logs entry per commit (action import) with batch id and counts.
10. Batch processing and rollback: commit in chunks of 100 rows, each chunk one transaction. A failing chunk rolls back only itself and its rows are recorded as failed (explicit partial success). A committed batch cannot be committed twice. Undo of a committed batch is out of scope for 5g; created rows carry the batch id so a later undo is possible.
11. Formula injection: on import, cells starting with = + - @ TAB or CR (also after leading whitespace) are neutralized or flagged in preview. On export keep sanitizeCell, extend it to CR and leading-whitespace cases, and apply it to every exported column. Tests for both directions.
12. Limits: 2 MB, 1000 rows, 50 columns, 2000 chars per cell, about 20 s execution guard per request (the chunk loop stops cleanly and the batch stays resumable), one active dry-run per user, dry-run batches purged after 24 h.

Tests to add (PHPUnit + MySQL smoke, same style as 5f): parsing limits and encodings, mapping whitelist, required fields, normalization parity with the duplicate service, duplicates in file and in DB, foreign workspace references, manipulated workspace or batch id, role matrix, wrong or missing nonce per action, chunk rollback, partial success counts, no SQL in messages, formula injection both ways, Search and Duplicate Management regression.
Guardrails: do not touch Tasks or Research files, main, production or Nile Supplies.
