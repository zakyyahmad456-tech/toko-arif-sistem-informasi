<?php

namespace Tests\Feature;

use App\Models\Barang;
use App\Models\DetailNota;
use App\Models\Nota;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class DashboardAnalysisTest extends TestCase
{
    use RefreshDatabase;

    public function test_dashboard_calculates_active_sales_kpis_and_top_products(): void
    {
        $this->travelTo(Carbon::parse('2026-12-09 12:00:00'));

        $admin = User::factory()->create(['role' => 'admin']);
        $barangA = $this->createBarang('ITEM00001', 'Produk A');
        $barangB = $this->createBarang('ITEM00002', 'Produk B');
        $barangC = $this->createBarang('ITEM00003', 'Produk C');

        $this->createSale('SALE00001', '2026-12-02', 1000, $barangA, 2, 1000);
        $this->createSale('SALE00002', '2026-12-05', 2000, $barangA, 2, 2000);
        $this->createSale('SALE00003', '2026-12-08', 900, $barangB, 3, 900);

        $cancelled = $this->createSale('SALE00004', '2026-12-07', 50000, $barangC, 100, 50000);
        $cancelled->delete();
        $this->createSale('SALE00005', '2026-11-01', 70000, $barangC, 10, 70000);

        $response = $this->actingAs($admin)->get(route('dashboard'));

        $response->assertOk()
            ->assertViewIs('dashboard')
            ->assertViewHas('totalOmzet', 3900.0)
            ->assertViewHas('jumlahTransaksi', 3)
            ->assertViewHas('totalBarangTerjual', 7)
            ->assertViewHas('rataRataTransaksi', 1300.0)
            ->assertViewHas('produkTerlaris', function ($products): bool {
                $this->assertCount(2, $products);
                $this->assertSame('ITEM00001', $products[0]->id_barang);
                $this->assertSame(4, (int) $products[0]->total_terjual);
                $this->assertEquals(3000, $products[0]->total_nilai);
                $this->assertSame('ITEM00002', $products[1]->id_barang);
                $this->assertSame(3, (int) $products[1]->total_terjual);
                $this->assertEquals(900, $products[1]->total_nilai);

                return true;
            });
    }

    public function test_period_filter_is_consistent_across_kpis_chart_and_top_products(): void
    {
        $this->travelTo(Carbon::parse('2026-12-09 12:00:00'));

        $admin = User::factory()->create(['role' => 'admin']);
        $barang = $this->createBarang('PERIOD001', 'Produk Periode');
        $this->createSale('PERIOD002', '2026-11-01', 10000, $barang, 20, 10000);
        $this->createSale('PERIOD003', '2026-11-26', 2000, $barang, 2, 2000);
        $this->createSale('PERIOD004', '2026-12-03', 3000, $barang, 3, 3000);
        $this->createSale('PERIOD005', '2026-12-09', 4000, $barang, 4, 4000);

        $expected = [
            'hari_ini' => ['omzet' => 4000, 'transaksi' => 1, 'barang' => 4, 'points' => 1],
            '7_hari' => ['omzet' => 7000, 'transaksi' => 2, 'barang' => 7, 'points' => 7],
            '30_hari' => ['omzet' => 9000, 'transaksi' => 3, 'barang' => 9, 'points' => 30],
            'bulan_ini' => ['omzet' => 7000, 'transaksi' => 2, 'barang' => 7, 'points' => 9],
            'tahun_ini' => ['omzet' => 19000, 'transaksi' => 4, 'barang' => 29, 'points' => 12],
        ];

        foreach ($expected as $periode => $values) {
            $response = $this->actingAs($admin)->get(route('dashboard', ['periode' => $periode]));

            $response->assertOk()
                ->assertViewHas('totalOmzet', (float) $values['omzet'])
                ->assertViewHas('jumlahTransaksi', $values['transaksi'])
                ->assertViewHas('totalBarangTerjual', $values['barang'])
                ->assertViewHas('rataRataTransaksi', $values['omzet'] / $values['transaksi'])
                ->assertViewHas('salesChart', function (array $chart) use ($values, $periode): bool {
                    $this->assertCount($values['points'], $chart['labels']);
                    $this->assertCount($values['points'], $chart['values']);
                    $this->assertEquals($values['omzet'], array_sum($chart['values']));
                    $this->assertSame($periode === 'tahun_ini' ? 'monthly' : 'daily', $chart['granularity']);

                    if ($values['points'] > $values['transaksi']) {
                        $this->assertContains(0.0, $chart['values']);
                    }

                    return true;
                })
                ->assertViewHas('produkTerlaris', function ($products) use ($values): bool {
                    $this->assertCount(1, $products);
                    $this->assertSame($values['barang'], (int) $products[0]->total_terjual);
                    $this->assertEquals($values['omzet'], $products[0]->total_nilai);

                    return true;
                });
        }
    }

    public function test_admin_and_cashier_can_view_dashboard_but_guest_cannot(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->get(route('dashboard'))
            ->assertOk();

        $this->actingAs(User::factory()->create(['role' => 'kasir']))
            ->get(route('dashboard'))
            ->assertOk()
            ->assertDontSee('Data operasional');

        auth()->logout();

        $this->get(route('dashboard'))->assertRedirect(route('login'));
    }

    public function test_dashboard_handles_a_period_with_no_sales_without_dividing_by_zero(): void
    {
        $this->travelTo(Carbon::parse('2026-12-09 12:00:00'));

        $response = $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->get(route('dashboard', ['periode' => '30_hari']));

        $response->assertOk()
            ->assertViewHas('totalOmzet', 0.0)
            ->assertViewHas('jumlahTransaksi', 0)
            ->assertViewHas('totalBarangTerjual', 0)
            ->assertViewHas('rataRataTransaksi', 0.0)
            ->assertViewHas('produkTerlaris', fn ($products) => $products->isEmpty())
            ->assertViewHas('salesChart', function (array $chart): bool {
                $this->assertCount(30, $chart['values']);
                $this->assertSame(array_fill(0, 30, 0.0), $chart['values']);

                return true;
            });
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

    private function createSale(
        string $id,
        string $date,
        int $total,
        Barang $barang,
        int $quantity,
        int $subtotal,
    ): Nota {
        $nota = Nota::create([
            'id_nota' => $id,
            'tanggal_nota' => $date,
            'total_jumlah_nota' => $total,
        ]);

        DetailNota::create([
            'id_nota' => $nota->id_nota,
            'id_barang' => $barang->id_barang,
            'banyaknya' => $quantity,
            'subtotal_nota' => $subtotal,
        ]);

        return $nota;
    }
}
