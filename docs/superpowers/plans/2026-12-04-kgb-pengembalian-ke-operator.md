# KGB Return to Operator Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Allow the active Kasubag Umum or Kepala Kantor verifier to return a KGB directly to Operator for correction, then restart the full verification sequence.

**Architecture:** Add a dedicated authenticated POST action, guarded by the caller's mapped role and the KGB's active stage. In one transaction, return the active stage to `operator`, preserve the SK data and `proses` status, add a reasoned `KgbLog`, and notify the Operator and applicant through existing helpers. Expose the action only to the current Kasubag or Kepala in the KGB detail view.

**Tech Stack:** Laravel 8.75, Eloquent, Blade, Laravel Notifications, PHPUnit.

**Spec:** `docs/superpowers/specs/2026-12-04-kgb-pengembalian-ke-operator-design.md`

## Global Constraints

- Aksi pengembalian hanya tersedia bagi verifikator yang sedang mendapat giliran pada tahap Kasubag Umum atau Kepala Kantor.
- Pengembalian mengatur tahap aktif menjadi `operator` dan mempertahankan status `proses`.
- Data SK yang sudah diisi tetap tersimpan agar Operator dapat memperbaikinya; belum ada perubahan gaji karena perubahan gaji hanya diterapkan pada persetujuan final.
- Alasan pengembalian wajib diisi, disimpan pada `KgbLog`, dan dikirim bersama notifikasi kepada Operator serta pemohon.
- Riwayat persetujuan/pengembalian tidak dihapus. Pengajuan ulang berjalan melalui ketiga tahap dari awal.
- Tidak ada perubahan pada pembatalan KGB yang sudah selesai, role mapping, atau skema database. Implementasi memakai log dan notifikasi yang sudah tersedia.
- Jangan mengubah role mapping yang sedang ada. Saat rencana ini ditulis, mapping lokal adalah Operator `3`, Kasubag Umum `1`, dan Kepala Kantor `2`; tes fitur baru harus mengikuti mapping tersebut.

## Review Focus

- Operator, pemohon, atau pengguna lain tidak boleh mengembalikan KGB; uji permintaan yang tidak berwenang dan pastikan tahap tidak berubah.
- Verifikator Kasubag/Kepala tidak boleh mengembalikan KGB yang sedang berada pada tahap lain; uji ketidakcocokan tahap.
- Alasan kosong harus ditolak tanpa perubahan status atau tahap; uji validasi.
- Pengembalian tidak boleh menghapus isian SK atau mengubah gaji/riwayat gaji; uji seluruh nilai sebelum dan sesudah.
- Notifikasi dan log harus ditujukan ke pihak yang benar dan mencantumkan alasan; uji penerima dan data audit.

---

### Task 1: Returning KGB to Operator

**Files:**
- Modify: `app/Http/Controllers/KgbPengurusanController.php`
- Modify: `routes/web.php`
- Modify: `resources/views/kgb/show.blade.php`
- Test: `tests/Feature/KgbVerificationWorkflowTest.php`

**Interfaces:**
- Add `POST /kgb/{id}/kembalikan-ke-operator`, route name `kgb.kembalikan-ke-operator`.
- Add controller action `kembalikanKeOperator(Request $request, $id)`; validate required string input `alasan` with a maximum length of 1000.
- Add view flag `$canReturnToOperator`, true only when the authenticated verifier is the current Kasubag or Kepala and the record is active (`pending` or `proses`) at that verifier's stage.
- Use existing `assertVerifierStage`, `notifyVerifier('operator', ...)`, and `notifyApplicant(...)`; log the reason with activity `pengembalian_ke_operator`.

- [x] **Step 1: Write focused failing tests**

Add tests proving:
- `test_kasubag_can_return_kgb_directly_to_operator_with_reason_and_notifications`: a current Kasubag (Pegawai ID `1` under the current local mapping) return sets `tahap_verifikasi` to `operator`, keeps `status` as `proses`, records the reason, and notifies the mapped Operator and applicant.
- `test_head_can_return_kgb_directly_to_operator_with_reason_and_notifications`: a current Head return has the same behavior and notifies the same parties.
- `test_only_the_current_kasubag_or_head_can_return_kgb_to_operator`: Operator and a verifier whose role does not match the record's active stage receive 403 and do not alter the record.
- `test_return_to_operator_requires_a_reason`: a missing reason fails validation and leaves the stage unchanged.
- `test_returned_kgb_can_be_resubmitted_by_operator`: after return, Operator can use the existing `kgb.proses` action and the record advances to `kasubag_umum`.
- Assert that existing SK fields, employee salary, and salary history remain unchanged by the return.

- [x] **Step 2: Run the focused tests and confirm they fail**

Run: `php artisan test --filter=KgbVerificationWorkflowTest`
Expected: FAIL because the return route/action and view action do not exist yet. Tests use the suite's SQLite in-memory schema; do not run migrations against the user's database.

- [x] **Step 3: Implement the authorized return action**

Register the POST route and implement `kembalikanKeOperator(Request $request, $id)` in `KgbPengurusanController`. Resolve the authenticated verifier, allow only `kasubag_umum` or `kepala_kantor`, lock the record inside a transaction, and re-check that the caller owns its active stage. Set `tahap_verifikasi` to `operator` and `status` to `proses`; leave SK and employee salary fields untouched. Create a `KgbLog` entry with activity `pengembalian_ke_operator` and the supplied reason, then notify the Operator and applicant using the existing helpers.

- [x] **Step 4: Expose the action on the detail page**

Compute `$canReturnToOperator` in `show()` only for the current Kasubag/Kepala stage on a record in `pending` or `proses`. In `resources/views/kgb/show.blade.php`, render a separate `Kembalikan ke Operator` POST form only when that flag is true, with a required `alasan` field. Keep the existing final `Batal Proses` action distinct.

- [x] **Step 5: Run tests and route checks**

Run the new return tests in `KgbVerificationWorkflowTest` by their test names.
Expected: PASS, including role/stage authorization, required reason, retained SK/salary data, notifications, and resubmission through Operator. Also run the complete `KgbVerificationWorkflowTest` filter and report any pre-existing failures caused by existing tests assuming Kasubag Pegawai ID `14`; do not change the user's local role mapping or unrelated tests to mask them.

Run: `php artisan route:list --name=kgb`
Expected: the new `kgb.kembalikan-ke-operator` POST route is listed.

Run: `git diff --check`
Expected: no whitespace errors.
