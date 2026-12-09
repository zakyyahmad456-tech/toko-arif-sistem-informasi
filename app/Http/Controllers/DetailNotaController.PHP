<?php

namespace App\Http\Controllers;

use App\Models\DetailNota;
use App\Models\Nota;
use App\Models\Barang;
use App\Models\StokMovement;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class DetailNotaController extends Controller
{
    public function index()
    {
        $details = DetailNota::with('nota', 'barang')->paginate(10);

        return view('detail-nota.index', compact('details'));
    }

    public function create()
    {
        $notas = Nota::all();
        $barangs = Barang::orderBy('nama_barang')->get();

        return view('detail-nota.create', compact('notas', 'barangs'));
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'id_nota' => 'required|exists:nota,id_nota',
            'id_barang' => 'required|exists:barang,id_barang',
            'banyaknya' => 'required|integer|min:1',
            'diskon' => 'nullable|numeric|min:0|max:100',
        ]);

        $nota = DB::transaction(function () use ($validated) {

            $barang = Barang::where('id_barang', $validated['id_barang'])
                ->lockForUpdate()
                ->firstOrFail();

            if (!$barang->stok_terverifikasi) {
                throw ValidationException::withMessages([
                    'id_barang' => 'Stok barang belum diverifikasi. Verifikasi stok terlebih dahulu sebelum melakukan penjualan.',
                ]);
            }

            $jumlah = (int) $validated['banyaknya'];

            if ($barang->stok < $jumlah) {
                throw ValidationException::withMessages([
                    'banyaknya' => 'Stok tidak mencukupi. Stok tersedia: ' . $barang->stok,
                ]);
            }

            $stokSebelum = $barang->stok;
            $stokSesudah = $stokSebelum - $jumlah;

            $diskon = $validated['diskon'] ?? 0;
            $subtotal = ($barang->harga * $jumlah) * (1 - $diskon / 100);

            $detail = DetailNota::create([
                'id_nota' => $validated['id_nota'],
                'id_barang' => $barang->id_barang,
                'banyaknya' => $jumlah,
                'diskon' => $diskon,
                'subtotal_nota' => $subtotal,
            ]);

            $barang->update([
                'stok' => $stokSesudah,
            ]);

            StokMovement::create([
                'id_barang' => $barang->id_barang,
                'jenis' => 'keluar',
                'jumlah' => $jumlah,
                'stok_sebelum' => $stokSebelum,
                'stok_sesudah' => $stokSesudah,
                'keterangan' => 'Penjualan detail nota #' . $detail->id,
                'referensi_tipe' => 'detail_nota',
                'referensi_id' => $detail->id,
            ]);

            $nota = Nota::findOrFail($validated['id_nota']);
            $nota->total_jumlah_nota = $nota->detailNota()->sum('subtotal_nota');
            $nota->save();

            return $nota;
        });

        return redirect()->route('nota.show', $nota)
            ->with('success', 'Item penjualan berhasil ditambahkan dan stok berhasil diperbarui.');
    }

    public function edit(DetailNota $detailNota)
    {
        $notas = Nota::all();
        $barangs = Barang::orderBy('nama_barang')->get();

        return view('detail-nota.edit', compact('detailNota', 'notas', 'barangs'));
    }

    public function update(Request $request, DetailNota $detailNota)
    {
        $validated = $request->validate([
            'id_nota' => 'required|exists:nota,id_nota',
            'id_barang' => 'required|exists:barang,id_barang',
            'banyaknya' => 'required|integer|min:1',
            'diskon' => 'nullable|numeric|min:0|max:100',
        ]);

        $idNotaLama = null;

        $nota = DB::transaction(function () use ($validated, $detailNota, &$idNotaLama) {

            $detail = DetailNota::whereKey($detailNota->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $idNotaLama = $detail->id_nota;

            // Cek apakah transaksi ini sebelumnya sudah memengaruhi stok.
            // Jika tidak ditemukan, berarti transaksi tersebut merupakan data historis.
            $movement = StokMovement::where('referensi_tipe', 'detail_nota')
                ->where('referensi_id', $detail->id)
                ->where('jenis', 'keluar')
                ->first();

            $barangLamaId = $detail->id_barang;
            $barangBaruId = $validated['id_barang'];

            $barangs = Barang::whereIn('id_barang', array_unique([
                $barangLamaId,
                $barangBaruId,
            ]))
                ->orderBy('id_barang')
                ->lockForUpdate()
                ->get()
                ->keyBy('id_barang');

            $barangBaru = $barangs->get($barangBaruId);

            if (!$barangBaru) {
                throw ValidationException::withMessages([
                    'id_barang' => 'Barang tidak ditemukan.',
                ]);
            }

            // Hanya transaksi yang memiliki movement yang boleh mengubah stok.
            if ($movement) {

                $barangLama = $barangs->get($barangLamaId);

                if (!$barangLama || !$barangLama->stok_terverifikasi) {
                    throw ValidationException::withMessages([
                        'id_barang' => 'Stok barang lama tidak dapat diverifikasi. Periksa data stok terlebih dahulu.',
                    ]);
                }

                if (!$barangBaru->stok_terverifikasi) {
                    throw ValidationException::withMessages([
                        'id_barang' => 'Stok barang baru belum diverifikasi.',
                    ]);
                }

                // Kembalikan stok dari transaksi sebelumnya.
                $barangLama->stok += $movement->jumlah;
                $barangLama->save();

                // Periksa stok setelah pengembalian transaksi lama.
                $jumlahBaru = (int) $validated['banyaknya'];

                if ($barangBaru->stok < $jumlahBaru) {
                    throw ValidationException::withMessages([
                        'banyaknya' => 'Stok tidak mencukupi untuk perubahan penjualan. Stok tersedia: ' . $barangBaru->stok,
                    ]);
                }

                $stokSebelum = $barangBaru->stok;
                $stokSesudah = $stokSebelum - $jumlahBaru;

                $barangBaru->update([
                    'stok' => $stokSesudah,
                ]);

                // Perbarui catatan movement yang terkait dengan detail ini.
                $movement->update([
                    'id_barang' => $barangBaru->id_barang,
                    'jenis' => 'keluar',
                    'jumlah' => $jumlahBaru,
                    'stok_sebelum' => $stokSebelum,
                    'stok_sesudah' => $stokSesudah,
                    'keterangan' => 'Penjualan detail nota #' . $detail->id,
                ]);
            }

            // Hitung ulang harga berdasarkan harga barang saat ini.
            $jumlah = (int) $validated['banyaknya'];
            $diskon = $validated['diskon'] ?? 0;
            $subtotal = ($barangBaru->harga * $jumlah) * (1 - $diskon / 100);

            $detail->update([
                'id_nota' => $validated['id_nota'],
                'id_barang' => $barangBaru->id_barang,
                'banyaknya' => $jumlah,
                'diskon' => $diskon,
                'subtotal_nota' => $subtotal,
            ]);

            // Perbarui total nota lama.
            $notaLama = Nota::find($idNotaLama);

            if ($notaLama) {
                $notaLama->total_jumlah_nota =
                    $notaLama->detailNota()->sum('subtotal_nota');

                $notaLama->save();
            }

            // Perbarui total nota baru.
            $notaBaru = Nota::findOrFail($validated['id_nota']);

            if ($idNotaLama !== $validated['id_nota']) {
                $notaBaru->total_jumlah_nota =
                    $notaBaru->detailNota()->sum('subtotal_nota');

                $notaBaru->save();
            }

            return $notaBaru;
        });

        return redirect()->route('nota.show', $nota)
            ->with('success', 'Detail penjualan berhasil diperbarui.');
    }

    public function destroy(DetailNota $detailNota)
    {
        $idNota = $detailNota->id_nota;

        DB::transaction(function () use ($detailNota, $idNota) {

            $detail = DetailNota::whereKey($detailNota->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $movement = StokMovement::where('referensi_tipe', 'detail_nota')
                ->where('referensi_id', $detail->id)
                ->where('jenis', 'keluar')
                ->first();

            // Stok hanya dikembalikan jika transaksi sebelumnya memang
            // sudah mengurangi stok.
            if ($movement) {

                $barang = Barang::where('id_barang', $movement->id_barang)
                    ->lockForUpdate()
                    ->firstOrFail();

                if (!$barang->stok_terverifikasi) {
                    throw ValidationException::withMessages([
                        'stok' => 'Stok barang belum terverifikasi. Penghapusan transaksi dibatalkan.',
                    ]);
                }

                $stokSebelum = $barang->stok;
                $stokSesudah = $stokSebelum + $movement->jumlah;

                $barang->update([
                    'stok' => $stokSesudah,
                ]);

                // Simpan catatan pengembalian stok.
                $movement->update([
                    'jenis' => 'masuk',
                    'stok_sebelum' => $stokSebelum,
                    'stok_sesudah' => $stokSesudah,
                    'keterangan' => 'Pembatalan penjualan detail nota #' . $detail->id,
                ]);
            }

            $detail->delete();

            $nota = Nota::find($idNota);

            if ($nota) {
                $nota->total_jumlah_nota =
                    $nota->detailNota()->sum('subtotal_nota');

                $nota->save();
            }
        });

        $nota = Nota::find($idNota);

        if ($nota) {
            return redirect()->route('nota.show', $nota)
                ->with('success', 'Item penjualan berhasil dihapus.');
        }

        return redirect()->route('nota.index')
            ->with('success', 'Item penjualan berhasil dihapus.');
    }
}
