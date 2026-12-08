# Desain Tahap Antrean Operator untuk KGB Bulanan

## Maksud dan tujuan

Pengurusan KGB baru yang dibuat oleh `kgb:check-bulanan` harus muncul di dashboard operator. Saat ini dashboard memfilter tahap `operator`, sedangkan record dari command menyimpan `tahap_verifikasi = NULL`.

## Cakupan dan batasan

- Saat membuat record pengurusan baru melalui command, simpan `status = pending` dan `tahap_verifikasi = operator`.
- Jangan ubah aturan pemilihan pegawai, proses verifikasi, atau tampilan dashboard.
- Tambahkan tes regresi untuk memastikan record yang dibuat command berada dalam antrean operator.

## Pendekatan yang dipertimbangkan

1. **Tetapkan tahap secara eksplisit di command (dipilih):** record baru memenuhi kontrak antrean saat dibuat, sama seperti alur KGB yang sudah mengatur tahap. Tidak mengubah makna record dengan tahap kosong.
2. **Anggap tahap kosong sebagai operator di dashboard:** dapat menampilkan record lama tanpa tahap, tetapi mencampur record tak terklasifikasi ke antrean operator dan menyamarkan kesalahan pada alur pembuat data.

## Keputusan implementasi

Tambahkan `tahap_verifikasi => operator` ke atribut `KgbPengurusan::create` di command bulanan dan uji hasilnya melalui dashboard operator. Tidak diperlukan migrasi karena kolom `tahap_verifikasi` sudah tersedia.
