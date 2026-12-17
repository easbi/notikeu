@extends('template')

@push('styles')
<link rel="stylesheet" href="{{ asset('adminlte/plugins/datatables-bs4/css/dataTables.bootstrap4.min.css') }}">
<link rel="stylesheet" href="{{ asset('adminlte/plugins/datatables-responsive/css/responsive.bootstrap4.min.css') }}">
<style>
    /* Matikan ikon sort bawaan jquery.dataTables.css agar tidak dobel dengan versi Bootstrap 4 */
    .kgb-table.dataTable thead .sorting,
    .kgb-table.dataTable thead .sorting_asc,
    .kgb-table.dataTable thead .sorting_desc { background-image: none; }
    .kgb-table.dataTable { border-collapse: collapse !important; margin-top: .5rem !important; }
    .kgb-table td { vertical-align: middle; }
    .kgb-table .nama { font-weight: 600; }
    .kgb-table .nip { font-size: .8rem; color: #6c757d; }
    .kgb-toolbar .dt-buttons .btn { margin-right: .25rem; }
    .kgb-filter-status { max-width: 200px; }
    .small-box .inner p { font-weight: 500; }
</style>
@endpush

@section('content')
@php
    $stageLabels = [
        'operator' => 'Operator',
        'kasubag_umum' => 'Kasubag Umum',
        'kepala_kantor' => 'Kepala Kantor',
    ];
@endphp
<div class="content-wrapper">
    <div class="content-header">
        <div class="container-fluid">
            <div class="row mb-2">
                <div class="col-sm-6">
                    <h1 class="m-0"><i class="fas fa-file-contract"></i> Pengurusan KGB</h1>
                </div>
                <div class="col-sm-6">
                    <ol class="breadcrumb float-sm-right">
                        <li class="breadcrumb-item"><a href="#">Home</a></li>
                        <li class="breadcrumb-item active">Pengurusan KGB</li>
                    </ol>
                </div>
            </div>
        </div>
    </div>

    <div class="content">
        <div class="container-fluid">
            @if ($message = Session::get('success'))
                <div class="alert alert-success alert-dismissible">
                    <button type="button" class="close" data-dismiss="alert">×</button>
                    <i class="fas fa-check-circle"></i> {{ $message }}
                </div>
            @endif

            @if ($message = Session::get('error'))
                <div class="alert alert-danger alert-dismissible">
                    <button type="button" class="close" data-dismiss="alert">×</button>
                    <i class="fas fa-exclamation-circle"></i> {{ $message }}
                </div>
            @endif

            {{-- ============ STATISTIK ============ --}}
            @php
                if ($verifierStage) {
                    $cards = [
                        ['bg-warning', 'fa-clock', $stats['total_ongoing'] ?? 0, 'Menunggu Verifikasi Anda'],
                        ['bg-success', 'fa-check-circle', $stats['total_selesai'] ?? 0, 'Selesai'],
                        ['bg-info', 'fa-users', $stats['total_pegawai'] ?? 0, 'Pegawai Aktif'],
                        ['bg-danger', 'fa-calendar-alt', $stats['total_bulan_ini'] ?? 0, 'Pengajuan Bulan Ini'],
                    ];
                } else {
                    $cards = [
                        ['bg-info', 'fa-folder-open', $stats['total_pengajuan'] ?? 0, 'Total Pengajuan Saya'],
                        ['bg-warning', 'fa-clock', $stats['total_ongoing'] ?? 0, 'Sedang Proses'],
                        ['bg-success', 'fa-check-circle', $stats['total_selesai'] ?? 0, 'Sudah Berkas'],
                    ];
                }
                $colClass = count($cards) === 4 ? 'col-lg-3 col-6' : 'col-md-4 col-12';
            @endphp
            <div class="row">
                @foreach ($cards as [$bg, $icon, $value, $label])
                    <div class="{{ $colClass }}">
                        <div class="small-box {{ $bg }}">
                            <div class="inner">
                                <h3>{{ $value }}</h3>
                                <p>{{ $label }}</p>
                            </div>
                            <div class="icon">
                                <i class="fas {{ $icon }}"></i>
                            </div>
                        </div>
                    </div>
                @endforeach
            </div>

            {{-- ============ ANTREAN VERIFIKASI (khusus verifikator) ============ --}}
            @if ($verifierStage)
                <div class="card card-outline card-primary">
                    <div class="card-header">
                        <h3 class="card-title">
                            <i class="fas fa-tasks mr-1"></i>
                            Menunggu Verifikasi {{ $stageLabels[$verifierStage] ?? '' }}
                        </h3>
                        <div class="card-tools">
                            <span class="badge badge-primary">{{ $onGoing->count() }} pengajuan</span>
                            <button type="button" class="btn btn-tool" data-card-widget="collapse">
                                <i class="fas fa-minus"></i>
                            </button>
                        </div>
                    </div>
                    <div class="card-body">
                        <table id="tabel-antrean-kgb" class="table table-bordered table-hover table-striped kgb-table dt-responsive w-100">
                            <thead class="thead-light">
                                <tr>
                                    <th class="text-center" style="width: 40px">No</th>
                                    <th>Nama / NIP</th>
                                    <th class="text-center">Golongan</th>
                                    <th class="text-center">TMT KGB</th>
                                    <th class="text-center">Status</th>
                                    <th class="text-center" style="width: 150px">Aksi</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($onGoing as $item)
                                    <tr>
                                        <td class="text-center"></td>
                                        <td>
                                            <div class="nama">{{ $item->nama }}</div>
                                            <div class="nip">{{ $item->nip }}</div>
                                        </td>
                                        <td class="text-center"><span class="badge badge-secondary">{{ $item->golongan }}</span></td>
                                        <td class="text-center" data-order="{{ optional($item->tmt_kgb_baru)->format('Y-m-d') }}">
                                            {{ optional($item->tmt_kgb_baru)->format('d-m-Y') ?? '-' }}
                                        </td>
                                        <td class="text-center">
                                            <span class="badge badge-{{ $item->status_badge }}">{{ $item->status_label }}</span>
                                        </td>
                                        <td class="text-center text-nowrap">
                                            <a href="{{ route('kgb.show', $item->id) }}" class="btn btn-sm btn-info" title="Detail">
                                                <i class="fas fa-eye"></i>
                                            </a>
                                            <a href="{{ route('kgb.proses-form', $item->id) }}" class="btn btn-sm btn-success" title="Verifikasi">
                                                <i class="fas fa-check"></i> Verifikasi
                                            </a>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
            @endif

            {{-- ============ RIWAYAT ============ --}}
            <div class="card card-outline card-secondary">
                <div class="card-header">
                    <h3 class="card-title">
                        <i class="fas fa-history mr-1"></i>
                        {{ $verifierStage ? 'Riwayat Pengajuan KGB' : 'Riwayat Pengajuan KGB Saya' }}
                    </h3>
                    <div class="card-tools">
                        <span class="badge badge-secondary">{{ $riwayat->count() }} data</span>
                        <button type="button" class="btn btn-tool" data-card-widget="collapse">
                            <i class="fas fa-minus"></i>
                        </button>
                    </div>
                </div>
                <div class="card-body">
                    <div class="form-inline mb-2">
                        <label for="filter-status-riwayat" class="mr-2 small text-muted">Status:</label>
                        <select id="filter-status-riwayat" class="form-control form-control-sm kgb-filter-status">
                            <option value="">Semua</option>
                            <option value="Sedang Proses">Sedang Proses</option>
                            <option value="Sudah Berkas">Sudah Berkas</option>
                        </select>
                    </div>

                    <table id="tabel-riwayat-kgb" class="table table-bordered table-hover table-striped kgb-table dt-responsive w-100">
                        <thead class="thead-light">
                            <tr>
                                <th class="text-center" style="width: 40px">No</th>
                                <th>Nama / NIP</th>
                                <th class="text-center">Golongan</th>
                                <th class="text-center">TMT KGB</th>
                                <th class="text-center">Status</th>
                                <th>Nomor SK</th>
                                <th class="text-center">Tanggal Selesai</th>
                                <th class="text-center">Aksi</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($riwayat as $item)
                                @php
                                    $sudahBerkas = $item->status == 'selesai';
                                    $tahap = $stageLabels[$item->tahap_verifikasi] ?? null;
                                @endphp
                                <tr>
                                    <td class="text-center"></td>
                                    <td>
                                        <div class="nama">{{ $item->nama }}</div>
                                        <div class="nip">{{ $item->nip }}</div>
                                    </td>
                                    <td class="text-center"><span class="badge badge-secondary">{{ $item->golongan }}</span></td>
                                    <td class="text-center" data-order="{{ optional($item->tmt_kgb_baru)->format('Y-m-d') }}">
                                        {{ optional($item->tmt_kgb_baru)->format('d-m-Y') ?? '-' }}
                                    </td>
                                    <td class="text-center" data-search="{{ $sudahBerkas ? 'Sudah Berkas' : 'Sedang Proses' }}">
                                        @if ($sudahBerkas)
                                            <span class="badge badge-success"><i class="fas fa-check-circle"></i> Sudah Berkas</span>
                                        @else
                                            <span class="badge badge-warning"><i class="fas fa-clock"></i> Sedang Proses</span>
                                            @if ($tahap)
                                                <div class="small text-muted">di {{ $tahap }}</div>
                                            @endif
                                        @endif
                                    </td>
                                    <td>{{ $item->nomor_sk ?: '-' }}</td>
                                    <td class="text-center" data-order="{{ optional($item->tanggal_selesai)->format('Y-m-d') }}">
                                        {{ optional($item->tanggal_selesai)->format('d-m-Y') ?? '-' }}
                                    </td>
                                    <td class="text-center text-nowrap">
                                        <div class="btn-group btn-group-sm">
                                            <a href="{{ route('kgb.show', $item->id) }}" class="btn btn-info" title="Detail">
                                                <i class="fas fa-eye"></i>
                                            </a>
                                            @if ($sudahBerkas)
                                                <a href="{{ route('kgb.preview', $item->id) }}" class="btn btn-secondary" title="Preview SK" target="_blank">
                                                    <i class="fas fa-file-alt"></i>
                                                </a>
                                                <a href="{{ route('kgb.word', $item->id) }}" class="btn btn-primary" title="Download Word" target="_blank">
                                                    <i class="fas fa-file-word"></i>
                                                </a>
                                            @endif
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>
@endsection

@push('scripts')
<script src="{{ asset('adminlte/plugins/datatables-bs4/js/dataTables.bootstrap4.min.js') }}"></script>
<script src="{{ asset('adminlte/plugins/datatables-responsive/js/dataTables.responsive.min.js') }}"></script>
<script src="{{ asset('adminlte/plugins/datatables-responsive/js/responsive.bootstrap4.min.js') }}"></script>
<script>
    $(function () {
        if (!$.fn.DataTable) {
            return;
        }

        var bahasa = {
            search: '',
            searchPlaceholder: 'Cari nama, NIP, nomor SK...',
            lengthMenu: 'Tampilkan _MENU_ data',
            info: 'Menampilkan _START_ - _END_ dari _TOTAL_ data',
            infoEmpty: 'Tidak ada data',
            infoFiltered: '(disaring dari _MAX_ data)',
            zeroRecords: 'Data tidak ditemukan',
            paginate: { first: 'Awal', last: 'Akhir', previous: '&lsaquo;', next: '&rsaquo;' }
        };

        // Nomor urut mengikuti urutan & filter yang sedang tampil
        function penomoran(api) {
            api.column(0, { search: 'applied', order: 'applied' }).nodes().each(function (cell, i) {
                cell.innerHTML = i + 1;
            });
        }

        var antrean = $('#tabel-antrean-kgb');
        if (antrean.length) {
            var tabelAntrean = antrean.DataTable({
                responsive: true,
                autoWidth: false,
                pageLength: 10,
                order: [[3, 'asc']],
                columnDefs: [
                    { orderable: false, searchable: false, targets: [0, 5] },
                    { responsivePriority: 1, targets: 1 },
                    { responsivePriority: 2, targets: 5 }
                ],
                language: $.extend({}, bahasa, { emptyTable: 'Tidak ada pengajuan yang menunggu verifikasi Anda' })
            });
            tabelAntrean.on('order.dt search.dt draw.dt', function () { penomoran(tabelAntrean); });
            penomoran(tabelAntrean);
        }

        var riwayat = $('#tabel-riwayat-kgb');
        if (riwayat.length) {
            var opsiRiwayat = {
                responsive: true,
                autoWidth: false,
                pageLength: 10,
                lengthMenu: [[10, 25, 50, -1], [10, 25, 50, 'Semua']],
                order: [],
                columnDefs: [
                    { orderable: false, searchable: false, targets: [0, 7] },
                    { responsivePriority: 1, targets: 1 },
                    { responsivePriority: 2, targets: 4 },
                    { responsivePriority: 3, targets: 7 }
                ],
                language: $.extend({}, bahasa, { emptyTable: 'Belum ada riwayat pengajuan KGB' })
            };

            // Tombol ekspor (jika plugin Buttons tersedia)
            if ($.fn.dataTable.Buttons) {
                var kolomEkspor = {
                    columns: [1, 2, 3, 4, 5, 6],
                    format: {
                        body: function (data) {
                            return String(data).replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim();
                        }
                    }
                };
                opsiRiwayat.dom =
                    "<'row kgb-toolbar'<'col-md-6'B><'col-md-6'f>>" +
                    "<'row'<'col-sm-12'tr>>" +
                    "<'row'<'col-md-4'l><'col-md-4'i><'col-md-4'p>>";
                opsiRiwayat.buttons = [
                    { extend: 'excelHtml5', text: '<i class="fas fa-file-excel"></i> Excel', className: 'btn btn-sm btn-success', title: 'Riwayat Pengajuan KGB', exportOptions: kolomEkspor },
                    { extend: 'print', text: '<i class="fas fa-print"></i> Cetak', className: 'btn btn-sm btn-secondary', title: 'Riwayat Pengajuan KGB', exportOptions: kolomEkspor }
                ];
            }

            var tabelRiwayat = riwayat.DataTable(opsiRiwayat);
            tabelRiwayat.on('order.dt search.dt draw.dt', function () { penomoran(tabelRiwayat); });
            penomoran(tabelRiwayat);

            $('#filter-status-riwayat').on('change', function () {
                var nilai = $(this).val();
                tabelRiwayat.column(4).search(nilai ? '^' + nilai + '$' : '', true, false).draw();
            });
        }
    });
</script>
@endpush
