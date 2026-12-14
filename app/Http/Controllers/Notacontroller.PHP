<?php

namespace App\Http\Controllers;

use App\Models\Barang;
use App\Models\Customer;
use App\Models\DetailNota;
use App\Models\Nota;
use App\Models\Pegawai;
use App\Models\StokMovement;
use App\Services\StockMovementReversal;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class NotaController extends Controller
{
    public function index()
    {
        $notas = Nota::with('customer', 'pegawai')
            ->latest('tanggal_nota')
            ->paginate(10);

        return view('nota.index', compact('notas'));
    }

    public function create()
    {
        $customers = Customer::all();
        $pegawais = Pegawai::all();
        $barangs = Barang::all();

        return view('nota.create', compact(
            'customers',
            'pegawais',
            'barangs'
        ));
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'tanggal_nota' => 'required|date|before_or_equal:today',
            'id_customer' => 'nullable|exists:customer,id_customer',
            'id_pegawai' => 'nullable|exists:pegawai,id_pegawai',
            'tanda_terima' => 'nullable|string|max:100',

            'items' => 'required|array|min:1',
            'items.*.id_barang' => 'required|exists:barang,id_barang',
            'items.*.banyaknya' => 'required|integer|min:1',
            'items.*.diskon' => 'nullable|numeric|min:0|max:100',
        ]);

        $nota = DB::transaction(function () use ($validated) {

            $nota = Nota::create([
                'id_nota' => $this->generateNotaId(),
                'tanggal_nota' => $validated['tanggal_nota'],
                'id_customer' => $validated['id_customer'] ?? null,
                'id_pegawai' => $validated['id_pegawai'] ?? null,
                'tanda_terima' => $validated['tanda_terima'] ?? null,
                'total_jumlah_nota' => 0,
            ]);

            foreach ($validated['items'] as $item) {

                $barang = Barang::where(
                    'id_barang',
                    $item['id_barang']
                )->lockForUpdate()->firstOrFail();

                if (! $barang->stok_terverifikasi) {
                    throw ValidationException::withMessages([
                        'items' => 'Stok '.$barang->nama_barang.
                            ' belum diinput atau diverifikasi di Manajemen Stok.',
                    ]);
                }

                $jumlah = (int) $item['banyaknya'];

                if ($barang->stok < $jumlah) {
                    throw ValidationException::withMessages([
                        'items' => 'Stok '.$barang->nama_barang.
                            ' tidak mencukupi. Stok tersedia: '.
                            $barang->stok,
                    ]);
                }

                $diskon = round((float) ($item['diskon'] ?? 0), 2);

                // Hitung subtotal berdasarkan harga barang di database.
                $hargaBarang = round((float) $barang->harga, 2);
                $subtotal = round(($hargaBarang * $jumlah)
                    * (1 - ($diskon / 100)), 2);

                $detail = DetailNota::create([
                    'id_nota' => $nota->id_nota,
                    'id_barang' => $barang->id_barang,
                    'banyaknya' => $jumlah,
                    'diskon' => $diskon,
                    'subtotal_nota' => $subtotal,
                ]);

                // Kurangi stok secara otomatis.
                $stokSebelum = $barang->stok;
                $stokSesudah = $stokSebelum - $jumlah;

                $barang->update([
                    'stok' => $stokSesudah,
                ]);

                // Catat pergerakan stok.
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

            }

            $nota->total_jumlah_nota = $nota->detailNota()->sum('subtotal_nota');
            $nota->save();

            return $nota;
        });

        return redirect()
            ->route('nota.show', $nota)
            ->with('success', 'Nota berhasil ditambahkan dan stok berhasil diperbarui!');
    }

    public function show(Nota $nota)
    {
        $nota->load('customer', 'pegawai', 'detailNota.barang');

        $barangs = Barang::all();

        return view('Nota.Show', compact('nota', 'barangs'));
    }

    public function edit(Nota $nota)
    {
        $nota->load('detailNota.barang');

        $customers = Customer::all();
        $pegawais = Pegawai::all();
        $barangs = Barang::all();

        return view('nota.edit', compact(
            'nota',
            'customers',
            'pegawais',
            'barangs'
        ));
    }

    public function update(
        Request $request,
        Nota $nota,
        StockMovementReversal $reversals,
    ) {
        $validated = $request->validate([
            'tanggal_nota' => 'required|date|before_or_equal:today',
            'id_customer' => 'nullable|exists:customer,id_customer',
            'id_pegawai' => 'nullable|exists:pegawai,id_pegawai',
            'tanda_terima' => 'nullable|string|max:100',

            'items' => 'required|array|min:1',
            'items.*.id' => 'required|distinct|exists:detail_nota,id',
            'items.*.banyaknya' => 'required|integer|min:1',
            'items.*.diskon' => 'nullable|numeric|min:0|max:100',
        ]);

        DB::transaction(function () use ($validated, $nota, $reversals) {

            $nota = Nota::whereKey($nota->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $itemIds = array_column($validated['items'], 'id');
            $items = collect($validated['items'])
                ->keyBy(fn (array $item) => (int) $item['id']);
            $details = $nota->detailNota()
                ->whereIn('id', $itemIds)
                ->orderBy('id_barang')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($details->count() !== count($itemIds)) {
                throw ValidationException::withMessages([
                    'items' => 'Satu atau lebih detail tidak termasuk dalam nota ini.',
                ]);
            }

            foreach ($details as $detail) {
                $item = $items->get((int) $detail->getKey());

                if (! $item) {
                    throw ValidationException::withMessages([
                        'items' => 'Detail nota berubah selama proses. Muat ulang sebelum mencoba kembali.',
                    ]);
                }

                $jumlahBaru = (int) $item['banyaknya'];
                $barang = $reversals->adjustSale(
                    $detail,
                    (string) $detail->id_barang,
                    $jumlahBaru,
                );

                $diskon = (float) ($item['diskon'] ?? 0);

                $diskon = round($diskon, 2);
                $hargaBarang = round((float) $barang->harga, 2);
                $subtotal = round(($hargaBarang * $jumlahBaru)
                    * (1 - ($diskon / 100)), 2);

                $detail->update([
                    'banyaknya' => $jumlahBaru,
                    'diskon' => $diskon,
                    'subtotal_nota' => $subtotal,
                ]);
            }

            $total = $nota->detailNota()->sum('subtotal_nota');

            $nota->update([
                'tanggal_nota' => $validated['tanggal_nota'],
                'id_customer' => $validated['id_customer'] ?? null,
                'id_pegawai' => $validated['id_pegawai'] ?? null,
                'tanda_terima' => $validated['tanda_terima'] ?? null,
                'total_jumlah_nota' => $total,
            ]);
        });

        return redirect()
            ->route('nota.show', $nota)
            ->with('success', 'Nota berhasil diperbarui.');
    }

    public function destroy(Nota $nota, StockMovementReversal $reversals)
    {
        DB::transaction(function () use ($nota, $reversals) {

            $nota = Nota::whereKey($nota->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $details = $nota->detailNota()
                ->orderBy('id_barang')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            foreach ($details as $detail) {
                $reversals->reverseSale($detail);

                $detail->delete();
            }

            $nota->delete();
        });

        return redirect()
            ->route('nota.index')
            ->with('success', 'Nota berhasil dibatalkan. Stok diperbarui hanya untuk detail yang memiliki movement.');
    }

    public function print(Nota $nota)
    {
        $nota->load('customer', 'pegawai', 'detailNota.barang');

        return view('nota.print', compact('nota'));
    }

    private function generateNotaId(): string
    {
        $last = Nota::withTrashed()
            ->where('id_nota', 'like', 'NTA%')
            ->orderByRaw(
                'CAST(SUBSTRING(id_nota, 4) AS UNSIGNED) DESC'
            )
            ->first();

        $nextNumber = 1;

        if ($last && preg_match('/(\d+)$/', $last->id_nota, $match)) {
            $nextNumber = ((int) $match[1]) + 1;
        }

        do {
            $newId = 'NTA'.str_pad(
                (string) $nextNumber,
                3,
                '0',
                STR_PAD_LEFT
            );

            $nextNumber++;
        } while (Nota::withTrashed()->where('id_nota', $newId)->exists());

        return $newId;
    }
}
