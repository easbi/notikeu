# KGB Individual Notifications Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Notify each employee whose new monthly KGB workflow is created through WhatsApp and the Morin in-app inbox, while keeping the operator summary.

**Architecture:** Extend `CheckKgbBulanan` to notify the applicant after the KGB database transaction commits. Reuse `SendNotification` for queued WhatsApp and `KgbVerificationNotification` for the database inbox, finding the applicant account by NIP. Send the operator summary only for newly created workflows and list those same employees.

**Tech Stack:** PHP 7.3/8.x, Laravel 8, Laravel Notifications and Queue, PHPUnit.

**Spec:** `docs/superpowers/specs/2026-12-08-kgb-notification-design.md`

## Global Constraints

- Use the existing WhatsApp queue job and in-app KGB notification; add no dependencies or notification channels.
- Send applicant notifications only after a new KGB workflow is successfully created; do not send for `--dry-run`, skipped workflows, or failed creation.
- Notify through WhatsApp to `Pegawai.no_hp` and through the in-app inbox to the `User` whose NIP matches.
- Log a warning for a missing WhatsApp number or matching account, and continue the other channel and command.
- Use the requested message, correcting “memneuhi” to “memenuhi”.
- Keep the operator summary, and make its names and count match newly created workflows.

## Review Focus

- A matching applicant receives the exact message in both channels, with the in-app notification linked to the new KGB record.
- A missing applicant account does not block WhatsApp delivery or command completion.
- A missing applicant phone number does not block in-app delivery or command completion.
- A dry run and a repeated run for an existing workflow do not send applicant notifications.
- In a mixed run, the operator summary lists only newly created workflows, not skipped candidates.

---

### Task 1: Notify Newly Created KGB Applicants

**Files:**
- Modify: `app/Console/Commands/CheckKgbBulanan.php`
- Modify: `tests/Feature/KgbVerificationWorkflowTest.php`

**Interfaces:**
- Consumes: `App\Jobs\SendNotification` with `message`, `no_hp`, and `id` details; `App\Notifications\KgbVerificationNotification(int $kgbId, string $nama, string $nip, ?string $stage, string $message)`.
- Produces: No new public interfaces. The command dispatches both applicant notifications after the transaction commits and retains the existing operator summary.

- [ ] **Step 1: Add a failing test for a new applicant workflow**

Add `test_monthly_kgb_check_notifies_new_applicant_over_whatsapp_and_in_app` to the existing KGB feature test. Seed an active applicant whose next KGB TMT is February 2027, both required history records, a matching `User` by NIP, and a distinct operator phone. Run `kgb:check-bulanan` with `--bulan=12` and `--tahun=2026`. Assert one new KGB workflow, an applicant `SendNotification` with the exact message and employee phone, an in-app notification containing the same message, applicant NIP and new KGB ID, and an operator summary job.

- [ ] **Step 2: Run the test and confirm it fails**

Run: `.\vendor\bin\phpunit tests\Feature\KgbVerificationWorkflowTest.php --filter=test_monthly_kgb_check_notifies_new_applicant_over_whatsapp_and_in_app`

Expected: FAIL because the command currently notifies only the operator.

- [ ] **Step 3: Add failing tests for delivery boundaries**

Add tests that assert:
- a second execution for an already-created workflow sends no applicant notifications;
- `--dry-run` sends no applicant notifications and creates no workflow;
- when the applicant account is missing, the WhatsApp job is still dispatched and a warning is logged;
- when the applicant phone is missing, the in-app notification is still stored and a warning is logged;
- when a candidate is skipped while another workflow is created, the operator summary names and count include only the newly created workflow.

- [ ] **Step 4: Run the boundary tests and confirm they fail**

Run: `.\vendor\bin\phpunit tests\Feature\KgbVerificationWorkflowTest.php --filter=test_monthly_kgb_check`

Expected: FAIL on applicant delivery and/or summary expectations not yet implemented.

- [ ] **Step 5: Implement post-commit applicant notifications**

In `CheckKgbBulanan`, retain the records successfully returned from `DB::transaction` and notify applicants only after the transaction completes. Queue WhatsApp to each successful applicant's non-empty `no_hp`; notify the `User` found by matching NIP with `KgbVerificationNotification`, using the new KGB ID, applicant name/NIP, a null verification stage, and the specified message. Log a channel-specific warning when a recipient is unavailable, without suppressing the other channel.

Build the operator summary from those successfully created applicants, keeping its count aligned with the listed names. Preserve the existing no-candidate, duplicate, error, and dry-run behavior.

- [ ] **Step 6: Run the focused feature tests**

Run: `.\vendor\bin\phpunit tests\Feature\KgbVerificationWorkflowTest.php`

Expected: PASS, including existing workflow tests and the new monthly-command notification tests.
