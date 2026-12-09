<?php

namespace App\Http\Controllers;

use App\Models\Nota;
use App\Models\DetailNota;
use App\Models\Customer;
use App\Models\Pegawai;
use App\Models\Barang;
use App\Models\StokMovement;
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

            $total = 0;

            foreach ($validated['items'] as $item) {

                $barang = Barang::where(
                    'id_barang',
                    $item['id_barang']
                )->lockForUpdate()->firstOrFail();

                if (!$barang->stok_terverifikasi) {
                    throw ValidationException::withMessages([
                        'items' => 'Stok ' . $barang->nama_barang .
                            ' belum diinput atau diverifikasi di Manajemen Stok.',
                    ]);
                }

                $jumlah = (int) $item['banyaknya'];

                if ($barang->stok < $jumlah) {
                    throw ValidationException::withMessages([
                        'items' => 'Stok ' . $barang->nama_barang .
                            ' tidak mencukupi. Stok tersedia: ' .
                            $barang->stok,
                    ]);
                }

                $diskon = (float) ($item['diskon'] ?? 0);

                // Hitung subtotal berdasarkan harga barang di database.
                $subtotal = ($barang->harga * $jumlah)
                    * (1 - ($diskon / 100));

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
                    'keterangan' => 'Penjualan detail nota #' . $detail->id,
                    'referensi_tipe' => 'detail_nota',
                    'referensi_id' => $detail->id,
                ]);

                $total += $subtotal;
            }

            $nota->update([
                'total_jumlah_nota' => $total,
            ]);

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

    public function update(Request $request, Nota $nota)
    {
        $validated = $request->validate([
            'tanggal_nota' => 'required|date|before_or_equal:today',
            'id_customer' => 'nullable|exists:customer,id_customer',
            'id_pegawai' => 'nullable|exists:pegawai,id_pegawai',
            'tanda_terima' => 'nullable|string|max:100',

            'items' => 'required|array|min:1',
            'items.*.id' => 'required|exists:detail_nota,id',
            'items.*.banyaknya' => 'required|integer|min:1',
            'items.*.diskon' => 'nullable|numeric|min:0|max:100',
        ]);

        DB::transaction(function () use ($validated, $nota) {

            $nota = Nota::whereKey($nota->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            foreach ($validated['items'] as $item) {

                $detail = $nota->detailNota()
                    ->where('id', $item['id'])
                    ->lockForUpdate()
                    ->first();

                if (!$detail) {
                    continue;
                }

                $movement = StokMovement::where(
                    'referensi_tipe',
                    'detail_nota'
                )
                    ->where('referensi_id', $detail->id)
                    ->where('jenis', 'keluar')
                    ->first();

                $barang = Barang::where(
                    'id_barang',
                    $detail->id_barang
                )->lockForUpdate()->firstOrFail();

                $jumlahBaru = (int) $item['banyaknya'];

                // Transaksi yang sebelumnya memengaruhi stok
                // harus mengembalikan jumlah lama sebelum dikurangi ulang.
                if ($movement) {

                    if (!$barang->stok_terverifikasi) {
                        throw ValidationException::withMessages([
                            'items' => 'Stok barang belum diverifikasi.',
                        ]);
                    }

                    $barang->stok += $movement->jumlah;

                    if ($barang->stok < $jumlahBaru) {
                        throw ValidationException::withMessages([
                            'items' => 'Stok ' . $barang->nama_barang .
                                ' tidak mencukupi untuk perubahan nota.',
                        ]);
                    }

                    $stokSebelum = $barang->stok;
                    $stokSesudah = $stokSebelum - $jumlahBaru;

                    $barang->update([
                        'stok' => $stokSesudah,
                    ]);

                    $movement->update([
                        'jumlah' => $jumlahBaru,
                        'stok_sebelum' => $stokSebelum,
                        'stok_sesudah' => $stokSesudah,
                        'keterangan' => 'Penjualan detail nota #' . $detail->id,
                    ]);
                }

                $diskon = (float) ($item['diskon'] ?? 0);

                $subtotal = ($barang->harga * $jumlahBaru)
                    * (1 - ($diskon / 100));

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

    public function destroy(Nota $nota)
    {
        DB::transaction(function () use ($nota) {

            $nota = Nota::whereKey($nota->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $details = $nota->detailNota()
                ->lockForUpdate()
                ->get();

            foreach ($details as $detail) {

                $movement = StokMovement::where(
                    'referensi_tipe',
                    'detail_nota'
                )
                    ->where('referensi_id', $detail->id)
                    ->where('jenis', 'keluar')
                    ->first();

                if ($movement) {

                    $barang = Barang::where(
                        'id_barang',
                        $movement->id_barang
                    )->lockForUpdate()->firstOrFail();

                    $stokSebelum = $barang->stok;
                    $stokSesudah = $stokSebelum + $movement->jumlah;

                    $barang->update([
                        'stok' => $stokSesudah,
                    ]);

                    $movement->update([
                        'jenis' => 'masuk',
                        'stok_sebelum' => $stokSebelum,
                        'stok_sesudah' => $stokSesudah,
                        'keterangan' => 'Pembatalan nota #' . $detail->id,
                    ]);
                }

                $detail->delete();
            }

            $nota->delete();
        });

        return redirect()
            ->route('nota.index')
            ->with('success', 'Nota berhasil dihapus dan stok dikembalikan.');
    }

    public function print(Nota $nota)
    {
        $nota->load('customer', 'pegawai', 'detailNota.barang');

        return view('nota.print', compact('nota'));
    }

    private function generateNotaId(): string
    {
        $last = Nota::where('id_nota', 'like', 'NTA%')
            ->orderByRaw(
                'CAST(SUBSTRING(id_nota, 4) AS UNSIGNED) DESC'
            )
            ->first();

        $nextNumber = 1;

        if ($last && preg_match('/(\d+)$/', $last->id_nota, $match)) {
            $nextNumber = ((int) $match[1]) + 1;
        }

        do {
            $newId = 'NTA' . str_pad(
                (string) $nextNumber,
                3,
                '0',
                STR_PAD_LEFT
            );

            $nextNumber++;
        } while (Nota::where('id_nota', $newId)->exists());

        return $newId;
    }
}
