# Desain: Pengembalian Verifikasi KGB ke Operator

## Tujuan

Kasubag Umum atau Kepala Kantor dapat mengembalikan pengurusan KGB langsung ke Operator untuk diperbaiki. Setelah dikirim ulang, KGB harus melewati kembali seluruh urutan Operator → Kasubag Umum → Kepala Kantor.

## Cakupan dan batasan

- Aksi pengembalian hanya tersedia bagi verifikator yang sedang mendapat giliran pada tahap Kasubag Umum atau Kepala Kantor.
- Pengembalian mengatur tahap aktif menjadi `operator` dan mempertahankan status `proses`.
- Data SK yang sudah diisi tetap tersimpan agar Operator dapat memperbaikinya; belum ada perubahan gaji karena perubahan gaji hanya diterapkan pada persetujuan final.
- Alasan pengembalian wajib diisi, disimpan pada `KgbLog`, dan dikirim bersama notifikasi kepada Operator serta pemohon.
- Riwayat persetujuan/pengembalian tidak dihapus. Pengajuan ulang berjalan melalui ketiga tahap dari awal.
- Tidak ada perubahan pada pembatalan KGB yang sudah selesai, role mapping, atau skema database. Implementasi memakai log dan notifikasi yang sudah tersedia.

## Pendekatan

1. **Kembali langsung ke Operator (dipilih):** satu aksi dari Kasubag maupun Kepala; konsisten dengan keputusan pengguna dan memastikan semua tahap memeriksa ulang setelah perbaikan.
2. **Mundur satu tahap:** Kepala mengembalikan ke Kasubag, lalu Kasubag dapat mengembalikan ke Operator; mempertahankan pemeriksaan bertingkat, tetapi memperlambat koreksi dan bukan alur yang dipilih.
3. **Membatalkan pengajuan:** mengakhiri proses, bukan mengirimnya untuk diperbaiki; perilaku pembatalan terpisah sudah ada.

## Perilaku yang direncanakan

`Kasubag/Kepala memilih "Kembalikan ke Operator" + alasan → tahap aktif Operator → Operator memperbaiki/mengirim ulang → Kasubag → Kepala`

Transisi dilakukan secara atomik, dicek terhadap tahap dan identitas verifikator yang sedang aktif, dicatat di `KgbLog`, dan mengirim notifikasi kepada Operator serta pemohon. Aksi ini tidak mengubah data pegawai atau riwayat gaji.
