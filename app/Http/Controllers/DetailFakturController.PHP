<?php

namespace App\Http\Controllers;

use App\Models\DetailFaktur;
use App\Models\Faktur;
use App\Models\Barang;
use App\Models\StokMovement;
use App\Services\StockMovementReversal;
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

            $faktur = Faktur::whereKey($validated['id_faktur'])
                ->lockForUpdate()
                ->firstOrFail();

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

    public function update(
        Request $request,
        DetailFaktur $detailFaktur,
        StockMovementReversal $reversals,
    ) {
        $validated = $request->validate([
            'id_faktur'  => 'required|exists:faktur,id_faktur',
            'id_barang'  => 'required|exists:barang,id_barang',
            'quantity'   => 'required|integer|min:1',
            'harga_beli' => 'required|numeric|min:0',
        ]);

        $idFakturAsal = $detailFaktur->id_faktur;

        $faktur = DB::transaction(function () use (
            $validated,
            $detailFaktur,
            $idFakturAsal,
            $reversals
        ) {

            $idFakturDikunci = array_values(array_unique([
                $idFakturAsal,
                $validated['id_faktur'],
            ]));

            $fakturs = Faktur::whereIn('id_faktur', $idFakturDikunci)
                ->orderBy('id_faktur')
                ->lockForUpdate()
                ->get()
                ->keyBy('id_faktur');

            if ($fakturs->count() !== count($idFakturDikunci)) {
                throw ValidationException::withMessages([
                    'id_faktur' => 'Faktur sudah tidak tersedia untuk diperbarui.',
                ]);
            }

            $detail = DetailFaktur::whereKey($detailFaktur->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if (!$fakturs->has($detail->id_faktur)) {
                throw ValidationException::withMessages([
                    'id_faktur' => 'Detail faktur berubah selama proses. Muat ulang sebelum mencoba kembali.',
                ]);
            }

            $idFakturLama = $detail->id_faktur;
            $quantity = (int) $validated['quantity'];
            $barangBaru = $reversals->adjustPurchase(
                $detail,
                (string) $validated['id_barang'],
                $quantity,
            );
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

    public function destroy(DetailFaktur $detailFaktur, StockMovementReversal $reversals)
    {
        $idFaktur = $detailFaktur->id_faktur;

        DB::transaction(function () use ($detailFaktur, $idFaktur, $reversals) {

            $faktur = Faktur::whereKey($idFaktur)
                ->lockForUpdate()
                ->firstOrFail();

            $detail = $faktur->detailFaktur()
                ->whereKey($detailFaktur->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $reversals->reversePurchase($detail);

            $detail->delete();

            $faktur->total_jumlah_faktur =
                $faktur->detailFaktur()->sum('subtotal_faktur');

            $faktur->save();
        });

        $faktur = Faktur::find($idFaktur);

        if ($faktur) {
            return redirect()
                ->route('faktur.show', $faktur)
                ->with('success', 'Item pembelian berhasil dibatalkan.');
        }

        return redirect()
            ->route('faktur.index')
            ->with('success', 'Item pembelian berhasil dibatalkan.');
    }
}
