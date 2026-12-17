@extends('template')

@section('content')
    @php
        // Ambil data pegawai ID 2 untuk default Pejabat Penetap
        $pejabatId2 = \App\Models\Pegawai::find(2);
        $namaPejabat = $pejabatId2 ? $pejabatId2->fullname : 'Kepala Badan Pusat Statistik Kota Padang Panjang';
        $nipPejabat = $pejabatId2 ? $pejabatId2->nip : '';

        $formValues = [
            'gaji_pokok_lama' => $pengurusan->gaji_pokok_lama ?? $gaji_lama,
            'gaji_pokok_baru' => $pengurusan->gaji_pokok_baru ?? $gaji_baru,
            'masa_kerja_golongan' => $pengurusan->masa_kerja_golongan ?? $masa_kerja_golongan,
            'masa_kerja_kgb' => $pengurusan->masa_kerja_kgb ?? $masa_kerja_kgb,
            'dasar_peraturan' => $pengurusan->dasar_peraturan ?? 'PP 5/2024',
            'tmt_gaji_baru' => $pengurusan->tmt_gaji_baru
                ? $pengurusan->tmt_gaji_baru->format('Y-m-d')
                : $pengurusan->tmt_kgb_baru->format('Y-m-d'),
            'nomor_sk' => $pengurusan->nomor_sk ?? $nomor_sk_saran,
            'tanggal_sk' => $pengurusan->tanggal_sk
                ? $pengurusan->tanggal_sk->format('Y-m-d')
                : date('Y-m-d'),
            'pejabat_penetap' => $pengurusan->pejabat_penetap ?? $namaPejabat,
            'nip_pejabat' => $pengurusan->nip_pejabat ?? $nipPejabat,
            'sk_pangkat_nomor' => $pengurusan->sk_pangkat_nomor ?? ($sk_terakhir['nomor'] ?? '-'),
            'sk_pangkat_tanggal' => $pengurusan->sk_pangkat_tanggal
                ? $pengurusan->sk_pangkat_tanggal->format('Y-m-d')
                : ($sk_terakhir['tanggal']
                    ? \Carbon\Carbon::parse($sk_terakhir['tanggal'])->format('Y-m-d')
                    : ''),
            'sk_pangkat_pejabat' => $pengurusan->sk_pangkat_pejabat
                ?? ($sk_terakhir['pejabat'] ?? 'Kepala Instansi'),
            'sk_pangkat_tmt_gaji' => $pengurusan->sk_pangkat_tmt_gaji
                ? $pengurusan->sk_pangkat_tmt_gaji->format('Y-m-d')
                : ($sk_terakhir['tmt']
                    ? \Carbon\Carbon::parse($sk_terakhir['tmt'])->format('Y-m-d')
                    : ''),
            'sk_pangkat_masa_kerja' => $pengurusan->sk_pangkat_masa_kerja ?? $masa_kerja_golongan,
        ];

        if (!$readOnly) {
            foreach ($formValues as $field => $value) {
                $formValues[$field] = old($field, $value);
            }
        }
    @endphp
    <div class="content-wrapper">
        <div class="content-header">
            <div class="container-fluid">
                <div class="row mb-2">
                    <div class="col-sm-6">
                <h1 class="m-0"><i class="fas fa-edit"></i>
                    {{ $readOnly ? 'Verifikasi Kenaikan Gaji Berkala' : 'Proses Kenaikan Gaji Berkala' }}</h1>
                    </div>
                    <div class="col-sm-6">
                        <ol class="breadcrumb float-sm-right">
                            <li class="breadcrumb-item"><a href="#">Home</a></li>
                            <li class="breadcrumb-item"><a href="{{ route('kgb.index') }}">Pengurusan KGB</a></li>
                            <li class="breadcrumb-item active">Proses</li>
                        </ol>
                    </div>
                </div>
            </div>
        </div>

        <div class="content">
            <div class="container-fluid">
                @if (!$readOnly && $errors->any())
                    <div class="alert alert-danger alert-dismissible">
                        <button type="button" class="close" data-dismiss="alert">×</button>
                        <i class="fas fa-exclamation-circle"></i> Data belum dapat disimpan:
                        <ul class="mb-0">
                            @foreach ($errors->all() as $error)
                                <li>{{ $error }}</li>
                            @endforeach
                        </ul>
                    </div>
                @endif

                @if (!$readOnly)
                    <form action="{{ route('kgb.proses', $pengurusan->id) }}" method="POST">
                        @csrf
                @endif

                    {{-- ============ DATA PEGAWAI ============ --}}
                    <div class="card">
                        <div class="card-header bg-primary text-white">
                            <h5 class="mb-0"><i class="fas fa-user"></i> Data Pegawai</h5>
                        </div>
                        <div class="card-body">
                            <div class="row">
                                <div class="col-md-6">
                                    <table class="table table-sm table-bordered">
                                        <tr>
                                            <th width="35%">Nama</th>
                                            <td>{{ $pegawai->fullname }}</td>
                                        </tr>
                                        <tr>
                                            <th>NIP</th>
                                            <td>{{ $pegawai->nip }}</td>
                                        </tr>
                                        <tr>
                                            <th>Golongan</th>
                                            <td><span class="badge badge-secondary">{{ $pegawai->golongan }}</span></td>
                                        </tr>
                                        <tr>
                                            <th>Pangkat</th>
                                            <td>{{ $pegawai->pangkat }}</td>
                                        </tr>
                                        <tr>
                                            <th>Jabatan</th>
                                            <td>{{ $pegawai->jabatan ?? '-' }}</td>
                                        </tr>
                                    </table>
                                </div>
                                <div class="col-md-6">
                                    <table class="table table-sm table-bordered">
                                        <tr>
                                            <th width="35%">TMT CPNS</th>
                                            <td>{{ $tmt_cpns ? $tmt_cpns->format('d-m-Y') : '-' }}</td>
                                        </tr>
                                        <tr>
                                            <th>TMT Pangkat</th>
                                            <td>{{ $pegawai->tmt_pangkat_terakhir ? $pegawai->tmt_pangkat_terakhir->format('d-m-Y') : '-' }}</td>
                                        </tr>
                                        <tr>
                                            <th>TMT KGB Baru</th>
                                            <td><strong>{{ $pengurusan->tmt_kgb_baru->format('d-m-Y') }}</strong></td>
                                        </tr>
                                        <tr>
                                            <th>Kenaikan y.a.d</th>
                                            <td>{{ $pengurusan->tmt_kgb_berikutnya->format('d-m-Y') }}</td>
                                        </tr>
                                    </table>
                                </div>
                            </div>
                        </div>
                    </div>

                    {{-- ============ DATA KENAIKAN GAJI ============ --}}
                    <div class="card">
                        <div class="card-header bg-success text-white">
                            <h5 class="mb-0"><i class="fas fa-calculator"></i> Data Kenaikan Gaji</h5>
                        </div>
                        <div class="card-body">
                            <div class="row">
                                <div class="col-md-6">
                                    <div class="form-group">
                                        <label>Gaji Pokok Lama <span class="text-danger">*</span></label>
                                        <input type="number" name="gaji_pokok_lama" class="form-control"
                                            value="{{ $formValues['gaji_pokok_lama'] }}" required
                                            @if ($readOnly) disabled @endif>
                                        <small class="text-muted">Dari database: Rp {{ number_format($gaji_lama, 0, ',', '.') }}</small>
                                    </div>
                                </div>
                                <div class="col-md-6">
                                    <div class="form-group">
                                        <label>Gaji Pokok Baru <span class="text-danger">*</span></label>
                                        <input type="number" name="gaji_pokok_baru" class="form-control"
                                            value="{{ $formValues['gaji_pokok_baru'] }}" required
                                            @if ($readOnly) disabled @endif>
                                        <small class="text-muted">Dari tabel referensi: Rp {{ number_format($gaji_baru, 0, ',', '.') }}</small>
                                    </div>
                                </div>
                            </div>
                            <div class="row">
                                <div class="col-md-6">
                                    <div class="form-group">
                                        <label>Masa Kerja Golongan Pada tanggal tersebut <span class="text-danger">*</span></label>
                                        <input type="text" name="masa_kerja_golongan" class="form-control"
                                            value="{{ $formValues['masa_kerja_golongan'] }}" required
                                            @if ($readOnly) disabled @endif>
                                        <small class="text-muted">Sesuai aturan segaris & MKG awal</small>
                                    </div>
                                </div>
                                <div class="col-md-6">
                                    <div class="form-group">
                                        <label>Masa Kerja KGB <span class="text-danger">*</span></label>
                                        <input type="text" name="masa_kerja_kgb" class="form-control"
                                            value="{{ $formValues['masa_kerja_kgb'] }}" required
                                            @if ($readOnly) disabled @endif>
                                        <small class="text-muted">MKS disesuaikan dengan aturan segaris</small>
                                    </div>
                                </div>
                            </div>
                            <div class="row">
                                <div class="col-md-6">
                                    <div class="form-group">
                                        <label>Dasar Peraturan <span class="text-danger">*</span></label>
                                        <input type="text" name="dasar_peraturan" class="form-control"
                                            value="{{ $formValues['dasar_peraturan'] }}" required
                                            @if ($readOnly) disabled @endif>
                                    </div>
                                </div>
                                <div class="col-md-6">
                                    <div class="form-group">
                                        <label>TMT Gaji Baru <span class="text-danger">*</span></label>
                                        <input type="date" name="tmt_gaji_baru" class="form-control"
                                            value="{{ $formValues['tmt_gaji_baru'] }}" required
                                            @if ($readOnly) disabled @endif>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    {{-- ============ DATA SK KGB ============ --}}
                    <div class="card">
                        <div class="card-header bg-secondary text-white">
                            <h5 class="mb-0"><i class="fas fa-file-alt"></i> Data SK KGB</h5>
                        </div>
                        <div class="card-body">
                            <div class="row">
                                <div class="col-md-4">
                                    <div class="form-group">
                                        <label>Nomor SK <span class="text-danger">*</span></label>
                                        <input type="text" name="nomor_sk" id="nomor_sk"
                                            class="form-control @error('nomor_sk') is-invalid @enderror"
                                            value="{{ $formValues['nomor_sk'] }}" required
                                            @if ($readOnly) disabled @endif>
                                        @error('nomor_sk')
                                            <span class="invalid-feedback d-block">{{ $message }}</span>
                                        @enderror
                                        @unless ($readOnly)
                                            <small class="text-muted">
                                                Saran: <span id="nomor_sk_saran">{{ $nomor_sk_saran }}</span>
                                                <a href="#" id="pakai_nomor_sk_saran" class="ml-1">(pakai)</a>
                                            </small>
                                            <small class="form-text text-muted">Format: TTBBXXX/13741/KPG.630 Tahun YYYY, mengikuti Tanggal SK.</small>
                                        @endunless
                                    </div>
                                </div>
                                <div class="col-md-4">
                                    <div class="form-group">
                                        <label>Tanggal SK <span class="text-danger">*</span></label>
                                        <input type="date" name="tanggal_sk" id="tanggal_sk" class="form-control"
                                            value="{{ $formValues['tanggal_sk'] }}" required
                                            @if ($readOnly) disabled @endif>
                                    </div>
                                </div>
                                <div class="col-md-4">
                                    <div class="form-group">
                                        <label>Pejabat Penetap <span class="text-danger">*</span></label>
                                        <input type="text" name="pejabat_penetap" class="form-control"
                                            value="{{ $formValues['pejabat_penetap'] }}" required
                                            @if ($readOnly) disabled @endif>
                                    </div>
                                </div>
                            </div>
                            <div class="row">
                                <div class="col-md-4">
                                    <div class="form-group">
                                        <label>NIP Pejabat</label>
                                        <input type="text" name="nip_pejabat" class="form-control"
                                            value="{{ $formValues['nip_pejabat'] }}" placeholder="NIP Pejabat"
                                            @if ($readOnly) disabled @endif>
                                    </div>
                                </div>

                                {{-- MENGGUNAKAN VARIABEL $sk_terakhir DARI CONTROLLER --}}
                                <div class="col-md-4">
                                    <div class="form-group">
                                        <label>SK Pangkat / KGB Terakhir (Nomor)</label>
                                        <input type="text" name="sk_pangkat_nomor" class="form-control"
                                            value="{{ $formValues['sk_pangkat_nomor'] }}"
                                            @if ($readOnly) disabled @endif>
                                        <small class="text-muted">Otomatis dari SK terbaru</small>
                                    </div>
                                </div>
                                <div class="col-md-4">
                                    <div class="form-group">
                                        <label>SK Pangkat / KGB Terakhir (Tanggal)</label>
                                        <input type="date" name="sk_pangkat_tanggal" class="form-control"
                                            value="{{ $formValues['sk_pangkat_tanggal'] }}"
                                            @if ($readOnly) disabled @endif>
                                    </div>
                                </div>
                            </div>
                            <div class="row">
                                <div class="col-md-4">
                                    <div class="form-group">
                                        <label>Pejabat SK Terakhir</label>
                                        <input type="text" name="sk_pangkat_pejabat" class="form-control"
                                            value="{{ $formValues['sk_pangkat_pejabat'] }}"
                                            @if ($readOnly) disabled @endif>
                                    </div>
                                </div>
                                <div class="col-md-4">
                                    <div class="form-group">
                                        <label>TMT Gaji SK Terakhir</label>
                                        <input type="date" name="sk_pangkat_tmt_gaji" class="form-control"
                                            value="{{ $formValues['sk_pangkat_tmt_gaji'] }}"
                                            @if ($readOnly) disabled @endif>
                                    </div>
                                </div>
                                <div class="col-md-4">
                                    <div class="form-group">
                                        <label>Masa Kerja Golongan (SK Terakhir)</label>
                                        <input type="text" name="sk_pangkat_masa_kerja" class="form-control"
                                            value="{{ $formValues['sk_pangkat_masa_kerja'] }}"
                                            @if ($readOnly) disabled @endif>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    {{-- ============ TOMBOL ============ --}}
                    <div class="row mt-3">
                        <div class="col-md-12">
                            @if (!$readOnly)
                                <a href="{{ route('kgb.index') }}" class="btn btn-secondary">
                                    <i class="fas fa-arrow-left"></i> Batal
                                </a>
                                <button type="submit" class="btn btn-success float-right">
                                    <i class="fas fa-check"></i> Verifikasi
                                </button>
                            @endif
                        </div>
                    </div>
                @if (!$readOnly)
                    </form>
                @else
                    <div class="row">
                        <div class="col-md-12">
                            <a href="{{ route('kgb.index') }}" class="btn btn-secondary">
                                <i class="fas fa-arrow-left"></i> Kembali
                            </a>
                            <form action="{{ route('kgb.verifikasi', $pengurusan->id) }}" method="POST" class="d-inline">
                                @csrf
                                <button type="submit" class="btn btn-success">
                                    <i class="fas fa-check"></i> Verifikasi Disetujui
                                </button>
                            </form>
                            <form action="{{ route('kgb.kembalikan-ke-operator', $pengurusan->id) }}" method="POST"
                                class="d-inline">
                                @csrf
                                <div class="form-group mt-3">
                                    <label for="alasan-pengembalian">Alasan pengembalian ke Operator</label>
                                    <textarea id="alasan-pengembalian" name="alasan" class="form-control" rows="2"
                                        maxlength="1000" required>{{ old('alasan') }}</textarea>
                                    @error('alasan')
                                        <span class="text-danger">{{ $message }}</span>
                                    @enderror
                                </div>
                                <button type="submit" class="btn btn-warning">
                                    <i class="fas fa-undo"></i> Kembalikan ke Operator
                                </button>
                            </form>
                        </div>
                    </div>
                @endif
            </div>
        </div>
    </div>
@endsection

@unless ($readOnly)
@push('scripts')
<script>
    (function () {
        var inputNomor = document.getElementById('nomor_sk');
        var inputTanggal = document.getElementById('tanggal_sk');
        var teksSaran = document.getElementById('nomor_sk_saran');
        var tombolPakai = document.getElementById('pakai_nomor_sk_saran');
        if (!inputNomor || !inputTanggal || !teksSaran) {
            return;
        }

        var urlSaran = @json(route('kgb.nomor-sk-saran', $pengurusan->id));

        // Nomor ikut diperbarui hanya jika operator belum mengetik nomor sendiri
        function nomorBelumDiubah() {
            return inputNomor.value.trim() === '' || inputNomor.value.trim() === teksSaran.textContent.trim();
        }

        inputTanggal.addEventListener('change', function () {
            if (!inputTanggal.value) {
                return;
            }

            var ikutiSaran = nomorBelumDiubah();
            fetch(urlSaran + '?tanggal=' + encodeURIComponent(inputTanggal.value), {
                headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                credentials: 'same-origin'
            })
                .then(function (res) { return res.ok ? res.json() : Promise.reject(res); })
                .then(function (data) {
                    teksSaran.textContent = data.nomor_sk;
                    if (ikutiSaran) {
                        inputNomor.value = data.nomor_sk;
                    }
                })
                .catch(function () { /* biarkan saran lama bila gagal */ });
        });

        if (tombolPakai) {
            tombolPakai.addEventListener('click', function (e) {
                e.preventDefault();
                inputNomor.value = teksSaran.textContent.trim();
            });
        }
    })();
</script>
@endpush
@endunless
