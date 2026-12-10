<?php

namespace App\Services;

class RestockRecommendationCalculator
{
    public function calculate(
        int $stok,
        int $stokMinimum,
        float $rataRataHarian,
        bool $stokTerverifikasi,
    ): array {
        $targetStok = ($rataRataHarian * 7) + $stokMinimum;

        if (! $stokTerverifikasi) {
            return [
                'target_stok' => $targetStok,
                'jumlah_restock' => null,
                'alasan' => 'Verifikasi stok fisik terlebih dahulu.',
            ];
        }

        $jumlahRestock = max(0, (int) ceil($targetStok - $stok));
        $alasan = $jumlahRestock > 0
            ? sprintf(
                'Stok %d di bawah target %s (rata-rata %s unit/hari + minimum %d).',
                $stok,
                number_format($targetStok, 1, ',', '.'),
                number_format($rataRataHarian, 2, ',', '.'),
                $stokMinimum,
            )
            : sprintf(
                'Stok memenuhi target %s untuk 7 hari ditambah stok minimum.',
                number_format($targetStok, 1, ',', '.'),
            );

        return [
            'target_stok' => $targetStok,
            'jumlah_restock' => $jumlahRestock,
            'alasan' => $alasan,
        ];
    }
}
