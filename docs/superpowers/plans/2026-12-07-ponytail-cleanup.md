# Ponytail Cleanup Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Remove the duplication and dead code the 2026-12-07 ponytail audit found, with no behaviour change.

**Architecture:** Seven small, independent tasks, cheapest first. Each ends with the suites green and one commit. Task 6 is a spike: it proceeds only if the measured cut is worth it.

**Tech Stack:** PHP 8.1+ (no composer), vanilla JS (`public/assets/js/app.js`, `tables.js`), docker test image `sw-php:8.3`, node `--test` with jsdom.

**Spec:** the audit result in the conversation. Nothing else is written down. Dropped from the audit on purpose: the `exportLink()` vs the 2 hand-written anchors (2 call sites, not worth it) and an `ExportController` name => closure table (only pays off with more exports).

## Global Constraints

- No behaviour change. The suites must stay at PHP 1299, JS 169, browser 26 of 26 (counts drop only where a test is deleted with the code it tested; say so in the commit).
- PHP tests: `tests/docker/run.sh 8.3 > /tmp/php.out 2>&1` in the background (over 2 minutes). JS: `cd tests/js && node --test`. Browser: `tests/docker/smoke.sh down; tests/browser/run.sh; tests/docker/smoke.sh down`.
- PDO needs unique named parameters. A `LIKE` helper must emit `:t1 :t2 …`.
- `BASE` and `cfg` are not available when the jsdom tests eval `app.js` (see `exportLink()`).
- Stage specific paths only (`git add core public tests docs`), never `git add -A`. Commits end with the two attribution lines.
- Deploy only after the final task: the deploy script prints "workers restarted" once.

## Review Focus

- Empty or whitespace-only search text: the helper must add no clause and no bindings.
- Search text containing `%`, `_` or `\`: still escaped (`Validator::like`).
- Text longer than 200 characters: still cut to 200 before binding.
- Audit CSV export with a bad `sort` value: still falls back to `id`.
- The bulk action `<select>`: option order and labels unchanged.

---

### Task 1: Delete the three unused methods

**Files:**
- Modify: `core/Auth.php` (remove `resetCache`), `core/Response.php` (remove `serverError`), `core/Database.php` (remove `getPrefix`)

**Interfaces:** Produces nothing.

- [ ] **Step 1:** `grep -rn "resetCache\|serverError\|getPrefix" core modules public tests config bin` and confirm the only hits are the three definitions. Any other hit means leave that method and say so.
- [ ] **Step 2:** Delete the three methods and any docblock above each.
- [ ] **Step 3:** Run the PHP suite. Expected: 1299 pass.
- [ ] **Step 4:** Commit `chore: remove three methods nothing calls`.

### Task 2: One audit sort whitelist

**Files:**
- Modify: `core/AuditController.php:24` (`private const SORTS` becomes `public const SORTS`), `core/ExportController.php:151`

**Interfaces:** Produces `AuditController::SORTS` (public `string[]`).

- [ ] **Step 1:** Add to `tests/cases/100_table_filters.php` a test that `/api/export/audit-log?sort=bogus` still returns rows ordered by `id` (assert the first CSV data row is the newest id). Run it. Expected: passes already (it pins existing behaviour).
- [ ] **Step 2:** Make the constant public and change `ExportController::auditLog` to `in_array(Request::query('sort'), AuditController::SORTS, true)`.
- [ ] **Step 3:** Run the PHP suite. Expected: all pass.
- [ ] **Step 4:** Commit `refactor: the audit log export reuses the audit sort list`.

### Task 3: One search helper for the five LIKE filters

**Files:**
- Modify: `core/Validator.php` (add `search`), `core/MediaFill.php:83`, `core/AuditController.php:31`, `core/Piwigo.php:289`, `core/PiwigoSuggest.php:224`, `modules/Monitor/MonitorController.php:27`
- Test: `tests/cases/100_table_filters.php`

**Interfaces:**
- Produces: `Validator::search(array $columns, string $text): array` returns `['', []]` when `trim($text)` is empty, otherwise `['(c1 LIKE :t1 OR c2 LIKE :t2 …)', ['t1' => $like, 't2' => $like, …]]`, where `$like = self::like(mb_substr(trim($text), 0, 200))`. Column names are code constants, never user input.

- [ ] **Step 1:** Write the failing test `testSearchHelper` in `tests/cases/100_table_filters.php`. Assert:
  - `Validator::search(['a','b'], '  ')` equals `['', []]`
  - `Validator::search(['a','b'], '50%')` equals `['(a LIKE :t1 OR b LIKE :t2)', ['t1' => '%50\\%%', 't2' => '%50\\%%']]`
  - a 300-character input binds a value with 200 characters between the `%`.
- [ ] **Step 2:** Run it. Expected: FAIL, `Validator::search` undefined.
- [ ] **Step 3:** Implement `Validator::search` next to `like()`.
- [ ] **Step 4:** Replace each of the five blocks with one call. Where the caller builds `$w[]` and `$b`, use `[$c, $p] = Validator::search([...], $text); if ($c) { $w[] = $c; $b += $p; }`. `Piwigo` and `MediaFill` build a string, so use `$w .= ' AND ' . $c`. Keep each caller's existing column list.
- [ ] **Step 5:** Run the PHP suite. Expected: all pass, including the existing media, Piwigo, audit and 404 search tests.
- [ ] **Step 6:** Commit `refactor: one search helper for the five LIKE filters`.

### Task 4: One list of bulk actions

**Recommended (small):** keep both lists and pin them together.

**Files:**
- Test: `tests/cases/100_table_filters.php`

- [ ] **Step 1:** Add `testBulkActionsMatchApp`. Read `public/assets/js/app.js`, take the `const BULK_ACTIONS = [...]` literal, extract each `['key', 'label']` pair with `preg_match_all("/\['(\w+)', '([^']+)'\]/", …)`, and assert the result equals `SiteBulk::ACTIONS` (same keys, labels and order).
- [ ] **Step 2:** Run it. Expected: PASS today. Mutate one label in `app.js`, see it FAIL, and revert.
- [ ] **Step 3:** Commit `test: the bulk action list in app.js must match SiteBulk::ACTIONS`.

**Alternative (removes the duplicate):** serve `bulk_actions` from `GET /api/sites` and delete `BULK_ACTIONS` from `app.js`. It touches the jsdom render tests, which build the toolbar with no server data. Do it only if you want one place.

### Task 5: Delete the old reports

**Files:**
- Delete: `docs/history/` (5 files), `docs/audit/` (2 files)
- Modify: `docs/remediation/REMEDIATION_REPORT.md:3,5,71-77,190`

- [ ] **Step 1:** `grep -rn "docs/history\|docs/audit" README.md bin docs core public tests config`. Expected: only `docs/remediation/REMEDIATION_REPORT.md` (plus the folders themselves). Do not touch `bin/check-ledger.sh` or the `docs/remediation/` files.
- [ ] **Step 2:** `git rm -r docs/history docs/audit`.
- [ ] **Step 3:** In `REMEDIATION_REPORT.md`, add one line under the header: "The baseline audit and the old reports named below were removed from the tree on 2026-12-07; they remain in git history." Leave the table rows as the record.
- [ ] **Step 4:** Run `bin/check-ledger.sh` if it runs on its own, then the PHP suite. Expected: pass.
- [ ] **Step 5:** Commit `docs: remove the stale audit and history reports (still in git history)`.

### Task 6 (spike): One toolbar builder for client and server lists

**Files:**
- Modify: `public/assets/js/tables.js`, `public/assets/js/app.js` (`remoteBar`, around line 2440)
- Test: `tests/js/tables.test.js`

**Interfaces:**
- Produces (only if the spike passes): `SWTables.toolbar({placeholder, sorts, onQuery(text), onSort(key, dir), csv})` returns the toolbar element. The client mode and `remoteBar` both call it. Neither one's count text or saved-views hook changes.

- [ ] **Step 1:** Spike. List the DOM each of the two builders creates (search box, sort select, direction button, count, CSV) and diff them. Write the number of lines a shared builder would remove at the top of this task.
- [ ] **Step 2:** If the cut is under 40 lines, or the two differ in more than their callbacks, stop. Mark this task "skipped: not worth it" with the numbers and go to Task 7.
- [ ] **Step 3:** Otherwise write one failing `tables.test.js` test that builds the toolbar with a stub `onQuery` and asserts typing calls it once and the count text settles (no observer loop).
- [ ] **Step 4:** Move the shared construction into `SWTables.toolbar`, switch both callers, and keep the count-text guard (`if (cnt.textContent !== msg)`).
- [ ] **Step 5:** `cd tests/js && node --test` (expected 169 pass or more, no hang), then `tests/browser/run.sh`. Expected: 26 of 26.
- [ ] **Step 6:** Commit `refactor: one toolbar builder for client and server lists`.

### Task 7: Verify and ship

- [ ] **Step 1:** Run all three suites. Expected: PHP, JS and browser all green.
- [ ] **Step 2:** Push, then run `scratchpad/deploy.sh > /tmp/dep.out 2>&1; grep -c "workers restarted" /tmp/dep.out`. Expected: 1.
- [ ] **Step 3:** On prod through Playwright (never sign out): open Alerts, 404 Log, Audit, Image SEO and the Sites bulk action list. Search and sort each, and export one CSV. Expected: results and the option list are the same as before.
- [ ] **Step 4:** Update `project-sitewright-todo.md`: remove the "Not yet covered by server-side sort" line, which is now done.

---

**Net:** about -80 lines of code and 7 deleted doc files. Tasks 1, 2, 3, 5 are mechanical. Tasks 4 and 6 hold the only judgment calls.
