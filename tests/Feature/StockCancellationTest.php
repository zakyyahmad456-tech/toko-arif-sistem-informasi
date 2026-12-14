<?php

namespace Tests\Feature;

use App\Models\Barang;
use App\Models\DetailFaktur;
use App\Models\DetailNota;
use App\Models\Faktur;
use App\Models\Nota;
use App\Models\StockOpname;
use App\Models\StokMovement;
use App\Models\User;
use App\Services\StockMovementReversal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class StockCancellationTest extends TestCase
{
    use RefreshDatabase;

    public function test_cancelling_a_sale_keeps_the_source_movement_and_records_one_reversal(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $barang = $this->createVerifiedBarang('SALE001', 10);

        $this->actingAs($admin)->post(route('nota.store'), [
            'tanggal_nota' => now()->toDateString(),
            'items' => [[
                'id_barang' => $barang->id_barang,
                'banyaknya' => 3,
                'diskon' => 0,
            ]],
        ])->assertRedirect();

        $nota = Nota::firstOrFail();
        $detail = $nota->detailNota()->firstOrFail();
        $source = StokMovement::where('referensi_tipe', 'detail_nota')
            ->where('referensi_id', $detail->getKey())
            ->firstOrFail();
        $sourceState = $this->movementState($source);
        $deleteUrl = route('nota.destroy', $nota);

        $this->delete($deleteUrl)->assertRedirect(route('nota.index'));

        $source->refresh();
        $this->assertSame($sourceState, $this->movementState($source));
        $this->assertSame(10, (int) $barang->fresh()->stok);
        $this->assertSoftDeleted('nota', ['id_nota' => $nota->id_nota]);
        $this->assertSoftDeleted('detail_nota', ['id' => $detail->getKey()]);

        $reversal = StokMovement::where('dibalik_dari_id', $source->getKey())
            ->firstOrFail();
        $this->assertSame('masuk', $reversal->jenis);
        $this->assertSame(3, (int) $reversal->jumlah);
        $this->assertSame(7, (int) $reversal->stok_sebelum);
        $this->assertSame(10, (int) $reversal->stok_sesudah);
        $this->assertSame($source->getKey(), (int) $reversal->dibalik_dari_id);
        $this->assertSame(2, StokMovement::count());

        $this->delete($deleteUrl)->assertNotFound();
        $this->assertSame(10, (int) $barang->fresh()->stok);
        $this->assertSame(2, StokMovement::count());

        $this->post(route('nota.store'), [
            'tanggal_nota' => now()->toDateString(),
            'items' => [[
                'id_barang' => $barang->id_barang,
                'banyaknya' => 1,
                'diskon' => 0,
            ]],
        ])->assertRedirect();
        $this->assertDatabaseHas('nota', ['id_nota' => 'NTA002']);
    }

    public function test_cancelling_a_purchase_keeps_the_source_and_preserves_its_invoice_file(): void
    {
        Storage::fake('public');

        $admin = User::factory()->create(['role' => 'admin']);
        $barang = $this->createVerifiedBarang('BUY001', 5);

        $this->actingAs($admin)->post(route('faktur.store'), [
            'no_faktur' => 'SUPPLIER-INV-001',
            'tanggal_faktur' => now()->toDateString(),
            'items' => [[
                'id_barang' => $barang->id_barang,
                'quantity' => 3,
                'harga_satuan' => 2500,
            ]],
        ])->assertRedirect();

        $faktur = Faktur::firstOrFail();
        $this->patch(route('faktur.confirm', $faktur))->assertRedirect();
        $detail = $faktur->detailFaktur()->firstOrFail();
        $source = StokMovement::where('referensi_tipe', 'detail_faktur')
            ->where('referensi_id', $detail->getKey())
            ->firstOrFail();
        $sourceState = $this->movementState($source);
        $filePath = 'faktur/original.pdf';
        Storage::disk('public')->put($filePath, 'test invoice');
        $faktur->update(['file_faktur' => $filePath]);
        $deleteUrl = route('faktur.destroy', $faktur);

        $this->delete($deleteUrl)->assertRedirect(route('faktur.index'));

        $source->refresh();
        $this->assertSame($sourceState, $this->movementState($source));
        $this->assertSame(5, (int) $barang->fresh()->stok);
        $this->assertSoftDeleted('faktur', ['id_faktur' => $faktur->id_faktur]);
        $this->assertSoftDeleted('detail_faktur', ['id' => $detail->getKey()]);
        Storage::disk('public')->assertExists($filePath);

        $reversal = StokMovement::where('dibalik_dari_id', $source->getKey())
            ->firstOrFail();
        $this->assertSame('keluar', $reversal->jenis);
        $this->assertSame(3, (int) $reversal->jumlah);
        $this->assertSame(8, (int) $reversal->stok_sebelum);
        $this->assertSame(5, (int) $reversal->stok_sesudah);
        $this->assertSame(2, StokMovement::count());

        $this->delete($deleteUrl)->assertNotFound();
        $this->assertSame(5, (int) $barang->fresh()->stok);
        $this->assertSame(2, StokMovement::count());

        $this->post(route('faktur.store'), [
            'no_faktur' => 'SUPPLIER-INV-004',
            'tanggal_faktur' => now()->toDateString(),
            'items' => [[
                'id_barang' => $barang->id_barang,
                'quantity' => 1,
                'harga_satuan' => 2500,
            ]],
        ])->assertRedirect();
        $this->assertDatabaseHas('faktur', ['id_faktur' => 'FKT002']);
    }

    public function test_cancelling_a_draft_purchase_detail_does_not_change_stock(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $barangJual = $this->createVerifiedBarang('DTL001', 8);
        $barangBeli = $this->createVerifiedBarang('DTL002', 4);

        $this->actingAs($admin)->post(route('nota.store'), [
            'tanggal_nota' => now()->toDateString(),
            'items' => [[
                'id_barang' => $barangJual->id_barang,
                'banyaknya' => 2,
                'diskon' => 0,
            ]],
        ])->assertRedirect();
        $detailNota = DetailNota::firstOrFail();
        $sourceNota = StokMovement::where('referensi_tipe', 'detail_nota')
            ->where('referensi_id', $detailNota->getKey())
            ->firstOrFail();
        $deleteNotaDetailUrl = route('detail-nota.destroy', $detailNota);

        $this->delete($deleteNotaDetailUrl)->assertRedirect();
        $this->assertSame(8, (int) $barangJual->fresh()->stok);
        $this->assertSoftDeleted('detail_nota', ['id' => $detailNota->getKey()]);
        $this->assertDatabaseHas('stok_movements', [
            'dibalik_dari_id' => $sourceNota->getKey(),
            'jenis' => 'masuk',
        ]);
        $this->delete($deleteNotaDetailUrl)->assertNotFound();
        $this->assertSame(8, (int) $barangJual->fresh()->stok);

        $this->post(route('faktur.store'), [
            'no_faktur' => 'SUPPLIER-INV-002',
            'tanggal_faktur' => now()->toDateString(),
            'items' => [[
                'id_barang' => $barangBeli->id_barang,
                'quantity' => 3,
                'harga_satuan' => 1200,
            ]],
        ])->assertRedirect();
        $detailFaktur = DetailFaktur::firstOrFail();
        $deleteFakturDetailUrl = route('detail-faktur.destroy', $detailFaktur);

        $this->delete($deleteFakturDetailUrl)->assertRedirect();
        $this->assertSame(4, (int) $barangBeli->fresh()->stok);
        $this->assertSoftDeleted('detail_faktur', ['id' => $detailFaktur->getKey()]);
        $this->delete($deleteFakturDetailUrl)->assertNotFound();
        $this->assertSame(4, (int) $barangBeli->fresh()->stok);

        $this->assertSame(2, StokMovement::count());
    }

    public function test_detail_add_and_edit_flows_still_adjust_stock(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $barangJual = $this->createVerifiedBarang('EDIT001', 10);
        $barangBeli = $this->createVerifiedBarang('EDIT002', 4);
        $nota = Nota::create([
            'id_nota' => 'NTA910',
            'tanggal_nota' => now()->toDateString(),
            'total_jumlah_nota' => 0,
        ]);
        $faktur = Faktur::create([
            'id_faktur' => 'FKT910',
            'no_faktur' => 'EDIT-INV',
            'tanggal_faktur' => now()->toDateString(),
            'total_jumlah_faktur' => 0,
            'status' => 'draft',
        ]);

        $this->actingAs($admin)->post(route('detail-nota.store'), [
            'id_nota' => $nota->id_nota,
            'id_barang' => $barangJual->id_barang,
            'banyaknya' => 2,
            'diskon' => 0,
        ])->assertRedirect();
        $detailNota = $nota->detailNota()->firstOrFail();
        $this->assertSame(8, (int) $barangJual->fresh()->stok);

        $this->put(route('detail-nota.update', $detailNota), [
            'id_nota' => $nota->id_nota,
            'id_barang' => $barangJual->id_barang,
            'banyaknya' => 3,
            'diskon' => 0,
        ])->assertRedirect();
        $this->assertSame(7, (int) $barangJual->fresh()->stok);

        $this->post(route('detail-faktur.store'), [
            'id_faktur' => $faktur->id_faktur,
            'id_barang' => $barangBeli->id_barang,
            'quantity' => 2,
            'harga_beli' => 1200,
        ])->assertRedirect();
        $detailFaktur = $faktur->detailFaktur()->firstOrFail();
        $this->assertSame(4, (int) $barangBeli->fresh()->stok);

        $this->put(route('detail-faktur.update', $detailFaktur), [
            'id_faktur' => $faktur->id_faktur,
            'id_barang' => $barangBeli->id_barang,
            'quantity' => 3,
            'harga_beli' => 1300,
        ])->assertRedirect();
        $this->assertSame(4, (int) $barangBeli->fresh()->stok);

        $this->patch(route('faktur.confirm', $faktur))->assertRedirect();
        $this->assertSame(7, (int) $barangBeli->fresh()->stok);
    }

    public function test_repeated_sale_edits_append_movements_and_cancellation_reverses_only_the_active_event(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $barangA = $this->createVerifiedBarang('EDITSALEA', 20);
        $barangB = $this->createVerifiedBarang('EDITSALEB', 8);
        $barangC = $this->createVerifiedBarang('EDITSALEC', 12);

        $this->actingAs($admin)->post(route('nota.store'), [
            'tanggal_nota' => now()->toDateString(),
            'items' => [[
                'id_barang' => $barangA->id_barang,
                'banyaknya' => 3,
                'diskon' => 0,
            ]],
        ])->assertRedirect();

        $nota = Nota::firstOrFail();
        $detail = $nota->detailNota()->firstOrFail();
        $initialSource = StokMovement::where('referensi_tipe', 'detail_nota')
            ->where('referensi_id', $detail->getKey())
            ->firstOrFail();
        $initialState = $this->movementState($initialSource);

        foreach ([
            [$barangA, 5],
            [$barangB, 4],
            [$barangC, 2],
            [$barangC, 3],
        ] as [$barang, $quantity]) {
            $this->put(route('detail-nota.update', $detail), [
                'id_nota' => $nota->id_nota,
                'id_barang' => $barang->id_barang,
                'banyaknya' => $quantity,
                'diskon' => 0,
            ])->assertRedirect();
        }

        $sources = StokMovement::where('referensi_tipe', 'detail_nota')
            ->where('referensi_id', $detail->getKey())
            ->orderBy('id')
            ->get();
        $sourceStates = $sources->mapWithKeys(
            fn (StokMovement $source) => [$source->getKey() => $this->movementState($source)]
        );

        $this->assertCount(5, $sources);
        $this->assertSame($initialState, $this->movementState($initialSource->fresh()));
        $this->assertSame(20, (int) $barangA->fresh()->stok);
        $this->assertSame(8, (int) $barangB->fresh()->stok);
        $this->assertSame(9, (int) $barangC->fresh()->stok);

        foreach ($sources->take(4) as $source) {
            $this->assertSame(1, StokMovement::where('dibalik_dari_id', $source->getKey())->count());
        }
        $this->assertSame(0, StokMovement::where('dibalik_dari_id', $sources->last()->getKey())->count());

        $this->delete(route('nota.destroy', $nota))
            ->assertRedirect(route('nota.index'));

        $this->assertSame(20, (int) $barangA->fresh()->stok);
        $this->assertSame(8, (int) $barangB->fresh()->stok);
        $this->assertSame(12, (int) $barangC->fresh()->stok);
        $this->assertSame(10, StokMovement::count());

        foreach ($sourceStates as $sourceId => $state) {
            $this->assertSame(
                $state,
                $this->movementState(StokMovement::findOrFail($sourceId))
            );
        }
    }

    public function test_draft_purchase_edits_do_not_change_stock_and_cancellation_reverses_confirmation_once(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $barangA = $this->createVerifiedBarang('EDITBUYA', 5);
        $barangB = $this->createVerifiedBarang('EDITBUYB', 4);
        $barangC = $this->createVerifiedBarang('EDITBUYC', 2);

        $this->actingAs($admin)->post(route('faktur.store'), [
            'no_faktur' => 'EDIT-APPEND-BUY-001',
            'tanggal_faktur' => now()->toDateString(),
            'items' => [[
                'id_barang' => $barangA->id_barang,
                'quantity' => 3,
                'harga_satuan' => 1000,
            ]],
        ])->assertRedirect();

        $faktur = Faktur::firstOrFail();
        $detail = $faktur->detailFaktur()->firstOrFail();

        foreach ([
            [$barangA, 5],
            [$barangB, 4],
            [$barangC, 7],
            [$barangC, 8],
        ] as [$barang, $quantity]) {
            $this->put(route('detail-faktur.update', $detail), [
                'id_faktur' => $faktur->id_faktur,
                'id_barang' => $barang->id_barang,
                'quantity' => $quantity,
                'harga_beli' => 1000,
            ])->assertRedirect();
        }

        $this->assertSame(5, (int) $barangA->fresh()->stok);
        $this->assertSame(4, (int) $barangB->fresh()->stok);
        $this->assertSame(2, (int) $barangC->fresh()->stok);
        $this->assertSame(0, StokMovement::count());

        $this->patch(route('faktur.confirm', $faktur))->assertRedirect();
        $source = StokMovement::where('referensi_tipe', 'detail_faktur')
            ->where('referensi_id', $detail->getKey())
            ->firstOrFail();
        $this->assertSame('EDITBUYC', $detail->fresh()->id_barang);
        $this->assertSame(8, (int) $detail->fresh()->quantity);
        $this->assertSame(5, (int) $barangA->fresh()->stok);
        $this->assertSame(4, (int) $barangB->fresh()->stok);
        $this->assertSame(10, (int) $barangC->fresh()->stok);
        $this->assertSame(1, StokMovement::count());

        $this->delete(route('faktur.destroy', $faktur))
            ->assertRedirect(route('faktur.index'));

        $this->assertSame(5, (int) $barangA->fresh()->stok);
        $this->assertSame(4, (int) $barangB->fresh()->stok);
        $this->assertSame(2, (int) $barangC->fresh()->stok);
        $this->assertSame(1, StokMovement::where('dibalik_dari_id', $source->getKey())->count());
        $this->assertSame(2, StokMovement::count());
    }

    public function test_unchanged_sale_quantities_do_not_write_movements_and_mass_update_rejects_duplicate_details(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $barang = $this->createVerifiedBarang('NOOPSALE', 10);

        $this->actingAs($admin)->post(route('nota.store'), [
            'tanggal_nota' => now()->toDateString(),
            'items' => [[
                'id_barang' => $barang->id_barang,
                'banyaknya' => 2,
                'diskon' => 0,
            ]],
        ])->assertRedirect();

        $nota = Nota::firstOrFail();
        $detail = $nota->detailNota()->firstOrFail();
        $source = StokMovement::where('referensi_tipe', 'detail_nota')
            ->where('referensi_id', $detail->getKey())
            ->firstOrFail();
        $sourceState = $this->movementState($source);

        $this->put(route('detail-nota.update', $detail), [
            'id_nota' => $nota->id_nota,
            'id_barang' => $barang->id_barang,
            'banyaknya' => 2,
            'diskon' => 5,
        ])->assertRedirect();

        $this->assertSame(1, StokMovement::count());
        $this->assertSame($sourceState, $this->movementState($source->fresh()));

        $this->put(route('nota.update', $nota), [
            'tanggal_nota' => now()->toDateString(),
            'items' => [[
                'id' => $detail->getKey(),
                'banyaknya' => 2,
                'diskon' => 5,
            ]],
        ])->assertRedirect();

        $this->assertSame(1, StokMovement::count());
        $this->assertSame($sourceState, $this->movementState($source->fresh()));

        $this->put(route('nota.update', $nota), [
            'tanggal_nota' => now()->toDateString(),
            'items' => [
                ['id' => $detail->getKey(), 'banyaknya' => 2, 'diskon' => 5],
                ['id' => $detail->getKey(), 'banyaknya' => 2, 'diskon' => 5],
            ],
        ])->assertSessionHasErrors();

        $this->assertSame(8, (int) $barang->fresh()->stok);
        $this->assertSame(1, StokMovement::count());
        $this->assertSame($sourceState, $this->movementState($source->fresh()));
    }

    public function test_mass_sale_edit_rolls_back_earlier_item_changes_when_a_later_item_fails(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $barangA = $this->createVerifiedBarang('BATCHA', 10);
        $barangB = $this->createVerifiedBarang('BATCHB', 5);

        $this->actingAs($admin)->post(route('nota.store'), [
            'tanggal_nota' => now()->toDateString(),
            'items' => [
                ['id_barang' => $barangA->id_barang, 'banyaknya' => 2, 'diskon' => 0],
                ['id_barang' => $barangB->id_barang, 'banyaknya' => 2, 'diskon' => 0],
            ],
        ])->assertRedirect();

        $nota = Nota::firstOrFail();
        $details = $nota->detailNota()->orderBy('id_barang')->get();

        $this->post(route('nota.store'), [
            'tanggal_nota' => now()->toDateString(),
            'items' => [[
                'id_barang' => $barangB->id_barang,
                'banyaknya' => 2,
                'diskon' => 0,
            ]],
        ])->assertRedirect();

        $movementStates = StokMovement::orderBy('id')->get()->mapWithKeys(
            fn (StokMovement $movement) => [$movement->getKey() => $this->movementState($movement)]
        );
        $showUrl = route('nota.show', $nota);

        $this->from($showUrl)->put(route('nota.update', $nota), [
            'tanggal_nota' => now()->toDateString(),
            'items' => [
                ['id' => $details[0]->getKey(), 'banyaknya' => 3, 'diskon' => 0],
                ['id' => $details[1]->getKey(), 'banyaknya' => 4, 'diskon' => 0],
            ],
        ])->assertRedirect($showUrl)
            ->assertSessionHasErrors('stok');

        $this->assertSame(8, (int) $barangA->fresh()->stok);
        $this->assertSame(1, (int) $barangB->fresh()->stok);
        $this->assertSame(3, StokMovement::count());
        $this->assertSame(0, StokMovement::whereNotNull('dibalik_dari_id')->count());

        foreach ($movementStates as $movementId => $state) {
            $this->assertSame(
                $state,
                $this->movementState(StokMovement::findOrFail($movementId))
            );
        }

        $this->assertSame([2, 2], $details->map(
            fn (DetailNota $detail) => (int) $detail->fresh()->banyaknya
        )->all());
    }

    public function test_mismatched_reversal_fields_and_wrong_source_links_are_rejected_without_mutating_stock(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $barangA = $this->createVerifiedBarang('REVERSALA', 20);
        $barangB = $this->createVerifiedBarang('REVERSALB', 20);

        $this->actingAs($admin)->post(route('nota.store'), [
            'tanggal_nota' => now()->toDateString(),
            'items' => [[
                'id_barang' => $barangA->id_barang,
                'banyaknya' => 2,
                'diskon' => 0,
            ]],
        ])->assertRedirect();

        $notaA = Nota::firstOrFail();
        $detailA = $notaA->detailNota()->firstOrFail();
        $sourceA = StokMovement::where('referensi_tipe', 'detail_nota')
            ->where('referensi_id', $detailA->getKey())
            ->firstOrFail();

        DB::transaction(fn () => app(StockMovementReversal::class)->reverseSale($detailA));
        $reversal = StokMovement::where('dibalik_dari_id', $sourceA->getKey())->firstOrFail();
        $validReversalState = $this->movementState($reversal);
        $stockAfterValidReversal = (int) $barangA->fresh()->stok;
        $movementCountAfterValidReversal = StokMovement::count();

        try {
            DB::transaction(fn () => app(StockMovementReversal::class)->reverseSale($detailA));
            $this->fail('A movement source with an existing reversal must not be reversed again.');
        } catch (ValidationException) {
            $this->assertSame($stockAfterValidReversal, (int) $barangA->fresh()->stok);
            $this->assertSame($movementCountAfterValidReversal, StokMovement::count());
        }

        $invalidReversals = [
            ['jenis' => 'keluar'],
            ['id_barang' => $barangB->id_barang],
            ['jumlah' => 3],
            ['referensi_tipe' => 'detail_nota'],
            ['referensi_id' => $detailA->getKey()],
            ['stok_sesudah' => (int) $reversal->stok_sesudah + 1],
        ];

        foreach ($invalidReversals as $invalidFields) {
            $reversal->update($invalidFields);
            $corruptState = $this->movementState($reversal->fresh());
            $showUrlA = route('nota.show', $notaA);

            $this->from($showUrlA)
                ->put(route('detail-nota.update', $detailA), [
                    'id_nota' => $notaA->id_nota,
                    'id_barang' => $barangA->id_barang,
                    'banyaknya' => 3,
                    'diskon' => 0,
                ])
                ->assertRedirect($showUrlA)
                ->assertSessionHasErrors('stok');

            $this->assertSame($stockAfterValidReversal, (int) $barangA->fresh()->stok);
            $this->assertSame($movementCountAfterValidReversal, StokMovement::count());
            $this->assertSame($corruptState, $this->movementState($reversal->fresh()));

            $reversal->update($validReversalState);
        }

        $this->post(route('nota.store'), [
            'tanggal_nota' => now()->toDateString(),
            'items' => [[
                'id_barang' => $barangB->id_barang,
                'banyaknya' => 3,
                'diskon' => 0,
            ]],
        ])->assertRedirect();
        $notaB = Nota::where('id_nota', 'NTA002')->firstOrFail();
        $detailB = $notaB->detailNota()->firstOrFail();
        $sourceB = StokMovement::where('referensi_tipe', 'detail_nota')
            ->where('referensi_id', $detailB->getKey())
            ->firstOrFail();

        $reversal->update(['dibalik_dari_id' => $sourceB->getKey()]);
        $stockA = (int) $barangA->fresh()->stok;
        $stockB = (int) $barangB->fresh()->stok;
        $showUrlB = route('nota.show', $notaB);

        $this->from($showUrlB)
            ->put(route('detail-nota.update', $detailB), [
                'id_nota' => $notaB->id_nota,
                'id_barang' => $barangB->id_barang,
                'banyaknya' => 3,
                'diskon' => 0,
            ])
            ->assertRedirect($showUrlB)
            ->assertSessionHasErrors('stok');

        $this->assertSame($stockA, (int) $barangA->fresh()->stok);
        $this->assertSame($stockB, (int) $barangB->fresh()->stok);
        $this->assertSame(3, StokMovement::count());
    }

    public function test_legacy_transactions_without_movements_are_cancelled_without_changing_stock(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $barang = $this->createVerifiedBarang('OLD001', 12);

        $nota = Nota::create([
            'id_nota' => 'NTA901',
            'tanggal_nota' => now()->toDateString(),
            'total_jumlah_nota' => 2400,
        ]);
        $detailNota = DetailNota::create([
            'id_nota' => $nota->id_nota,
            'id_barang' => $barang->id_barang,
            'banyaknya' => 2,
            'diskon' => 0,
            'subtotal_nota' => 2400,
        ]);

        $faktur = Faktur::create([
            'id_faktur' => 'FKT901',
            'no_faktur' => 'LEGACY-INV',
            'tanggal_faktur' => now()->toDateString(),
            'total_jumlah_faktur' => 3600,
        ]);
        $detailFaktur = DetailFaktur::create([
            'id_faktur' => $faktur->id_faktur,
            'id_barang' => $barang->id_barang,
            'quantity' => 3,
            'harga_beli' => 1200,
            'subtotal_faktur' => 3600,
        ]);

        $this->actingAs($admin)
            ->delete(route('nota.destroy', $nota))
            ->assertRedirect(route('nota.index'));
        $this->delete(route('faktur.destroy', $faktur))
            ->assertRedirect(route('faktur.index'));

        $this->assertSame(12, (int) $barang->fresh()->stok);
        $this->assertSame(0, StokMovement::count());
        $this->assertSoftDeleted('nota', ['id_nota' => $nota->id_nota]);
        $this->assertSoftDeleted('detail_nota', ['id' => $detailNota->getKey()]);
        $this->assertSoftDeleted('faktur', ['id_faktur' => $faktur->id_faktur]);
        $this->assertSoftDeleted('detail_faktur', ['id' => $detailFaktur->getKey()]);
    }

    public function test_sale_cancellation_cannot_overflow_the_stock_column(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $barang = $this->createVerifiedBarang('MAXREV001', 2);

        $this->actingAs($admin)->post(route('nota.store'), [
            'tanggal_nota' => now()->toDateString(),
            'items' => [[
                'id_barang' => $barang->id_barang,
                'banyaknya' => 1,
                'diskon' => 0,
            ]],
        ])->assertRedirect();
        $nota = Nota::firstOrFail();

        $this->post(route('stock-opname.store'))->assertRedirect();
        $opname = StockOpname::latest('id')->firstOrFail();
        $this->put(route('stock-opname.update', $opname), [
            'items' => [[
                'id' => $opname->items()->value('id'),
                'stok_fisik' => 2147483647,
            ]],
        ])->assertRedirect();
        $this->post(route('stock-opname.confirm', $opname))->assertRedirect();

        $stockBefore = (int) $barang->fresh()->stok;
        $movementsBefore = StokMovement::count();
        $notaBackUrl = route('nota.show', $nota);

        $this->from($notaBackUrl)
            ->delete(route('nota.destroy', $nota))
            ->assertRedirect($notaBackUrl)
            ->assertSessionHasErrors('stok');

        $this->assertSame(2147483647, $stockBefore);
        $this->assertSame($stockBefore, (int) $barang->fresh()->stok);
        $this->assertSame($movementsBefore, StokMovement::count());
        $this->assertDatabaseHas('nota', ['id_nota' => $nota->id_nota, 'deleted_at' => null]);
    }

    public function test_failed_purchase_cancellation_rolls_back_all_prior_reversals(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $barangA = $this->createVerifiedBarang('ROLL001', 0);
        $barangB = $this->createVerifiedBarang('ROLL002', 0);

        $this->actingAs($admin)->post(route('faktur.store'), [
            'no_faktur' => 'SUPPLIER-INV-003',
            'tanggal_faktur' => now()->toDateString(),
            'items' => [
                [
                    'id_barang' => $barangA->id_barang,
                    'quantity' => 2,
                    'harga_satuan' => 1000,
                ],
                [
                    'id_barang' => $barangB->id_barang,
                    'quantity' => 2,
                    'harga_satuan' => 1000,
                ],
            ],
        ])->assertRedirect();
        $faktur = Faktur::firstOrFail();
        $this->patch(route('faktur.confirm', $faktur))->assertRedirect();
        $details = $faktur->detailFaktur()->orderBy('id_barang')->get();
        $showUrl = route('faktur.show', $faktur);
        $sourceStates = StokMovement::where('referensi_tipe', 'detail_faktur')
            ->whereIn('referensi_id', $details->modelKeys())
            ->get()
            ->keyBy('referensi_id')
            ->map(fn (StokMovement $movement) => $this->movementState($movement));

        $this->post(route('nota.store'), [
            'tanggal_nota' => now()->toDateString(),
            'items' => [[
                'id_barang' => $barangB->id_barang,
                'banyaknya' => 2,
                'diskon' => 0,
            ]],
        ])->assertRedirect();

        $this->from($showUrl)
            ->delete(route('faktur.destroy', $faktur))
            ->assertRedirect($showUrl)
            ->assertSessionHasErrors('stok');

        $this->assertSame(2, (int) $barangA->fresh()->stok);
        $this->assertSame(0, (int) $barangB->fresh()->stok);
        $this->assertSame(3, StokMovement::count());
        $this->assertSame(0, StokMovement::whereNotNull('dibalik_dari_id')->count());
        $this->assertDatabaseHas('faktur', [
            'id_faktur' => $faktur->id_faktur,
            'deleted_at' => null,
        ]);
        $this->assertDatabaseHas('detail_faktur', [
            'id' => $details[0]->getKey(),
            'deleted_at' => null,
        ]);

        foreach ($details as $detail) {
            $source = StokMovement::where('referensi_tipe', 'detail_faktur')
                ->where('referensi_id', $detail->getKey())
                ->firstOrFail();
            $this->assertSame($sourceStates[$detail->getKey()], $this->movementState($source));
        }
    }

    private function movementState(StokMovement $movement): array
    {
        return [
            'id_barang' => $movement->id_barang,
            'jenis' => $movement->jenis,
            'jumlah' => $movement->jumlah,
            'stok_sebelum' => $movement->stok_sebelum,
            'stok_sesudah' => $movement->stok_sesudah,
            'keterangan' => $movement->keterangan,
            'referensi_tipe' => $movement->referensi_tipe,
            'referensi_id' => $movement->referensi_id,
            'dibalik_dari_id' => $movement->dibalik_dari_id,
            'created_at' => $movement->created_at?->format('Y-m-d H:i:s.u'),
            'updated_at' => $movement->updated_at?->format('Y-m-d H:i:s.u'),
        ];
    }

    private function createVerifiedBarang(string $id, int $stok): Barang
    {
        return Barang::create([
            'id_barang' => $id,
            'nama_barang' => $id,
            'harga' => 1000,
            'stok' => $stok,
            'stok_minimum' => 0,
            'stok_terverifikasi' => true,
        ]);
    }
}
