<?php

namespace App\Http\Controllers;

use App\Models\Barang;
use App\Models\DetailNota;
use App\Models\Nota;
use App\Models\StokMovement;
use App\Services\StockMovementReversal;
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

            $nota = Nota::whereKey($validated['id_nota'])
                ->lockForUpdate()
                ->firstOrFail();

            $barang = Barang::where('id_barang', $validated['id_barang'])
                ->lockForUpdate()
                ->firstOrFail();

            if (! $barang->stok_terverifikasi) {
                throw ValidationException::withMessages([
                    'id_barang' => 'Stok barang belum diverifikasi. Verifikasi stok terlebih dahulu sebelum melakukan penjualan.',
                ]);
            }

            $jumlah = (int) $validated['banyaknya'];

            if ($barang->stok < $jumlah) {
                throw ValidationException::withMessages([
                    'banyaknya' => 'Stok tidak mencukupi. Stok tersedia: '.$barang->stok,
                ]);
            }

            $stokSebelum = $barang->stok;
            $stokSesudah = $stokSebelum - $jumlah;

            $diskon = round((float) ($validated['diskon'] ?? 0), 2);
            $hargaBarang = round((float) $barang->harga, 2);
            $subtotal = round(($hargaBarang * $jumlah) * (1 - $diskon / 100), 2);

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
                'keterangan' => 'Penjualan detail nota #'.$detail->id,
                'referensi_tipe' => 'detail_nota',
                'referensi_id' => $detail->id,
            ]);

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

    public function update(
        Request $request,
        DetailNota $detailNota,
        StockMovementReversal $reversals,
    ) {
        $validated = $request->validate([
            'id_nota' => 'required|exists:nota,id_nota',
            'id_barang' => 'required|exists:barang,id_barang',
            'banyaknya' => 'required|integer|min:1',
            'diskon' => 'nullable|numeric|min:0|max:100',
        ]);

        $idNotaLama = null;
        $idNotaAsal = $detailNota->id_nota;

        $nota = DB::transaction(function () use (
            $validated,
            $detailNota,
            $idNotaAsal,
            $reversals,
            &$idNotaLama
        ) {

            $idNotaDikunci = array_values(array_unique([
                $idNotaAsal,
                $validated['id_nota'],
            ]));

            $notas = Nota::whereIn('id_nota', $idNotaDikunci)
                ->orderBy('id_nota')
                ->lockForUpdate()
                ->get()
                ->keyBy('id_nota');

            if ($notas->count() !== count($idNotaDikunci)) {
                throw ValidationException::withMessages([
                    'id_nota' => 'Nota sudah tidak tersedia untuk diperbarui.',
                ]);
            }

            $detail = DetailNota::whereKey($detailNota->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if (! $notas->has($detail->id_nota)) {
                throw ValidationException::withMessages([
                    'id_nota' => 'Detail nota berubah selama proses. Muat ulang sebelum mencoba kembali.',
                ]);
            }

            $idNotaLama = $detail->id_nota;
            $jumlah = (int) $validated['banyaknya'];
            $barangBaru = $reversals->adjustSale(
                $detail,
                (string) $validated['id_barang'],
                $jumlah,
            );

            // Hitung ulang harga berdasarkan harga barang saat ini.
            $diskon = round((float) ($validated['diskon'] ?? 0), 2);
            $hargaBarang = round((float) $barangBaru->harga, 2);
            $subtotal = round(($hargaBarang * $jumlah) * (1 - $diskon / 100), 2);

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

    public function destroy(DetailNota $detailNota, StockMovementReversal $reversals)
    {
        $idNota = $detailNota->id_nota;

        DB::transaction(function () use ($detailNota, $idNota, $reversals) {

            $nota = Nota::whereKey($idNota)
                ->lockForUpdate()
                ->firstOrFail();

            $detail = $nota->detailNota()
                ->whereKey($detailNota->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $reversals->reverseSale($detail);

            $detail->delete();

            $nota->total_jumlah_nota =
                $nota->detailNota()->sum('subtotal_nota');

            $nota->save();
        });

        $nota = Nota::find($idNota);

        return redirect()->route('nota.show', $nota)
            ->with('success', 'Item penjualan berhasil dibatalkan.');
    }
}
