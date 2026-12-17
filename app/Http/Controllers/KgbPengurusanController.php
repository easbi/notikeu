<?php

namespace App\Http\Controllers;

use App\Models\Pegawai;
use App\Models\KgbPengurusan;
use App\Models\KgbRiwayatGaji;
use App\Models\KgbRiwayatPangkat;
use App\Models\KgbLog;
use App\Models\RefGajiPokok;
use App\Models\User;
use App\Notifications\KgbVerificationNotification;
use App\Jobs\SendNotification;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Carbon\Carbon;
use PhpOffice\PhpWord\TemplateProcessor;

class KgbPengurusanController extends Controller
{
    private const VERIFICATION_STAGES = [
        'operator' => 1,
        'kasubag_umum' => 14,
        'kepala_kantor' => 2,
    ];

    public function __construct()
    {
        $this->middleware('auth');
    }

    /**
     * Dashboard Pengurusan KGB
     */
    public function index()
    {
        $pegawaiUser = $this->authenticatedPegawai();
        $verifierStage = $pegawaiUser ? $this->verificationStageFor($pegawaiUser) : null;

        if ($verifierStage) {
            $onGoing = KgbPengurusan::onGoing()
                ->where('tahap_verifikasi', $verifierStage)
                ->with(['pegawai', 'diprosesOleh'])
                ->orderBy('created_at', 'desc')
                ->get();

            $riwayat = KgbPengurusan::with(['pegawai', 'diprosesOleh'])
                ->orderBy('created_at', 'desc')
                ->get();

            $stats = [
                'total_ongoing' => $onGoing->count(),
                'total_selesai' => KgbPengurusan::selesai()->count(),
                'total_pegawai' => Pegawai::where('status_aktif', true)->count(),
                'total_bulan_ini' => KgbPengurusan::whereMonth('created_at', Carbon::now()->month)
                    ->whereYear('created_at', Carbon::now()->year)
                    ->count(),
            ];
        } else {
            $onGoing = collect([]);
            $riwayat = KgbPengurusan::where('pegawai_id', $pegawaiUser->id ?? 0)
                ->with(['pegawai', 'diprosesOleh'])
                ->orderBy('created_at', 'desc')
                ->get();

            $stats = [
                'total_ongoing' => $riwayat->where('status', '!=', 'selesai')->count(),
                'total_selesai' => $riwayat->where('status', 'selesai')->count(),
                'total_pengajuan' => $riwayat->count(),
            ];
        }

        return view('kgb.index', compact('onGoing', 'riwayat', 'stats', 'verifierStage'));
    }

    /**
     * Detail pengurusan KGB
     */
    public function show($id)
    {
        $pengurusan = KgbPengurusan::with([
            'pegawai',
            'diprosesOleh',
            'logs.dilakukanOleh'
        ])->findOrFail($id);
        $this->authorizeKgbView($pengurusan);

        $pegawai = $pengurusan->pegawai;

        if ($pegawai) {
            // 1. Ambil data KGB terakhir dari riwayat gaji (jika ada)
            $riwayatKgbTerakhir = $pegawai->riwayatGaji->where('jenis', 'KGB')->first();

            // 2. Tentukan SK Terakhir (Bandingkan TMT Gaji vs TMT Pangkat)
            $riwayatGaji = $pegawai->riwayatGaji->first();
            $tmtPangkat = $pegawai->tmt_pangkat_terakhir;
            $tmtGaji = $pegawai->tmt_gaji_terakhir ?? ($riwayatGaji ? $riwayatGaji->tmt_berlaku : null);

            $gunakanGaji = false;
            if ($tmtGaji && $tmtPangkat) {
                $gunakanGaji = $tmtGaji > $tmtPangkat;
            } elseif ($tmtGaji) {
                $gunakanGaji = true;
            }

            $tglAcuanMKG = $gunakanGaji ? $tmtGaji : $tmtPangkat;

            // 3. OVERRIDE NILAI DARI DATABASE DENGAN HASIL HITUNG / DATA TERBARU
            $pengurusan->masa_kerja_golongan = $pegawai->hitungMasaKerjaSegaris($tglAcuanMKG);
            $pengurusan->masa_kerja_kgb = $pegawai->hitungMasaKerjaSegaris($pengurusan->tmt_kgb_baru);

            // OVERRIDE TMT KGB LAMA
            // Jika di database pengurusan masih NULL, tapi di riwayat gaji sudah ada
            if (!$pengurusan->tmt_kgb_lama && $riwayatKgbTerakhir) {
                $pengurusan->tmt_kgb_lama = $riwayatKgbTerakhir->tmt_berlaku;
            }
            // Jika di database masih NULL dan di tabel pegawai juga NULL, tapi riwayat gaji ada
            if (!$pengurusan->tmt_gaji_lama && $riwayatGaji) {
                $pengurusan->tmt_gaji_lama = $riwayatGaji->tmt_berlaku;
            }
        }

        $pegawaiUser = $this->authenticatedPegawai();
        $verifierStage = $pegawaiUser ? $this->verificationStageFor($pegawaiUser) : null;
        $canEditVerification = $verifierStage === 'operator'
            && $pengurusan->tahap_verifikasi === 'operator'
            && in_array($pengurusan->status, ['pending', 'proses'], true);
        $canVerify = in_array($verifierStage, ['kasubag_umum', 'kepala_kantor'], true)
            && $pengurusan->tahap_verifikasi === $verifierStage
            && in_array($pengurusan->status, ['pending', 'proses'], true);
        if ($canVerify) {
            return redirect()->route('kgb.proses-form', $pengurusan->id);
        }

        $canCancelProses = $verifierStage === 'kepala_kantor'
            && $pengurusan->status === 'selesai'
            && $pengurusan->logs()
                ->where('dilakukan_oleh', Auth::id())
                ->where('aktivitas', 'verifikasi_kepala_kantor')
                ->exists();

        return view('kgb.show', compact(
            'pengurusan',
            'canEditVerification',
            'canCancelProses',
            'verifierStage'
        ));
    }

    /**
     * Form Proses KGB
     */
    public function prosesForm($id)
    {
        $pengurusan = KgbPengurusan::findOrFail($id);

        $pegawaiUser = $this->authenticatedPegawai();
        $verifierStage = $pegawaiUser ? $this->verificationStageFor($pegawaiUser) : null;

        if (!in_array($verifierStage, ['operator', 'kasubag_umum', 'kepala_kantor'], true)) {
            abort(403);
        }

        $this->assertVerifierStage($pengurusan, $verifierStage);
        $readOnly = $verifierStage !== 'operator';

        if (!in_array($pengurusan->status, ['pending', 'proses'], true)) {
            return redirect()->route('kgb.index')->with('error', 'Pengurusan ini sudah diproses atau selesai.');
        }

        $pegawai = $pengurusan->pegawai;

        // =========================================================
        // 1. TENTUKAN SK TERAKHIR (BANDINGKAN TMT GAJI vs TMT PANGKAT)
        // =========================================================
        $riwayatPangkat = $pegawai->riwayatPangkat->first();
        $riwayatGaji = $pegawai->riwayatGaji->first();

        $tmtPangkat = $pegawai->tmt_pangkat_terakhir;
        $tmtGaji = $pegawai->tmt_gaji_terakhir ?? ($riwayatGaji ? $riwayatGaji->tmt_berlaku : null);

        $gunakanGaji = false;
        if ($tmtGaji && $tmtPangkat) {
            $gunakanGaji = $tmtGaji > $tmtPangkat; // Jika Gaji lebih baru dari Pangkat
        } elseif ($tmtGaji) {
            $gunakanGaji = true;
        }

        if ($gunakanGaji && $riwayatGaji) {
            // Pakai Data SK Gaji/KGB Terakhir
            $skTerakhir = [
                'nomor' => $riwayatGaji->nomor_sk,
                'tanggal' => $riwayatGaji->tanggal_sk,
                'pejabat' => $riwayatGaji->pejabat_penetap,
                'tmt' => $riwayatGaji->tmt_berlaku,
            ];
            $tglAcuanMKG = $riwayatGaji->tmt_berlaku;
        } else {
            // Pakai Data SK Pangkat Terakhir
            $skTerakhir = [
                'nomor' => $riwayatPangkat->nomor_sk ?? '-',
                'tanggal' => $riwayatPangkat->tanggal_sk ?? null,
                'pejabat' => $riwayatPangkat->pejabat_penetap ?? '-',
                'tmt' => $riwayatPangkat->tmt_mulai ?? null,
            ];
            $tglAcuanMKG = $pegawai->tmt_pangkat_terakhir;
        }

        // =========================================================
        // 2. HITUNG MASA KERJA (Berdasarkan TMT Acuan Terbaru)
        // =========================================================
        // Poin e: Hitung MKG s.d TMT SK Terakhir
        $masaKerjaGolongan = $pegawai->hitungMasaKerjaSegaris($tglAcuanMKG);

        // Poin 7: Hitung MKS s.d TMT KGB Baru
        $masaKerjaKGB = $pegawai->hitungMasaKerjaSegaris($pengurusan->tmt_kgb_baru);

        $data = [
            'pengurusan' => $pengurusan,
            'pegawai' => $pegawai,
            'gaji_lama' => $pegawai->gaji_pokok_saat_ini ?? 0,
            'gaji_baru' => $pegawai->gaji_pokok_baru ?? 0,
            'tmt_cpns' => $pegawai->tmt_cpns,
            'masa_kerja_golongan' => $masaKerjaGolongan,
            'masa_kerja_kgb' => $masaKerjaKGB,
            'tmt_kgb_berikutnya' => $pegawai->tmt_kgb_berikutnya,
            'sk_terakhir' => $skTerakhir, // Kirim variabel ini ke View
            'nomor_sk_saran' => $this->generateNomorSk($pengurusan, $pengurusan->tanggal_sk),
            'pejabat_default' => 'Kepala Badan Pusat Statistik',
            'readOnly' => $readOnly,
            'verifierStage' => $verifierStage,
        ];

        return view('kgb.proses', $data);
    }

    /**
     * Simpan pemeriksaan Operator dan teruskan KGB ke Kasubag Umum.
     */
    public function proses(Request $request, $id)
    {
        $pengurusan = KgbPengurusan::findOrFail($id);
        $this->assertVerifierStage($pengurusan, 'operator');

        if (!in_array($pengurusan->status, ['pending', 'proses'], true)) {
            abort(403);
        }

        $data = $request->validate([
            'nomor_sk' => [
                'required',
                'string',
                'max:50',
                Rule::unique('pengurusan_sk_kgb', 'nomor_sk')->ignore($pengurusan->id),
            ],
            'tanggal_sk' => 'required|date',
            'pejabat_penetap' => 'required|string|max:100',
            'nip_pejabat' => 'nullable|string|max:18',
            'gaji_pokok_lama' => 'required|numeric|min:0',
            'gaji_pokok_baru' => 'required|numeric|min:0',
            'masa_kerja_golongan' => 'required|string|max:20',
            'masa_kerja_kgb' => 'required|string|max:20',
            'dasar_peraturan' => 'required|string|max:50',
            'tmt_gaji_baru' => 'required|date',
            'sk_pangkat_nomor' => 'nullable|string|max:50',
            'sk_pangkat_tanggal' => 'nullable|date',
            'sk_pangkat_pejabat' => 'nullable|string|max:100',
            'sk_pangkat_tmt_gaji' => 'nullable|date',
            'sk_pangkat_masa_kerja' => 'nullable|string|max:20',
        ], [
            'nomor_sk.unique' => 'Nomor SK sudah digunakan pada pengajuan KGB lain.',
        ]);

        DB::transaction(function () use ($request, $data, $id) {
            $pengurusan = KgbPengurusan::lockForUpdate()->findOrFail($id);
            $this->assertVerifierStage($pengurusan, 'operator');

            if (!in_array($pengurusan->status, ['pending', 'proses'], true)) {
                abort(403);
            }

            $dataLama = $pengurusan->getOriginal();
            $pengurusan->update([
                'nomor_sk' => $data['nomor_sk'],
                'tanggal_sk' => $data['tanggal_sk'],
                'pejabat_penetap' => $data['pejabat_penetap'],
                'nip_pejabat' => $data['nip_pejabat'] ?? null,
                'gaji_pokok_lama' => $data['gaji_pokok_lama'],
                'gaji_pokok_baru' => $data['gaji_pokok_baru'],
                'masa_kerja_golongan' => $data['masa_kerja_golongan'],
                'masa_kerja_kgb' => $data['masa_kerja_kgb'],
                'dasar_peraturan' => $data['dasar_peraturan'],
                'tmt_gaji_baru' => $data['tmt_gaji_baru'],
                'sk_pangkat_nomor' => $data['sk_pangkat_nomor'] ?? null,
                'sk_pangkat_tanggal' => $data['sk_pangkat_tanggal'] ?? null,
                'sk_pangkat_pejabat' => $data['sk_pangkat_pejabat'] ?? null,
                'sk_pangkat_tmt_gaji' => $data['sk_pangkat_tmt_gaji'] ?? null,
                'sk_pangkat_masa_kerja' => $data['sk_pangkat_masa_kerja'] ?? null,
                'status' => 'proses',
                'tahap_verifikasi' => 'kasubag_umum',
                'keterangan' => 'Diverifikasi Operator; menunggu verifikasi Kasubag Umum',
            ]);

            KgbLog::create([
                'pengurusan_sk_kgb_id' => $pengurusan->id,
                'pegawai_id' => $pengurusan->pegawai_id,
                'nip' => $pengurusan->nip,
                'nama' => $pengurusan->nama,
                'aktivitas' => 'verifikasi_operator',
                'deskripsi' => 'KGB diverifikasi Operator dan diteruskan ke Kasubag Umum',
                'data_lama' => $dataLama,
                'data_baru' => $pengurusan->getAttributes(),
                'dilakukan_oleh' => Auth::id(),
                'ip_address' => $request->ip(),
                'waktu' => Carbon::now(),
            ]);

            $this->notifyVerifier(
                'kasubag_umum',
                $pengurusan,
                'KGB ' . $pengurusan->nama . ' menunggu verifikasi Anda sebagai Kasubag Umum.'
            );
        });

        $this->broadcastKgbWhatsApp($id, 'operator_forwarded');

        return redirect()->route('kgb.show', $pengurusan->id)
            ->with('success', 'KGB berhasil diverifikasi dan diteruskan ke Kasubag Umum.');
    }

    /**
     * Verifikasi tahap Kasubag Umum atau Kepala Kantor.
     */
    public function verifikasi(Request $request, $id)
    {
        $pegawaiUser = $this->authenticatedPegawai();
        $verifierStage = $pegawaiUser ? $this->verificationStageFor($pegawaiUser) : null;

        if (!in_array($verifierStage, ['kasubag_umum', 'kepala_kantor'], true)) {
            abort(403);
        }

        DB::transaction(function () use ($request, $id, $verifierStage) {
            $pengurusan = KgbPengurusan::lockForUpdate()->findOrFail($id);
            $this->assertVerifierStage($pengurusan, $verifierStage);

            if ($verifierStage === 'kasubag_umum') {
                $pengurusan->update([
                    'tahap_verifikasi' => 'kepala_kantor',
                    'status' => 'proses',
                    'keterangan' => 'Diverifikasi Kasubag Umum; menunggu verifikasi Kepala Kantor',
                ]);

                KgbLog::create([
                    'pengurusan_sk_kgb_id' => $pengurusan->id,
                    'pegawai_id' => $pengurusan->pegawai_id,
                    'nip' => $pengurusan->nip,
                    'nama' => $pengurusan->nama,
                    'aktivitas' => 'verifikasi_kasubag_umum',
                    'deskripsi' => 'KGB diverifikasi Kasubag Umum dan diteruskan ke Kepala Kantor',
                    'data_lama' => ['tahap_verifikasi' => 'kasubag_umum'],
                    'data_baru' => ['tahap_verifikasi' => 'kepala_kantor'],
                    'dilakukan_oleh' => Auth::id(),
                    'ip_address' => $request->ip(),
                    'waktu' => Carbon::now(),
                ]);

                $this->notifyVerifier(
                    'kepala_kantor',
                    $pengurusan,
                    'KGB ' . $pengurusan->nama . ' menunggu verifikasi Anda sebagai Kepala Kantor.'
                );

                return;
            }

            $pegawai = $pengurusan->pegawai;
            if (!$pegawai) {
                abort(404);
            }

            $dataLama = $pegawai->toArray();
            $pegawai->tmt_kgb_terakhir = $pengurusan->tmt_kgb_baru;
            $pegawai->tmt_gaji_terakhir = $pengurusan->tmt_gaji_baru;
            $pegawai->gaji_pokok_saat_ini = $pengurusan->gaji_pokok_baru;
            $pegawai->save();

            KgbRiwayatGaji::create([
                'pegawai_id' => $pegawai->id,
                'gaji_pokok' => $pengurusan->gaji_pokok_baru,
                'tmt_berlaku' => $pengurusan->tmt_gaji_baru,
                'jenis' => 'KGB',
                'nomor_sk' => $pengurusan->nomor_sk,
                'tanggal_sk' => $pengurusan->tanggal_sk,
                'pejabat_penetap' => $pengurusan->pejabat_penetap,
                'dasar_peraturan' => $pengurusan->dasar_peraturan,
            ]);

            $pengurusan->update([
                'status' => 'selesai',
                'tahap_verifikasi' => null,
                'tanggal_selesai' => Carbon::now(),
                'diproses_oleh' => Auth::id(),
                'keterangan' => 'SK KGB selesai diverifikasi Kepala Kantor',
            ]);

            KgbLog::create([
                'pengurusan_sk_kgb_id' => $pengurusan->id,
                'pegawai_id' => $pegawai->id,
                'nip' => $pegawai->nip,
                'nama' => $pegawai->fullname,
                'aktivitas' => 'verifikasi_kepala_kantor',
                'deskripsi' => 'KGB disetujui Kepala Kantor dan proses SK selesai',
                'data_lama' => $dataLama,
                'data_baru' => $pegawai->toArray(),
                'dilakukan_oleh' => Auth::id(),
                'ip_address' => $request->ip(),
                'waktu' => Carbon::now(),
            ]);

            $message = 'KGB ' . $pengurusan->nama . ' telah disetujui Kepala Kantor.';
            $this->notifyApplicant($pengurusan, $message);
        });

        $whatsAppMessageKey = $verifierStage === 'kasubag_umum'
            ? 'kasubag_forwarded'
            : 'head_approved';
        $this->broadcastKgbWhatsApp($id, $whatsAppMessageKey);

        $message = $verifierStage === 'kasubag_umum'
            ? 'KGB berhasil diverifikasi dan diteruskan ke Kepala Kantor.'
            : 'KGB berhasil diverifikasi dan ditandai selesai.';

        return redirect()->route('kgb.show', $id)->with('success', $message);
    }

    /**
     * Generate Word (.docx) dari template
     */
    public function generateWord($id)
    {
        $pengurusan = KgbPengurusan::with(['pegawai'])->findOrFail($id);
        $this->authorizeKgbView($pengurusan);

        if ($pengurusan->status != 'selesai') {
            return redirect()->route('kgb.index')
                ->with('error', 'SK belum selesai diproses.');
        }

        $templatePath = storage_path('app/templates/template_sk_kgb.docx');

        if (!file_exists($templatePath)) {
            return back()->with('error', 'Template SK KGB tidak ditemukan! Letakkan di storage/app/templates/template_sk_kgb.docx');
        }

        $templateProcessor = new TemplateProcessor($templatePath);
        $data = $this->generateSkContent($pengurusan);

        // Isi semua variabel
        $templateProcessor->setValue('nomor_naskah', $data['nomor_naskah']);
        $templateProcessor->setValue('tanggal_naskah', $data['tanggal_naskah']);
        $templateProcessor->setValue('sifat', $data['sifat']);
        $templateProcessor->setValue('hal', $data['hal']);

        $templateProcessor->setValue('nama_pegawai', $data['nama_pegawai']);
        $templateProcessor->setValue('nip', $data['nip']);
        $templateProcessor->setValue('pangkat_jabatan', $data['pangkat_jabatan']);
        $templateProcessor->setValue('instansi', $data['instansi']);
        $templateProcessor->setValue('gaji_pokok_lama', $data['gaji_pokok_lama']);

        $templateProcessor->setValue('pejabat_sk_lama', $data['pejabat_sk_lama']);
        $templateProcessor->setValue('tanggal_sk_lama', $data['tanggal_sk_lama']);
        $templateProcessor->setValue('nomor_sk_lama', $data['nomor_sk_lama']);
        $templateProcessor->setValue('tmt_gaji_lama', $data['tmt_gaji_lama']);
        $templateProcessor->setValue('masa_kerja_golongan', $data['masa_kerja_golongan']);

        $templateProcessor->setValue('gaji_pokok_baru', $data['gaji_pokok_baru']);
        $templateProcessor->setValue('dasar_peraturan', $data['dasar_peraturan']);
        $templateProcessor->setValue('masa_kerja_kgb', $data['masa_kerja_kgb']);
        $templateProcessor->setValue('golongan', $data['golongan']);
        $templateProcessor->setValue('tmt_kgb_baru', $data['tmt_kgb_baru']);
        $templateProcessor->setValue('tmt_kgb_berikutnya', $data['tmt_kgb_berikutnya']);

        $templateProcessor->setValue('jabatan_pengirim', $data['jabatan_pengirim']);
        $templateProcessor->setValue('nama_pengirim', $data['nama_pengirim']);

        // Nama file
        $fileName = "sk_kgb_" . strtolower(str_replace(' ', '_', $pengurusan->nama)) . "_" . date('Y') . ".docx";
        $tempPath = storage_path("app/temp/{$fileName}");

        if (!is_dir(storage_path('app/temp'))) {
            mkdir(storage_path('app/temp'), 0777, true);
        }

        $templateProcessor->saveAs($tempPath);

        return response()->download($tempPath, $fileName)->deleteFileAfterSend(true);
    }

    /**
     * Preview SK KGB (tampilan HTML)
     */
    public function preview($id)
    {
        $pengurusan = KgbPengurusan::with(['pegawai'])->findOrFail($id);
        $this->authorizeKgbView($pengurusan);

        if ($pengurusan->status != 'selesai') {
            return redirect()->route('kgb.index')
                ->with('error', 'SK belum selesai diproses.');
        }

        $data = $this->generateSkContent($pengurusan);
        return view('kgb.preview_sk', compact('pengurusan', 'data'));
    }

    /**
     * Update data pegawai dari form KGB
     */
    public function updatePegawai(Request $request, $id)
    {
        $pegawai = Pegawai::findOrFail($id);

        $request->validate([
            'golongan' => 'required|string|max:10',
            'pangkat' => 'required|string|max:50',
            'jabatan' => 'nullable|string|max:100',
            'tmt_pangkat_terakhir' => 'required|date',
            'gaji_pokok_saat_ini' => 'required|numeric|min:0',
        ]);

        DB::transaction(function () use ($request, $pegawai) {
            $berubah = (
                $pegawai->golongan != $request->golongan ||
                $pegawai->pangkat != $request->pangkat ||
                $pegawai->jabatan != $request->jabatan ||
                $pegawai->tmt_pangkat_terakhir != $request->tmt_pangkat_terakhir ||
                $pegawai->gaji_pokok_saat_ini != $request->gaji_pokok_saat_ini
            );

            if ($berubah) {
                KgbRiwayatPangkat::create([
                    'pegawai_id' => $pegawai->id,
                    'golongan' => $request->golongan,
                    'pangkat' => $request->pangkat,
                    'jabatan' => $request->jabatan ?? $pegawai->jabatan,
                    'tmt_mulai' => $request->tmt_pangkat_terakhir,
                    'nomor_sk' => $request->nomor_sk_pangkat ?? '-',
                    'tanggal_sk' => $request->tanggal_sk_pangkat ?? now(),
                    'pejabat_penetap' => $request->pejabat_penetap ?? '-',
                    'masa_kerja_golongan' => $pegawai->mkg_golongan,
                ]);

                KgbRiwayatGaji::create([
                    'pegawai_id' => $pegawai->id,
                    'gaji_pokok' => $request->gaji_pokok_saat_ini,
                    'tmt_berlaku' => $request->tmt_pangkat_terakhir,
                    'jenis' => 'PANGKAT',
                    'nomor_sk' => $request->nomor_sk_pangkat ?? '-',
                    'tanggal_sk' => $request->tanggal_sk_pangkat ?? now(),
                    'pejabat_penetap' => $request->pejabat_penetap ?? '-',
                    'dasar_peraturan' => 'PP 5/2024',
                ]);

                $pegawai->update([
                    'golongan' => $request->golongan,
                    'pangkat' => $request->pangkat,
                    'jabatan' => $request->jabatan,
                    'tmt_pangkat_terakhir' => $request->tmt_pangkat_terakhir,
                    'gaji_pokok_saat_ini' => $request->gaji_pokok_saat_ini,
                ]);

                return response()->json([
                    'success' => true,
                    'message' => 'Data pegawai berhasil diperbarui!'
                ]);
            }

            return response()->json([
                'success' => false,
                'message' => 'Tidak ada perubahan data.'
            ]);
        });
    }

    /**
     * Kembalikan pengurusan KGB ke Operator untuk diperbaiki.
     */
    public function kembalikanKeOperator(Request $request, $id)
    {
        $pegawaiUser = $this->authenticatedPegawai();
        $verifierStage = $pegawaiUser ? $this->verificationStageFor($pegawaiUser) : null;

        if (!in_array($verifierStage, ['kasubag_umum', 'kepala_kantor'], true)) {
            abort(403);
        }

        $data = $request->validate([
            'alasan' => 'required|string|max:1000',
        ]);

        DB::transaction(function () use ($request, $data, $id, $verifierStage) {
            $pengurusan = KgbPengurusan::lockForUpdate()->findOrFail($id);
            $this->assertVerifierStage($pengurusan, $verifierStage);

            if (!in_array($pengurusan->status, ['pending', 'proses'], true)) {
                abort(403);
            }

            $dataLama = $pengurusan->getOriginal();
            $pengurusan->update([
                'status' => 'proses',
                'tahap_verifikasi' => 'operator',
                'keterangan' => 'Dikembalikan ke Operator untuk diperbaiki',
            ]);

            $namaTahap = $verifierStage === 'kasubag_umum'
                ? 'Kasubag Umum'
                : 'Kepala Kantor';
            $pesan = 'KGB ' . $pengurusan->nama . ' dikembalikan ke Operator oleh '
                . $namaTahap . '. Alasan: ' . $data['alasan'];

            KgbLog::create([
                'pengurusan_sk_kgb_id' => $pengurusan->id,
                'pegawai_id' => $pengurusan->pegawai_id,
                'nip' => $pengurusan->nip,
                'nama' => $pengurusan->nama,
                'aktivitas' => 'pengembalian_ke_operator',
                'deskripsi' => $pesan,
                'data_lama' => $dataLama,
                'data_baru' => $pengurusan->getAttributes(),
                'dilakukan_oleh' => Auth::id(),
                'ip_address' => $request->ip(),
                'waktu' => Carbon::now(),
            ]);

            $this->notifyVerifier('operator', $pengurusan, $pesan);
            $this->notifyApplicant($pengurusan, $pesan);
        });

        $this->broadcastKgbWhatsApp($id, 'returned_to_operator');

        return redirect()->route('kgb.show', $id)
            ->with('success', 'KGB berhasil dikembalikan ke Operator.');
    }

    /**
     * Batalkan pengurusan KGB
     */
    public function batal($id)
    {
        $pengurusan = KgbPengurusan::findOrFail($id);
        $this->assertVerifierStage($pengurusan, 'operator');

        if ($pengurusan->status != 'pending') {
            return redirect()->route('kgb.index')
                ->with('error', 'Pengurusan ini tidak bisa dibatalkan.');
        }

        $pengurusan->update([
            'status' => 'dibatalkan',
            'tahap_verifikasi' => null,
            'keterangan' => 'Dibatalkan oleh operator',
        ]);

        KgbLog::create([
            'pengurusan_sk_kgb_id' => $pengurusan->id,
            'pegawai_id' => $pengurusan->pegawai_id,
            'nip' => $pengurusan->nip,
            'nama' => $pengurusan->nama,
            'aktivitas' => 'batal',
            'deskripsi' => 'Pengurusan KGB dibatalkan',
            'dilakukan_oleh' => Auth::id(),
            'ip_address' => request()->ip(),
            'waktu' => Carbon::now()
        ]);

        $this->notifyApplicant(
            $pengurusan,
            'Pengajuan KGB ' . $pengurusan->nama . ' telah dibatalkan.'
        );

        return redirect()->route('kgb.index')
            ->with('success', 'Pengurusan KGB berhasil dibatalkan.');
    }

    // ============================================================
    // HELPER FUNCTIONS
    // ============================================================

    private function authenticatedPegawai(): ?Pegawai
    {
        $user = Auth::user();

        if (!$user || !$user->nip) {
            return null;
        }

        return Pegawai::where('nip', $user->nip)->first();
    }

    private function verificationStageFor(Pegawai $pegawai): ?string
    {
        foreach (self::VERIFICATION_STAGES as $stage => $pegawaiId) {
            if ((int) $pegawai->id === $pegawaiId) {
                return $stage;
            }
        }

        return null;
    }

    private function assertVerifierStage(KgbPengurusan $pengurusan, string $stage): void
    {
        $pegawai = $this->authenticatedPegawai();

        if (
            !$pegawai
            || $this->verificationStageFor($pegawai) !== $stage
            || $pengurusan->tahap_verifikasi !== $stage
        ) {
            abort(403);
        }
    }

    private function assertFinalApprover(KgbPengurusan $pengurusan): void
    {
        $pegawai = $this->authenticatedPegawai();

        if (
            !$pegawai
            || $this->verificationStageFor($pegawai) !== 'kepala_kantor'
            || !$pengurusan->logs()
                ->where('dilakukan_oleh', Auth::id())
                ->where('aktivitas', 'verifikasi_kepala_kantor')
                ->exists()
        ) {
            abort(403);
        }
    }

    private function authorizeKgbView(KgbPengurusan $pengurusan): void
    {
        $pegawai = $this->authenticatedPegawai();

        if (!$pegawai) {
            abort(403);
        }

        $verifierStage = $this->verificationStageFor($pegawai);

        if (
            $verifierStage
            && (
                $pengurusan->tahap_verifikasi === $verifierStage
                || (int) $pengurusan->pegawai_id === (int) $pegawai->id
                || $pengurusan->logs()->where('dilakukan_oleh', Auth::id())->exists()
            )
        ) {
            return;
        }

        if (
            !$verifierStage
            && (int) $pengurusan->pegawai_id === (int) $pegawai->id
        ) {
            return;
        }

        abort(403);
    }

    private function notifyVerifier(string $stage, KgbPengurusan $pengurusan, string $message): void
    {
        $pegawaiId = self::VERIFICATION_STAGES[$stage];
        $pegawai = Pegawai::find($pegawaiId);
        $user = $pegawai ? User::where('nip', $pegawai->nip)->first() : null;

        if (!$user) {
            Log::warning('Tidak dapat mengirim notifikasi verifikasi KGB: akun verifikator tidak ditemukan.', [
                'kgb_id' => $pengurusan->id,
                'tahap_verifikasi' => $stage,
                'pegawai_id' => $pegawaiId,
            ]);

            return;
        }

        $user->notify(new KgbVerificationNotification(
            (int) $pengurusan->id,
            $pengurusan->nama,
            $pengurusan->nip,
            $stage,
            $message
        ));
    }

    private function broadcastKgbWhatsApp(int $kgbId, string $messageKey): void
    {
        $pengurusan = KgbPengurusan::with('pegawai')->findOrFail($kgbId);
        $recipients = Pegawai::whereIn('id', array_values(self::VERIFICATION_STAGES))->get();
        $url = route('kgb.show', $pengurusan->id);

        if ($pengurusan->pegawai) {
            $recipients->push($pengurusan->pegawai);
        } else {
            Log::warning('Tidak dapat mengirim WhatsApp KGB: data pegawai pemohon tidak ditemukan.', [
                'kgb_id' => $pengurusan->id,
                'pegawai_id' => $pengurusan->pegawai_id,
            ]);
        }

        $sentNumbers = [];

        foreach ($recipients->unique('id') as $recipient) {
            $phone = trim((string) $recipient->no_hp);

            if ($phone === '') {
                Log::warning('Tidak dapat mengirim WhatsApp KGB: nomor telepon pegawai kosong.', [
                    'kgb_id' => $pengurusan->id,
                    'pegawai_id' => $recipient->id,
                ]);

                continue;
            }

            $phoneKey = $this->normalizeWhatsAppPhoneKey($phone);

            if ($phoneKey === '') {
                Log::warning('Tidak dapat mengirim WhatsApp KGB: nomor telepon pegawai tidak valid.', [
                    'kgb_id' => $pengurusan->id,
                    'pegawai_id' => $recipient->id,
                ]);

                continue;
            }

            if (isset($sentNumbers[$phoneKey])) {
                continue;
            }

            $sentNumbers[$phoneKey] = true;

            $linkText = $this->canOpenKgbLink($recipient, $pengurusan)
                ? $this->kgbWhatsAppText('access_link', ['url' => $url])
                : $this->kgbWhatsAppText('no_access_link');
            $message = $this->kgbWhatsAppText($messageKey, [
                'nama' => $pengurusan->nama,
                'tautan' => $linkText,
            ]);

            SendNotification::dispatch([
                'no_hp' => $phone,
                'message' => $message,
            ]);
        }
    }

    private function canOpenKgbLink(Pegawai $recipient, KgbPengurusan $pengurusan): bool
    {
        $userIds = User::where('nip', $recipient->nip)->pluck('id');

        if ($userIds->isEmpty()) {
            return false;
        }

        $verifierStage = $this->verificationStageFor($recipient);

        if (
            ($verifierStage && $pengurusan->tahap_verifikasi === $verifierStage)
            || (int) $pengurusan->pegawai_id === (int) $recipient->id
        ) {
            return true;
        }

        return $pengurusan->logs()
            ->whereIn('dilakukan_oleh', $userIds)
            ->exists();
    }

    private function normalizeWhatsAppPhoneKey(string $phone): string
    {
        $digits = preg_replace('/\D+/', '', $phone);

        if ($digits === '') {
            return '';
        }

        if (substr($digits, 0, 1) === '0') {
            return '62' . substr($digits, 1);
        }

        if (substr($digits, 0, 2) === '62') {
            return $digits;
        }

        if (substr($digits, 0, 1) === '8') {
            return '62' . $digits;
        }

        return $digits;
    }

    private function kgbWhatsAppText(string $key, array $replacements = []): string
    {
        $translationKey = 'kgb.whatsapp.' . $key;
        $text = Lang::get($translationKey, $replacements, 'id');

        if (!is_string($text) || $text === $translationKey) {
            throw new \LogicException('Template WhatsApp KGB tidak ditemukan: ' . $translationKey);
        }

        return $text;
    }

    private function notifyApplicant(KgbPengurusan $pengurusan, string $message): void
    {
        $user = User::where('nip', $pengurusan->nip)->first();

        if (!$user) {
            Log::warning('Tidak dapat mengirim notifikasi KGB: akun pemohon dengan NIP terkait tidak ditemukan.', [
                'kgb_id' => $pengurusan->id,
                'nip' => $pengurusan->nip,
            ]);

            return;
        }

        $user->notify(new KgbVerificationNotification(
            (int) $pengurusan->id,
            $pengurusan->nama,
            $pengurusan->nip,
            null,
            $message
        ));
    }

    /**
     * Generate Nomor SK Otomatis
     */
    /**
     * Standar: TTBBXXX/{kode_instansi}/KPG.630 Tahun YYYY
     * TT, BB, YYYY = tanggal, bulan, tahun Tanggal SK;
     * XXX = nomor urut SK pada Tanggal SK tersebut.
     */
    protected function generateNomorSk(KgbPengurusan $pengurusan, $tanggalSk = null): string
    {
        $tanggal = $tanggalSk ? Carbon::parse($tanggalSk) : Carbon::today();
        $prefix = $tanggal->format('dm');

        // Semua SK lain yang sudah bernomor pada Tanggal SK yang sama (status apa pun).
        // SK yang dibatalkan nomornya dikosongkan, sehingga tidak ikut dihitung.
        $nomorTerpakai = KgbPengurusan::whereDate('tanggal_sk', $tanggal->toDateString())
            ->whereNotNull('nomor_sk')
            ->where('nomor_sk', '!=', '')
            ->where('id', '!=', $pengurusan->id)
            ->pluck('nomor_sk');

        $urutanTerbesar = $nomorTerpakai->reduce(function ($max, $nomor) use ($prefix) {
            if (preg_match('/^' . $prefix . '(\d{3,})\//', trim($nomor), $match)) {
                return max($max, (int) $match[1]);
            }

            return $max;
        }, 0);

        // Nomor yang diketik di luar format tetap dihitung sebagai satu SK pada tanggal itu.
        $urutan = max($urutanTerbesar, $nomorTerpakai->count()) + 1;
        $urutan = str_pad((string) $urutan, 3, '0', STR_PAD_LEFT);
        $kodeInstansi = $pengurusan->kode_instansi ?: '13741';

        return "{$prefix}{$urutan}/{$kodeInstansi}/KPG.630 Tahun {$tanggal->year}";
    }

    /**
     * Saran nomor SK untuk Tanggal SK tertentu (dipanggil saat Tanggal SK di form diubah).
     */
    public function nomorSkSaran(Request $request, $id)
    {
        $pengurusan = KgbPengurusan::findOrFail($id);
        $this->assertVerifierStage($pengurusan, 'operator');

        $data = $request->validate([
            'tanggal' => 'required|date',
        ]);

        return response()->json([
            'nomor_sk' => $this->generateNomorSk($pengurusan, $data['tanggal']),
        ]);
    }
    /**
     * Generate isi SK KGB untuk template
     */
    protected function generateSkContent($pengurusan)
    {
        $bulanIndo = [
            1 => 'Januari',
            2 => 'Februari',
            3 => 'Maret',
            4 => 'April',
            5 => 'Mei',
            6 => 'Juni',
            7 => 'Juli',
            8 => 'Agustus',
            9 => 'September',
            10 => 'Oktober',
            11 => 'November',
            12 => 'Desember'
        ];

        $formatTanggal = function ($tanggal) use ($bulanIndo) {
            if (!$tanggal)
                return '';
            $carbon = Carbon::parse($tanggal);
            return $carbon->format('d') . ' ' . $bulanIndo[(int) $carbon->format('m')] . ' ' . $carbon->format('Y');
        };

        return [
            'nomor_naskah' => $pengurusan->nomor_sk ?? '',
            'tanggal_naskah' => $formatTanggal($pengurusan->tanggal_sk),
            'sifat' => 'Penting',
            'hal' => 'Kenaikan Gaji Berkala',
            'nama_pegawai' => $pengurusan->nama,
            'nip' => $pengurusan->nip,
            'pangkat_jabatan' => $pengurusan->pangkat . ' (' . $pengurusan->golongan . ') / ' . $pengurusan->jabatan,
            'instansi' => $pengurusan->instansi,
            'gaji_pokok_lama' => 'Rp ' . number_format($pengurusan->gaji_pokok_lama, 0, ',', '.') . ',-',

            // =======================================================
            // LANGSUNG AMBIL DARI TABEL PENGURUSAN (Hasil input form)
            // =======================================================
            'pejabat_sk_lama' => $pengurusan->sk_pangkat_pejabat ?? '-',
            'tanggal_sk_lama' => $formatTanggal($pengurusan->sk_pangkat_tanggal),
            'nomor_sk_lama' => $pengurusan->sk_pangkat_nomor ?? '-',
            'tmt_gaji_lama' => $formatTanggal($pengurusan->sk_pangkat_tmt_gaji),
            'masa_kerja_golongan' => $pengurusan->sk_pangkat_masa_kerja ?? '-',

            'gaji_pokok_baru' => 'Rp ' . number_format($pengurusan->gaji_pokok_baru, 0, ',', '.') . ',-',
            'dasar_peraturan' => $pengurusan->dasar_peraturan ?? '',
            'masa_kerja_kgb' => $pengurusan->masa_kerja_kgb ?? '-',
            'golongan' => $pengurusan->golongan,
            'tmt_kgb_baru' => $formatTanggal($pengurusan->tmt_kgb_baru),
            'tmt_kgb_berikutnya' => $formatTanggal($pengurusan->tmt_kgb_berikutnya),
            'jabatan_pengirim' => $pengurusan->pejabat_penetap ?? '',
            'nama_pengirim' => $pengurusan->pejabat_penetap ?? '',
        ];
    }

    public function batalProses($id)
    {
        $pengurusan = KgbPengurusan::findOrFail($id);
        $this->assertFinalApprover($pengurusan);

        if ($pengurusan->status != 'selesai') {
            return back()->with('error', 'Hanya pengurusan yang sudah selesai yang dapat dibatalkan.');
        }

        DB::transaction(function () use ($pengurusan) {
            $pegawai = $pengurusan->pegawai;

            // 1. Hapus riwayat gaji yang tercipta dari SK KGB ini
            KgbRiwayatGaji::where('pegawai_id', $pegawai->id)
                ->where('nomor_sk', $pengurusan->nomor_sk)
                ->where('jenis', 'KGB')
                ->delete();

            // 2. Kembalikan data pegawai ke kondisi sebelum KGB
            $pegawai->tmt_kgb_terakhir = $pengurusan->tmt_kgb_lama;
            $pegawai->tmt_gaji_terakhir = $pengurusan->tmt_gaji_lama;
            $pegawai->gaji_pokok_saat_ini = $pengurusan->gaji_pokok_lama;
            $pegawai->save();

            // 3. Kembalikan status pengurusan ke pending & kosongkan data SK
            $pengurusan->update([
                'status' => 'pending',
                'tahap_verifikasi' => 'operator',
                'nomor_sk' => null,
                'tanggal_sk' => null,
                'pejabat_penetap' => null,
                'nip_pejabat' => null,
                'tanggal_selesai' => null,
                'keterangan' => 'Proses dibatalkan, dikembalikan ke pending',
                'diproses_oleh' => null
            ]);

            // 4. Log aktivitas
            KgbLog::create([
                'pengurusan_sk_kgb_id' => $pengurusan->id,
                'pegawai_id' => $pegawai->id,
                'nip' => $pegawai->nip,
                'nama' => $pegawai->fullname,
                'aktivitas' => 'batal_proses',
                'deskripsi' => 'Proses KGB dibatalkan oleh operator',
                'dilakukan_oleh' => Auth::id(),
                'ip_address' => request()->ip(),
                'waktu' => Carbon::now()
            ]);

            $this->notifyVerifier(
                'operator',
                $pengurusan,
                'KGB ' . $pengurusan->nama . ' dikembalikan ke tahap verifikasi Operator.'
            );
            $this->notifyApplicant(
                $pengurusan,
                'Proses KGB ' . $pengurusan->nama . ' dibatalkan dan dikembalikan ke tahap Operator.'
            );
        });

        $this->broadcastKgbWhatsApp($pengurusan->id, 'rollback_to_operator');

        return back()->with('success', 'Proses KGB berhasil dibatalkan dan dikembalikan ke status Pending.');
    }
}
