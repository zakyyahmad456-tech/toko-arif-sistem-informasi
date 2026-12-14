<?php

namespace App\Services;

use App\Models\Barang;
use App\Models\DetailFaktur;
use App\Models\DetailNota;
use App\Models\StokMovement;
use Illuminate\Validation\ValidationException;

class StockMovementReversal
{
    public function adjustSale(DetailNota $detail, string $barangBaruId, int $jumlahBaru): Barang
    {
        return $this->adjust(
            referenceType: 'detail_nota',
            detailId: (int) $detail->getKey(),
            currentBarangId: (string) $detail->id_barang,
            currentQuantity: (int) $detail->banyaknya,
            newBarangId: $barangBaruId,
            newQuantity: $jumlahBaru,
            originalType: 'keluar',
        );
    }

    public function adjustPurchase(DetailFaktur $detail, string $barangBaruId, int $jumlahBaru): Barang
    {
        return $this->adjust(
            referenceType: 'detail_faktur',
            detailId: (int) $detail->getKey(),
            currentBarangId: (string) $detail->id_barang,
            currentQuantity: (int) $detail->quantity,
            newBarangId: $barangBaruId,
            newQuantity: $jumlahBaru,
            originalType: 'masuk',
        );
    }

    public function reverseSale(DetailNota $detail): void
    {
        $this->reverseCurrent(
            referenceType: 'detail_nota',
            detailId: (int) $detail->getKey(),
            barangId: (string) $detail->id_barang,
            quantity: (int) $detail->banyaknya,
            originalType: 'keluar',
        );
    }

    public function reversePurchase(DetailFaktur $detail): void
    {
        $this->reverseCurrent(
            referenceType: 'detail_faktur',
            detailId: (int) $detail->getKey(),
            barangId: (string) $detail->id_barang,
            quantity: (int) $detail->quantity,
            originalType: 'masuk',
        );
    }

    private function adjust(
        string $referenceType,
        int $detailId,
        string $currentBarangId,
        int $currentQuantity,
        string $newBarangId,
        int $newQuantity,
        string $originalType,
    ): Barang {
        if ($newQuantity < 1) {
            $this->reject('Jumlah barang harus lebih besar dari nol.');
        }

        $sources = $this->validatedSources($referenceType, $detailId, $originalType);

        if ($sources->isEmpty()) {
            return Barang::where('id_barang', $newBarangId)
                ->lockForUpdate()
                ->firstOrFail();
        }

        $source = $this->activeSource($sources, $currentBarangId, $currentQuantity);
        $barangIds = array_values(array_unique([
            (string) $source->id_barang,
            $newBarangId,
        ]));
        sort($barangIds, SORT_STRING);

        $barangs = Barang::whereIn('id_barang', $barangIds)
            ->orderBy('id_barang')
            ->lockForUpdate()
            ->get()
            ->keyBy('id_barang');

        $barangLama = $barangs->get($source->id_barang);
        $barangBaru = $barangs->get($newBarangId);

        if (! $barangLama || ! $barangBaru) {
            $this->reject('Barang pada histori transaksi tidak ditemukan.');
        }

        if (! $barangLama->stok_terverifikasi || ! $barangBaru->stok_terverifikasi) {
            $this->reject('Stok barang belum terverifikasi. Perubahan tidak dilakukan.');
        }

        if ($source->id_barang === $newBarangId && (int) $source->jumlah === $newQuantity) {
            return $barangBaru;
        }

        $this->recordReversal($source, $barangLama, $referenceType);
        $this->recordSource(
            barang: $barangBaru,
            referenceType: $referenceType,
            detailId: $detailId,
            quantity: $newQuantity,
            sourceType: $originalType,
        );

        return $barangBaru;
    }

    private function reverseCurrent(
        string $referenceType,
        int $detailId,
        string $barangId,
        int $quantity,
        string $originalType,
    ): void {
        $sources = $this->validatedSources($referenceType, $detailId, $originalType);

        if ($sources->isEmpty()) {
            return;
        }

        $source = $this->activeSource($sources, $barangId, $quantity);
        $barang = Barang::where('id_barang', $source->id_barang)
            ->lockForUpdate()
            ->firstOrFail();

        if (! $barang->stok_terverifikasi) {
            $this->reject('Stok barang belum terverifikasi. Pembatalan tidak dilakukan.');
        }

        $this->recordReversal($source, $barang, $referenceType);
    }

    private function validatedSources(string $referenceType, int $detailId, string $originalType)
    {
        $sources = StokMovement::where('referensi_tipe', $referenceType)
            ->where('referensi_id', $detailId)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        foreach ($sources as $source) {
            if (
                $source->dibalik_dari_id !== null
                || $source->referensi_tipe !== $referenceType
                || (int) $source->referensi_id !== $detailId
                || $source->jenis !== $originalType
                || (int) $source->jumlah < 1
                || ! $this->hasValidSnapshot($source)
            ) {
                $this->reject('Rantai movement detail tidak konsisten. Periksa histori sebelum melanjutkan.');
            }

            $reversals = StokMovement::where('dibalik_dari_id', $source->getKey())
                ->lockForUpdate()
                ->get();

            if ($reversals->count() > 1) {
                $this->reject('Movement memiliki reversal ganda. Operasi dibatalkan.');
            }

            $source->setRelation('validatedReversal', $reversals->first());
            $reversal = $reversals->first();

            if ($reversal && ! $this->isValidReversal($source, $reversal)) {
                $this->reject('Reversal movement tidak cocok dengan sumbernya. Periksa histori sebelum melanjutkan.');
            }
        }

        return $sources;
    }

    private function activeSource($sources, string $barangId, int $quantity): StokMovement
    {
        $activeSources = $sources->filter(
            fn (StokMovement $source) => $source->getRelation('validatedReversal') === null
        );

        if ($activeSources->count() !== 1) {
            $this->reject('Riwayat detail tidak memiliki tepat satu movement aktif. Periksa histori sebelum melanjutkan.');
        }

        $source = $activeSources->first();

        if ($source->id_barang !== $barangId || (int) $source->jumlah !== $quantity) {
            $this->reject('Movement aktif tidak cocok dengan detail transaksi. Periksa histori sebelum melanjutkan.');
        }

        return $source;
    }

    private function isValidReversal(StokMovement $source, StokMovement $reversal): bool
    {
        $expectedType = $source->jenis === 'keluar' ? 'masuk' : 'keluar';

        return (int) $reversal->dibalik_dari_id === (int) $source->getKey()
            && $reversal->referensi_tipe === null
            && $reversal->referensi_id === null
            && $reversal->id_barang === $source->id_barang
            && $reversal->jenis === $expectedType
            && (int) $reversal->jumlah === (int) $source->jumlah
            && $this->hasValidSnapshot($reversal);
    }

    private function hasValidSnapshot(StokMovement $movement): bool
    {
        $before = (int) $movement->stok_sebelum;
        $after = (int) $movement->stok_sesudah;
        $quantity = (int) $movement->jumlah;

        if ($before < 0 || $after < 0 || $quantity < 1) {
            return false;
        }

        return match ($movement->jenis) {
            'masuk' => $after === $before + $quantity,
            'keluar' => $before >= $quantity && $after === $before - $quantity,
            default => false,
        };
    }

    private function recordReversal(
        StokMovement $source,
        Barang $barang,
        string $referenceType,
    ): void {
        $quantity = (int) $source->jumlah;
        $stockBefore = (int) $barang->stok;

        if ($source->jenis === 'keluar') {
            $reversalType = 'masuk';
            if ($stockBefore < 0 || $stockBefore > 2147483647 - $quantity) {
                $this->reject('Stok akan melebihi kapasitas penyimpanan saat pembalikan. Operasi tidak dilakukan.');
            }

            $stockAfter = $stockBefore + $quantity;
        } else {
            if ($stockBefore < $quantity) {
                $this->reject('Stok tidak mencukupi untuk membalik pembelian. Operasi tidak dilakukan.');
            }

            $reversalType = 'keluar';
            $stockAfter = $stockBefore - $quantity;
        }

        $barang->update(['stok' => $stockAfter]);

        StokMovement::create([
            'id_barang' => $barang->id_barang,
            'jenis' => $reversalType,
            'jumlah' => $quantity,
            'stok_sebelum' => $stockBefore,
            'stok_sesudah' => $stockAfter,
            'keterangan' => 'Pembalikan movement #'.$source->getKey()
                .' ('.$referenceType.')',
            'referensi_tipe' => null,
            'referensi_id' => null,
            'dibalik_dari_id' => $source->getKey(),
        ]);
    }

    private function recordSource(
        Barang $barang,
        string $referenceType,
        int $detailId,
        int $quantity,
        string $sourceType,
    ): void {
        if (! $barang->stok_terverifikasi) {
            $this->reject('Stok barang belum terverifikasi. Perubahan tidak dilakukan.');
        }

        $stockBefore = (int) $barang->stok;

        if ($sourceType === 'keluar') {
            if ($stockBefore < $quantity) {
                $this->reject('Stok tidak mencukupi untuk perubahan penjualan. Stok tersedia: '.$stockBefore);
            }

            $stockAfter = $stockBefore - $quantity;
        } else {
            if ($stockBefore < 0 || $stockBefore > 2147483647 - $quantity) {
                $this->reject('Stok akan melebihi kapasitas penyimpanan. Perubahan tidak dilakukan.');
            }

            $stockAfter = $stockBefore + $quantity;
        }

        $barang->update(['stok' => $stockAfter]);

        StokMovement::create([
            'id_barang' => $barang->id_barang,
            'jenis' => $sourceType,
            'jumlah' => $quantity,
            'stok_sebelum' => $stockBefore,
            'stok_sesudah' => $stockAfter,
            'keterangan' => ($sourceType === 'keluar' ? 'Penjualan' : 'Pembelian')
                .' detail #'.$detailId.' (koreksi)',
            'referensi_tipe' => $referenceType,
            'referensi_id' => $detailId,
            'dibalik_dari_id' => null,
        ]);
    }

    private function reject(string $message): never
    {
        throw ValidationException::withMessages([
            'stok' => $message,
        ]);
    }
}
