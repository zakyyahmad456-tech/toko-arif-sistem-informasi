# Audit Integritas Persediaan

## Ruang lingkup dan metode

Audit ulang dilakukan pada 11 Desember 2026 terhadap file SQLite yang dikonfigurasi aplikasi (`DB_CONNECTION=sqlite`, `DB_DATABASE=toko_arif_update`). File dibuka dengan mode SQLite read-only dan `PRAGMA query_only=ON`. Pemeriksaan hanya menggunakan `SELECT` dan `PRAGMA`; database operasional tidak diubah.

Audit menelusuri empat temuan terdahulu: movement dengan jenis dan referensi detail yang tidak cocok, celah rantai snapshot ledger, detail transaksi aktif tanpa movement, serta perbedaan metadata `barang.nama_barang` terhadap migration.

## Hasil

| Temuan terdahulu | Bukti pada snapshot saat audit ulang | Kesimpulan |
|---|---|---|
| 3 movement memiliki referensi detail yang tidak sesuai jenis pergerakannya | `stok_movements` berisi 0 baris. | Tidak dapat diverifikasi. Tidak ada movement untuk menguji jenis maupun referensinya. |
| 5 celah rantai snapshot ledger pada 3 produk | `barang` dan `stok_movements` masing-masing berisi 0 baris. | Tidak dapat diverifikasi. Tidak ada produk atau pasangan snapshot yang dapat dibandingkan. |
| 8 detail transaksi aktif belum memiliki movement | `detail_nota`, `nota`, `detail_faktur`, dan `faktur` masing-masing berisi 0 baris. | Tidak dapat diverifikasi. Tidak ada detail atau transaksi aktif untuk diperiksa. |
| Struktur `barang.nama_barang` berbeda dari migration | `PRAGMA table_info('barang')` melaporkan tipe `varchar`; migration `2026_05_28_132152_create_barang_table` mendeklarasikan `$table->string('nama_barang', 100)`. Migration tersebut tercatat sudah diterapkan. | Bukan drift yang terbukti pada SQLite. Grammar SQLite menormalkan string menjadi `varchar` tanpa panjang dan SQLite tidak menegakkan batas panjang `VARCHAR`; validasi aplikasi tetap membatasi nama hingga 100 karakter. |

Hitungan tabel yang relevan pada saat audit ulang: barang 0, stock movement 0, detail nota 0, nota 0, detail faktur 0, dan faktur 0. Dengan demikian, angka temuan 3/5/8 tidak terbukti pada snapshot database yang saat ini dikonfigurasi.

### Anomali nyata versus data historis

Temuan 3/5/8 berstatus **belum terverifikasi**, bukan dinyatakan sudah diperbaiki atau dipastikan sebagai data historis. Karena sumber data yang memuat baris-baris temuan awal tidak tersedia pada snapshot ini, audit tidak dapat menentukan apakah temuan tersebut nyata pada sumber awal, sudah ditangani sebelumnya, atau berasal dari periode sebelum ledger dibentuk. Untuk memutuskan status historis, diperlukan snapshot/backup sumber temuan beserta tanggal transaksi dan riwayat movement-nya.

## Stock Opname dan status skema operasional

Migration `2026_12_10_000001_create_stock_opnames_tables` belum tercatat pada tabel `migrations` database operasional dan tabel `stock_opnames`/`stock_opname_items` belum tersedia di sana. Migration tidak dijalankan selama audit karena database operasional hanya boleh dibaca. Deploy fitur harus menjalankan migration tersebut melalui prosedur rilis normal sebelum alur Stock Opname digunakan.

## Rekomendasi

1. Ulangi query audit read-only pada salinan database yang benar-benar memuat temuan awal sebelum menutup atau memperbaiki temuan 3/5/8.
2. Klasifikasikan detail transaksi lama sebagai historis hanya setelah tanggal transaksi dibandingkan dengan awal pencatatan ledger (migration ledger mulai 12 November 2026); jangan membuat movement sintetis hanya dari kuantitas detail.
3. Jika anomali terkonfirmasi, telusuri parent transaksi, status pembatalan, tipe/ID referensi, dan saldo pada movement di kedua sisi. Rekonsiliasi dahulu, lalu lakukan koreksi hanya melalui prosedur bisnis yang disetujui dan catat sebagai movement baru.
4. Perlakukan perbedaan panjang kolom pada SQLite sebagai representasi driver, bukan bukti drift. Untuk deployment dengan driver lain, bandingkan skema aktual terhadap migration driver tersebut.
5. Jalankan migration Stock Opname hanya dalam rilis terencana setelah backup dan pemeriksaan skema deployment; jangan mengubah tabel atau saldo secara manual.

Tidak ada saldo stok, movement, detail transaksi, maupun struktur database operasional yang diperbaiki selama audit ini.
