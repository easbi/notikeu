# KGB Dashboard History Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Show each applicant their KGB submissions and show all submissions in the history to Operator, Kasubag Umum, and Kepala verifiers.

**Architecture:** Populate the existing `riwayat` data in `KgbPengurusanController@index` for applicants and verifier roles. Keep the existing stage-filtered `onGoing` queue and render history through the current `kgb.index` view.

**Tech Stack:** Laravel, Eloquent, Blade, PHPUnit 9.

**Spec:** `docs/superpowers/specs/2026-12-17-kgb-dashboard-history-design.md`

## Global Constraints

- Applicant history includes their own submissions, including submissions that are not complete.
- Verifier history includes submissions for all employees.
- Active verification actions remain restricted to the verifier's assigned stage.
- Applicant `total_selesai` counts only completed submissions.
- Do not change verification flow, authorization for detail/actions, or history UI format.

## Review Focus

- An applicant's pending KGB must appear in history; another applicant's KGB must not. Test in Task 1.
- Each verifier role must see all employees' KGB history, not only completed entries. Test all configured verifier IDs in Task 1.
- Verifier histories must include non-completed submissions without adding them to another stage's action queue. Test the `riwayat` and `onGoing` view data independently in Task 1.
- A user with no matching Pegawai record must continue to receive an empty history without an error. Test in Task 1.
- Existing history row rendering must remain usable with pending records that may not have `tanggal_selesai`. Test the response in Task 1.

---

### Task 1: Populate applicant and verifier KGB history

**Files:**
- Modify: `app/Http/Controllers/KgbPengurusanController.php` (`index`)
- Test: `tests/Feature/KgbVerificationWorkflowTest.php`
- Existing view: `resources/views/kgb/index.blade.php` (no UI change expected)

**Interfaces:**
- Consumes: `KgbPengurusan::onGoing()`, `KgbPengurusan::selesai()`, `authenticatedPegawai()`, `verificationStageFor()`.
- Produces: `riwayat` collection passed to `kgb.index`; verifier `onGoing` remains filtered by `tahap_verifikasi`.

- [ ] **Step 1: Add failing feature tests**

Add `test_applicant_history_includes_own_pending_kgb_only`, asserting an applicant sees their pending KGB in `riwayat` and not another employee's KGB.

Add `test_each_verifier_sees_all_kgb_history_without_expanding_stage_queue`, exercising verifier Pegawai IDs `14` (Operator), `2` (Kasubag Umum), and `1` (Kepala). Assert each sees records from all employees in `riwayat`, while `onGoing` contains only records whose `tahap_verifikasi` matches that verifier's stage.

Add `test_user_without_pegawai_has_empty_kgb_history`, asserting the returned `riwayat` is empty.

- [ ] **Step 2: Run the focused feature tests and verify they fail for the missing history**

Run: `vendor/bin/phpunit tests/Feature/KgbVerificationWorkflowTest.php --filter "history"`

Expected: the new history visibility assertions fail before the controller change.

- [ ] **Step 3: Populate `riwayat` in `KgbPengurusanController@index`**

For verifier users, query all `KgbPengurusan` records with `pegawai` and `diprosesOleh`, newest first. Keep the existing `onGoing` stage filter unchanged.

For regular users, query their KGB records regardless of status, with the existing relations and date ordering. Keep the no-Pegawai fallback as an empty collection.

- [ ] **Step 4: Run focused and existing workflow tests**

Run: `vendor/bin/phpunit tests/Feature/KgbVerificationWorkflowTest.php`

Expected: new history tests and existing KGB workflow tests pass; verifier queues remain stage-specific.
