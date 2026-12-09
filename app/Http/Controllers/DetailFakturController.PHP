<?php

namespace App\Http\Controllers;

use App\Models\DetailFaktur;
use App\Models\Faktur;
use App\Models\Barang;
use App\Models\StokMovement;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class DetailFakturController extends Controller
{
    public function index()
    {
        $details = DetailFaktur::with('faktur', 'barang')->paginate(10);

        return view('detail-faktur.index', compact('details'));
    }

    public function create()
    {
        $fakturs = Faktur::all();
        $barangs = Barang::orderBy('nama_barang')->get();

        return view('detail-faktur.create', compact('fakturs', 'barangs'));
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'id_faktur'  => 'required|exists:faktur,id_faktur',
            'id_barang'  => 'required|exists:barang,id_barang',
            'quantity'   => 'required|integer|min:1',
            'harga_beli' => 'required|numeric|min:0',
        ]);

        $faktur = DB::transaction(function () use ($validated) {

            $barang = Barang::where('id_barang', $validated['id_barang'])
                ->lockForUpdate()
                ->firstOrFail();

            $quantity = (int) $validated['quantity'];
            $hargaBeli = $validated['harga_beli'];
            $subtotal = $quantity * $hargaBeli;

            $detail = DetailFaktur::create([
                'id_faktur'       => $validated['id_faktur'],
                'id_barang'       => $barang->id_barang,
                'quantity'        => $quantity,
                'harga_beli'      => $hargaBeli,
                'subtotal_faktur' => $subtotal,
            ]);

            // Pembelian hanya menambah stok jika stok sudah diverifikasi.
            if ($barang->stok_terverifikasi) {

                $stokSebelum = $barang->stok;
                $stokSesudah = $stokSebelum + $quantity;

                $barang->update([
                    'stok' => $stokSesudah,
                ]);

                StokMovement::create([
                    'id_barang'      => $barang->id_barang,
                    'jenis'          => 'masuk',
                    'jumlah'         => $quantity,
                    'stok_sebelum'   => $stokSebelum,
                    'stok_sesudah'   => $stokSesudah,
                    'keterangan'     => 'Pembelian detail faktur #' . $detail->id,
                    'referensi_tipe' => 'detail_faktur',
                    'referensi_id'   => $detail->id,
                ]);
            }

            $faktur = Faktur::findOrFail($validated['id_faktur']);

            $faktur->total_jumlah_faktur =
                $faktur->detailFaktur()->sum('subtotal_faktur');

            $faktur->save();

            return $faktur;
        });

        return redirect()
            ->route('faktur.show', $faktur)
            ->with('success', 'Item pembelian berhasil ditambahkan.');
    }

    public function edit(DetailFaktur $detailFaktur)
    {
        $fakturs = Faktur::all();
        $barangs = Barang::orderBy('nama_barang')->get();

        return view(
            'detail-faktur.edit',
            compact('detailFaktur', 'fakturs', 'barangs')
        );
    }

    public function update(Request $request, DetailFaktur $detailFaktur)
    {
        $validated = $request->validate([
            'id_faktur'  => 'required|exists:faktur,id_faktur',
            'id_barang'  => 'required|exists:barang,id_barang',
            'quantity'   => 'required|integer|min:1',
            'harga_beli' => 'required|numeric|min:0',
        ]);

        $faktur = DB::transaction(function () use ($validated, $detailFaktur) {

            $detail = DetailFaktur::whereKey($detailFaktur->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $idFakturLama = $detail->id_faktur;

            // Cari movement pembelian yang masih aktif.
            $movement = StokMovement::where('referensi_tipe', 'detail_faktur')
                ->where('referensi_id', $detail->id)
                ->where('jenis', 'masuk')
                ->first();

            $barangLamaId = $detail->id_barang;
            $barangBaruId = $validated['id_barang'];

            // Kunci barang berdasarkan urutan ID untuk mengurangi risiko deadlock.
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

            // Koreksi stok hanya jika pembelian sebelumnya memang
            // sudah memengaruhi stok.
            if ($movement) {

                $barangLama = $barangs->get($movement->id_barang);

                if (!$barangLama || !$barangLama->stok_terverifikasi) {
                    throw ValidationException::withMessages([
                        'id_barang' => 'Stok barang lama belum terverifikasi.',
                    ]);
                }

                if (!$barangBaru->stok_terverifikasi) {
                    throw ValidationException::withMessages([
                        'id_barang' => 'Stok barang baru belum terverifikasi.',
                    ]);
                }

                // Keluarkan kembali jumlah pembelian lama.
                if ($barangLama->stok < $movement->jumlah) {
                    throw ValidationException::withMessages([
                        'quantity' => 'Pembelian tidak dapat diubah karena sebagian stok sudah terpakai.',
                    ]);
                }

                $barangLama->stok -= $movement->jumlah;
                $barangLama->save();

                // Tambahkan jumlah pembelian yang baru.
                $quantityBaru = (int) $validated['quantity'];

                $stokSebelum = $barangBaru->stok;
                $stokSesudah = $stokSebelum + $quantityBaru;

                $barangBaru->update([
                    'stok' => $stokSesudah,
                ]);

                // Perbarui movement yang terhubung dengan detail pembelian.
                $movement->update([
                    'id_barang'    => $barangBaru->id_barang,
                    'jenis'        => 'masuk',
                    'jumlah'       => $quantityBaru,
                    'stok_sebelum' => $stokSebelum,
                    'stok_sesudah' => $stokSesudah,
                    'keterangan'   => 'Pembelian detail faktur #' . $detail->id,
                ]);
            }

            $quantity = (int) $validated['quantity'];
            $hargaBeli = $validated['harga_beli'];
            $subtotal = $quantity * $hargaBeli;

            $detail->update([
                'id_faktur'       => $validated['id_faktur'],
                'id_barang'       => $barangBaru->id_barang,
                'quantity'        => $quantity,
                'harga_beli'      => $hargaBeli,
                'subtotal_faktur' => $subtotal,
            ]);

            // Hitung ulang faktur lama.
            $fakturLama = Faktur::find($idFakturLama);

            if ($fakturLama) {
                $fakturLama->total_jumlah_faktur =
                    $fakturLama->detailFaktur()->sum('subtotal_faktur');

                $fakturLama->save();
            }

            // Hitung ulang faktur baru jika berbeda.
            $fakturBaru = Faktur::findOrFail($validated['id_faktur']);

            if ($idFakturLama !== $validated['id_faktur']) {
                $fakturBaru->total_jumlah_faktur =
                    $fakturBaru->detailFaktur()->sum('subtotal_faktur');

                $fakturBaru->save();
            }

            return $fakturBaru;
        });

        return redirect()
            ->route('faktur.show', $faktur)
            ->with('success', 'Detail pembelian berhasil diperbarui.');
    }

    public function destroy(DetailFaktur $detailFaktur)
    {
        $idFaktur = $detailFaktur->id_faktur;

        DB::transaction(function () use ($detailFaktur, $idFaktur) {

            $detail = DetailFaktur::whereKey($detailFaktur->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $movement = StokMovement::where('referensi_tipe', 'detail_faktur')
                ->where('referensi_id', $detail->id)
                ->where('jenis', 'masuk')
                ->first();

            // Kurangi stok hanya jika pembelian sebelumnya
            // memang sudah menambah stok.
            if ($movement) {

                $barang = Barang::where('id_barang', $movement->id_barang)
                    ->lockForUpdate()
                    ->firstOrFail();

                if (!$barang->stok_terverifikasi) {
                    throw ValidationException::withMessages([
                        'stok' => 'Stok barang belum terverifikasi. Penghapusan dibatalkan.',
                    ]);
                }

                if ($barang->stok < $movement->jumlah) {
                    throw ValidationException::withMessages([
                        'stok' => 'Pembelian tidak dapat dihapus karena sebagian stok sudah terpakai.',
                    ]);
                }

                $stokSebelum = $barang->stok;
                $stokSesudah = $stokSebelum - $movement->jumlah;

                $barang->update([
                    'stok' => $stokSesudah,
                ]);

                // Simpan catatan pembatalan pembelian.
                $movement->update([
                    'jenis'        => 'keluar',
                    'stok_sebelum' => $stokSebelum,
                    'stok_sesudah' => $stokSesudah,
                    'keterangan'   => 'Pembatalan pembelian detail faktur #' . $detail->id,
                ]);
            }

            $detail->delete();

            $faktur = Faktur::find($idFaktur);

            if ($faktur) {
                $faktur->total_jumlah_faktur =
                    $faktur->detailFaktur()->sum('subtotal_faktur');

                $faktur->save();
            }
        });

        $faktur = Faktur::find($idFaktur);

        if ($faktur) {
            return redirect()
                ->route('faktur.show', $faktur)
                ->with('success', 'Item pembelian berhasil dihapus.');
        }

        return redirect()
            ->route('faktur.index')
            ->with('success', 'Item pembelian berhasil dihapus.');
    }
}
