<?php

namespace Tests\Feature;

use App\Models\Barang;
use App\Models\Customer;
use App\Models\DetailFaktur;
use App\Models\DetailNota;
use App\Models\Faktur;
use App\Models\Nota;
use App\Models\StokMovement;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class ReportTest extends TestCase
{
    use RefreshDatabase;

    public function test_reports_use_active_transactions_and_actual_stock_ledger_entries(): void
    {
        $this->travelTo(Carbon::parse('2026-12-10 12:00:00'));

        $admin = User::factory()->create(['role' => 'admin']);
        $barangA = $this->createBarang('REPORT001', 'Beras');
        $barangB = $this->createBarang('REPORT002', 'Gula');

        $sale = $this->createSale('REPORTS001', '2026-12-03', 1500, [
            [$barangA, 3, 1200],
            [$barangB, 1, 300],
        ]);
        $cancelledSale = $this->createSale('REPORTS002', '2026-12-04', 80000, [
            [$barangA, 100, 80000],
        ]);
        $this->cancelSale($cancelledSale);

        $purchase = $this->createPurchase('REPORTP001', 'REPORT-INV-01', '2026-12-05', 7000, [
            [$barangA, 4, 7000],
        ]);
        $cancelledPurchase = $this->createPurchase('REPORTP002', 'REPORT-INV-02', '2026-12-06', 90000, [
            [$barangB, 30, 90000],
        ]);
        $this->cancelPurchase($cancelledPurchase);

        $this->createMovement($barangA, 'keluar', 4, 10, 6);
        $saleMovement = $this->createMovement($barangA, 'keluar', 100, 110, 10);
        $this->createMovement($barangA, 'masuk', 100, 10, 110, $saleMovement->getKey());
        $this->createMovement($barangA, 'masuk', 4, 6, 10);
        $purchaseMovement = $this->createMovement($barangB, 'masuk', 30, 0, 30);
        $this->createMovement($barangB, 'keluar', 30, 30, 0, $purchaseMovement->getKey());
        $this->createMovement($barangA, 'penyesuaian', 3, 10, 13);
        $this->createMovement($barangA, 'penyesuaian', 2, 13, 11);

        $this->actingAs($admin)
            ->get(route('reports.index', [
                'jenis' => 'penjualan',
                'tanggal_mulai' => '2026-12-01',
                'tanggal_selesai' => '2026-12-10',
            ]))
            ->assertOk()
            ->assertViewHas('report', function (array $report): bool {
                $this->assertSame(1500.0, $report['summary']['total']);
                $this->assertSame(1, $report['summary']['transaksi']);
                $this->assertSame(4, $report['summary']['kuantitas']);
                $this->assertSame('REPORT001', $report['products']->first()->id_barang);
                $this->assertSame(3, (int) $report['products']->first()->jumlah_terjual);
                $this->assertSame('REPORT002', $report['lowestProducts']->first()->id_barang);

                return true;
            })
            ->assertDontSee('REPORTS002');

        $purchaseResponse = $this->actingAs($admin)->get(route('reports.index', [
            'jenis' => 'pembelian',
            'tanggal_mulai' => '2026-12-01',
            'tanggal_selesai' => '2026-12-10',
        ]))->assertOk();
        $this->assertSame(7000.0, $purchaseResponse->viewData('report')['summary']['total']);
        $this->assertSame(1, $purchaseResponse->viewData('report')['summary']['transaksi']);
        $this->assertSame(4, $purchaseResponse->viewData('report')['summary']['kuantitas']);
        $this->assertNotNull($sale->fresh());
        $this->assertNotNull($purchase->fresh());

        $movementResponse = $this->actingAs($admin)->get(route('reports.index', [
            'jenis' => 'pergerakan',
            'tanggal_mulai' => '2026-12-01',
            'tanggal_selesai' => '2026-12-10',
        ]))->assertOk();
        $this->assertSame([
            'masuk' => 137,
            'keluar' => 136,
            'pergerakan' => 8,
        ], $movementResponse->viewData('report')['summary']);

        $incomingResponse = $this->actingAs($admin)->get(route('reports.index', [
            'jenis' => 'stok_masuk',
            'tanggal_mulai' => '2026-12-01',
            'tanggal_selesai' => '2026-12-10',
        ]))->assertOk();
        $this->assertSame(4, $incomingResponse->viewData('rows')->total());
        $this->assertSame(4, $incomingResponse->viewData('report')['summary']['pergerakan']);

        $outgoingResponse = $this->actingAs($admin)->get(route('reports.index', [
            'jenis' => 'stok_keluar',
            'tanggal_mulai' => '2026-12-01',
            'tanggal_selesai' => '2026-12-10',
        ]))->assertOk();
        $this->assertSame(4, $outgoingResponse->viewData('rows')->total());
        $this->assertSame(4, $outgoingResponse->viewData('report')['summary']['pergerakan']);
    }

    public function test_excel_and_pdf_exports_keep_filters_and_exclude_cancelled_sales(): void
    {
        $this->travelTo(Carbon::parse('2026-12-10 12:00:00'));

        $admin = User::factory()->create(['role' => 'admin']);
        $barang = $this->createBarang('EXPORT001', 'Produk Ekspor');
        $active = $this->createSale('EXPORTS001', '2026-12-10', 1000, [[$barang, 1, 1000]]);
        $customer = Customer::create([
            'id_customer' => 'EXPORTC001',
            'nama_customer' => '=HYPERLINK("A1")',
        ]);
        $active->update(['id_customer' => $customer->id_customer]);
        $cancelled = $this->createSale('EXPORTS002', '2026-12-10', 5000, [[$barang, 5, 5000]]);
        $this->cancelSale($cancelled);

        $filters = [
            'jenis' => 'penjualan',
            'tanggal_mulai' => '2026-12-01',
            'tanggal_selesai' => '2026-12-10',
        ];

        $excel = $this->actingAs($admin)
            ->get(route('reports.export', ['format' => 'excel'] + $filters))
            ->assertOk()
            ->assertHeader('content-type', 'text/csv; charset=UTF-8');
        $csv = $excel->streamedContent();
        $this->assertStringContainsString('ID Nota', $csv);
        $this->assertStringContainsString($active->id_nota, $csv);
        $this->assertStringNotContainsString($cancelled->id_nota, $csv);
        $this->assertStringContainsString("'=HYPERLINK", $csv);

        $pdf = $this->actingAs($admin)
            ->get(route('reports.export', ['format' => 'pdf'] + $filters))
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');
        $pdfBytes = $pdf->getContent();
        $this->assertStringStartsWith('%PDF-1.4', $pdfBytes);
        $this->assertStringContainsString('Total penjualan: Rp 1.000', $pdfBytes);
        $this->assertStringContainsString($active->id_nota, $pdfBytes);
        $this->assertStringNotContainsString($cancelled->id_nota, $pdfBytes);
        $this->assertSame(1, preg_match('/startxref\n(\d+)\n%%EOF/', $pdfBytes, $xref));
        $this->assertSame("xref\n", substr($pdfBytes, (int) $xref[1], 5));
    }

    public function test_cashier_cannot_view_or_export_administrative_reports(): void
    {
        $cashier = User::factory()->create(['role' => 'kasir']);

        $this->actingAs($cashier)->get(route('reports.index'))->assertForbidden();
        $this->actingAs($cashier)->get(route('reports.export', ['format' => 'pdf']))->assertForbidden();
    }

    public function test_report_date_filters_require_a_valid_ordered_period(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)->get(route('reports.index', [
            'tanggal_mulai' => '2026-12-11',
            'tanggal_selesai' => '2026-12-10',
        ]))->assertSessionHasErrors(['tanggal_mulai', 'tanggal_selesai']);

        $this->get(route('reports.index', [
            'tanggal_mulai' => '2026-12-01',
        ]))->assertSessionHasErrors('tanggal_selesai');
    }

    public function test_purchase_reports_exclude_draft_invoices_until_they_are_confirmed(): void
    {
        $this->travelTo(Carbon::parse('2026-12-10 12:00:00'));

        $admin = User::factory()->create(['role' => 'admin']);
        $barang = $this->createBarang('REPORT003', 'Produk Pembelian');
        $this->createPurchase('REPORTP100', 'REPORT-INV-100', '2026-12-05', 2000, [
            [$barang, 2, 2000],
        ]);
        $draft = $this->createPurchase('REPORTP101', 'REPORT-INV-101', '2026-12-06', 9000, [
            [$barang, 3, 9000],
        ]);
        $draft->update(['status' => 'draft']);

        $this->actingAs($admin)
            ->get(route('reports.index', [
                'jenis' => 'pembelian',
                'tanggal_mulai' => '2026-12-01',
                'tanggal_selesai' => '2026-12-10',
            ]))
            ->assertOk()
            ->assertViewHas('report', function (array $report): bool {
                $this->assertSame(2000.0, $report['summary']['total']);
                $this->assertSame(1, $report['summary']['transaksi']);
                $this->assertSame(2, $report['summary']['kuantitas']);

                return true;
            })
            ->assertDontSee('REPORTP101');
    }

    private function createBarang(string $id, string $name): Barang
    {
        return Barang::create([
            'id_barang' => $id,
            'nama_barang' => $name,
            'harga' => 1000,
            'disc' => 0,
            'satuan' => 'pcs',
            'stok' => 0,
            'stok_minimum' => 0,
            'stok_terverifikasi' => true,
        ]);
    }

    private function createSale(string $id, string $date, int $total, array $items): Nota
    {
        $nota = Nota::create([
            'id_nota' => $id,
            'tanggal_nota' => $date,
            'total_jumlah_nota' => $total,
        ]);

        foreach ($items as [$barang, $quantity, $subtotal]) {
            DetailNota::create([
                'id_nota' => $nota->id_nota,
                'id_barang' => $barang->id_barang,
                'banyaknya' => $quantity,
                'subtotal_nota' => $subtotal,
            ]);
        }

        return $nota;
    }

    private function createPurchase(
        string $id,
        string $invoiceNumber,
        string $date,
        int $total,
        array $items,
    ): Faktur {
        $faktur = Faktur::create([
            'id_faktur' => $id,
            'no_faktur' => $invoiceNumber,
            'tanggal_faktur' => $date,
            'total_jumlah_faktur' => $total,
        ]);

        foreach ($items as [$barang, $quantity, $subtotal]) {
            DetailFaktur::create([
                'id_faktur' => $faktur->id_faktur,
                'id_barang' => $barang->id_barang,
                'quantity' => $quantity,
                'harga_beli' => $subtotal / $quantity,
                'subtotal_faktur' => $subtotal,
            ]);
        }

        return $faktur;
    }

    private function cancelSale(Nota $nota): void
    {
        $nota->detailNota()->delete();
        $nota->delete();
    }

    private function cancelPurchase(Faktur $faktur): void
    {
        $faktur->detailFaktur()->delete();
        $faktur->delete();
    }

    private function createMovement(
        Barang $barang,
        string $type,
        int $quantity,
        int $before,
        int $after,
        ?int $reversalOf = null,
    ): StokMovement {
        return StokMovement::create([
            'id_barang' => $barang->id_barang,
            'jenis' => $type,
            'jumlah' => $quantity,
            'stok_sebelum' => $before,
            'stok_sesudah' => $after,
            'dibalik_dari_id' => $reversalOf,
        ]);
    }
}
