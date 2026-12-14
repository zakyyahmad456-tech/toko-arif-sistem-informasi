<?php

namespace Tests\Feature;

use App\Models\Barang;
use App\Models\DetailNota;
use App\Models\Faktur;
use App\Models\Nota;
use App\Models\StokMovement;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BarangCrudSecurityTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_create_barang_without_setting_initial_stock(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)->post(route('barang.store'), [
            'id_barang' => 'SAFE001',
            'nama_barang' => 'Barang Baru',
            'harga' => 12500,
            'disc' => 5,
            'satuan' => 'pcs',
            'stok_minimum' => 4,
            'stok' => 73,
            'stok_terverifikasi' => true,
        ])->assertRedirect(route('barang.index'));

        $barang = Barang::findOrFail('SAFE001');

        $this->assertSame('Barang Baru', $barang->nama_barang);
        $this->assertEquals(12500, $barang->harga);
        $this->assertEquals(5, $barang->disc);
        $this->assertSame('pcs', $barang->satuan);
        $this->assertSame(4, $barang->stok_minimum);
        $this->assertSame(0, $barang->stok);
        $this->assertFalse((bool) $barang->stok_terverifikasi);
    }

    public function test_admin_can_update_allowed_fields_but_protected_fields_are_ignored(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $barang = Barang::create([
            'id_barang' => 'SAFE002',
            'nama_barang' => 'Barang Lama',
            'harga' => 10000,
            'disc' => 2,
            'satuan' => 'pcs',
            'stok' => 12,
            'stok_minimum' => 3,
            'stok_terverifikasi' => true,
        ]);

        $this->actingAs($admin)->put(route('barang.update', $barang), [
            'id_barang' => 'ATTACK01',
            'nama_barang' => 'Barang Diperbarui',
            'harga' => 15000,
            'disc' => 10,
            'satuan' => 'dus',
            'stok_minimum' => 6,
            'stok' => 999,
            'stok_terverifikasi' => false,
        ])->assertRedirect(route('barang.index'));

        $barang->refresh();

        $this->assertSame('SAFE002', $barang->id_barang);
        $this->assertSame('Barang Diperbarui', $barang->nama_barang);
        $this->assertEquals(15000, $barang->harga);
        $this->assertEquals(10, $barang->disc);
        $this->assertSame('dus', $barang->satuan);
        $this->assertSame(6, $barang->stok_minimum);
        $this->assertSame(12, $barang->stok);
        $this->assertTrue((bool) $barang->stok_terverifikasi);
        $this->assertDatabaseMissing('barang', ['id_barang' => 'ATTACK01']);
    }

    public function test_barang_with_transaction_or_movement_history_cannot_be_deleted(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $barangWithDetail = Barang::create([
            'id_barang' => 'SAFE003',
            'nama_barang' => 'Barang Bertransaksi',
            'harga' => 10000,
        ]);
        $nota = Nota::create([
            'id_nota' => 'NTA901',
            'tanggal_nota' => now()->toDateString(),
            'total_jumlah_nota' => 10000,
        ]);
        $detail = DetailNota::create([
            'id_nota' => $nota->id_nota,
            'id_barang' => $barangWithDetail->id_barang,
            'banyaknya' => 1,
            'diskon' => 0,
            'subtotal_nota' => 10000,
        ]);

        $barangWithMovement = Barang::create([
            'id_barang' => 'SAFE004',
            'nama_barang' => 'Barang Bermovement',
            'harga' => 10000,
        ]);
        $movement = StokMovement::create([
            'id_barang' => $barangWithMovement->id_barang,
            'jenis' => 'penyesuaian',
            'jumlah' => 2,
            'stok_sebelum' => 0,
            'stok_sesudah' => 2,
            'keterangan' => 'Test movement',
        ]);

        foreach ([$barangWithDetail, $barangWithMovement] as $barang) {
            $this->actingAs($admin)
                ->from(route('barang.index'))
                ->delete(route('barang.destroy', $barang))
                ->assertRedirect(route('barang.index'))
                ->assertSessionHas('error');
        }

        $this->assertDatabaseHas('barang', ['id_barang' => $barangWithDetail->id_barang]);
        $this->assertDatabaseHas('detail_nota', ['id' => $detail->id]);
        $this->assertDatabaseHas('barang', ['id_barang' => $barangWithMovement->id_barang]);
        $this->assertDatabaseHas('stok_movements', ['id' => $movement->id]);
    }

    public function test_barang_with_soft_deleted_legacy_transaction_details_cannot_be_deleted(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $barang = Barang::create([
            'id_barang' => 'SAFE008',
            'nama_barang' => 'Barang Riwayat Lama',
            'harga' => 10000,
        ]);
        $nota = Nota::create([
            'id_nota' => 'NTA902',
            'tanggal_nota' => now()->toDateString(),
            'total_jumlah_nota' => 10000,
        ]);
        $detail = DetailNota::create([
            'id_nota' => $nota->id_nota,
            'id_barang' => $barang->id_barang,
            'banyaknya' => 1,
            'diskon' => 0,
            'subtotal_nota' => 10000,
        ]);
        $detail->delete();
        $nota->delete();

        $this->actingAs($admin)
            ->from(route('barang.index'))
            ->delete(route('barang.destroy', $barang))
            ->assertRedirect(route('barang.index'))
            ->assertSessionHas('error');

        $this->assertDatabaseHas('barang', ['id_barang' => $barang->id_barang]);
        $this->assertSoftDeleted('detail_nota', ['id' => $detail->id]);
        $this->assertSoftDeleted('nota', ['id_nota' => $nota->id_nota]);
    }

    public function test_cashier_cannot_access_barang_crud_routes(): void
    {
        $cashier = User::factory()->create(['role' => 'kasir']);
        $barang = Barang::create([
            'id_barang' => 'SAFE005',
            'nama_barang' => 'Barang Kasir',
            'harga' => 5000,
        ]);

        $this->actingAs($cashier)->post(route('barang.store'), [
            'id_barang' => 'SAFE006',
            'nama_barang' => 'Tidak Boleh Dibuat',
            'harga' => 5000,
        ])->assertForbidden();

        $this->put(route('barang.update', $barang), [
            'nama_barang' => 'Tidak Boleh Diubah',
            'harga' => 5000,
        ])->assertForbidden();

        $this->delete(route('barang.destroy', $barang))->assertForbidden();

        $this->assertDatabaseMissing('barang', ['id_barang' => 'SAFE006']);
        $this->assertDatabaseHas('barang', [
            'id_barang' => 'SAFE005',
            'nama_barang' => 'Barang Kasir',
        ]);
    }

    public function test_sales_and_purchases_still_adjust_verified_stock(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $barang = Barang::create([
            'id_barang' => 'SAFE007',
            'nama_barang' => 'Barang Transaksi',
            'harga' => 2000,
            'stok' => 5,
            'stok_minimum' => 1,
            'stok_terverifikasi' => true,
        ]);

        $this->actingAs($admin)->post(route('nota.store'), [
            'tanggal_nota' => now()->toDateString(),
            'items' => [[
                'id_barang' => $barang->id_barang,
                'banyaknya' => 1,
                'diskon' => 0,
            ]],
        ])->assertRedirect();

        $this->assertSame(4, (int) $barang->fresh()->stok);

        $this->post(route('faktur.store'), [
            'no_faktur' => 'TEST-PURCHASE-1',
            'tanggal_faktur' => now()->toDateString(),
            'items' => [[
                'id_barang' => $barang->id_barang,
                'quantity' => 2,
                'harga_satuan' => 1500,
            ]],
        ])->assertRedirect();

        $faktur = Faktur::firstOrFail();
        $this->patch(route('faktur.confirm', $faktur))->assertRedirect();
        $this->assertSame(6, (int) $barang->fresh()->stok);
        $this->assertDatabaseCount('stok_movements', 2);
    }
}
