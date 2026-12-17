<?php

namespace Tests\Feature;

use App\Models\KgbPengurusan;
use App\Models\KgbLog;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class KgbVerificationWorkflowTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
        ]);
        DB::purge('sqlite');

        Schema::connection('sqlite')->create('users', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('name')->nullable();
            $table->string('fullname')->nullable();
            $table->string('email')->nullable();
            $table->string('password')->nullable();
            $table->timestamps();
        });

        Schema::connection('sqlite')->create('pegawai', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('fullname')->nullable();
            $table->string('nip', 18)->nullable();
            $table->string('no_hp')->nullable();
            $table->string('email')->nullable();
            $table->string('organisasi')->nullable();
            $table->string('kode_instansi')->nullable();
            $table->string('unit_kerja')->nullable();
            $table->string('jabatan')->nullable();
            $table->string('golongan')->nullable();
            $table->string('pangkat')->nullable();
            $table->date('tmt_pangkat_terakhir')->nullable();
            $table->date('tmt_kgb_terakhir')->nullable();
            $table->date('tmt_gaji_terakhir')->nullable();
            $table->decimal('gaji_pokok_saat_ini', 15, 2)->nullable();
            $table->boolean('status_aktif')->default(true);
            $table->timestamps();
        });

        $this->runMigrationIfPresent('*_create_pengurusan_sk_kgb_table.php');
        $this->runMigrationIfPresent('*_create_log_kgb_table.php');
        $this->runMigrationIfPresent('*_create_riwayat_gaji_table.php');
        $this->runMigrationIfPresent('*_create_riwayat_pangkat_table.php');
        $this->runMigrationIfPresent('*_create_ref_gaji_pokok_table.php');

        if (count(glob(database_path('migrations/*_create_notifications_table.php'))) === 1) {
            $this->runMigrationIfPresent('*_create_notifications_table.php');
        } else {
            Schema::connection('sqlite')->create('notifications', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->string('type');
                $table->morphs('notifiable');
                $table->text('data');
                $table->timestamp('read_at')->nullable();
                $table->timestamps();
            });
        }
    }

    public function test_sidebar_shows_kgb_link_after_pegawai()
    {
        $user = User::create([
            'name' => 'Sidebar user',
            'email' => 'sidebar@example.test',
            'password' => 'hashed-password',
        ]);

        $this->actingAs($user)
            ->view('template')
            ->assertSeeInOrder([
                'Tabel Pegawai',
                route('kgb.index'),
                'KGB',
            ], false);
    }

    public function test_notifications_migration_creates_the_database_notification_schema()
    {
        Schema::connection('sqlite')->drop('notifications');
        $this->runMigrationIfPresent('*_create_notifications_table.php');

        $this->assertTrue(Schema::connection('sqlite')->hasTable('notifications'));
        $this->assertTrue(Schema::connection('sqlite')->hasColumns('notifications', [
            'id', 'type', 'notifiable_id', 'notifiable_type', 'data', 'read_at',
        ]));
    }

    public function test_notification_inbox_only_shows_notifications_for_the_authenticated_user()
    {
        $user = User::create([
            'name' => 'Inbox user',
            'email' => 'inbox@example.test',
            'password' => 'hashed-password',
        ]);
        $otherUser = User::create([
            'name' => 'Other user',
            'email' => 'other@example.test',
            'password' => 'hashed-password',
        ]);
        $this->insertNotification($user, 'For this user');
        $this->insertNotification($otherUser, 'For another user');

        $this->actingAs($user)
            ->get(route('notifications.index'))
            ->assertOk()
            ->assertSee('For this user')
            ->assertDontSee('For another user');
    }

    public function test_user_can_mark_own_notification_read_but_not_another_users()
    {
        $user = User::create([
            'name' => 'Inbox user',
            'email' => 'inbox@example.test',
            'password' => 'hashed-password',
        ]);
        $otherUser = User::create([
            'name' => 'Other user',
            'email' => 'other@example.test',
            'password' => 'hashed-password',
        ]);
        $notificationId = $this->insertNotification($user, 'Read this');

        $this->actingAs($user)
            ->post(route('notifications.read', $notificationId))
            ->assertRedirect(route('notifications.index'));

        $this->assertNotNull(DB::table('notifications')->where('id', $notificationId)->value('read_at'));

        $this->actingAs($otherUser)
            ->post(route('notifications.read', $notificationId))
            ->assertNotFound();
    }

    public function test_user_nip_is_available_in_a_fresh_schema()
    {
        $this->runMigrationIfPresent('*_add_nip_to_users_table.php');

        $this->assertTrue(Schema::connection('sqlite')->hasColumn('users', 'nip'));

        DB::table('users')->insert([
            'email' => 'applicant@example.test',
            'password' => 'hashed-password',
            'nip' => null,
        ]);

        $this->assertNull(DB::table('users')->value('nip'));
    }

    public function test_monthly_kgb_check_notifies_new_applicant_over_whatsapp_and_in_app()
    {
        Queue::fake();
        $fixture = $this->createMonthlyKgbApplicantFixture();

        $exitCode = \Illuminate\Support\Facades\Artisan::call('kgb:check-bulanan', [
            '--bulan' => 12,
            '--tahun' => 2026,
        ]);

        $this->assertSame(0, $exitCode);
        $commandOutput = \Illuminate\Support\Facades\Artisan::output();
        $this->assertStringContainsString(
            'Ditemukan 1 pegawai',
            $commandOutput
        );
        $this->assertSame(1, DB::table('pengurusan_sk_kgb')
            ->where('pegawai_id', 50)
            ->whereDate('tmt_kgb_baru', '2027-02-01')
            ->count(), $commandOutput);

        $message = "Pemberitahuan Kenaikan Gaji Berkala (KGB) - Morin App\n\n"
            . "Sistem Morin mendeteksi bahwasanya kamu sudah memenuhi masa periode untuk KGB. "
            . "silahkan hubungi tim administrasi keuangan mengenai hal ini. Terima Kasih\n\n"
            . "Morin - Always Reminder";

        $jobs = Queue::pushed(\App\Jobs\SendNotification::class);
        $applicantJob = $jobs->first(function ($job) use ($fixture) {
            return $job->details['no_hp'] === $fixture['phone'];
        });

        $this->assertNotNull($applicantJob, 'A WhatsApp notification should be queued for the applicant.');
        $this->assertSame($message, $applicantJob->details['message']);

        $notification = DB::table('notifications')
            ->where('notifiable_type', User::class)
            ->where('notifiable_id', $fixture['user']->id)
            ->first();

        $this->assertNotNull($notification, 'An in-app notification should be stored for the applicant.');
        $notificationData = json_decode($notification->data, true);
        $this->assertSame($message, $notificationData['message']);
        $this->assertSame($fixture['nip'], $notificationData['nip']);
        $this->assertSame(
            route('kgb.show', $notificationData['kgb_id']),
            $notificationData['url']
        );

        $operatorJob = $jobs->first(function ($job) use ($fixture) {
            return $job->details['no_hp'] === $fixture['operator_phone'];
        });
        $this->assertNotNull($operatorJob, 'The operator summary should still be queued.');
    }

    public function test_monthly_kgb_check_does_not_repeat_applicant_notifications_for_an_existing_workflow()
    {
        Queue::fake();
        $fixture = $this->createMonthlyKgbApplicantFixture();

        $this->runMonthlyKgbCheck();
        $this->runMonthlyKgbCheck();

        $applicantJobs = Queue::pushed(\App\Jobs\SendNotification::class)
            ->filter(function ($job) use ($fixture) {
                return $job->details['no_hp'] === $fixture['phone'];
            });

        $this->assertCount(1, $applicantJobs);
        $this->assertSame(1, DB::table('notifications')
            ->where('notifiable_type', User::class)
            ->where('notifiable_id', $fixture['user']->id)
            ->count());
    }

    public function test_monthly_kgb_check_dry_run_does_not_notify_or_create_a_workflow()
    {
        Queue::fake();
        $this->createMonthlyKgbApplicantFixture();

        $this->runMonthlyKgbCheck(true);

        $this->assertSame(0, DB::table('pengurusan_sk_kgb')->count());
        $this->assertSame(0, DB::table('notifications')->count());
        $this->assertCount(0, Queue::pushed(\App\Jobs\SendNotification::class));
    }

    public function test_monthly_kgb_check_sends_whatsapp_when_applicant_account_is_missing()
    {
        Queue::fake();
        $fixture = $this->createMonthlyKgbApplicantFixture('082222222222', false);
        $this->expectKgbLogWarnings(1);

        $this->assertSame(0, $this->runMonthlyKgbCheck());

        $applicantJob = Queue::pushed(\App\Jobs\SendNotification::class)->first(function ($job) use ($fixture) {
            return $job->details['no_hp'] === $fixture['phone'];
        });
        $this->assertNotNull($applicantJob);
        $this->assertSame(0, DB::table('notifications')->count());
    }

    public function test_monthly_kgb_check_stores_in_app_notification_when_applicant_phone_is_missing()
    {
        Queue::fake();
        $fixture = $this->createMonthlyKgbApplicantFixture(null);
        $this->expectKgbLogWarnings(1);

        $this->assertSame(0, $this->runMonthlyKgbCheck());

        $this->assertSame(1, DB::table('notifications')
            ->where('notifiable_type', User::class)
            ->where('notifiable_id', $fixture['user']->id)
            ->count());
        $jobs = Queue::pushed(\App\Jobs\SendNotification::class);
        $this->assertSame(1, $jobs->count());
        $this->assertSame($fixture['operator_phone'], $jobs->first()->details['no_hp']);
    }

    public function test_monthly_kgb_operator_summary_lists_only_newly_created_workflows()
    {
        Queue::fake();
        $fixture = $this->createMonthlyKgbApplicantFixture();
        $this->createPegawai(51, '123456782019020002', 'Candidate without history', 3500000);
        DB::table('pegawai')->where('id', 51)->update([
            'tmt_kgb_terakhir' => '2025-02-01',
            'tmt_gaji_terakhir' => '2025-02-01',
        ]);

        $this->runMonthlyKgbCheck();

        $operatorJob = Queue::pushed(\App\Jobs\SendNotification::class)->first(function ($job) use ($fixture) {
            return $job->details['no_hp'] === $fixture['operator_phone'];
        });
        $this->assertNotNull($operatorJob);
        $this->assertStringContainsString('Terdapat *1 pegawai*', $operatorJob->details['message']);
        $this->assertStringContainsString('KGB applicant', $operatorJob->details['message']);
        $this->assertStringNotContainsString('Candidate without history', $operatorJob->details['message']);
    }

    public function test_monthly_kgb_check_places_new_workflow_in_operator_queue()
    {
        $this->createMonthlyKgbApplicantFixture();
        $this->runMonthlyKgbCheck();

        $operator = User::where('nip', 'NIP-1')->firstOrFail();
        $this->actingAs($operator)
            ->get(route('kgb.index'))
            ->assertOk()
            ->assertSee('KGB applicant')
            ->assertSee('Menunggu Verifikasi Operator');
    }

    public function test_verification_stage_migration_backfills_open_and_completed_records()
    {
        foreach ([3, 14, 2] as $pegawaiId) {
            $this->createPegawai($pegawaiId, 'NIP-' . $pegawaiId, 'Pegawai ' . $pegawaiId, 3500000);
        }

        foreach ([3 => 'pending', 14 => 'proses', 2 => 'selesai'] as $pegawaiId => $status) {
            DB::table('pengurusan_sk_kgb')->insert(
                array_merge($this->kgbAttributes($pegawaiId), ['status' => $status])
            );
        }

        $this->runMigrationIfPresent('*_add_tahap_verifikasi_to_pengurusan_sk_kgb_table.php');

        $this->assertTrue(Schema::connection('sqlite')->hasColumn('pengurusan_sk_kgb', 'tahap_verifikasi'));
        $this->assertSame(
            ['operator', 'operator', null],
            DB::table('pengurusan_sk_kgb')->orderBy('id')->pluck('tahap_verifikasi')->all()
        );
    }

    public function test_kgb_model_can_mass_assign_verification_stage_without_changing_status_label()
    {
        $pengurusan = new KgbPengurusan();
        $pengurusan->fill([
            'status' => 'pending',
            'tahap_verifikasi' => 'operator',
        ]);

        $this->assertSame('operator', $pengurusan->tahap_verifikasi);
        $this->assertSame('Menunggu Proses', $pengurusan->status_label);
    }

    public function test_operator_submission_saves_sk_and_advances_without_applying_salary()
    {
        $operator = $this->createVerifier(3);
        $kasubag = $this->createVerifier(14);
        $this->createPegawai(50, 'NIP-50', 'Applicant for operator stage', 3500000);
        $kgbId = $this->createKgb(50, 'operator');

        $response = $this->actingAs($operator)->post(route('kgb.proses', $kgbId), $this->skInput());

        $response->assertRedirect(route('kgb.show', $kgbId));
        $this->assertDatabaseHas('pengurusan_sk_kgb', [
            'id' => $kgbId,
            'status' => 'proses',
            'tahap_verifikasi' => 'kasubag_umum',
            'nomor_sk' => 'SK-TEST-1',
        ]);
        $this->assertDatabaseHas('pegawai', [
            'id' => 50,
            'gaji_pokok_saat_ini' => 3500000,
        ]);
        $this->assertDatabaseMissing('riwayat_gaji', ['pegawai_id' => 50]);

        $notification = DB::table('notifications')->where('notifiable_id', $kasubag->id)->first();
        $this->assertNotNull($notification);
        $notificationData = json_decode($notification->data, true);
        $this->assertSame('kasubag_umum', $notificationData['tahap_verifikasi']);
        $this->assertSame(route('kgb.show', $kgbId), $notificationData['url']);
    }

    public function test_only_the_operator_can_submit_the_operator_stage()
    {
        $head = $this->createVerifier(2);
        $this->createPegawai(50, 'NIP-50', 'Applicant for operator stage', 3500000);
        $kgbId = $this->createKgb(50, 'operator');

        $response = $this->actingAs($head)->post(route('kgb.proses', $kgbId), $this->skInput());

        $response->assertForbidden();
        $this->assertDatabaseHas('pengurusan_sk_kgb', [
            'id' => $kgbId,
            'tahap_verifikasi' => 'operator',
        ]);
    }

    public function test_only_the_kasubag_can_advance_to_the_head_stage()
    {
        $operator = $this->createVerifier(3);
        $kasubag = $this->createVerifier(14);
        $head = $this->createVerifier(2);
        $this->createPegawai(50, 'NIP-50', 'Applicant for Kasubag stage', 3500000);
        $kgbId = $this->createKgb(50, 'kasubag_umum');

        $this->actingAs($operator)
            ->post(route('kgb.verifikasi', $kgbId))
            ->assertForbidden();

        $this->actingAs($kasubag)
            ->post(route('kgb.verifikasi', $kgbId))
            ->assertRedirect(route('kgb.show', $kgbId));

        $this->assertDatabaseHas('pengurusan_sk_kgb', [
            'id' => $kgbId,
            'status' => 'proses',
            'tahap_verifikasi' => 'kepala_kantor',
        ]);
        $this->assertDatabaseHas('notifications', [
            'notifiable_type' => User::class,
            'notifiable_id' => $head->id,
        ]);
    }

    public function test_head_approval_completes_the_kgb_once_and_applies_salary()
    {
        Queue::fake();
        $operator = $this->createVerifier(3);
        $kasubag = $this->createVerifier(14);
        $head = $this->createVerifier(2);
        $this->createPegawai(50, 'NIP-50', 'Applicant for head stage', 3500000);
        $applicant = User::create([
            'name' => 'Applicant',
            'email' => 'applicant@example.test',
            'password' => 'hashed-password',
            'nip' => 'NIP-50',
        ]);
        $kgbId = $this->createKgb(50, 'operator');

        $this->actingAs($operator)
            ->post(route('kgb.proses', $kgbId), $this->skInput())
            ->assertRedirect(route('kgb.show', $kgbId));
        $this->actingAs($kasubag)
            ->post(route('kgb.verifikasi', $kgbId))
            ->assertRedirect(route('kgb.show', $kgbId));
        Queue::assertNothingPushed();

        $this->actingAs($head)
            ->post(route('kgb.verifikasi', $kgbId))
            ->assertRedirect(route('kgb.show', $kgbId));

        $this->assertDatabaseHas('pengurusan_sk_kgb', [
            'id' => $kgbId,
            'status' => 'selesai',
            'tahap_verifikasi' => null,
        ]);
        $this->assertDatabaseHas('pegawai', [
            'id' => 50,
            'gaji_pokok_saat_ini' => 4000000,
        ]);
        $this->assertSame(1, DB::table('riwayat_gaji')->where('pegawai_id', 50)->count());
        $this->assertDatabaseHas('notifications', [
            'notifiable_type' => User::class,
            'notifiable_id' => $applicant->id,
        ]);
        Queue::assertPushed(\App\Jobs\SendNotification::class, function ($job) {
            return $job->details['no_hp'] === '081234567890';
        });

        $this->actingAs($head)
            ->post(route('kgb.verifikasi', $kgbId))
            ->assertForbidden();

        $this->assertSame(1, DB::table('riwayat_gaji')->where('pegawai_id', 50)->count());
    }

    public function test_operator_forward_broadcasts_whatsapp_to_all_parties()
    {
        Queue::fake();
        list($verifiers, $phones) = $this->createWhatsAppRecipients();
        $kgbId = $this->createKgb(50, 'operator');

        $this->actingAs($verifiers['operator'])
            ->post(route('kgb.proses', $kgbId), $this->skInput())
            ->assertRedirect(route('kgb.show', $kgbId));

        $this->assertWhatsAppBroadcast(
            $kgbId,
            $phones,
            'menunggu verifikasi Kasubag Umum',
            [$phones[0], $phones[1], $phones[3]]
        );
    }

    public function test_kasubag_forward_broadcasts_whatsapp_to_all_parties()
    {
        Queue::fake();
        list($verifiers, $phones) = $this->createWhatsAppRecipients();
        $kgbId = $this->createKgb(50, 'kasubag_umum');

        $this->actingAs($verifiers['kasubag_umum'])
            ->post(route('kgb.verifikasi', $kgbId))
            ->assertRedirect(route('kgb.show', $kgbId));

        $this->assertWhatsAppBroadcast(
            $kgbId,
            $phones,
            'menunggu verifikasi Kepala Kantor',
            [$phones[1], $phones[2], $phones[3]]
        );
    }

    public function test_head_approval_broadcasts_whatsapp_to_all_parties_once()
    {
        Queue::fake();
        list($verifiers, $phones) = $this->createWhatsAppRecipients();
        $kgbId = $this->createKgb(50, 'kepala_kantor');
        DB::table('pengurusan_sk_kgb')->where('id', $kgbId)->update([
            'nomor_sk' => 'SK-FINAL-1',
            'tanggal_sk' => '2025-12-04',
            'pejabat_penetap' => 'Kepala Kantor',
            'dasar_peraturan' => 'PP 5/2024',
        ]);

        $this->actingAs($verifiers['kepala_kantor'])
            ->post(route('kgb.verifikasi', $kgbId))
            ->assertRedirect(route('kgb.show', $kgbId));

        $this->assertWhatsAppBroadcast(
            $kgbId,
            $phones,
            'telah disetujui Kepala Kantor',
            [$phones[2], $phones[3]]
        );
    }

    public function test_return_to_operator_broadcasts_whatsapp_to_all_parties()
    {
        Queue::fake();
        list($verifiers, $phones) = $this->createWhatsAppRecipients();
        $kgbId = $this->createKgb(50, 'kasubag_umum');
        DB::table('pengurusan_sk_kgb')->where('id', $kgbId)->update([
            'status' => 'proses',
            'nomor_sk' => 'SK-RETURN-1',
        ]);

        $this->actingAs($verifiers['kasubag_umum'])
            ->post(route('kgb.kembalikan-ke-operator', $kgbId), [
                'alasan' => 'Perlu diperbaiki.',
            ])
            ->assertRedirect(route('kgb.show', $kgbId));

        $this->assertWhatsAppBroadcast(
            $kgbId,
            $phones,
            'dikembalikan ke Operator',
            [$phones[0], $phones[1], $phones[3]]
        );
    }

    public function test_completed_kgb_rollback_broadcasts_whatsapp_to_all_parties()
    {
        Queue::fake();
        list($verifiers, $phones) = $this->createWhatsAppRecipients();
        $kgbId = $this->createKgb(50, 'kepala_kantor');
        DB::table('pengurusan_sk_kgb')->where('id', $kgbId)->update([
            'status' => 'selesai',
            'tahap_verifikasi' => null,
            'nomor_sk' => 'SK-ROLLBACK-1',
        ]);
        KgbLog::create([
            'pengurusan_sk_kgb_id' => $kgbId,
            'pegawai_id' => 50,
            'nip' => 'NIP-50',
            'nama' => 'WhatsApp Applicant',
            'aktivitas' => 'verifikasi_kepala_kantor',
            'deskripsi' => 'KGB disetujui Kepala Kantor',
            'dilakukan_oleh' => $verifiers['kepala_kantor']->id,
            'waktu' => now(),
        ]);

        $this->actingAs($verifiers['kepala_kantor'])
            ->post(route('kgb.batal-proses', $kgbId))
            ->assertRedirect();

        $this->assertWhatsAppBroadcast(
            $kgbId,
            $phones,
            'dikembalikan ke tahap Operator',
            [$phones[0], $phones[2], $phones[3]]
        );
    }

    public function test_whatsapp_broadcast_skips_missing_phone_and_logs_warning()
    {
        Queue::fake();
        Log::spy();
        list($verifiers, $phones) = $this->createWhatsAppRecipients();
        DB::table('pegawai')->where('id', 2)->update(['no_hp' => null]);
        $kgbId = $this->createKgb(50, 'operator');

        $this->actingAs($verifiers['operator'])
            ->post(route('kgb.proses', $kgbId), $this->skInput())
            ->assertRedirect(route('kgb.show', $kgbId));

        $jobs = Queue::pushed(\App\Jobs\SendNotification::class);
        $this->assertCount(3, $jobs);
        $this->assertNotContains($phones[1], $jobs->map(function ($job) {
            return $job->details['no_hp'];
        })->all());
        Log::shouldHaveReceived('warning')->once();
    }

    public function test_whatsapp_broadcast_deduplicates_shared_phone_numbers()
    {
        Queue::fake();
        list($verifiers, $phones) = $this->createWhatsAppRecipients();
        DB::table('pegawai')->where('id', 50)->update([
            'no_hp' => '+62' . substr($phones[0], 1),
        ]);
        $kgbId = $this->createKgb(50, 'operator');

        $this->actingAs($verifiers['operator'])
            ->post(route('kgb.proses', $kgbId), $this->skInput())
            ->assertRedirect(route('kgb.show', $kgbId));

        $jobs = Queue::pushed(\App\Jobs\SendNotification::class);
        $this->assertCount(3, $jobs);
        $this->assertSame(
            3,
            $jobs->pluck('details.no_hp')->unique()->count()
        );
    }

    public function test_whatsapp_broadcast_logs_phone_numbers_without_digits()
    {
        Queue::fake();
        Log::spy();
        list($verifiers) = $this->createWhatsAppRecipients();
        DB::table('pegawai')->where('id', 2)->update(['no_hp' => '---']);
        $kgbId = $this->createKgb(50, 'operator');

        $this->actingAs($verifiers['operator'])
            ->post(route('kgb.proses', $kgbId), $this->skInput())
            ->assertRedirect(route('kgb.show', $kgbId));

        $this->assertCount(3, Queue::pushed(\App\Jobs\SendNotification::class));
        Log::shouldHaveReceived('warning')->once();
    }

    public function test_index_only_lists_kgb_waiting_for_the_authenticated_verifier()
    {
        $kasubag = $this->createVerifier(14);
        $this->createPegawai(50, 'NIP-50', 'Waiting for Operator', 3500000);
        $this->createPegawai(51, 'NIP-51', 'Waiting for Kasubag', 3500000);
        $this->createKgb(50, 'operator');
        $this->createKgb(51, 'kasubag_umum');

        $response = $this->actingAs($kasubag)->get(route('kgb.index'));

        $response->assertOk();
        $response->assertSee('Waiting for Kasubag');
        $response->assertSee('Menunggu Verifikasi Kasubag Umum');
        $response->assertDontSee('Waiting for Operator');
    }

    public function test_applicant_history_includes_own_pending_kgb_only()
    {
        $this->runMigrationIfPresent('*_add_nip_to_users_table.php');
        $this->createPegawai(50, 'NIP-50', 'Applicant pending KGB', 3500000);
        $this->createPegawai(51, 'NIP-51', 'Other pending KGB', 3500000);
        $applicant = User::create([
            'name' => 'Applicant',
            'email' => 'applicant@example.test',
            'password' => 'hashed-password',
            'nip' => 'NIP-50',
        ]);
        $pendingKgbId = $this->createKgb(50, 'operator');
        $completedKgbId = $this->createKgb(50, 'operator');
        DB::table('pengurusan_sk_kgb')
            ->where('id', $completedKgbId)
            ->update(['status' => 'selesai']);
        $this->createKgb(51, 'operator');

        $response = $this->actingAs($applicant)->get(route('kgb.index'));

        $response->assertOk()
            ->assertSee('Applicant pending KGB')
            ->assertDontSee('Other pending KGB');
        $this->assertEqualsCanonicalizing(
            [$pendingKgbId, $completedKgbId],
            $response->viewData('riwayat')->pluck('id')->all()
        );
        $this->assertSame(1, $response->viewData('stats')['total_selesai']);
    }

    public function test_each_verifier_sees_all_kgb_history_without_expanding_stage_queue()
    {
        $this->runMigrationIfPresent('*_add_nip_to_users_table.php');
        $this->createVerifier(1);
        $this->createVerifier(14);
        $this->createVerifier(2);
        $this->createPegawai(50, 'NIP-50', 'Operator-stage KGB', 3500000);
        $this->createPegawai(51, 'NIP-51', 'Kasubag-stage KGB', 3500000);
        $this->createPegawai(52, 'NIP-52', 'Head-stage KGB', 3500000);
        $this->createPegawai(53, 'NIP-53', 'Completed KGB', 3500000);

        $kgbByStage = [
            'operator' => $this->createKgb(50, 'operator'),
            'kasubag_umum' => $this->createKgb(51, 'kasubag_umum'),
            'kepala_kantor' => $this->createKgb(52, 'kepala_kantor'),
        ];
        $completedKgbId = $this->createKgb(53, 'operator');
        DB::table('pengurusan_sk_kgb')
            ->where('id', $kgbByStage['kasubag_umum'])
            ->update(['status' => 'proses']);
        DB::table('pengurusan_sk_kgb')
            ->where('id', $completedKgbId)
            ->update(['status' => 'selesai']);

        $allKgbIds = array_merge(array_values($kgbByStage), [$completedKgbId]);
        $verifiers = [
            1 => 'operator',
            14 => 'kasubag_umum',
            2 => 'kepala_kantor',
        ];

        foreach ($verifiers as $pegawaiId => $stage) {
            $response = $this->actingAs(User::where('nip', 'NIP-' . $pegawaiId)->first())
                ->get(route('kgb.index'));

            $response->assertOk();
            $response->assertSee('Operator-stage KGB')
                ->assertSee('Kasubag-stage KGB')
                ->assertSee('Head-stage KGB')
                ->assertSee('Completed KGB');
            $this->assertEqualsCanonicalizing(
                $allKgbIds,
                $response->viewData('riwayat')->pluck('id')->all()
            );
            $this->assertSame(
                [$kgbByStage[$stage]],
                $response->viewData('onGoing')->pluck('id')->all()
            );
        }
    }

    public function test_user_without_pegawai_has_empty_kgb_history()
    {
        $this->runMigrationIfPresent('*_add_nip_to_users_table.php');
        $user = User::create([
            'name' => 'No employee record',
            'email' => 'no-pegawai@example.test',
            'password' => 'hashed-password',
        ]);

        $response = $this->actingAs($user)->get(route('kgb.index'));

        $response->assertOk();
        $this->assertTrue($response->viewData('riwayat')->isEmpty());
    }

    public function test_verifier_queue_links_to_review_page_instead_of_inline_approval()
    {
        $kasubag = $this->createVerifier(2);
        $this->createPegawai(50, 'NIP-50', 'Waiting for Kasubag', 3500000);
        $kgbId = $this->createKgb(50, 'kasubag_umum');

        $this->actingAs($kasubag)
            ->get(route('kgb.index'))
            ->assertOk()
            ->assertSee(route('kgb.proses-form', $kgbId))
            ->assertDontSee('action="' . route('kgb.verifikasi', $kgbId) . '"', false);
    }

    public function test_verifier_cannot_open_a_kgb_waiting_for_another_stage()
    {
        $kasubag = $this->createVerifier(14);
        $this->createPegawai(50, 'NIP-50', 'Waiting for Operator', 3500000);
        $kgbId = $this->createKgb(50, 'operator');

        $this->actingAs($kasubag)
            ->get(route('kgb.show', $kgbId))
            ->assertForbidden();
    }

    public function test_operator_can_open_their_current_stage_with_a_verification_action()
    {
        $operator = $this->createVerifier(3);
        $this->createPegawai(50, 'NIP-50', 'Waiting for Operator', 3500000);
        $kgbId = $this->createKgb(50, 'operator');

        $this->actingAs($operator)
            ->get(route('kgb.show', $kgbId))
            ->assertOk()
            ->assertSee('Verifikasi')
            ->assertSee(route('kgb.proses-form', $kgbId));
    }

    public function test_kasubag_can_return_kgb_directly_to_operator_with_reason_and_notifications()
    {
        $operator = $this->createVerifier(3);
        $kasubag = $this->createVerifier(1);
        list($kgbId, $applicant) = $this->createKgbReadyForReturn('kasubag_umum');
        $reason = 'Nomor SK perlu diperbaiki.';

        $this->actingAs($kasubag)
            ->post('/kgb/' . $kgbId . '/kembalikan-ke-operator', ['alasan' => $reason])
            ->assertRedirect(route('kgb.show', $kgbId));

        $this->assertDatabaseHas('pengurusan_sk_kgb', [
            'id' => $kgbId,
            'status' => 'proses',
            'tahap_verifikasi' => 'operator',
            'nomor_sk' => 'SK-KEEP-1',
            'gaji_pokok_baru' => 4000000,
        ]);
        $this->assertDatabaseHas('pegawai', [
            'id' => 50,
            'gaji_pokok_saat_ini' => 3500000,
        ]);
        $this->assertDatabaseMissing('riwayat_gaji', ['pegawai_id' => 50]);

        $log = KgbLog::where('pengurusan_sk_kgb_id', $kgbId)
            ->where('aktivitas', 'pengembalian_ke_operator')
            ->first();
        $this->assertNotNull($log);
        $this->assertStringContainsString($reason, $log->deskripsi);

        foreach ([$operator, $applicant] as $recipient) {
            $notification = DB::table('notifications')
                ->where('notifiable_id', $recipient->id)
                ->first();
            $this->assertNotNull($notification);
            $this->assertStringContainsString($reason, json_decode($notification->data, true)['message']);
        }
    }

    public function test_head_can_return_kgb_directly_to_operator_with_reason_and_notifications()
    {
        $operator = $this->createVerifier(3);
        $head = $this->createVerifier(2);
        list($kgbId, $applicant) = $this->createKgbReadyForReturn('kepala_kantor');
        $reason = 'Data gaji pada SK perlu dikoreksi.';

        $this->actingAs($head)
            ->post('/kgb/' . $kgbId . '/kembalikan-ke-operator', ['alasan' => $reason])
            ->assertRedirect(route('kgb.show', $kgbId));

        $this->assertDatabaseHas('pengurusan_sk_kgb', [
            'id' => $kgbId,
            'status' => 'proses',
            'tahap_verifikasi' => 'operator',
            'nomor_sk' => 'SK-KEEP-1',
            'gaji_pokok_baru' => 4000000,
        ]);
        $this->assertDatabaseHas('pegawai', [
            'id' => 50,
            'gaji_pokok_saat_ini' => 3500000,
        ]);
        $this->assertDatabaseMissing('riwayat_gaji', ['pegawai_id' => 50]);

        $log = KgbLog::where('pengurusan_sk_kgb_id', $kgbId)
            ->where('aktivitas', 'pengembalian_ke_operator')
            ->first();
        $this->assertNotNull($log);
        $this->assertStringContainsString($reason, $log->deskripsi);

        foreach ([$operator, $applicant] as $recipient) {
            $notification = DB::table('notifications')
                ->where('notifiable_id', $recipient->id)
                ->first();
            $this->assertNotNull($notification);
            $this->assertStringContainsString($reason, json_decode($notification->data, true)['message']);
        }
    }

    public function test_only_the_current_kasubag_or_head_can_return_kgb_to_operator()
    {
        $operator = $this->createVerifier(3);
        $kasubag = $this->createVerifier(1);
        $head = $this->createVerifier(2);
        list($kgbId) = $this->createKgbReadyForReturn('kasubag_umum');

        $this->actingAs($operator)
            ->post('/kgb/' . $kgbId . '/kembalikan-ke-operator', ['alasan' => 'Perlu koreksi'])
            ->assertForbidden();

        $this->actingAs($head)
            ->post('/kgb/' . $kgbId . '/kembalikan-ke-operator', ['alasan' => 'Perlu koreksi'])
            ->assertForbidden();

        DB::table('pengurusan_sk_kgb')->where('id', $kgbId)->update([
            'tahap_verifikasi' => 'kepala_kantor',
        ]);

        $this->actingAs($kasubag)
            ->post('/kgb/' . $kgbId . '/kembalikan-ke-operator', ['alasan' => 'Perlu koreksi'])
            ->assertForbidden();

        $this->assertDatabaseHas('pengurusan_sk_kgb', [
            'id' => $kgbId,
            'status' => 'proses',
            'tahap_verifikasi' => 'kepala_kantor',
        ]);
    }

    public function test_return_to_operator_requires_a_reason()
    {
        $kasubag = $this->createVerifier(1);
        list($kgbId) = $this->createKgbReadyForReturn('kasubag_umum');

        $this->actingAs($kasubag)
            ->post('/kgb/' . $kgbId . '/kembalikan-ke-operator')
            ->assertSessionHasErrors('alasan');

        $this->assertDatabaseHas('pengurusan_sk_kgb', [
            'id' => $kgbId,
            'status' => 'proses',
            'tahap_verifikasi' => 'kasubag_umum',
        ]);
    }

    public function test_returned_kgb_can_be_resubmitted_by_operator()
    {
        $operator = $this->createVerifier(3);
        $kasubag = $this->createVerifier(1);
        list($kgbId) = $this->createKgbReadyForReturn('kasubag_umum');

        $this->actingAs($kasubag)
            ->post('/kgb/' . $kgbId . '/kembalikan-ke-operator', ['alasan' => 'Perlu koreksi'])
            ->assertRedirect(route('kgb.show', $kgbId));

        $this->actingAs($operator)
            ->post(route('kgb.proses', $kgbId), $this->skInput())
            ->assertRedirect(route('kgb.show', $kgbId));

        $this->assertDatabaseHas('pengurusan_sk_kgb', [
            'id' => $kgbId,
            'status' => 'proses',
            'tahap_verifikasi' => 'kasubag_umum',
            'nomor_sk' => 'SK-TEST-1',
        ]);
    }

    public function test_return_action_is_only_shown_to_the_current_verifier()
    {
        $operator = $this->createVerifier(1);
        $kasubag = $this->createVerifier(2);
        list($kgbId) = $this->createKgbReadyForReturn('kasubag_umum');
        KgbLog::create([
            'pengurusan_sk_kgb_id' => $kgbId,
            'pegawai_id' => 50,
            'nip' => 'NIP-50',
            'nama' => 'Applicant for return',
            'aktivitas' => 'verifikasi_operator',
            'deskripsi' => 'KGB diteruskan ke Kasubag Umum',
            'dilakukan_oleh' => $operator->id,
            'waktu' => now(),
        ]);

        $this->actingAs($kasubag)
            ->get(route('kgb.show', $kgbId))
            ->assertRedirect(route('kgb.proses-form', $kgbId));

        $this->actingAs($kasubag)
            ->get(route('kgb.proses-form', $kgbId))
            ->assertOk()
            ->assertSee('name="nomor_sk"', false)
            ->assertSee('value="SK-KEEP-1"', false)
            ->assertSee('disabled', false)
            ->assertSee('Verifikasi Disetujui')
            ->assertSee('Kembalikan ke Operator');

        $this->actingAs($operator)
            ->get(route('kgb.show', $kgbId))
            ->assertOk()
            ->assertDontSee('Kembalikan ke Operator');
    }

    public function test_head_sees_the_same_read_only_process_form_with_decision_actions()
    {
        $operator = $this->createVerifier(1);
        $head = $this->createVerifier(3);
        list($kgbId) = $this->createKgbReadyForReturn('kepala_kantor');

        $this->actingAs($head)
            ->get(route('kgb.show', $kgbId))
            ->assertRedirect(route('kgb.proses-form', $kgbId));

        $this->actingAs($head)
            ->get(route('kgb.proses-form', $kgbId))
            ->assertOk()
            ->assertSee('name="nomor_sk"', false)
            ->assertSee('value="SK-KEEP-1"', false)
            ->assertSee('disabled', false)
            ->assertSee('Verifikasi Disetujui')
            ->assertSee('Kembalikan ke Operator');
    }

    public function test_verifiers_cannot_submit_operator_edits_from_the_read_only_form()
    {
        $kasubag = $this->createVerifier(2);
        list($kgbId) = $this->createKgbReadyForReturn('kasubag_umum');

        $this->actingAs($kasubag)
            ->post(route('kgb.proses', $kgbId), $this->skInput())
            ->assertForbidden();

        $this->assertDatabaseHas('pengurusan_sk_kgb', [
            'id' => $kgbId,
            'status' => 'proses',
            'tahap_verifikasi' => 'kasubag_umum',
            'nomor_sk' => 'SK-KEEP-1',
        ]);
    }

    public function test_canceling_a_completed_kgb_returns_it_to_the_operator_stage()
    {
        $operator = $this->createVerifier(3);
        $head = $this->createVerifier(2);
        $this->createPegawai(50, 'NIP-50', 'Applicant for rollback', 4000000);
        $applicant = User::create([
            'name' => 'Applicant',
            'email' => 'rollback-applicant@example.test',
            'password' => 'hashed-password',
            'nip' => 'NIP-50',
        ]);
        $kgbId = $this->createKgb(50, 'kepala_kantor');
        DB::table('pengurusan_sk_kgb')->where('id', $kgbId)->update([
            'status' => 'selesai',
            'tahap_verifikasi' => null,
            'nomor_sk' => 'SK-ROLLBACK',
        ]);
        KgbLog::create([
            'pengurusan_sk_kgb_id' => $kgbId,
            'pegawai_id' => 50,
            'nip' => 'NIP-50',
            'nama' => 'Applicant for rollback',
            'aktivitas' => 'verifikasi_kepala_kantor',
            'deskripsi' => 'KGB disetujui Kepala Kantor',
            'dilakukan_oleh' => $head->id,
            'waktu' => now(),
        ]);

        $this->actingAs($head)
            ->post(route('kgb.batal-proses', $kgbId))
            ->assertRedirect();

        $this->assertDatabaseHas('pengurusan_sk_kgb', [
            'id' => $kgbId,
            'status' => 'pending',
            'tahap_verifikasi' => 'operator',
        ]);
        $this->assertDatabaseHas('notifications', [
            'notifiable_id' => $operator->id,
        ]);
        $this->assertDatabaseHas('notifications', [
            'notifiable_id' => $applicant->id,
        ]);
    }

    public function test_only_the_head_who_approved_a_kgb_can_cancel_its_completion()
    {
        $kasubag = $this->createVerifier(14);
        $head = $this->createVerifier(2);
        $this->createPegawai(50, 'NIP-50', 'Applicant for protected cancellation', 4000000);
        $kgbId = $this->createKgb(50, 'kepala_kantor');
        DB::table('pengurusan_sk_kgb')->where('id', $kgbId)->update([
            'status' => 'selesai',
            'tahap_verifikasi' => null,
            'nomor_sk' => 'SK-PROTECTED',
        ]);
        KgbLog::create([
            'pengurusan_sk_kgb_id' => $kgbId,
            'pegawai_id' => 50,
            'nip' => 'NIP-50',
            'nama' => 'Applicant for protected cancellation',
            'aktivitas' => 'verifikasi_kepala_kantor',
            'deskripsi' => 'KGB disetujui Kepala Kantor',
            'dilakukan_oleh' => $head->id,
            'waktu' => now(),
        ]);

        $this->actingAs($kasubag)
            ->post(route('kgb.batal-proses', $kgbId))
            ->assertForbidden();

        $this->assertDatabaseHas('pengurusan_sk_kgb', [
            'id' => $kgbId,
            'status' => 'selesai',
            'tahap_verifikasi' => null,
        ]);
    }

    public function test_nomor_sk_saran_uses_sk_date_and_daily_index_across_statuses()
    {
        $operator = $this->createVerifier($this->verifierPegawaiId('operator'));
        $this->createPegawai(50, 'NIP-50', 'Pemohon nomor SK', 3500000);
        $kgbId = $this->createKgb(50, 'operator');

        // SK lain pada tanggal yang sama: satu masih proses, satu selesai
        $this->createNumberedKgb(51, '2026-12-18', '1812001/13741/KPG.630 Tahun 2026', 'proses');
        $this->createNumberedKgb(52, '2026-12-18', '1812002/13741/KPG.630 Tahun 2026', 'selesai');
        // Tanggal lain dan tahun lain tidak boleh memengaruhi urutan
        $this->createNumberedKgb(53, '2026-12-17', '1712005/13741/KPG.630 Tahun 2026', 'selesai');
        $this->createNumberedKgb(54, '2025-12-18', '1812009/13741/KPG.630 Tahun 2025', 'selesai');

        $this->actingAs($operator)
            ->getJson(route('kgb.nomor-sk-saran', ['id' => $kgbId, 'tanggal' => '2026-12-18']))
            ->assertOk()
            ->assertExactJson(['nomor_sk' => '1812003/13741/KPG.630 Tahun 2026']);

        $this->actingAs($operator)
            ->getJson(route('kgb.nomor-sk-saran', ['id' => $kgbId, 'tanggal' => '2026-12-19']))
            ->assertOk()
            ->assertExactJson(['nomor_sk' => '1912001/13741/KPG.630 Tahun 2026']);

        $this->actingAs($operator)
            ->getJson(route('kgb.nomor-sk-saran', ['id' => $kgbId, 'tanggal' => '2027-01-05']))
            ->assertOk()
            ->assertExactJson(['nomor_sk' => '0501001/13741/KPG.630 Tahun 2027']);
    }

    public function test_nomor_sk_saran_ignores_own_number_and_cleared_numbers()
    {
        $operator = $this->createVerifier($this->verifierPegawaiId('operator'));
        $this->createPegawai(50, 'NIP-50', 'Pemohon dikembalikan', 3500000);
        $kgbId = $this->createKgb(50, 'operator');
        DB::table('pengurusan_sk_kgb')->where('id', $kgbId)->update([
            'tanggal_sk' => '2026-12-18',
            'nomor_sk' => '1812001/13741/KPG.630 Tahun 2026',
        ]);
        // SK yang dibatalkan: nomornya dikosongkan
        $this->createNumberedKgb(51, '2026-12-18', null, 'pending');

        $this->actingAs($operator)
            ->getJson(route('kgb.nomor-sk-saran', ['id' => $kgbId, 'tanggal' => '2026-12-18']))
            ->assertOk()
            ->assertExactJson(['nomor_sk' => '1812001/13741/KPG.630 Tahun 2026']);
    }

    public function test_nomor_sk_saran_counts_numbers_typed_outside_the_format()
    {
        $operator = $this->createVerifier($this->verifierPegawaiId('operator'));
        $this->createPegawai(50, 'NIP-50', 'Pemohon format bebas', 3500000);
        $kgbId = $this->createKgb(50, 'operator');
        $this->createNumberedKgb(51, '2026-12-18', 'B-123/KPG/2026', 'selesai');

        $this->actingAs($operator)
            ->getJson(route('kgb.nomor-sk-saran', ['id' => $kgbId, 'tanggal' => '2026-12-18']))
            ->assertOk()
            ->assertExactJson(['nomor_sk' => '1812002/13741/KPG.630 Tahun 2026']);
    }

    public function test_nomor_sk_saran_is_only_available_to_the_operator_stage()
    {
        $kasubag = $this->createVerifier($this->verifierPegawaiId('kasubag_umum'));
        $this->createPegawai(50, 'NIP-50', 'Pemohon tahap operator', 3500000);
        $kgbId = $this->createKgb(50, 'operator');

        $this->actingAs($kasubag)
            ->getJson(route('kgb.nomor-sk-saran', ['id' => $kgbId, 'tanggal' => '2026-12-18']))
            ->assertForbidden();
    }

    public function test_operator_cannot_save_a_nomor_sk_already_used_by_another_kgb()
    {
        $operator = $this->createVerifier($this->verifierPegawaiId('operator'));
        $this->createPegawai(50, 'NIP-50', 'Pemohon nomor ganda', 3500000);
        $kgbId = $this->createKgb(50, 'operator');
        $this->createNumberedKgb(51, '2026-12-18', '1812001/13741/KPG.630 Tahun 2026', 'selesai');

        $this->actingAs($operator)
            ->from(route('kgb.proses-form', $kgbId))
            ->post(route('kgb.proses', $kgbId), array_merge($this->skInput(), [
                'nomor_sk' => '1812001/13741/KPG.630 Tahun 2026',
                'tanggal_sk' => '2026-12-18',
            ]))
            ->assertRedirect(route('kgb.proses-form', $kgbId))
            ->assertSessionHasErrors(['nomor_sk' => 'Nomor SK sudah digunakan pada pengajuan KGB lain.']);

        $this->assertDatabaseHas('pengurusan_sk_kgb', [
            'id' => $kgbId,
            'status' => 'pending',
            'tahap_verifikasi' => 'operator',
            'nomor_sk' => null,
        ]);
    }

    public function test_operator_process_form_suggests_todays_nomor_sk_and_refresh_endpoint()
    {
        \Carbon\Carbon::setTestNow('2026-12-18 09:00:00');

        try {
            $operator = $this->createVerifier($this->verifierPegawaiId('operator'));
            $this->createPegawai(50, 'NIP-50', 'Pemohon form', 3500000);
            $kgbId = $this->createKgb(50, 'operator');
            $this->createNumberedKgb(51, '2026-12-18', '1812001/13741/KPG.630 Tahun 2026', 'proses');

            $this->actingAs($operator)
                ->get(route('kgb.proses-form', $kgbId))
                ->assertOk()
                ->assertSee('1812002/13741/KPG.630 Tahun 2026')
                ->assertSee('nomor-sk-saran', false);
        } finally {
            \Carbon\Carbon::setTestNow();
        }
    }

    private function verifierPegawaiId(string $stage): int
    {
        $stages = (new \ReflectionClassConstant(
            \App\Http\Controllers\KgbPengurusanController::class,
            'VERIFICATION_STAGES'
        ))->getValue();

        return $stages[$stage];
    }

    private function createNumberedKgb(int $pegawaiId, string $tanggalSk, ?string $nomorSk, string $status): int
    {
        $this->createPegawai($pegawaiId, 'NIP-' . $pegawaiId, 'Pegawai ' . $pegawaiId, 3500000);
        $kgbId = $this->createKgb($pegawaiId, $status === 'selesai' ? 'operator' : 'kasubag_umum');

        DB::table('pengurusan_sk_kgb')->where('id', $kgbId)->update([
            'status' => $status,
            'tahap_verifikasi' => $status === 'selesai' ? null : 'kasubag_umum',
            'tanggal_sk' => $tanggalSk,
            'nomor_sk' => $nomorSk,
        ]);

        return $kgbId;
    }

    private function createKgbReadyForReturn(string $stage): array
    {
        $this->createPegawai(50, 'NIP-50', 'Applicant for return', 3500000);
        $applicant = User::create([
            'name' => 'Applicant',
            'email' => 'return-applicant@example.test',
            'password' => 'hashed-password',
            'nip' => 'NIP-50',
        ]);
        $kgbId = $this->createKgb(50, $stage);

        DB::table('pengurusan_sk_kgb')->where('id', $kgbId)->update([
            'status' => 'proses',
            'nomor_sk' => 'SK-KEEP-1',
            'tanggal_sk' => '2025-12-04',
            'gaji_pokok_baru' => 4000000,
        ]);

        return [$kgbId, $applicant];
    }

    private function createWhatsAppRecipients(): array
    {
        $verifiers = [
            'operator' => $this->createVerifier(1),
            'kasubag_umum' => $this->createVerifier(2),
            'kepala_kantor' => $this->createVerifier(3),
        ];

        $this->createPegawai(50, 'NIP-50', 'WhatsApp Applicant', 3500000);
        User::create([
            'name' => 'WhatsApp Applicant',
            'email' => 'whatsapp-applicant@example.test',
            'password' => 'hashed-password',
            'nip' => 'NIP-50',
        ]);

        $phonesByPegawai = [
            1 => '081111111111',
            2 => '082222222222',
            3 => '083333333333',
            50 => '084444444444',
        ];

        foreach ($phonesByPegawai as $pegawaiId => $phone) {
            DB::table('pegawai')
                ->where('id', $pegawaiId)
                ->update(['no_hp' => $phone]);
        }

        return [$verifiers, array_values($phonesByPegawai)];
    }

    private function assertWhatsAppBroadcast(
        int $kgbId,
        array $expectedPhones,
        string $messageFragment,
        array $phonesWithAccess
    ): void
    {
        $jobs = Queue::pushed(\App\Jobs\SendNotification::class);
        $this->assertCount(4, $jobs);

        $actualPhones = $jobs->map(function ($job) {
            return $job->details['no_hp'];
        })->sort()->values()->all();
        sort($expectedPhones);
        $this->assertSame($expectedPhones, $actualPhones);

        foreach ($jobs as $job) {
            $this->assertStringContainsString($messageFragment, $job->details['message']);

            if (in_array($job->details['no_hp'], $phonesWithAccess, true)) {
                $this->assertStringContainsString(route('kgb.show', $kgbId), $job->details['message']);
            } else {
                $this->assertStringNotContainsString(route('kgb.show', $kgbId), $job->details['message']);
                $this->assertStringContainsString('Tautan tidak disertakan', $job->details['message']);
            }
        }
    }

    private function createVerifier(int $pegawaiId): User
    {
        $this->runMigrationIfPresent('*_add_nip_to_users_table.php');

        $nip = 'NIP-' . $pegawaiId;
        $user = User::create([
            'name' => 'Verifier ' . $pegawaiId,
            'email' => 'verifier-' . $pegawaiId . '@example.test',
            'password' => 'hashed-password',
            'nip' => $nip,
        ]);

        $this->createPegawai($pegawaiId, $nip, 'Verifier ' . $pegawaiId, 3500000);

        return $user;
    }

    private function createPegawai(int $id, string $nip, string $name, float $salary): void
    {
        DB::table('pegawai')->insert([
            'id' => $id,
            'fullname' => $name,
            'nip' => $nip,
            'no_hp' => '081234567890',
            'email' => 'pegawai-' . $id . '@example.test',
            'organisasi' => 'BPS Kota Padang Panjang',
            'kode_instansi' => '13741',
            'unit_kerja' => 'BPS Kota Padang Panjang',
            'jabatan' => 'Pegawai',
            'golongan' => 'III/a',
            'pangkat' => 'Penata Muda',
            'tmt_pangkat_terakhir' => '2020-01-01',
            'tmt_kgb_terakhir' => '2024-01-01',
            'tmt_gaji_terakhir' => '2024-01-01',
            'gaji_pokok_saat_ini' => $salary,
            'status_aktif' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function createMonthlyKgbApplicantFixture(
        ?string $phone = '082222222222',
        bool $createApplicantUser = true
    ): array
    {
        $this->runMigrationIfPresent('*_add_nip_to_users_table.php');
        $this->runMigrationIfPresent('*_add_tahap_verifikasi_to_pengurusan_sk_kgb_table.php');

        User::create([
            'name' => 'KGB operator',
            'email' => 'kgb-operator@example.test',
            'password' => 'hashed-password',
            'nip' => 'NIP-1',
        ]);
        $user = $createApplicantUser
            ? User::create([
                'name' => 'KGB applicant',
                'email' => 'kgb-applicant@example.test',
                'password' => 'hashed-password',
                'nip' => '123456782019020001',
            ])
            : null;

        $this->createPegawai(1, 'NIP-1', 'KGB operator', 3500000);
        $this->createPegawai(50, '123456782019020001', 'KGB applicant', 3500000);

        $operatorPhone = '081111111111';
        DB::table('pegawai')->where('id', 1)->update(['no_hp' => $operatorPhone]);
        DB::table('pegawai')->where('id', 50)->update([
            'no_hp' => $phone,
            'tmt_kgb_terakhir' => '2025-02-01',
            'tmt_gaji_terakhir' => '2025-02-01',
        ]);

        DB::table('riwayat_pangkat')->insert([
            'pegawai_id' => 50,
            'golongan' => 'III/a',
            'pangkat' => 'Penata Muda',
            'jabatan' => 'Pegawai',
            'tmt_mulai' => '2020-01-01',
            'nomor_sk' => 'SK-PANGKAT-50',
            'tanggal_sk' => '2020-01-01',
            'pejabat_penetap' => 'Kepala Kantor',
            'masa_kerja_golongan' => '5 Tahun 0 Bulan',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('riwayat_gaji')->insert([
            'pegawai_id' => 50,
            'gaji_pokok' => 3500000,
            'tmt_berlaku' => '2025-02-01',
            'jenis' => 'KGB',
            'nomor_sk' => 'SK-GAJI-50',
            'tanggal_sk' => '2025-02-01',
            'pejabat_penetap' => 'Kepala Kantor',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return [
            'user' => $user,
            'nip' => '123456782019020001',
            'phone' => $phone,
            'operator_phone' => $operatorPhone,
        ];
    }

    private function runMonthlyKgbCheck(bool $dryRun = false): int
    {
        $options = [
            '--bulan' => 12,
            '--tahun' => 2026,
        ];

        if ($dryRun) {
            $options['--dry-run'] = true;
        }

        return \Illuminate\Support\Facades\Artisan::call('kgb:check-bulanan', $options);
    }

    private function expectKgbLogWarnings(int $warningCount): void
    {
        $logger = \Mockery::mock();
        $logger->shouldReceive('warning')->times($warningCount);
        $logger->shouldReceive('info')->once();
        Log::shouldReceive('channel')->with('kgb')->andReturn($logger);
    }

    private function createKgb(int $pegawaiId, string $stage): int
    {
        if (!Schema::connection('sqlite')->hasColumn('pengurusan_sk_kgb', 'tahap_verifikasi')) {
            $this->runMigrationIfPresent('*_add_tahap_verifikasi_to_pengurusan_sk_kgb_table.php');
        }

        return DB::table('pengurusan_sk_kgb')->insertGetId(array_merge(
            $this->kgbAttributes($pegawaiId),
            [
                'status' => 'pending',
                'tahap_verifikasi' => $stage,
            ]
        ));
    }

    private function kgbAttributes(int $pegawaiId): array
    {
        $pegawai = DB::table('pegawai')->where('id', $pegawaiId)->first();

        return [
            'pegawai_id' => $pegawaiId,
            'nip' => $pegawai->nip,
            'nama' => $pegawai->fullname,
            'golongan' => 'III/a',
            'pangkat' => 'Penata Muda',
            'jabatan' => 'Pegawai',
            'instansi' => 'BPS Kota Padang Panjang',
            'kode_instansi' => '13741',
            'tmt_kgb_lama' => '2024-01-01',
            'tmt_kgb_baru' => '2026-01-01',
            'tmt_gaji_lama' => '2024-01-01',
            'tmt_gaji_baru' => '2026-01-01',
            'tmt_kgb_berikutnya' => '2028-01-01',
            'gaji_pokok_lama' => 3500000,
            'gaji_pokok_baru' => 4000000,
            'dasar_peraturan' => 'PP 5/2024',
            'masa_kerja_golongan' => '10 Tahun 0 Bulan',
            'masa_kerja_kgb' => '12 Tahun 0 Bulan',
            'sk_pangkat_nomor' => 'SK-LAMA-1',
            'sk_pangkat_tanggal' => '2020-01-01',
            'sk_pangkat_pejabat' => 'Pejabat Lama',
            'sk_pangkat_tmt_gaji' => '2020-01-01',
            'sk_pangkat_masa_kerja' => '10 Tahun 0 Bulan',
            'tanggal_pengajuan' => '2025-12-01',
            'created_at' => now(),
            'updated_at' => now(),
        ];
    }

    private function skInput(): array
    {
        return [
            'nomor_sk' => 'SK-TEST-1',
            'tanggal_sk' => '2025-12-04',
            'pejabat_penetap' => 'Kepala Kantor',
            'nip_pejabat' => null,
            'gaji_pokok_lama' => 3500000,
            'gaji_pokok_baru' => 4000000,
            'masa_kerja_golongan' => '10 Tahun 0 Bulan',
            'masa_kerja_kgb' => '12 Tahun 0 Bulan',
            'dasar_peraturan' => 'PP 5/2024',
            'tmt_gaji_baru' => '2026-01-01',
            'sk_pangkat_nomor' => 'SK-LAMA-1',
            'sk_pangkat_tanggal' => '2020-01-01',
            'sk_pangkat_pejabat' => 'Pejabat Lama',
            'sk_pangkat_tmt_gaji' => '2020-01-01',
            'sk_pangkat_masa_kerja' => '10 Tahun 0 Bulan',
        ];
    }

    private function runMigrationIfPresent(string $pattern): void
    {
        $migrations = glob(database_path('migrations/' . $pattern));

        if (count($migrations) === 1) {
            $migration = require $migrations[0];
            $migration->up();
        }
    }

    private function insertNotification(User $user, string $message): string
    {
        $id = (string) Str::uuid();
        DB::table('notifications')->insert([
            'id' => $id,
            'type' => 'test',
            'notifiable_type' => User::class,
            'notifiable_id' => $user->id,
            'data' => json_encode([
                'message' => $message,
                'kgb_id' => 1,
                'url' => route('kgb.show', 1),
            ]),
            'read_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $id;
    }
}
