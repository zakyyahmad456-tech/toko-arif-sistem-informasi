<?php

namespace App\Http\Middleware;

use App\Models\Faktur;
use App\Models\DetailFaktur;
use App\Models\DetailNota;
use App\Models\Nota;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class LockExpiredTransaction
{
    /**
     * Blokir akses edit/update/destroy/tambah-item ke Nota & Faktur
     * yang sudah berumur lebih dari 14 hari. Nota/Faktur lama hanya
     * boleh dilihat (show), tidak boleh diubah lagi.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $notas = [];
        $fakturs = [];

        $notaRoute = $request->route('nota');
        if ($notaRoute instanceof Nota) {
            $notas[$notaRoute->getKey()] = $notaRoute;
        }

        $fakturRoute = $request->route('faktur');
        if ($fakturRoute instanceof Faktur) {
            $fakturs[$fakturRoute->getKey()] = $fakturRoute;
        }

        $detailNota = $request->route('detail_nota') ?? $request->route('detail-nota');
        if ($detailNota instanceof DetailNota) {
            $notaAsal = $detailNota->nota;
            if ($notaAsal instanceof Nota) {
                $notas[$notaAsal->getKey()] = $notaAsal;
            }
        }

        $detailFaktur = $request->route('detail_faktur') ?? $request->route('detail-faktur');
        if ($detailFaktur instanceof DetailFaktur) {
            $fakturAsal = $detailFaktur->faktur;
            if ($fakturAsal instanceof Faktur) {
                $fakturs[$fakturAsal->getKey()] = $fakturAsal;
            }
        }

        if ($request->filled('id_nota') && is_scalar($request->input('id_nota'))) {
            $notaTujuan = Nota::find($request->input('id_nota'));
            if ($notaTujuan) {
                $notas[$notaTujuan->getKey()] = $notaTujuan;
            }
        }

        if ($request->filled('id_faktur') && is_scalar($request->input('id_faktur'))) {
            $fakturTujuan = Faktur::find($request->input('id_faktur'));
            if ($fakturTujuan) {
                $fakturs[$fakturTujuan->getKey()] = $fakturTujuan;
            }
        }

        foreach ($notas as $nota) {
            if ($nota->isLocked()) {
                return back()->with('error', 'Nota ini sudah lebih dari 14 hari dan tidak bisa diubah lagi. Hanya dapat dilihat.');
            }
        }

        foreach ($fakturs as $faktur) {
            if ($faktur->isLocked()) {
                return back()->with('error', 'Faktur ini sudah lebih dari 14 hari dan tidak bisa diubah lagi. Hanya dapat dilihat.');
            }
        }

        return $next($request);
    }
}