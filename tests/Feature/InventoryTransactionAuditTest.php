<?php

namespace Tests\Feature;

use App\Models\Barang;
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

class InventoryTransactionAuditTest extends TestCase
{
    use RefreshDatabase;

    public function test_supplier_crud_validates_fields_and_preserves_suppliers_with_purchase_history(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)
            ->from(route('supplier.create'))
            ->post(route('supplier.store'), [
                'id_supplier' => 'SUPAUD01',
                'nama_supplier' => '',
                'no_telp_supplier' => str_repeat('1', 21),
            ])
            ->assertSessionHasErrors(['nama_supplier', 'no_telp_supplier']);
        $this->assertDatabaseMissing('supplier', ['id_supplier' => 'SUPAUD01']);

        $this->post(route('supplier.store'), [
            'id_supplier' => 'SUPAUD01',
            'nama_supplier' => 'Supplier Awal',
            'alamat_supplier' => 'Alamat Awal',
            'no_telp_supplier' => '08123456789',
        ])->assertRedirect(route('supplier.index'));

        $supplier = Supplier::findOrFail('SUPAUD01');
        $this->put(route('supplier.update', $supplier), [
            'id_supplier' => 'SUPAUD02',
            'nama_supplier' => 'Supplier Diperbarui',
            'alamat_supplier' => 'Alamat Baru',
            'no_telp_supplier' => '08234567890',
        ])->assertRedirect(route('supplier.index'));

        $this->assertSame('SUPAUD01', $supplier->fresh()->id_supplier);
        $this->assertSame('Supplier Diperbarui', $supplier->fresh()->nama_supplier);
        $this->assertSame('Alamat Baru', $supplier->fresh()->alamat_supplier);

        $faktur = Faktur::create([
            'id_faktur' => 'FKTAUD001',
            'no_faktur' => 'AUDIT-INV-001',
            'tanggal_faktur' => now()->toDateString(),
            'id_supplier' => $supplier->id_supplier,
            'total_jumlah_faktur' => 0,
        ]);
        $this->from(route('supplier.index'))
            ->delete(route('supplier.destroy', $supplier))
            ->assertRedirect(route('supplier.index'))
            ->assertSessionHas('error');

        $this->get(route('supplier.index'))
            ->assertOk()
            ->assertSee('Supplier tidak dapat dihapus karena masih memiliki riwayat faktur pembelian.');

        $this->assertDatabaseHas('supplier', ['id_supplier' => $supplier->id_supplier]);
        $this->assertDatabaseHas('faktur', ['id_faktur' => $faktur->id_faktur]);

        $supplierWithCancelledInvoice = Supplier::create([
            'id_supplier' => 'SUPAUD04',
            'nama_supplier' => 'Supplier Faktur Batal',
        ]);
        $cancelledInvoice = Faktur::create([
            'id_faktur' => 'FKTAUD002',
            'no_faktur' => 'AUDIT-INV-002',
            'tanggal_faktur' => now()->toDateString(),
            'id_supplier' => $supplierWithCancelledInvoice->id_supplier,
            'total_jumlah_faktur' => 0,
        ]);
        $cancelledInvoice->delete();

        $this->from(route('supplier.index'))
            ->delete(route('supplier.destroy', $supplierWithCancelledInvoice))
            ->assertRedirect(route('supplier.index'))
            ->assertSessionHas('error');
        $this->assertDatabaseHas('supplier', [
            'id_supplier' => $supplierWithCancelledInvoice->id_supplier,
        ]);

        $unusedSupplier = Supplier::create([
            'id_supplier' => 'SUPAUD03',
            'nama_supplier' => 'Supplier Tanpa Riwayat',
        ]);
        $this->delete(route('supplier.destroy', $unusedSupplier))
            ->assertRedirect(route('supplier.index'));
        $this->assertDatabaseMissing('supplier', ['id_supplier' => 'SUPAUD03']);
    }

    public function test_stock_adjustment_purchase_and_sale_write_correct_balances_and_totals(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $supplier = Supplier::create([
            'id_supplier' => 'SUPAUD10',
            'nama_supplier' => 'Pemasok Audit',
        ]);
        $barang = Barang::create([
            'id_barang' => 'BARANGAUD1',
            'nama_barang' => 'Produk Audit',
            'harga' => 2000,
            'disc' => 0,
            'satuan' => 'pcs',
            'stok' => 10,
            'stok_minimum' => 2,
            'stok_terverifikasi' => true,
        ]);

        $this->actingAs($admin)->put(route('stok.update', $barang->id_barang), [
            'stok_minimum' => 3,
        ])->assertRedirect(route('stok.index'));

        $this->post(route('stock-opname.store'))->assertRedirect();
        $opname = StockOpname::latest('id')->firstOrFail();
        $this->put(route('stock-opname.update', $opname), [
            'items' => [[
                'id' => $opname->items()->value('id'),
                'stok_fisik' => 12,
            ]],
        ])->assertRedirect();
        $this->post(route('stock-opname.confirm', $opname))->assertRedirect();

        $adjustment = StokMovement::latest('id')->firstOrFail();
        $this->assertSame('penyesuaian', $adjustment->jenis);
        $this->assertSame(2, (int) $adjustment->jumlah);
        $this->assertSame(10, (int) $adjustment->stok_sebelum);
        $this->assertSame(12, (int) $adjustment->stok_sesudah);

        $this->post(route('faktur.store'), [
            'no_faktur' => 'AUDIT-PURCHASE-001',
            'tanggal_faktur' => now()->toDateString(),
            'nama_supplier' => $supplier->nama_supplier,
            'items' => [[
                'id_barang' => $barang->id_barang,
                'quantity' => 4,
                'harga_satuan' => 1250,
                'subtotal_faktur' => 1,
            ]],
        ])->assertRedirect();

        $faktur = Faktur::firstOrFail();
        $detailPembelian = $faktur->detailFaktur()->firstOrFail();
        $this->assertSame($supplier->id_supplier, $faktur->id_supplier);
        $this->assertEquals(5000, $faktur->total_jumlah_faktur);
        $this->assertEquals(5000, $detailPembelian->subtotal_faktur);
        $this->assertSame('draft', $faktur->status);
        $this->assertSame(12, (int) $barang->fresh()->stok);

        $this->patch(route('faktur.confirm', $faktur))->assertRedirect();

        $this->assertSame(16, (int) $barang->fresh()->stok);
        $movementsAfterConfirmation = StokMovement::count();
        $this->patch(route('faktur.confirm', $faktur))->assertSessionHasErrors('faktur');
        $this->assertSame(16, (int) $barang->fresh()->stok);
        $this->assertSame($movementsAfterConfirmation, StokMovement::count());

        $this->post(route('nota.store'), [
            'tanggal_nota' => now()->toDateString(),
            'items' => [[
                'id_barang' => $barang->id_barang,
                'banyaknya' => 3,
                'diskon' => 10,
            ]],
        ])->assertRedirect();

        $nota = Nota::firstOrFail();
        $detailPenjualan = $nota->detailNota()->firstOrFail();
        $this->assertEquals(5400, $detailPenjualan->subtotal_nota);
        $this->assertEquals(5400, $nota->total_jumlah_nota);
        $this->assertSame(13, (int) $barang->fresh()->stok);
        $this->get(route('nota.print', $nota))->assertOk();
        $this->get(route('faktur.print', $faktur))->assertOk();

        $movements = StokMovement::orderBy('id')->get();
        $this->assertSame(
            [[10, 12], [12, 16], [16, 13]],
            $movements->map(fn (StokMovement $movement) => [
                (int) $movement->stok_sebelum,
                (int) $movement->stok_sesudah,
            ])->all(),
        );
        $this->assertSame(13, (int) $barang->fresh()->stok);
    }

    public function test_invalid_transactions_and_sales_above_stock_leave_no_partial_effects(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $barang = Barang::create([
            'id_barang' => 'BARANGAUD2',
            'nama_barang' => 'Produk Stok Terbatas',
            'harga' => 1000,
            'stok' => 2,
            'stok_minimum' => 0,
            'stok_terverifikasi' => true,
        ]);

        $this->actingAs($admin)
            ->from(route('nota.create'))
            ->post(route('nota.store'), [
                'tanggal_nota' => now()->toDateString(),
                'items' => [[
                    'id_barang' => $barang->id_barang,
                    'banyaknya' => 3,
                    'diskon' => 0,
                ]],
            ])
            ->assertSessionHasErrors('items');

        $this->post(route('faktur.store'), [
            'no_faktur' => 'AUDIT-INVALID-001',
            'tanggal_faktur' => now()->toDateString(),
            'items' => [[
                'id_barang' => $barang->id_barang,
                'quantity' => 0,
                'harga_satuan' => -1,
            ]],
        ])->assertSessionHasErrors(['items.0.quantity', 'items.0.harga_satuan']);

        $this->assertSame(2, (int) $barang->fresh()->stok);
        $this->assertSame(0, Nota::count());
        $this->assertSame(0, Faktur::count());
        $this->assertSame(0, StokMovement::count());
    }

    public function test_failed_multi_item_sale_rolls_back_earlier_stock_and_movement_changes(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $barangA = Barang::create([
            'id_barang' => 'ROLLBACKA1',
            'nama_barang' => 'Barang Stok Cukup',
            'harga' => 100,
            'stok' => 5,
            'stok_minimum' => 0,
            'stok_terverifikasi' => true,
        ]);
        $barangB = Barang::create([
            'id_barang' => 'ROLLBACKB1',
            'nama_barang' => 'Barang Stok Kurang',
            'harga' => 100,
            'stok' => 1,
            'stok_minimum' => 0,
            'stok_terverifikasi' => true,
        ]);

        $this->actingAs($admin)
            ->from(route('nota.create'))
            ->post(route('nota.store'), [
                'tanggal_nota' => now()->toDateString(),
                'items' => [
                    ['id_barang' => $barangA->id_barang, 'banyaknya' => 2, 'diskon' => 0],
                    ['id_barang' => $barangB->id_barang, 'banyaknya' => 2, 'diskon' => 0],
                ],
            ])
            ->assertSessionHasErrors('items');

        $this->assertSame(5, (int) $barangA->fresh()->stok);
        $this->assertSame(1, (int) $barangB->fresh()->stok);
        $this->assertSame(0, Nota::count());
        $this->assertSame(0, DetailNota::count());
        $this->assertSame(0, StokMovement::count());
    }

    public function test_sale_line_subtotals_and_totals_use_cent_precision_on_all_write_paths(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $barang = Barang::create([
            'id_barang' => 'ROUNDSALE1',
            'nama_barang' => 'Produk Pembulatan',
            'harga' => 0.05,
            'stok' => 10,
            'stok_minimum' => 0,
            'stok_terverifikasi' => true,
        ]);

        $this->actingAs($admin)->post(route('nota.store'), [
            'tanggal_nota' => now()->toDateString(),
            'items' => [
                ['id_barang' => $barang->id_barang, 'banyaknya' => 1, 'diskon' => 10],
                ['id_barang' => $barang->id_barang, 'banyaknya' => 1, 'diskon' => 10],
            ],
        ])->assertRedirect();

        $nota = Nota::firstOrFail();
        $details = $nota->detailNota()->orderBy('id')->get();
        $this->assertSame(['0.05', '0.05'], $details
            ->map(fn (DetailNota $detail): string => number_format((float) $detail->subtotal_nota, 2, '.', ''))
            ->all());
        $this->assertSame('0.10', number_format((float) $nota->total_jumlah_nota, 2, '.', ''));

        $this->put(route('detail-nota.update', $details[0]), [
            'id_nota' => $nota->id_nota,
            'id_barang' => $barang->id_barang,
            'banyaknya' => 1,
            'diskon' => 10,
        ])->assertRedirect();

        $this->post(route('detail-nota.store'), [
            'id_nota' => $nota->id_nota,
            'id_barang' => $barang->id_barang,
            'banyaknya' => 1,
            'diskon' => 10,
        ])->assertRedirect();

        $this->assertSame('0.15', number_format((float) $nota->fresh()->total_jumlah_nota, 2, '.', ''));
        $this->assertSame(7, (int) $barang->fresh()->stok);
    }

    public function test_purchase_unit_prices_and_totals_match_two_decimal_storage(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $barang = Barang::create([
            'id_barang' => 'ROUNDPURCH',
            'nama_barang' => 'Produk Pembelian Pecahan',
            'harga' => 1,
            'stok' => 0,
            'stok_minimum' => 0,
            'stok_terverifikasi' => true,
        ]);
        $items = [
            ['id_barang' => $barang->id_barang, 'quantity' => 3, 'harga_satuan' => 0.015],
            ['id_barang' => $barang->id_barang, 'quantity' => 3, 'harga_satuan' => 0.015],
        ];

        $this->actingAs($admin)->post(route('faktur.store'), [
            'no_faktur' => 'PURCHASE-ROUND-001',
            'tanggal_faktur' => now()->toDateString(),
            'items' => $items,
        ])->assertRedirect();

        $faktur = Faktur::firstOrFail();
        $details = $faktur->detailFaktur()->orderBy('id')->get();
        $this->assertSame(['0.02', '0.02'], $details
            ->map(fn (DetailFaktur $detail): string => number_format((float) $detail->harga_beli, 2, '.', ''))
            ->all());
        $this->assertSame(['0.06', '0.06'], $details
            ->map(fn (DetailFaktur $detail): string => number_format((float) $detail->subtotal_faktur, 2, '.', ''))
            ->all());
        $this->assertSame('0.12', number_format((float) $faktur->total_jumlah_faktur, 2, '.', ''));

        $this->post(route('detail-faktur.store'), [
            'id_faktur' => $faktur->id_faktur,
            'id_barang' => $barang->id_barang,
            'quantity' => 3,
            'harga_beli' => 0.015,
        ])->assertRedirect();

        $this->put(route('detail-faktur.update', $details[0]), [
            'id_faktur' => $faktur->id_faktur,
            'id_barang' => $barang->id_barang,
            'quantity' => 3,
            'harga_beli' => 0.015,
        ])->assertRedirect();

        $this->assertSame('0.18', number_format((float) $faktur->fresh()->total_jumlah_faktur, 2, '.', ''));
        $this->assertSame(0, (int) $barang->fresh()->stok);
    }

    public function test_cashiers_cannot_access_administration_routes_and_guests_cannot_access_internal_pages(): void
    {
        $adminRoutes = [
            'barang.index',
            'supplier.index',
            'stok.index',
            'faktur.index',
            'users.index',
            'persediaan.analisis',
            'restock-plans.index',
        ];
        $cashier = User::factory()->create(['role' => 'kasir']);

        foreach ($adminRoutes as $routeName) {
            $this->actingAs($cashier)->get(route($routeName))->assertForbidden();
        }

        $this->app['auth']->forgetGuards();
        $this->get(route('dashboard'))->assertRedirect(route('login'));
        $this->get(route('barang.index'))->assertRedirect(route('login'));
        $this->get(route('nota.index'))->assertRedirect(route('login'));
    }

    public function test_negative_stock_minimum_is_rejected_without_changing_stock_or_history(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $barang = Barang::create([
            'id_barang' => 'BARANGAUD3',
            'nama_barang' => 'Produk Penyesuaian',
            'harga' => 1000,
            'stok' => 5,
            'stok_minimum' => 1,
            'stok_terverifikasi' => true,
        ]);

        $this->actingAs($admin)
            ->from(route('stok.index'))
            ->put(route('stok.update', $barang->id_barang), [
                'stok_minimum' => -2,
            ])
            ->assertSessionHasErrors(['stok_minimum']);

        $this->assertSame(5, (int) $barang->fresh()->stok);
        $this->assertSame(0, StokMovement::count());
    }
}
