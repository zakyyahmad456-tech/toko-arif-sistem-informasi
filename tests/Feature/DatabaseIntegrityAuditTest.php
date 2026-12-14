<?php

namespace Tests\Feature;

use App\Models\Barang;
use App\Models\Customer;
use App\Models\DetailFaktur;
use App\Models\DetailNota;
use App\Models\Faktur;
use App\Models\Nota;
use App\Models\StockOpname;
use App\Models\StokMovement;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DatabaseIntegrityAuditTest extends TestCase
{
    use RefreshDatabase;

    public function test_purchase_sale_edit_and_cancellation_keep_transaction_links_and_stock_ledger_consistent(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $supplier = Supplier::create([
            'id_supplier' => 'SUPINT001',
            'nama_supplier' => 'Pemasok Integritas',
        ]);
        $customer = Customer::create([
            'id_customer' => 'CUSTINT001',
            'nama_customer' => 'Pelanggan Integritas',
        ]);
        $barang = Barang::create([
            'id_barang' => 'INTSTOCK1',
            'nama_barang' => 'Produk Integritas',
            'harga' => 1200,
            'disc' => 0,
            'satuan' => 'pcs',
            'stok' => 0,
            'stok_minimum' => 3,
            'stok_terverifikasi' => true,
        ]);

        $this->actingAs($admin)->post(route('stock-opname.store'))->assertRedirect();
        $opname = StockOpname::latest('id')->firstOrFail();
        $this->put(route('stock-opname.update', $opname), [
            'items' => [[
                'id' => $opname->items()->value('id'),
                'stok_fisik' => 20,
            ]],
        ])->assertRedirect();
        $this->post(route('stock-opname.confirm', $opname))->assertRedirect();

        $this->post(route('faktur.store'), [
            'no_faktur' => 'INTEGRITY-PURCHASE-001',
            'tanggal_faktur' => now()->toDateString(),
            'nama_supplier' => $supplier->nama_supplier,
            'items' => [[
                'id_barang' => $barang->id_barang,
                'quantity' => 4,
                'harga_satuan' => 900,
            ]],
        ])->assertRedirect();

        $faktur = Faktur::firstOrFail();
        $detailFaktur = $faktur->detailFaktur()->firstOrFail();
        $this->assertSame($supplier->id_supplier, $faktur->id_supplier);
        $this->assertEquals(3600, $faktur->total_jumlah_faktur);
        $this->patch(route('faktur.confirm', $faktur))->assertRedirect();

        $this->post(route('nota.store'), [
            'tanggal_nota' => now()->toDateString(),
            'id_customer' => $customer->id_customer,
            'items' => [[
                'id_barang' => $barang->id_barang,
                'banyaknya' => 3,
                'diskon' => 0,
            ]],
        ])->assertRedirect();

        $nota = Nota::firstOrFail();
        $detailNota = $nota->detailNota()->firstOrFail();
        $this->assertSame($customer->id_customer, $nota->id_customer);
        $this->assertSame($barang->id_barang, $detailFaktur->barang->id_barang);
        $this->assertSame($barang->id_barang, $detailNota->barang->id_barang);
        $this->assertSame(21, (int) $barang->fresh()->stok);

        $this->put(route('detail-nota.update', $detailNota), [
            'id_nota' => $nota->id_nota,
            'id_barang' => $barang->id_barang,
            'banyaknya' => 5,
            'diskon' => 10,
        ])->assertRedirect();

        $detailNota->refresh();
        $nota->refresh();
        $this->assertEquals(5400, $detailNota->subtotal_nota);
        $this->assertEquals(5400, $nota->total_jumlah_nota);
        $this->assertSame(19, (int) $barang->fresh()->stok);

        $this->delete(route('nota.destroy', $nota))->assertRedirect(route('nota.index'));
        $this->delete(route('faktur.destroy', $faktur))->assertRedirect(route('faktur.index'));

        $this->assertSoftDeleted('nota', ['id_nota' => $nota->id_nota]);
        $this->assertSoftDeleted('detail_nota', ['id' => $detailNota->getKey()]);
        $this->assertSoftDeleted('faktur', ['id_faktur' => $faktur->id_faktur]);
        $this->assertSoftDeleted('detail_faktur', ['id' => $detailFaktur->getKey()]);
        $this->assertSame(20, (int) $barang->fresh()->stok);

        $movements = StokMovement::where('id_barang', $barang->id_barang)
            ->orderBy('id')
            ->get();
        $this->assertCount(7, $movements);

        $previousAfter = null;
        foreach ($movements as $movement) {
            $before = (int) $movement->stok_sebelum;
            $after = (int) $movement->stok_sesudah;
            $quantity = (int) $movement->jumlah;

            if ($previousAfter !== null) {
                $this->assertSame($previousAfter, $before);
            }

            if ($movement->jenis === 'masuk') {
                $this->assertSame($before + $quantity, $after);
            } elseif ($movement->jenis === 'keluar') {
                $this->assertGreaterThanOrEqual($quantity, $before);
                $this->assertSame($before - $quantity, $after);
            } else {
                $this->assertSame(abs($after - $before), $quantity);
            }

            if ($movement->referensi_tipe === 'detail_nota') {
                $this->assertTrue(DetailNota::withTrashed()->whereKey($movement->referensi_id)->exists());
            } elseif ($movement->referensi_tipe === 'detail_faktur') {
                $this->assertTrue(DetailFaktur::withTrashed()->whereKey($movement->referensi_id)->exists());
            } elseif ($movement->referensi_tipe === 'stock_opname_item') {
                $this->assertDatabaseHas('stock_opname_items', ['id' => $movement->referensi_id]);
            } else {
                $this->assertNull($movement->referensi_id);
            }

            if ($movement->dibalik_dari_id !== null) {
                $source = StokMovement::findOrFail($movement->dibalik_dari_id);
                $this->assertSame($source->id_barang, $movement->id_barang);
                $this->assertSame($source->jumlah, $movement->jumlah);
                $this->assertSame(
                    $source->jenis === 'keluar' ? 'masuk' : 'keluar',
                    $movement->jenis,
                );
            }

            $previousAfter = $after;
        }

        $this->assertSame((int) $barang->fresh()->stok, $previousAfter);
    }
}
