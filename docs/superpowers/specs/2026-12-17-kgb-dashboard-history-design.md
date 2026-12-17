# Desain: Riwayat KGB untuk pemohon dan verifikator

## Tujuan dan cakupan

Pegawai yang diusulkan untuk KGB dapat melihat pengajuannya pada riwayat. Verifikator Operator, Kasubag Umum, dan Kepala dapat melihat riwayat KGB seluruh pegawai. Daftar pengajuan aktif dan tindakan verifikasi tetap dibatasi pada tahap masing-masing.

## Pendekatan

- **Dipilih:** Isi data `riwayat` pada halaman KGB yang benar-benar tersedia (`kgb.index`), untuk pemohon maupun ketiga verifier. Pertahankan filter antrean aktif per tahap. Ini memberi visibilitas riwayat tanpa memperluas kewenangan tindakan.
- **Riwayat selesai saja:** Tidak mencakup pengajuan pemohon yang masih berjalan, sehingga tidak memenuhi kebutuhan riwayat pengajuan.
- **Semua pengajuan aktif sebagai antrean semua verifier:** Menghapus pembatasan tahap dan berisiko memperluas akses tindakan; tidak dipilih.

## Rancangan dan batasan

Controller `KgbPengurusanController@index` akan mengirim riwayat sesuai peran; view `kgb.index` sudah memiliki bagian riwayat yang menggunakan data tersebut. Riwayat pemohon mencakup pengajuannya, termasuk yang belum selesai; riwayat verifier mencakup semua pegawai. Antrean `onGoing` tetap menggunakan tahap verifier. `KgbDashboardController` mengarah ke view `kgb.dashboard` yang tidak tersedia, jadi bukan lokasi tampilan aktif untuk perubahan ini.

Statistik `total_selesai` untuk pemohon tetap menghitung pengajuan berstatus selesai saja. Perubahan tidak mengubah alur verifikasi, otorisasi detail/tindakan, maupun format UI riwayat yang ada.
