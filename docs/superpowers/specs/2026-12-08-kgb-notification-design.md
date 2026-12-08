# Desain Notifikasi KGB Bulanan

## Maksud dan tujuan

Saat `kgb:check-bulanan` menemukan pegawai yang akan KGB pada periode target dan berhasil membuat pengurusan KGB baru, pegawai tersebut menerima pemberitahuan pribadi agar menghubungi tim administrasi keuangan. Ringkasan untuk penanggung jawab/operator tetap dikirim.

## Cakupan dan batasan

- Kirim WhatsApp melalui antrean `SendNotification` ke nomor `Pegawai.no_hp`.
- Kirim notifikasi database dalam aplikasi ke akun `User` dengan NIP yang cocok, memakai pola notifikasi KGB yang sudah ada.
- Kirim kedua notifikasi hanya setelah pengurusan baru berhasil dibuat. Pengurusan yang sudah ada, kegagalan data, serta `--dry-run` tidak memicu pemberitahuan pegawai; pengulangan command tidak mengirim ulang.
- Jika nomor WhatsApp atau akun aplikasi tidak tersedia, catat peringatan untuk kanal tersebut dan lanjutkan proses serta kanal lainnya.
- Isi pesan pegawai:

  > Pemberitahuan Kenaikan Gaji Berkala (KGB) - Morin App
  >
  > Sistem Morin mendeteksi bahwasanya kamu sudah memenuhi masa periode untuk KGB. silahkan hubungi tim administrasi keuangan mengenai hal ini. Terima Kasih
  >
  > Morin - Always Reminder

  Salah ketik “memneuhi” dari teks awal diperbaiki menjadi “memenuhi”; kapitalisasi lainnya mengikuti teks yang diberikan.
- Ringkasan operator tetap dikirim hanya ketika ada pengurusan baru yang berhasil; daftar nama harus sesuai dengan jumlah keberhasilan.

## Bukan tujuan

Tidak mengubah aturan penentuan pegawai/periode KGB, proses verifikasi, tampilan kotak notifikasi, atau integrasi penyedia WhatsApp. Tidak menambah kanal atau dependensi baru.

## Pendekatan yang dipertimbangkan

1. **WhatsApp saja:** paling dekat dengan pesan yang diminta dan jalur antrean yang sudah ada, tetapi tidak muncul di kotak notifikasi aplikasi.
2. **Kotak notifikasi aplikasi saja:** memanfaatkan akun berbasis NIP, tetapi hanya menjangkau pegawai yang memiliki akun.
3. **WhatsApp dan kotak notifikasi aplikasi (dipilih):** memberi jangkauan lebih luas melalui jalur yang sudah tersedia; kanal yang tidak memiliki penerima dicatat sebagai peringatan, tanpa menghentikan kanal lainnya.

## Keputusan implementasi

Pegawai menerima notifikasi satu kali ketika pengurusan KGB baru berhasil dibuat. Ini mencegah duplikasi dari jadwal cadangan tanggal 3 atau eksekusi manual berulang. Pengiriman WhatsApp menggunakan antrean yang ada; notifikasi aplikasi memakai akun yang cocok berdasarkan NIP. Daftar penerima ringkasan operator diselaraskan dengan pengurusan yang benar-benar baru dibuat.
