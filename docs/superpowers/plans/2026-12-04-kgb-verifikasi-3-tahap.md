# KGB Three-Stage Verification Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Add sequential Operator, Kasubag Umum, and Kepala Kantor verification to KGB and notify the next verifier or applicant.

**Architecture:** Keep `status` as `pending/proses/selesai` and add a nullable `tahap_verifikasi` column for the active stage. Resolve the logged-in `User` to `Pegawai` by matching NIP; assign verifier stages using Pegawai IDs 3, 14, and 2. Record transitions in `KgbLog`, deliver Laravel database notifications to the next verifier and applicant, and dispatch the existing WhatsApp job to the applicant after final approval.

**Tech Stack:** Laravel 8.75, Eloquent, Blade, Laravel Notifications, existing `SendNotification` queue job, PHPUnit.

**Spec:** `docs/superpowers/specs/2026-12-04-kgb-verifikasi-3-tahap-design.md`

## Global Constraints

- Peran verifikator ditetapkan tetap berdasarkan `Pegawai.id`: Operator `3`, Kasubag Umum `14`, dan Kepala Kantor `2`.
- Akun pemohon untuk notifikasi database dicari melalui NIP `User` yang cocok dengan NIP `Pegawai`.
- Database legacy sudah memiliki `users.nip`, tetapi migration Laravel saat ini belum mendefinisikannya; migration tambahan perlu menyediakan kolom tersebut pada instalasi baru tanpa menduplikasi kolom pada database legacy.
- Kasubag Umum dan Kepala Kantor hanya melihat antrean tahap masing-masing dan memverifikasi.
- Perubahan data gaji dan status selesai baru diterapkan setelah disetujui Operator, Kasubag Umum, dan Kepala Kantor.
- Setiap tahap mencatat pelaku dan waktu di `KgbLog`; antrean tahap aktif disimpan pada kolom baru di pengurusan KGB.
- Notifikasi database ditampilkan di aplikasi dan dikirim kepada verifikator berikutnya; setelah persetujuan Kepala Kantor, pemohon menerima notifikasi database dan WhatsApp.
- Di luar cakupan: pengelolaan role melalui UI, alur penolakan/pengembalian, dan perubahan perilaku KGB di luar proses verifikasi.
- Queue Laravel saat ini memakai driver `sync`; notifikasi mengikuti konfigurasi deployment. Pengiriman asynchronous membutuhkan driver queue dan worker aktif.

## Review Focus

- User dengan NIP yang tidak cocok ke Pegawai tidak boleh mendapat antrean verifikasi — test autentikasi/otorisasi menolak akses.
- Peran yang benar tetapi tahap belum menjadi giliran tidak boleh melihat antrean atau memverifikasi — test setiap transisi dengan role di luar giliran.
- Persetujuan berulang atau bersamaan tidak boleh melompati tahap atau menerapkan perubahan dua kali — test transisi akhir berulang dan status lama.
- Persetujuan Kepala Kantor tidak boleh menyelesaikan KGB bila penyimpanan data SK atau pembaruan pegawai gagal — test transaksi akhir gagal tanpa perubahan parsial.
- Pemohon tanpa akun User yang cocok melalui NIP atau tanpa nomor telepon tidak boleh menyebabkan notifikasi terkirim ke penerima yang salah — test penerima berdasarkan NIP dan perilaku nomor telepon kosong.

---

### Task 1: Persisting Verification Stages and Audit Trail

**Files:**
- Create: `database/migrations/*_add_tahap_verifikasi_to_pengurusan_sk_kgb_table.php`
- Create: `database/migrations/*_add_nip_to_users_table.php`
- Modify: `app/Models/KgbPengurusan.php`
- Modify: `app/Models/User.php`
- Test: `tests/Feature/KgbVerificationWorkflowTest.php`

**Interfaces:**
- Stage values are `operator`, `kasubag_umum`, and `kepala_kantor`; `null` means no active verification stage.
- New and legacy unfinished KGB rows start at `operator`; legacy `selesai` rows have no active stage.
- Preserve `status` values `pending`, `proses`, and `selesai`.
- Fresh Laravel migrations provide nullable, indexed `users.nip`; existing legacy databases that already contain the column are left unchanged.

- [x] **Step 1: Write failing persistence tests**

Add tests that verify the migrations assign `operator` to unfinished rows, leave completed rows with a null stage, and that KGB records expose the active stage while preserving the existing status label. Use test-only schema setup for the legacy `pegawai` table required by current KGB foreign keys; do not add a duplicate production `pegawai` table migration.

- [x] **Step 2: Run the focused tests and confirm they fail**

Run: `php artisan test --filter=KgbVerificationWorkflowTest`
Expected: FAIL because the stage column and behavior do not exist yet.

- [x] **Step 3: Add the stage migration and model support**

Add nullable `tahap_verifikasi` with allowed values `operator`, `kasubag_umum`, and `kepala_kantor`; backfill existing `status != selesai` to `operator` and completed rows to `null`. Add a guarded migration for nullable/indexed `users.nip` so clean installs support the existing User-to-Pegawai NIP lookup while legacy databases that already have that column remain compatible. Add `nip` to the User model's fillable fields for test and application account setup. Keep existing status scopes and labels unchanged.

- [x] **Step 4: Run the focused tests**

Run: `php artisan test --filter=KgbVerificationWorkflowTest`
Expected: PASS.

### Task 2: Enforcing Sequential Verification and Final KGB Application

**Files:**
- Modify: `app/Http/Controllers/KgbPengurusanController.php`
- Modify: `routes/web.php`
- Modify: `resources/views/kgb/index.blade.php`
- Modify: `resources/views/kgb/proses.blade.php`
- Modify: `resources/views/kgb/show.blade.php`
- Test: `tests/Feature/KgbVerificationWorkflowTest.php`

**Interfaces:**
- Current authenticated `User` resolves to `Pegawai` by matching NIP.
- Verifier map: `operator => Pegawai.id 3`, `kasubag_umum => Pegawai.id 14`, `kepala_kantor => Pegawai.id 2`.
- The existing `POST kgb.proses` saves the Operator-reviewed SK fields and advances to `kasubag_umum`; it no longer updates Pegawai salary or marks the KGB complete.
- Add `POST /kgb/{id}/verifikasi` (`kgb.verifikasi`) for Kasubag Umum and Kepala Kantor; reject callers who are not the current stage's assigned Pegawai.
- The final transition to `selesai` applies the stored SK and salary changes, sets `tanggal_selesai` and `diproses_oleh`, and clears `tahap_verifikasi`, atomically with the final log.
- The KGB index shows only the current verifier's pending-stage queue; applicants see only their own completed history, and direct detail/document access is scoped to the current stage, applicant, or a verifier's own audit log.

- [x] **Step 1: Add failing stage authorization and transition tests**

Test that only Pegawai 3 can process the Operator stage; that processing saves SK fields without changing the employee's salary or KGB status; that only Pegawai 14 can advance `kasubag_umum` to `kepala_kantor`; that only Pegawai 2 can complete the final stage; and that out-of-order and repeated POST requests do not advance or reapply the KGB.

- [x] **Step 2: Run the focused tests and confirm they fail**

Run: `php artisan test --filter=KgbVerificationWorkflowTest`
Expected: FAIL because the sequential verifier endpoints and stage restrictions do not exist.

- [x] **Step 3: Implement stage-scoped KGB queries, authorization, and transitions**

Use the verifier map above after resolving the authenticated User by NIP. Keep every transition inside a database transaction and lock the KGB row before checking/updating its stage. Preserve existing SK validation and apply the existing salary/history updates only in the final transition.

- [x] **Step 4: Update routes and Blade actions**

Show the Operator's editable SK form only at the Operator stage and label its submit action `Verifikasi`. Show a read-only KGB detail and a `Verifikasi` POST action only to the assigned Kasubag Umum or Kepala Kantor at their current stage. Render only the authenticated verifier's waiting queue in the KGB list.

- [x] **Step 5: Run the focused tests**

Run: `php artisan test --filter=KgbVerificationWorkflowTest`
Expected: PASS, including rejection of out-of-order, unauthorized, and repeated approvals.

### Task 3: Sending and Displaying Verification Notifications

**Files:**
- Create: `app/Notifications/KgbVerificationNotification.php`
- Create: `database/migrations/*_create_notifications_table.php`
- Create: `app/Http/Controllers/NotificationController.php`
- Modify: `app/Http/Controllers/KgbPengurusanController.php`
- Modify: `routes/web.php`
- Modify: `resources/views/template.blade.php`
- Create: `resources/views/notifications/index.blade.php`
- Modify: `app/Jobs/SendNotification.php` only if needed to surface WhatsApp delivery failures
- Test: `tests/Feature/KgbVerificationWorkflowTest.php`

**Interfaces:**
- Database notifications identify the KGB record, current stage, and destination URL.
- On the Operator-to-Kasubag transition, notify the User whose NIP matches Pegawai 14; on the Kasubag-to-Kepala transition, notify the User whose NIP matches Pegawai 2.
- On final approval, notify the User whose NIP matches the KGB applicant's Pegawai NIP, then dispatch `App\Jobs\SendNotification` to that Pegawai's `no_hp`.
- Store database notifications in the same transaction as each stage transition; dispatch WhatsApp only after final approval commits. Log missing recipient accounts or phone numbers without substituting a recipient.
- Display the authenticated User's unread database notifications in the application navbar; mark a notification read only through an authenticated, owner-scoped endpoint.

- [x] **Step 1: Add failing notification tests**

Assert that the next verifier receives a database notification at each intermediate transition, the applicant receives it only at final approval, and WhatsApp dispatch occurs only after final approval to the applicant's `no_hp`. Assert that the inbox is user-scoped and a notification cannot be marked read by another User.

- [x] **Step 2: Run the focused tests and confirm they fail**

Run: `php artisan test --filter=KgbVerificationWorkflowTest`
Expected: FAIL because notifications, inbox rendering, and the read endpoint do not exist.

- [x] **Step 3: Implement database notification delivery and navbar inbox**

Add the Laravel notifications table migration and notification class. Persist notifications atomically with the successful stage transition, using the exact NIP matching rules above. Add an owner-scoped inbox and mark-read route, then render the unread count in `template.blade.php`.

- [x] **Step 4: Dispatch the applicant WhatsApp notification after final approval**

Reuse `SendNotification` with the applicant Pegawai's phone number and a KGB completion message after the database transaction has committed; log an explicit warning when the applicant has no phone number.

- [x] **Step 5: Run the focused tests and available verification**

Run: `php artisan test --filter=KgbVerificationWorkflowTest`
Expected: PASS, covering recipient selection, stage events, WhatsApp dispatch timing, and notification ownership. Also run `php artisan route:list --name=kgb` and confirm the new verifier and notification-read routes are registered.
