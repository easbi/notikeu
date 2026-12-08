<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('pengurusan_sk_kgb', 'tahap_verifikasi')) {
            Schema::table('pengurusan_sk_kgb', function (Blueprint $table) {
                $table->enum('tahap_verifikasi', ['operator', 'kasubag_umum', 'kepala_kantor'])
                    ->nullable()
                    ->after('status');
                $table->index(['status', 'tahap_verifikasi'], 'kgb_status_tahap_verifikasi_index');
            });
        }

        DB::table('pengurusan_sk_kgb')
            ->whereIn('status', ['pending', 'proses'])
            ->update(['tahap_verifikasi' => 'operator']);

        DB::table('pengurusan_sk_kgb')
            ->where('status', 'selesai')
            ->update(['tahap_verifikasi' => null]);
    }

    public function down(): void
    {
        if (Schema::hasColumn('pengurusan_sk_kgb', 'tahap_verifikasi')) {
            Schema::table('pengurusan_sk_kgb', function (Blueprint $table) {
                $table->dropIndex('kgb_status_tahap_verifikasi_index');
                $table->dropColumn('tahap_verifikasi');
            });
        }
    }
};
