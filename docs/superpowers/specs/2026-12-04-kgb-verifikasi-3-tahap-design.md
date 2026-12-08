# Desain: Verifikasi KGB Tiga Tahap

## Tujuan

Tambahkan alur verifikasi berurutan untuk setiap pengurusan KGB agar perubahan data gaji dan status selesai baru diterapkan setelah disetujui Operator, Kasubag Umum, dan Kepala Kantor.

## Cakupan dan batasan

- Operator meninjau dan dapat memperbaiki data SK yang telah disiapkan sistem, lalu memverifikasi.
- Kasubag Umum dan Kepala Kantor hanya melihat antrean tahap masing-masing dan memverifikasi.
- Setiap tahap mencatat pelaku dan waktu di `KgbLog`; antrean tahap aktif disimpan pada kolom baru di pengurusan KGB.
- Notifikasi database ditampilkan di aplikasi dan dikirim kepada verifikator berikutnya; setelah persetujuan Kepala Kantor, pemohon menerima notifikasi database dan WhatsApp.
- Tahap awal pengurusan adalah Operator. Catatan lama yang belum selesai dimulai pada tahap Operator; catatan selesai tidak memiliki tahap aktif.
- Peran verifikator ditetapkan tetap berdasarkan `Pegawai.id`: Operator `3`, Kasubag Umum `14`, dan Kepala Kantor `2`.
- Akun pemohon untuk notifikasi database dicari melalui NIP `User` yang cocok dengan NIP `Pegawai`.
- Database legacy sudah memiliki `users.nip`, tetapi migration Laravel saat ini belum mendefinisikannya; migration tambahan perlu menyediakan kolom tersebut pada instalasi baru tanpa menduplikasi kolom pada database legacy.
- Di luar cakupan: pengelolaan role melalui UI, alur penolakan/pengembalian, dan perubahan perilaku KGB di luar proses verifikasi.
- Queue Laravel saat ini memakai driver `sync`; notifikasi mengikuti konfigurasi deployment. Pengiriman asynchronous membutuhkan driver queue dan worker aktif.

## Pendekatan

1. **Kolom tahap terpisah + `KgbLog` (dipilih):** mempertahankan status umum `pending/proses/selesai` dan memakai log yang sudah tersedia. Perubahan kecil dan kompatibel dengan query/dashboard lama.
2. **Memperluas nilai status:** tahap verifikasi masuk ke status utama, tetapi semua pemakai status lama harus disesuaikan.
3. **Tabel persetujuan baru:** menyimpan setiap tahap secara terpisah, tetapi tumpang tindih dengan audit `KgbLog` dan lebih kompleks untuk alur tetap.

## Perilaku yang direncanakan

`Operator meninjau/mengubah SK → Verifikasi Operator → Kasubag Umum → Verifikasi → Kepala Kantor → Verifikasi → terapkan perubahan gaji dan tandai selesai`

Setiap transisi mengirim notifikasi kepada tahap berikutnya. Transisi akhir menerapkan perubahan KGB dalam transaksi database, mencatat log, lalu mengirim notifikasi kepada pemohon. Notifikasi ber-queue hanya berjalan asynchronous jika driver dan worker queue dikonfigurasi untuk itu.

## Catatan implementasi

Pemetaan role sementara berbasis ID Pegawai yang ditentukan di atas. Penerima notifikasi database pemohon menggunakan `User` yang NIP-nya cocok dengan NIP Pegawai pada pengurusan KGB.
