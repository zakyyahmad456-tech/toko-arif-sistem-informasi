<?php

namespace Tests\Feature;

use App\Models\Barang;
use App\Models\DetailNota;
use App\Models\Nota;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class AnalisisPersediaanTest extends TestCase
{
    use RefreshDatabase;

    public function test_products_are_classified_by_sales_average_and_no_sales_is_separate(): void
    {
        $this->travelTo(Carbon::parse('2026-12-09 12:00:00'));

        $admin = User::factory()->create(['role' => 'admin']);
        $fast = $this->createBarang('MOVE00001', 'Produk Fast', 40, 5);
        $slow = $this->createBarang('MOVE00002', 'Produk Slow', 20, 5);
        $none = $this->createBarang('MOVE00003', 'Produk Tanpa Penjualan', 10, 5);

        $this->recordSale('MOVE-N001', '2026-12-03', $fast, 21, 2100);
        $this->recordSale('MOVE-N002', '2026-12-06', $slow, 7, 700);

        $response = $this->actingAs($admin)
            ->get(route('persediaan.analisis', ['periode' => '7_hari']))
            ->assertOk()
            ->assertViewHas('rataRataHarianPerProduk', 2.0)
            ->assertViewHas('inventorySummary', function (array $summary): bool {
                $this->assertSame(1, $summary['fast_moving']);
                $this->assertSame(1, $summary['slow_moving']);
                $this->assertSame(1, $summary['tidak_ada_penjualan']);

                return true;
            });

        $items = $response->viewData('inventoryItems')->getCollection()->keyBy('id_barang');
        $this->assertSame('fast', $items[$fast->id_barang]->status_pergerakan);
        $this->assertSame('slow', $items[$slow->id_barang]->status_pergerakan);
        $this->assertSame('none', $items[$none->id_barang]->status_pergerakan);
        $this->assertEquals(3, $items[$fast->id_barang]->rata_rata_harian);
        $this->assertEquals(1, $items[$slow->id_barang]->rata_rata_harian);
    }

    public function test_verified_stock_statuses_and_unverified_stock_are_classified_separately(): void
    {
        $this->travelTo(Carbon::parse('2026-12-09 12:00:00'));

        $admin = User::factory()->create(['role' => 'admin']);
        $critical = $this->createBarang('STOCK0001', 'Stok Kritis', 10, 10);
        $warning = $this->createBarang('STOCK0002', 'Stok Warning', 15, 10);
        $safe = $this->createBarang('STOCK0003', 'Stok Aman', 16, 10);
        $unverified = $this->createBarang('STOCK0004', 'Stok Belum Verifikasi', 99, 10, false);

        $response = $this->actingAs($admin)->get(route('persediaan.analisis'))->assertOk();
        $summary = $response->viewData('inventorySummary');
        $this->assertSame(1, $summary['kritis']);
        $this->assertSame(1, $summary['warning']);
        $this->assertSame(1, $summary['aman']);
        $this->assertSame(1, $summary['belum_diverifikasi']);

        $items = $response->viewData('inventoryItems')->getCollection()->keyBy('id_barang');
        $this->assertSame('critical', $items[$critical->id_barang]->status_stok);
        $this->assertSame('warning', $items[$warning->id_barang]->status_stok);
        $this->assertSame('safe', $items[$safe->id_barang]->status_stok);
        $this->assertSame('unverified', $items[$unverified->id_barang]->status_stok);
        $this->assertNull($items[$unverified->id_barang]->estimasi_hari);
        $this->assertNull($items[$unverified->id_barang]->jumlah_restock);
    }

    public function test_stock_life_and_restock_recommendations_use_daily_sales_and_round_up(): void
    {
        $this->travelTo(Carbon::parse('2026-12-09 12:00:00'));

        $admin = User::factory()->create(['role' => 'admin']);
        $restock = $this->createBarang('RESTOCK01', 'Perlu Restock', 7, 5);
        $noSales = $this->createBarang('RESTOCK02', 'Belum Ada Penjualan', 8, 5);
        $unverified = $this->createBarang('RESTOCK03', 'Perlu Verifikasi', 7, 5, false);

        $this->recordSale('REST-N001', '2026-12-09', $restock, 10, 1000);
        $this->recordSale('REST-N002', '2026-12-09', $unverified, 30, 3000);

        $response = $this->actingAs($admin)
            ->get(route('persediaan.analisis', ['periode' => '30_hari']))
            ->assertOk();
        $items = $response->viewData('inventoryItems')->getCollection()->keyBy('id_barang');

        $this->assertEquals(10 / 30, $items[$restock->id_barang]->rata_rata_harian);
        $this->assertEquals(21, $items[$restock->id_barang]->estimasi_hari);
        $this->assertEquals(5 + (10 / 30 * 7), $items[$restock->id_barang]->target_stok);
        $this->assertSame(1, $items[$restock->id_barang]->jumlah_restock);
        $this->assertStringContainsString('di bawah target', $items[$restock->id_barang]->alasan_restock);

        $this->assertNull($items[$noSales->id_barang]->estimasi_hari);
        $this->assertSame(0, $items[$noSales->id_barang]->jumlah_restock);
        $this->assertStringContainsString('memenuhi target', $items[$noSales->id_barang]->alasan_restock);

        $this->assertNull($items[$unverified->id_barang]->estimasi_hari);
        $this->assertNull($items[$unverified->id_barang]->jumlah_restock);
        $this->assertSame('Verifikasi stok fisik terlebih dahulu.', $items[$unverified->id_barang]->alasan_restock);
    }

    public function test_cancelled_sales_and_soft_deleted_details_are_excluded(): void
    {
        $this->travelTo(Carbon::parse('2026-12-09 12:00:00'));

        $admin = User::factory()->create(['role' => 'admin']);
        $barang = $this->createBarang('VALID0001', 'Produk Valid', 20, 5);
        $this->recordSale('VALID-N001', '2026-12-09', $barang, 5, 500);

        $cancelled = $this->recordSale('VALID-N002', '2026-12-09', $barang, 100, 10000);
        $cancelled->delete();

        $deletedDetailNota = $this->recordSale('VALID-N003', '2026-12-09', $barang, 200, 20000);
        $deletedDetailNota->detailNota()->firstOrFail()->delete();

        $response = $this->actingAs($admin)->get(route('persediaan.analisis'))->assertOk();
        $items = $response->viewData('inventoryItems')->getCollection()->keyBy('id_barang');

        $this->assertSame(5, (int) $items[$barang->id_barang]->jumlah_terjual);
        $this->assertEquals(500, $items[$barang->id_barang]->nilai_penjualan);
        $this->assertSame(1, $response->viewData('inventorySummary')['fast_moving']);
        $this->assertSame(0, $response->viewData('inventorySummary')['slow_moving']);
    }

    public function test_inventory_analysis_is_available_to_admin_but_not_cashier(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->get(route('persediaan.analisis'))
            ->assertOk();

        $this->actingAs(User::factory()->create(['role' => 'kasir']))
            ->get(route('persediaan.analisis'))
            ->assertForbidden();
    }

    private function createBarang(
        string $id,
        string $name,
        int $stok,
        int $stokMinimum,
        bool $verified = true,
    ): Barang {
        return Barang::create([
            'id_barang' => $id,
            'nama_barang' => $name,
            'harga' => 1000,
            'disc' => 0,
            'satuan' => 'pcs',
            'stok' => $stok,
            'stok_minimum' => $stokMinimum,
            'stok_terverifikasi' => $verified,
        ]);
    }

    private function recordSale(
        string $notaId,
        string $tanggal,
        Barang $barang,
        int $kuantitas,
        int $subtotal,
    ): Nota {
        $nota = Nota::create([
            'id_nota' => $notaId,
            'tanggal_nota' => $tanggal,
            'total_jumlah_nota' => $subtotal,
        ]);

        DetailNota::create([
            'id_nota' => $nota->id_nota,
            'id_barang' => $barang->id_barang,
            'banyaknya' => $kuantitas,
            'subtotal_nota' => $subtotal,
        ]);

        return $nota;
    }
}
