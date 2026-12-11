<?php

namespace Tests\Feature;

use App\Models\Barang;
use App\Models\StockOpname;
use App\Models\StokMovement;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StockOpnameTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_review_physical_counts_before_confirmation_and_ledger_records_the_adjustment(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $adjusted = $this->createBarang('OPN000001', 'Produk Selisih', 10);
        $unchanged = $this->createBarang('OPN000002', 'Produk Sesuai', 5);

        $this->actingAs($admin)
            ->post(route('stock-opname.store'))
            ->assertRedirect();

        $opname = StockOpname::firstOrFail();
        $this->assertSame((int) $admin->id, (int) $opname->created_by);
        $this->assertSame('draft', $opname->status);
        $this->assertDatabaseCount('stock_opname_items', 2);

        $items = $opname->items()->get()->keyBy('id_barang');
        $this->put(route('stock-opname.update', $opname), [
            'items' => [
                ['id' => $items->get($adjusted->id_barang)->id, 'stok_fisik' => 7],
                ['id' => $items->get($unchanged->id_barang)->id, 'stok_fisik' => 5],
            ],
        ])->assertRedirect(route('stock-opname.show', $opname));

        $this->assertSame(10, (int) $adjusted->fresh()->stok);
        $this->assertSame(5, (int) $unchanged->fresh()->stok);
        $this->assertSame(0, StokMovement::count());
        $this->get(route('stock-opname.show', $opname))
            ->assertOk()
            ->assertSee('Simpan & Tinjau Hasil')
            ->assertSee('Konfirmasi dan Sesuaikan Stok');

        $this->post(route('stock-opname.confirm', $opname))
            ->assertRedirect(route('stock-opname.show', $opname));

        $opname->refresh();
        $this->assertSame('confirmed', $opname->status);
        $this->assertSame((int) $admin->id, (int) $opname->confirmed_by);
        $this->assertNotNull($opname->confirmed_at);
        $this->assertSame(7, (int) $adjusted->fresh()->stok);
        $this->assertTrue((bool) $adjusted->fresh()->stok_terverifikasi);
        $this->assertTrue((bool) $unchanged->fresh()->stok_terverifikasi);

        $adjustedItem = $opname->items()->where('id_barang', $adjusted->id_barang)->firstOrFail();
        $this->assertSame(10, (int) $adjustedItem->stok_sebelum);
        $this->assertSame(7, (int) $adjustedItem->stok_sesudah);
        $this->assertSame(-3, (int) $adjustedItem->selisih);

        $movement = StokMovement::firstOrFail();
        $this->assertSame('penyesuaian', $movement->jenis);
        $this->assertSame(3, (int) $movement->jumlah);
        $this->assertSame(10, (int) $movement->stok_sebelum);
        $this->assertSame(7, (int) $movement->stok_sesudah);
        $this->assertSame('stock_opname_item', $movement->referensi_tipe);
        $this->assertSame((int) $adjustedItem->id, (int) $movement->referensi_id);
        $this->assertDatabaseCount('stok_movements', 1);

        $this->post(route('stock-opname.confirm', $opname))->assertStatus(409);
        $this->assertDatabaseCount('stok_movements', 1);
    }

    public function test_cashier_cannot_create_or_confirm_stock_opnames(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $cashier = User::factory()->create(['role' => 'kasir']);
        $barang = $this->createBarang('OPN000003', 'Produk Hak Akses', 6);

        $this->actingAs($admin)->post(route('stock-opname.store'))->assertRedirect();
        $opname = StockOpname::firstOrFail();

        $this->actingAs($cashier)
            ->get(route('stock-opname.index'))
            ->assertForbidden();
        $this->post(route('stock-opname.store'))->assertForbidden();
        $this->post(route('stock-opname.confirm', $opname))->assertForbidden();

        $this->assertSame(6, (int) $barang->fresh()->stok);
        $this->assertSame('draft', $opname->fresh()->status);
        $this->assertSame(0, StokMovement::count());
    }

    public function test_confirmation_rejects_a_stale_snapshot_without_partial_stock_changes(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $unchangedBeforeStale = $this->createBarang('OPN000004', 'Produk Pertama', 10);
        $stale = $this->createBarang('OPN000006', 'Produk Berubah', 12);

        $this->actingAs($admin)->post(route('stock-opname.store'))->assertRedirect();
        $opname = StockOpname::firstOrFail();
        $items = $opname->items()->get()->keyBy('id_barang');
        $this->put(route('stock-opname.update', $opname), [
            'items' => [
                ['id' => $items->get($unchangedBeforeStale->id_barang)->id, 'stok_fisik' => 8],
                ['id' => $items->get($stale->id_barang)->id, 'stok_fisik' => 10],
            ],
        ])->assertRedirect();

        $stale->update(['stok' => 11]);
        $this->post(route('stock-opname.confirm', $opname))->assertStatus(409);

        $this->assertSame(10, (int) $unchangedBeforeStale->fresh()->stok);
        $this->assertSame(11, (int) $stale->fresh()->stok);
        $this->assertSame('draft', $opname->fresh()->status);
        $this->assertSame(0, StokMovement::count());
    }

    public function test_legacy_stock_form_can_update_minimum_but_cannot_change_current_stock(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $barang = $this->createBarang('OPN000005', 'Produk Minimum', 10);

        $this->actingAs($admin)
            ->put(route('stok.update', $barang->id_barang), [
                'stok' => 99,
                'stok_minimum' => 4,
            ])
            ->assertRedirect(route('stok.index'));

        $this->assertSame(10, (int) $barang->fresh()->stok);
        $this->assertSame(4, (int) $barang->fresh()->stok_minimum);
        $this->assertSame(0, StokMovement::count());
    }

    private function createBarang(string $id, string $name, int $stock): Barang
    {
        return Barang::create([
            'id_barang' => $id,
            'nama_barang' => $name,
            'harga' => 1000,
            'satuan' => 'pcs',
            'stok' => $stock,
            'stok_minimum' => 0,
            'stok_terverifikasi' => false,
        ]);
    }
}
