# Monthly KGB Operator Queue Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Ensure KGB workflows created by the monthly command appear in the operator dashboard queue.

**Architecture:** Set the existing `tahap_verifikasi` field to `operator` when the command creates a new pending workflow. Add a feature test that runs the command and verifies the matching operator sees that workflow on the dashboard.

**Tech Stack:** PHP 7.3/8.x, Laravel 8, PHPUnit.

**Spec:** `docs/superpowers/specs/2026-12-08-monthly-kgb-operator-queue-design.md`

## Global Constraints

- Save `status = pending` and `tahap_verifikasi = operator` for new monthly-command workflows.
- Do not change employee selection, verification transitions, or dashboard rendering.
- No migration is needed because `tahap_verifikasi` already exists.

## Review Focus

- A new workflow is visible to an authenticated operator whose NIP matches the operator's `Pegawai` record.
- Existing verifier-stage filtering remains unchanged for other stages.
- Re-running the monthly command keeps its existing duplicate behavior.

---

### Task 1: Put Monthly KGB Workflows in the Operator Queue

**Files:**
- Modify: `app/Console/Commands/CheckKgbBulanan.php`
- Modify: `tests/Feature/KgbVerificationWorkflowTest.php`

**Interfaces:**
- Consumes: Existing `kgb:check-bulanan --bulan=12 --tahun=2026` command and `GET kgb.index` dashboard.
- Produces: Newly created KGB workflow rows with `tahap_verifikasi = operator`.

- [ ] **Step 1: Write a failing dashboard regression test**

Add `test_monthly_kgb_check_places_new_workflow_in_operator_queue`. Use the monthly KGB fixture with an operator account whose NIP matches operator `Pegawai` ID 1. Run the command, then request `route('kgb.index')` as that operator. Assert the response includes the applicant name and “Menunggu Verifikasi Operator”.

- [ ] **Step 2: Run the test and confirm it fails**

Run: `.\vendor\bin\phpunit.bat tests\Feature\KgbVerificationWorkflowTest.php --filter=test_monthly_kgb_check_places_new_workflow_in_operator_queue`

Expected: FAIL because the generated workflow has a null verification stage and is excluded from the operator queue query.

- [ ] **Step 3: Set the initial verification stage**

Add `'tahap_verifikasi' => 'operator'` to the new `KgbPengurusan::create` attributes in `app/Console/Commands/CheckKgbBulanan.php`.

- [ ] **Step 4: Run the new test and the monthly-command tests**

Run: `.\vendor\bin\phpunit.bat tests\Feature\KgbVerificationWorkflowTest.php --filter=test_monthly_kgb_check`

Expected: PASS for the dashboard regression and all monthly-command tests.
