# Audit Integritas Persediaan

## Ruang lingkup dan metode

Audit dilakukan pada 10 Desember 2026 terhadap file SQLite yang dikonfigurasi oleh aplikasi (`DB_CONNECTION=sqlite`, file `toko_arif_update`). Koneksi dibuka dalam mode read-only dan `PRAGMA query_only` diaktifkan. Pemeriksaan hanya memakai `SELECT` serta `PRAGMA`; database operasional tidak diubah.

Pemeriksaan integritas mencakup:

- movement yang referensinya menunjuk ke detail nota/faktur tetapi jenis movement tidak sesuai;
- rantai snapshot per barang, dengan membandingkan `stok_sesudah` movement sebelumnya dan `stok_sebelum` movement berikutnya berdasarkan urutan ID ledger;
- detail transaksi aktif (detail dan parent tidak dihapus) yang tidak memiliki movement dengan tipe dan ID referensi yang sesuai;
- metadata kolom `barang.nama_barang` dan riwayat migration.

## Temuan sebelumnya

| Temuan yang dilaporkan | Bukti pada database yang dikonfigurasi saat audit | Kesimpulan |
|---|---|---|
| 3 movement memiliki referensi detail yang tidak sesuai jenis pergerakannya | `stok_movements` berisi 0 baris | Tidak dapat diverifikasi pada snapshot ini; bukan bukti bahwa temuan sebelumnya salah atau sudah diperbaiki. |
| 5 celah rantai snapshot ledger pada 3 produk | `stok_movements` berisi 0 baris dan `barang` berisi 0 baris | Tidak dapat diverifikasi karena tidak ada ledger maupun produk untuk dibandingkan. |
| 8 detail transaksi aktif tidak memiliki movement | `detail_nota`, `nota`, `detail_faktur`, dan `faktur` masing-masing berisi 0 baris | Tidak dapat diverifikasi karena tidak ada detail atau transaksi aktif pada snapshot ini. |
| Struktur `barang.nama_barang` berbeda dari migration | `PRAGMA table_info('barang')` menunjukkan tipe deklarasi `varchar`; migration `2026_05_28_132152_create_barang_table` mendeklarasikan `$table->string('nama_barang', 100)`. Migration tercatat sudah diterapkan. | Perbedaan panjang tidak tersimpan sebagai drift pada SQLite: `SQLiteGrammar::typeString()` menghasilkan `varchar` dan SQLite tidak memberlakukan batas panjang `VARCHAR`. Migration dan metadata aktual konsisten dengan normalisasi driver ini. |

Hitungan baris inti pada saat pemeriksaan: barang 0, stock movement 0, detail nota 0, nota 0, detail faktur 0, faktur 0, dan users 0. Dengan demikian, tiga temuan data di atas masih berstatus **belum terverifikasi** terhadap sumber data yang memuat temuan awal.

Validasi aplikasi untuk `nama_barang` sudah membatasi input maksimal 100 karakter pada pembuatan dan perubahan barang. Pertahankan validasi itu karena SQLite tidak menegakkan panjang kolom. Jika deployment menggunakan driver selain SQLite, bandingkan skema database aktual dengan migration driver tersebut sebelum menyimpulkan ada drift.

## Rekomendasi tindak lanjut

1. Ulangi query audit read-only pada salinan/sumber database yang benar-benar memuat temuan awal sebelum menutup atau memperbaiki temuan 3/5/8.
2. Untuk detail transaksi yang lebih lama dari ledger (ledger mulai dibentuk oleh migration 12 November 2026), klasifikasikan sebagai data historis setelah membandingkan tanggal transaksi dan riwayat ledger; jangan membuat movement sintetis hanya dari kuantitas detail.
3. Jika anomali terkonfirmasi, telusuri parent transaksi, status pembatalan, referensi, dan snapshot terkait. Rekonsiliasi saldo terlebih dahulu; setiap koreksi harus lewat prosedur bisnis yang disetujui dan dicatat sebagai movement baru, bukan dengan mengubah atau menghapus histori.
4. Untuk celah rantai, cocokkan movement di kedua sisi celah dengan transaksi sumber serta saldo aktual sebelum memutuskan apakah merupakan gap nyata atau batas riwayat lama.

Tidak ada saldo stok, movement, detail transaksi, atau struktur database operasional yang diperbaiki selama audit ini.
