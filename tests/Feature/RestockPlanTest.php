<?php

namespace Tests\Feature;

use App\Models\Barang;
use App\Models\DetailFaktur;
use App\Models\Faktur;
use App\Models\RestockPlan;
use App\Models\StokMovement;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class RestockPlanTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_view_plans_and_cashier_is_forbidden(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)
            ->get(route('restock-plans.index'))
            ->assertOk()
            ->assertViewIs('restock-plans.index');

        $this->actingAs(User::factory()->create(['role' => 'kasir']))
            ->get(route('restock-plans.index'))
            ->assertForbidden();
    }

    public function test_admin_can_save_a_multi_product_draft_with_partial_cost_estimate(): void
    {
        $this->travelTo(Carbon::parse('2026-12-09 12:00:00'));

        $admin = User::factory()->create(['role' => 'admin']);
        $supplier = Supplier::create([
            'id_supplier' => 'SUP001',
            'nama_supplier' => 'Supplier Satu',
        ]);
        $priced = $this->createBarang('PLAN00001', 'Produk Berharga', 3, 5);
        $missingPrice = $this->createBarang('PLAN00002', 'Produk Tanpa Harga Beli', 0, 10, true, 9000);
        $this->recordPurchase('FPLAN001', $supplier, $priced, 2, 80);

        $this->actingAs($admin)
            ->get(route('restock-plans.create', ['periode' => '30_hari']))
            ->assertOk()
            ->assertViewHas('candidates', fn ($candidates) => $candidates->count() === 2);

        $this->post(route('restock-plans.store'), [
            'periode_analisis' => '30_hari',
            'items' => [
                ['id_barang' => $priced->id_barang, 'quantity' => 4],
                ['id_barang' => $missingPrice->id_barang, 'quantity' => 12],
            ],
        ])->assertRedirect();

        $plan = RestockPlan::with('items')->firstOrFail();
        $this->assertSame('draft', $plan->status);
        $this->assertSame('30_hari', $plan->periode_analisis);
        $this->assertCount(2, $plan->items);

        $pricedPlanItem = $plan->items->firstWhere('id_barang', $priced->id_barang);
        $missingPricePlanItem = $plan->items->firstWhere('id_barang', $missingPrice->id_barang);
        $this->assertSame(2, $pricedPlanItem->recommended_quantity);
        $this->assertSame(4, $pricedPlanItem->purchase_quantity);
        $this->assertSame('SUP001', $pricedPlanItem->id_supplier);
        $this->assertSame('Supplier Satu', $pricedPlanItem->supplier_name);
        $this->assertEquals(80, $pricedPlanItem->harga_beli_estimasi);
        $this->assertSame(10, $missingPricePlanItem->recommended_quantity);
        $this->assertSame(12, $missingPricePlanItem->purchase_quantity);
        $this->assertNull($missingPricePlanItem->harga_beli_estimasi);
        $this->assertNull($missingPricePlanItem->id_supplier);

        $this->get(route('restock-plans.show', $plan))
            ->assertOk()
            ->assertViewHas('costSummary', function (array $summary): bool {
                $this->assertSame('partial', $summary['status']);
                $this->assertSame(1, $summary['known_count']);
                $this->assertSame(2, $summary['item_count']);
                $this->assertEquals(320, $summary['total']);

                return true;
            });

        $this->assertSame(3, (int) $priced->fresh()->stok);
        $this->assertSame(0, (int) $missingPrice->fresh()->stok);
        $this->assertSame(1, Faktur::count());
        $this->assertSame(0, StokMovement::count());
    }

    public function test_purchase_quantity_must_be_a_positive_integer(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $barang = $this->createBarang('VALIDQTY01', 'Produk Validasi', 0, 5);
        $payload = [
            'periode_analisis' => '30_hari',
            'items' => [['id_barang' => $barang->id_barang, 'quantity' => 0]],
        ];

        $this->actingAs($admin)
            ->from(route('restock-plans.create'))
            ->post(route('restock-plans.store'), $payload)
            ->assertRedirect(route('restock-plans.create'))
            ->assertSessionHasErrors('items.0.quantity');

        $payload['items'][0]['quantity'] = '1.5';
        $this->post(route('restock-plans.store'), $payload)
            ->assertSessionHasErrors('items.0.quantity');

        $this->assertSame(0, RestockPlan::count());
    }

    public function test_duplicate_products_are_rejected_in_one_plan(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $barang = $this->createBarang('DUPLICATE1', 'Produk Duplikat', 0, 5);

        $this->actingAs($admin)
            ->post(route('restock-plans.store'), [
                'periode_analisis' => '30_hari',
                'items' => [
                    ['id_barang' => $barang->id_barang, 'quantity' => 2],
                    ['id_barang' => $barang->id_barang, 'quantity' => 3],
                ],
            ])
            ->assertSessionHasErrors('items.1.id_barang');

        $this->assertSame(0, RestockPlan::count());
    }

    public function test_unverified_stock_cannot_be_added_to_a_plan(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $barang = $this->createBarang('UNVERIF001', 'Produk Belum Verifikasi', 0, 10, false);

        $this->actingAs($admin)
            ->post(route('restock-plans.store'), [
                'periode_analisis' => '30_hari',
                'items' => [['id_barang' => $barang->id_barang, 'quantity' => 10]],
            ])
            ->assertSessionHasErrors('items');

        $this->assertSame(0, RestockPlan::count());
        $this->assertSame(0, StokMovement::count());
    }

    public function test_updating_draft_quantity_does_not_change_stock_or_create_faktur(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $barang = $this->createBarang('UPDATE0001', 'Produk Ubah Draft', 2, 5);
        $plan = $this->createPlan($admin, [[$barang, 3]]);
        $item = $plan->items()->firstOrFail();

        $this->actingAs($admin)
            ->put(route('restock-plans.update', $plan), [
                'items' => [['id' => $item->id, 'purchase_quantity' => 8]],
            ])
            ->assertRedirect(route('restock-plans.show', $plan));

        $this->assertSame(8, $item->fresh()->purchase_quantity);
        $this->assertSame(2, (int) $barang->fresh()->stok);
        $this->assertSame(0, Faktur::count());
        $this->assertSame(0, StokMovement::count());
    }

    public function test_cancelling_draft_preserves_items_and_does_not_change_stock(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $barang = $this->createBarang('CANCEL0001', 'Produk Batal Draft', 1, 4);
        $plan = $this->createPlan($admin, [[$barang, 5]]);

        $this->actingAs($admin)
            ->patch(route('restock-plans.cancel', $plan))
            ->assertRedirect(route('restock-plans.show', $plan));

        $plan->refresh();
        $this->assertSame('cancelled', $plan->status);
        $this->assertNotNull($plan->cancelled_at);
        $this->assertSame(1, $plan->items()->count());
        $this->assertSame(1, (int) $barang->fresh()->stok);
        $this->assertSame(0, Faktur::count());
        $this->assertSame(0, StokMovement::count());
    }

    public function test_restock_plan_can_prefill_official_invoice_form_without_creating_invoice_or_stock_movement(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $supplier = Supplier::create([
            'id_supplier' => 'SUP002',
            'nama_supplier' => 'Supplier Acuan',
        ]);
        $barang = $this->createBarang('INVOICE001', 'Produk Acuan', 0, 5);
        $this->recordPurchase('FINVOICE01', $supplier, $barang, 1, 125);
        $plan = $this->createPlan($admin, [[$barang, 7]]);
        $plan->items()->update([
            'id_supplier' => $supplier->id_supplier,
            'supplier_name' => $supplier->nama_supplier,
        ]);

        $this->actingAs($admin)
            ->get(route('faktur.create', [
                'restock_plan_id' => $plan->id,
                'supplier_group' => $supplier->id_supplier,
            ]))
            ->assertOk()
            ->assertViewHas('restockPlan', fn ($viewPlan) => $viewPlan->is($plan))
            ->assertViewHas('supplierPrefill', 'Supplier Acuan')
            ->assertViewHas('restockPlanItems', [
                ['id' => $plan->items->first()->id, 'id_barang' => $barang->id_barang, 'quantity' => 7],
            ]);

        $this->assertSame(1, Faktur::count());
        $this->assertSame(0, StokMovement::count());
        $this->assertSame(0, (int) $barang->fresh()->stok);
    }

    public function test_restock_purchase_stays_draft_until_confirmed_and_cancellation_reverses_stock_once(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $supplier = Supplier::create([
            'id_supplier' => 'SUP003',
            'nama_supplier' => 'Supplier Integrasi',
        ]);
        $barang = $this->createBarang('INTEGR001', 'Produk Integrasi', 2, 7);
        $plan = $this->createPlan($admin, [[$barang, 5]]);
        $planItem = $plan->items()->firstOrFail();
        $planItem->update([
            'id_supplier' => $supplier->id_supplier,
            'supplier_name' => $supplier->nama_supplier,
        ]);

        $createInvoice = function (string $invoiceNumber) use ($admin, $plan, $planItem, $supplier, $barang): void {
            $this->actingAs($admin)->post(route('faktur.store'), [
                'no_faktur' => $invoiceNumber,
                'tanggal_faktur' => now()->toDateString(),
                'nama_supplier' => $supplier->nama_supplier,
                'restock_plan_id' => $plan->id,
                'items' => [[
                    'id_barang' => $barang->id_barang,
                    'restock_plan_item_id' => $planItem->id,
                    'quantity' => 6,
                    'harga_satuan' => 150,
                ]],
            ]);
        };

        $this->actingAs($admin)->get(route('faktur.create', [
            'restock_plan_id' => $plan->id,
            'supplier_group' => $supplier->id_supplier,
            'items' => [$planItem->id],
        ]))
            ->assertOk()
            ->assertViewHas('restockPlanItems', [
                ['id' => $planItem->id, 'id_barang' => $barang->id_barang, 'quantity' => 5],
            ]);

        $createInvoice('INTEGRATION-DRAFT-1');
        $firstInvoice = Faktur::where('no_faktur', 'INTEGRATION-DRAFT-1')->firstOrFail();
        $firstDetail = $firstInvoice->detailFaktur()->firstOrFail();
        $this->assertSame('draft', $firstInvoice->status);
        $this->assertSame($plan->id, $firstInvoice->restock_plan_id);
        $this->assertSame($planItem->id, $firstDetail->restock_plan_item_id);
        $this->assertSame('in_progress', $plan->fresh()->status);
        $this->assertSame(6, $planItem->fresh()->purchase_quantity);
        $this->assertSame(2, (int) $barang->fresh()->stok);
        $this->assertSame(0, StokMovement::count());
        $this->get(route('faktur.show', $firstInvoice))
            ->assertOk()
            ->assertSee('Konfirmasi Pembelian');

        $this->from(route('faktur.create'))
            ->post(route('faktur.store'), [
                'no_faktur' => 'INTEGRATION-DUPLICATE',
                'tanggal_faktur' => now()->toDateString(),
                'restock_plan_id' => $plan->id,
                'items' => [[
                    'id_barang' => $barang->id_barang,
                    'restock_plan_item_id' => $planItem->id,
                    'quantity' => 6,
                    'harga_satuan' => 150,
                ]],
            ])
            ->assertSessionHasErrors('items');
        $this->assertSame(1, Faktur::count());

        $this->delete(route('faktur.destroy', $firstInvoice))->assertRedirect(route('faktur.index'));
        $this->assertSame(2, (int) $barang->fresh()->stok);
        $this->assertSame(0, StokMovement::count());
        $this->assertSame('draft', $plan->fresh()->status);

        $createInvoice('INTEGRATION-DRAFT-2');
        $invoice = Faktur::where('no_faktur', 'INTEGRATION-DRAFT-2')->firstOrFail();
        $this->patch(route('faktur.confirm', $invoice))->assertRedirect();
        $this->assertSame('confirmed', $invoice->fresh()->status);
        $this->assertNotNull($invoice->fresh()->confirmed_at);
        $this->assertSame('completed', $plan->fresh()->status);
        $this->assertSame(8, (int) $barang->fresh()->stok);
        $this->get(route('faktur.show', $invoice))
            ->assertOk()
            ->assertSee('Confirmed')
            ->assertDontSee('Konfirmasi Pembelian');
        $source = StokMovement::where('referensi_tipe', 'detail_faktur')
            ->where('referensi_id', $invoice->detailFaktur()->firstOrFail()->getKey())
            ->firstOrFail();
        $this->assertSame(1, StokMovement::count());

        $this->from(route('faktur.show', $invoice))
            ->patch(route('faktur.confirm', $invoice))
            ->assertSessionHasErrors('faktur');
        $this->assertSame(8, (int) $barang->fresh()->stok);
        $this->assertSame(1, StokMovement::count());

        $this->delete(route('faktur.destroy', $invoice))->assertRedirect(route('faktur.index'));
        $this->assertSame(2, (int) $barang->fresh()->stok);
        $this->assertSame(1, StokMovement::where('dibalik_dari_id', $source->getKey())->count());
        $this->assertSame(2, StokMovement::count());
        $this->assertSame('draft', $plan->fresh()->status);
        $this->get(route('restock-plans.show', $plan))->assertOk()->assertSee('Dibatalkan');
    }

    public function test_confirmation_with_unverified_stock_rolls_back_every_product_and_movement(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $verified = $this->createBarang('ATOMIC001', 'Barang Terverifikasi', 2, 0);
        $unverified = $this->createBarang('ATOMIC002', 'Barang Belum Verifikasi', 3, 0, false);

        $this->actingAs($admin)->post(route('faktur.store'), [
            'no_faktur' => 'ATOMIC-UNVERIFIED',
            'tanggal_faktur' => now()->toDateString(),
            'items' => [
                [
                    'id_barang' => $verified->id_barang,
                    'quantity' => 4,
                    'harga_satuan' => 100,
                ],
                [
                    'id_barang' => $unverified->id_barang,
                    'quantity' => 5,
                    'harga_satuan' => 200,
                ],
            ],
        ])->assertRedirect();

        $invoice = Faktur::firstOrFail();
        $this->from(route('faktur.show', $invoice))
            ->patch(route('faktur.confirm', $invoice))
            ->assertSessionHasErrors('stok');

        $this->assertSame('draft', $invoice->fresh()->status);
        $this->assertSame(2, (int) $verified->fresh()->stok);
        $this->assertSame(3, (int) $unverified->fresh()->stok);
        $this->assertSame(0, StokMovement::count());
    }

    public function test_unconfirmed_purchase_is_not_used_as_restock_supplier_or_price_history(): void
    {
        $this->travelTo(Carbon::parse('2026-12-09 12:00:00'));

        $admin = User::factory()->create(['role' => 'admin']);
        $supplier = Supplier::create([
            'id_supplier' => 'SUP004',
            'nama_supplier' => 'Supplier Draft',
        ]);
        $barang = $this->createBarang('DRFTHIST01', 'Produk Draft History', 0, 5);
        $invoice = Faktur::create([
            'id_faktur' => 'FDRAFT001',
            'no_faktur' => 'DRAFT-HISTORY',
            'tanggal_faktur' => now()->toDateString(),
            'total_jumlah_faktur' => 999,
            'id_supplier' => $supplier->id_supplier,
            'status' => 'draft',
        ]);
        DetailFaktur::create([
            'id_faktur' => $invoice->id_faktur,
            'id_barang' => $barang->id_barang,
            'quantity' => 1,
            'harga_beli' => 999,
            'subtotal_faktur' => 999,
        ]);

        $this->actingAs($admin)
            ->get(route('restock-plans.create', ['periode' => '30_hari']))
            ->assertOk()
            ->assertViewHas('candidates', function ($candidates) use ($barang): bool {
                $candidate = $candidates->firstWhere('barang.id_barang', $barang->id_barang);
                $this->assertNotNull($candidate);
                $this->assertNull($candidate['id_supplier']);
                $this->assertNull($candidate['harga_beli']);

                return true;
            });
    }

    private function createBarang(
        string $id,
        string $name,
        int $stok,
        int $stokMinimum,
        bool $verified = true,
        int $hargaJual = 1000,
    ): Barang {
        return Barang::create([
            'id_barang' => $id,
            'nama_barang' => $name,
            'harga' => $hargaJual,
            'disc' => 0,
            'satuan' => 'pcs',
            'stok' => $stok,
            'stok_minimum' => $stokMinimum,
            'stok_terverifikasi' => $verified,
        ]);
    }

    private function createPlan(User $admin, array $items): RestockPlan
    {
        $response = $this->actingAs($admin)->post(route('restock-plans.store'), [
            'periode_analisis' => '30_hari',
            'items' => collect($items)->map(fn ($item) => [
                'id_barang' => $item[0]->id_barang,
                'quantity' => $item[1],
            ])->all(),
        ]);

        $response->assertRedirect();

        return RestockPlan::with('items')->latest('id')->firstOrFail();
    }

    private function recordPurchase(
        string $fakturId,
        Supplier $supplier,
        Barang $barang,
        int $quantity,
        ?int $hargaBeli,
    ): Faktur {
        $faktur = Faktur::create([
            'id_faktur' => $fakturId,
            'no_faktur' => 'INV-'.$fakturId,
            'tanggal_faktur' => '2026-12-01',
            'total_jumlah_faktur' => $hargaBeli === null ? 0 : $quantity * $hargaBeli,
            'id_supplier' => $supplier->id_supplier,
        ]);

        DetailFaktur::create([
            'id_faktur' => $faktur->id_faktur,
            'id_barang' => $barang->id_barang,
            'quantity' => $quantity,
            'harga_beli' => $hargaBeli,
            'subtotal_faktur' => $hargaBeli === null ? 0 : $quantity * $hargaBeli,
        ]);

        return $faktur;
    }
}
