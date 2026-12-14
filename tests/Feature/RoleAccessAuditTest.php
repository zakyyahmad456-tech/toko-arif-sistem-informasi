<?php

namespace Tests\Feature;

use App\Models\Barang;
use App\Models\Customer;
use App\Models\Faktur;
use App\Models\Nota;
use App\Models\Pegawai;
use App\Models\StokMovement;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RoleAccessAuditTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_administration_route_declares_admin_middleware(): void
    {
        $adminPrefixes = [
            'analisis-persediaan',
            'barang',
            'customer',
            'detail-faktur',
            'faktur',
            'laporan',
            'pegawai',
            'restock-plans',
            'stock-opname',
            'stok',
            'storage/faktur',
            'supplier',
            'users',
        ];
        $adminRoutes = collect(app('router')->getRoutes())
            ->filter(function ($route) use ($adminPrefixes): bool {
                $uri = $route->uri();

                foreach ($adminPrefixes as $prefix) {
                    if ($uri === $prefix || str_starts_with($uri, $prefix.'/')) {
                        return true;
                    }
                }

                return false;
            });

        $this->assertNotEmpty($adminRoutes);

        foreach ($adminRoutes as $route) {
            $this->assertContains(
                'admin',
                $route->gatherMiddleware(),
                $route->methods()[0].' '.$route->uri().' is missing admin middleware',
            );
        }
    }

    public function test_admin_can_manage_customers_but_customer_ids_and_sales_history_are_protected(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)
            ->from(route('customer.create'))
            ->post(route('customer.store'), [
                'id_customer' => 'ROLECUST01',
                'nama_customer' => '',
                'kontak' => str_repeat('x', 51),
            ])
            ->assertSessionHasErrors(['nama_customer', 'kontak']);

        $this->post(route('customer.store'), [
            'id_customer' => 'ROLECUST01',
            'nama_customer' => 'Pelanggan Audit',
            'kontak' => '08123456789',
        ])->assertRedirect(route('customer.index'));

        $customer = Customer::findOrFail('ROLECUST01');
        $this->put(route('customer.update', $customer), [
            'id_customer' => 'CHANGED001',
            'nama_customer' => 'Nama Diperbarui',
            'kontak' => '08234567890',
        ])->assertRedirect(route('customer.index'));

        $this->assertSame('ROLECUST01', $customer->fresh()->id_customer);
        $this->assertSame('Nama Diperbarui', $customer->fresh()->nama_customer);
        $this->assertDatabaseMissing('customer', ['id_customer' => 'CHANGED001']);

        $nota = Nota::create([
            'id_nota' => 'ROLESALE01',
            'tanggal_nota' => now()->toDateString(),
            'id_customer' => $customer->id_customer,
            'total_jumlah_nota' => 0,
        ]);
        $nota->delete();

        $this->from(route('customer.index'))
            ->delete(route('customer.destroy', $customer))
            ->assertRedirect(route('customer.index'))
            ->assertSessionHas('error');

        $this->get(route('customer.index'))
            ->assertOk()
            ->assertSee('Customer tidak dapat dihapus karena masih memiliki riwayat nota penjualan.');
        $this->assertDatabaseHas('customer', ['id_customer' => $customer->id_customer]);
        $this->assertSoftDeleted('nota', ['id_nota' => $nota->id_nota]);

        $unusedCustomer = Customer::create([
            'id_customer' => 'ROLECUST02',
            'nama_customer' => 'Pelanggan Tanpa Transaksi',
        ]);
        $this->delete(route('customer.destroy', $unusedCustomer))
            ->assertRedirect(route('customer.index'));
        $this->assertDatabaseMissing('customer', ['id_customer' => $unusedCustomer->id_customer]);
    }

    public function test_cashier_can_login_and_complete_a_sale_but_cannot_manage_admin_data(): void
    {
        $cashier = User::factory()->create([
            'role' => 'kasir',
            'email' => 'cashier-stage7@example.test',
            'password' => 'Cashier-Password-123',
        ]);
        $customer = Customer::create([
            'id_customer' => 'ROLECUST03',
            'nama_customer' => 'Pelanggan Kasir',
        ]);
        $barang = Barang::create([
            'id_barang' => 'ROLEITEM01',
            'nama_barang' => 'Produk Kasir',
            'harga' => 15000,
            'disc' => 0,
            'satuan' => 'pcs',
            'stok' => 10,
            'stok_minimum' => 2,
            'stok_terverifikasi' => true,
        ]);

        $this->from('/login')->post('/login', [
            'email' => $cashier->email,
            'password' => 'Cashier-Password-123',
        ])->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($cashier);

        $this->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Nota Penjualan')
            ->assertDontSee('Master Data')
            ->assertDontSee('Analisis Persediaan')
            ->assertDontSee('Manajemen User')
            ->assertDontSee('Faktur Pembelian');

        $this->get(route('nota.create'))
            ->assertOk()
            ->assertViewHas('customers', fn ($customers) => $customers->contains('id_customer', $customer->id_customer))
            ->assertSee('Pelanggan Kasir');

        $this->get(route('customer.index'))->assertForbidden();
        $this->post(route('customer.store'), [
            'id_customer' => 'ROLEHACK01',
            'nama_customer' => 'Tidak Diizinkan',
        ])->assertForbidden();
        $this->put(route('customer.update', $customer), [
            'nama_customer' => 'Tidak Diizinkan',
        ])->assertForbidden();
        $this->delete(route('customer.destroy', $customer))->assertForbidden();

        $this->post(route('faktur.store'), [
            'no_faktur' => 'CASHIER-ADMIN-ATTEMPT',
            'tanggal_faktur' => now()->toDateString(),
            'items' => [[
                'id_barang' => $barang->id_barang,
                'quantity' => 1,
                'harga_satuan' => 1,
            ]],
        ])->assertForbidden();
        $this->put(route('stok.update', $barang->id_barang), [
            'stok' => 999,
            'stok_minimum' => 0,
        ])->assertForbidden();
        $this->post(route('users.store'), [
            'name' => 'User Tidak Diizinkan',
            'email' => 'unauthorized@example.test',
            'role' => 'admin',
            'password' => 'Password-123',
            'password_confirmation' => 'Password-123',
        ])->assertForbidden();

        $this->post(route('nota.store'), [
            'tanggal_nota' => now()->toDateString(),
            'id_customer' => $customer->id_customer,
            'items' => [[
                'id_barang' => $barang->id_barang,
                'banyaknya' => 2,
                'diskon' => 10,
                'subtotal_nota' => 1,
            ]],
        ])->assertRedirect();

        $nota = Nota::firstOrFail();
        $detail = $nota->detailNota()->firstOrFail();
        $this->assertSame($customer->id_customer, $nota->id_customer);
        $this->assertEquals(27000, $detail->subtotal_nota);
        $this->assertEquals(27000, $nota->total_jumlah_nota);
        $this->assertSame(8, (int) $barang->fresh()->stok);
        $this->assertDatabaseHas('stok_movements', [
            'referensi_tipe' => 'detail_nota',
            'referensi_id' => $detail->id,
            'stok_sebelum' => 10,
            'stok_sesudah' => 8,
        ]);

        $this->get(route('nota.show', $nota))
            ->assertOk()
            ->assertSee('Pelanggan Kasir')
            ->assertSee('Cetak');
        $this->get(route('nota.print', $nota))->assertOk()->assertSee('Pelanggan Kasir');

        $this->delete(route('nota.destroy', $nota))->assertRedirect(route('nota.index'));
        $this->assertSoftDeleted('nota', ['id_nota' => $nota->id_nota]);
        $this->assertSame(10, (int) $barang->fresh()->stok);
        $this->assertSame(1, StokMovement::whereNotNull('dibalik_dari_id')->count());
        $this->assertDatabaseMissing('users', ['email' => 'unauthorized@example.test']);
        $this->assertDatabaseHas('customer', ['id_customer' => $customer->id_customer]);
    }

    public function test_employees_with_soft_deleted_transaction_history_cannot_be_deleted(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $salesEmployee = Pegawai::create(['nama_pegawai' => 'Pegawai Penjualan']);
        $nota = Nota::create([
            'id_nota' => 'ROLESALE02',
            'tanggal_nota' => now()->toDateString(),
            'id_pegawai' => $salesEmployee->id_pegawai,
            'total_jumlah_nota' => 0,
        ]);
        $nota->delete();

        $purchaseEmployee = Pegawai::create(['nama_pegawai' => 'Pegawai Pembelian']);
        $faktur = Faktur::create([
            'id_faktur' => 'FKTROLE002',
            'no_faktur' => 'ROLE-INV-002',
            'tanggal_faktur' => now()->toDateString(),
            'id_pegawai' => $purchaseEmployee->id_pegawai,
            'total_jumlah_faktur' => 0,
        ]);
        $faktur->delete();

        foreach ([$salesEmployee, $purchaseEmployee] as $pegawai) {
            $this->actingAs($admin)
                ->from(route('pegawai.index'))
                ->delete(route('pegawai.destroy', $pegawai))
                ->assertRedirect(route('pegawai.index'))
                ->assertSessionHas('error');
        }

        $this->assertDatabaseHas('pegawai', ['id_pegawai' => $salesEmployee->id_pegawai]);
        $this->assertDatabaseHas('pegawai', ['id_pegawai' => $purchaseEmployee->id_pegawai]);
        $this->assertSoftDeleted('nota', ['id_nota' => $nota->id_nota]);
        $this->assertSoftDeleted('faktur', ['id_faktur' => $faktur->id_faktur]);

        $unusedEmployee = Pegawai::create(['nama_pegawai' => 'Pegawai Tanpa Riwayat']);
        $this->delete(route('pegawai.destroy', $unusedEmployee))
            ->assertRedirect(route('pegawai.index'));
        $this->assertDatabaseMissing('pegawai', ['id_pegawai' => $unusedEmployee->id_pegawai]);
    }
}
