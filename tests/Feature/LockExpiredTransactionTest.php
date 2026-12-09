<?php

namespace Tests\Feature;

use App\Models\Barang;
use App\Models\DetailFaktur;
use App\Models\DetailNota;
use App\Models\Faktur;
use App\Models\Nota;
use App\Models\StokMovement;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class LockExpiredTransactionTest extends TestCase
{
    use RefreshDatabase;

    private const LOCKED_DATE = '2026-11-24';
    private const ACTIVE_DATE = '2026-11-26';

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-12-09 12:00:00'));
    }

    public function test_active_sale_detail_cannot_move_to_a_locked_note(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $barang = $this->createVerifiedBarang('LOCKNOTE1', 20);
        [$origin, $detail] = $this->createSale($admin, $barang, self::ACTIVE_DATE);
        [$target] = $this->createSale($admin, $barang, self::LOCKED_DATE);

        $this->assertNotaMoveBlocked($detail, $origin, $target, $barang);
    }

    public function test_locked_sale_detail_cannot_move_to_an_active_note(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $barang = $this->createVerifiedBarang('LOCKNOTE2', 20);
        [$origin, $detail] = $this->createSale($admin, $barang, self::LOCKED_DATE);
        [$target] = $this->createSale($admin, $barang, self::ACTIVE_DATE);

        $this->assertNotaMoveBlocked($detail, $origin, $target, $barang);
    }

    public function test_active_purchase_detail_cannot_move_to_a_locked_invoice(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $barang = $this->createVerifiedBarang('LOCKFAKT1', 0);
        [$origin, $detail] = $this->createPurchase($admin, $barang, self::ACTIVE_DATE);
        [$target] = $this->createPurchase($admin, $barang, self::LOCKED_DATE);

        $this->assertFakturMoveBlocked($detail, $origin, $target, $barang);
    }

    public function test_locked_purchase_detail_cannot_move_to_an_active_invoice(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $barang = $this->createVerifiedBarang('LOCKFAKT2', 0);
        [$origin, $detail] = $this->createPurchase($admin, $barang, self::LOCKED_DATE);
        [$target] = $this->createPurchase($admin, $barang, self::ACTIVE_DATE);

        $this->assertFakturMoveBlocked($detail, $origin, $target, $barang);
    }

    public function test_adding_a_sale_detail_to_a_locked_note_is_rejected_without_side_effects(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $barang = $this->createVerifiedBarang('LOCKADDN', 20);
        [$nota] = $this->createSale($admin, $barang, self::LOCKED_DATE);

        $detailsBefore = DetailNota::count();
        $stockBefore = (int) $barang->fresh()->stok;
        $movementsBefore = $this->movementSnapshot();
        $totalBefore = (int) $nota->fresh()->total_jumlah_nota;
        $backUrl = route('nota.show', $nota);

        $this->from($backUrl)->actingAs($admin)->post(route('detail-nota.store'), [
            'id_nota' => $nota->id_nota,
            'id_barang' => $barang->id_barang,
            'banyaknya' => 1,
            'diskon' => 0,
        ])->assertRedirect($backUrl)
            ->assertSessionHas(
                'error',
                'Nota ini sudah lebih dari 14 hari dan tidak bisa diubah lagi. Hanya dapat dilihat.'
            );

        $this->assertSame($detailsBefore, DetailNota::count());
        $this->assertSame($stockBefore, (int) $barang->fresh()->stok);
        $this->assertSame($totalBefore, (int) $nota->fresh()->total_jumlah_nota);
        $this->assertSame($movementsBefore, $this->movementSnapshot());
    }

    public function test_adding_a_purchase_detail_to_a_locked_invoice_is_rejected_without_side_effects(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $barang = $this->createVerifiedBarang('LOCKADDF', 0);
        [$faktur] = $this->createPurchase($admin, $barang, self::LOCKED_DATE);

        $detailsBefore = DetailFaktur::count();
        $stockBefore = (int) $barang->fresh()->stok;
        $movementsBefore = $this->movementSnapshot();
        $totalBefore = (int) $faktur->fresh()->total_jumlah_faktur;
        $backUrl = route('faktur.show', $faktur);

        $this->from($backUrl)->actingAs($admin)->post(route('detail-faktur.store'), [
            'id_faktur' => $faktur->id_faktur,
            'id_barang' => $barang->id_barang,
            'quantity' => 1,
            'harga_beli' => 1000,
        ])->assertRedirect($backUrl)
            ->assertSessionHas(
                'error',
                'Faktur ini sudah lebih dari 14 hari dan tidak bisa diubah lagi. Hanya dapat dilihat.'
            );

        $this->assertSame($detailsBefore, DetailFaktur::count());
        $this->assertSame($stockBefore, (int) $barang->fresh()->stok);
        $this->assertSame($totalBefore, (int) $faktur->fresh()->total_jumlah_faktur);
        $this->assertSame($movementsBefore, $this->movementSnapshot());
    }

    public function test_detail_can_move_between_two_active_transactions_without_changing_stock_history(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $barangJual = $this->createVerifiedBarang('ACTIVE_MOVE_N', 20);
        [$notaAsal, $detailNota] = $this->createSale($admin, $barangJual, self::ACTIVE_DATE);
        [$notaTujuan] = $this->createSale($admin, $barangJual, self::ACTIVE_DATE);
        $saleStockBefore = (int) $barangJual->fresh()->stok;
        $saleMovementsBefore = $this->movementSnapshot();

        $this->put(route('detail-nota.update', $detailNota), [
            'id_nota' => $notaTujuan->id_nota,
            'id_barang' => $barangJual->id_barang,
            'banyaknya' => 1,
            'diskon' => 0,
        ])->assertRedirect();

        $this->assertSame($notaTujuan->id_nota, $detailNota->fresh()->id_nota);
        $this->assertSame(0, (int) $notaAsal->fresh()->total_jumlah_nota);
        $this->assertSame(2000, (int) $notaTujuan->fresh()->total_jumlah_nota);
        $this->assertSame($saleStockBefore, (int) $barangJual->fresh()->stok);
        $this->assertSame($saleMovementsBefore, $this->movementSnapshot());

        $barangBeli = $this->createVerifiedBarang('ACTIVE_MOVE_F', 0);
        [$fakturAsal, $detailFaktur] = $this->createPurchase($admin, $barangBeli, self::ACTIVE_DATE);
        [$fakturTujuan] = $this->createPurchase($admin, $barangBeli, self::ACTIVE_DATE);
        $purchaseStockBefore = (int) $barangBeli->fresh()->stok;
        $purchaseMovementsBefore = $this->movementSnapshot();

        $this->put(route('detail-faktur.update', $detailFaktur), [
            'id_faktur' => $fakturTujuan->id_faktur,
            'id_barang' => $barangBeli->id_barang,
            'quantity' => 1,
            'harga_beli' => 1000,
        ])->assertRedirect();

        $this->assertSame($fakturTujuan->id_faktur, $detailFaktur->fresh()->id_faktur);
        $this->assertSame(0, (int) $fakturAsal->fresh()->total_jumlah_faktur);
        $this->assertSame(2000, (int) $fakturTujuan->fresh()->total_jumlah_faktur);
        $this->assertSame($purchaseStockBefore, (int) $barangBeli->fresh()->stok);
        $this->assertSame($purchaseMovementsBefore, $this->movementSnapshot());
    }

    public function test_missing_destination_ids_are_left_to_existing_validation(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $barang = $this->createVerifiedBarang('MISSINGDST', 20);
        [$nota, $detailNota] = $this->createSale($admin, $barang, self::ACTIVE_DATE);
        [$faktur, $detailFaktur] = $this->createPurchase($admin, $barang, self::ACTIVE_DATE);

        $stockBefore = (int) $barang->fresh()->stok;
        $movementsBefore = $this->movementSnapshot();

        $this->put(route('detail-nota.update', $detailNota), [
            'id_nota' => 'NOTA-TIDAK-ADA',
            'id_barang' => $barang->id_barang,
            'banyaknya' => $detailNota->banyaknya,
            'diskon' => 0,
        ])->assertSessionHasErrors('id_nota');

        $this->put(route('detail-faktur.update', $detailFaktur), [
            'id_faktur' => 'FAKTUR-TIDAK-ADA',
            'id_barang' => $barang->id_barang,
            'quantity' => $detailFaktur->quantity,
            'harga_beli' => $detailFaktur->harga_beli,
        ])->assertSessionHasErrors('id_faktur');

        $this->assertSame($nota->id_nota, $detailNota->fresh()->id_nota);
        $this->assertSame($faktur->id_faktur, $detailFaktur->fresh()->id_faktur);
        $this->assertSame($stockBefore, (int) $barang->fresh()->stok);
        $this->assertSame($movementsBefore, $this->movementSnapshot());
    }

    public function test_locked_header_updates_are_rejected_for_the_bound_transactions(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $barang = $this->createVerifiedBarang('LOCKHEADER', 20);
        [$nota, $detailNota] = $this->createSale($admin, $barang, self::LOCKED_DATE);
        [$faktur, $detailFaktur] = $this->createPurchase($admin, $barang, self::LOCKED_DATE);

        $notaBefore = $nota->fresh()->getAttributes();
        $fakturBefore = $faktur->fresh()->getAttributes();
        $stockBefore = (int) $barang->fresh()->stok;
        $movementsBefore = $this->movementSnapshot();
        $notaBackUrl = route('nota.show', $nota);
        $fakturBackUrl = route('faktur.show', $faktur);

        $this->from($notaBackUrl)->put(route('nota.update', $nota), [
            'tanggal_nota' => self::ACTIVE_DATE,
            'items' => [[
                'id' => $detailNota->getKey(),
                'banyaknya' => $detailNota->banyaknya,
                'diskon' => 0,
            ]],
        ])->assertRedirect($notaBackUrl)
            ->assertSessionHas(
                'error',
                'Nota ini sudah lebih dari 14 hari dan tidak bisa diubah lagi. Hanya dapat dilihat.'
            );

        $this->from($fakturBackUrl)->put(route('faktur.update', $faktur), [
            'no_faktur' => 'CHANGED-LOCKED-INVOICE',
            'tanggal_faktur' => self::ACTIVE_DATE,
        ])->assertRedirect($fakturBackUrl)
            ->assertSessionHas(
                'error',
                'Faktur ini sudah lebih dari 14 hari dan tidak bisa diubah lagi. Hanya dapat dilihat.'
            );

        $this->assertSame($notaBefore, $nota->fresh()->getAttributes());
        $this->assertSame($fakturBefore, $faktur->fresh()->getAttributes());
        $this->assertSame($stockBefore, (int) $barang->fresh()->stok);
        $this->assertSame($movementsBefore, $this->movementSnapshot());
    }

    public function test_lock_middleware_remains_attached_to_all_required_routes(): void
    {
        $routes = [
            'nota.edit',
            'nota.update',
            'nota.destroy',
            'detail-nota.store',
            'detail-nota.edit',
            'detail-nota.update',
            'detail-nota.destroy',
            'faktur.edit',
            'faktur.update',
            'faktur.destroy',
            'detail-faktur.store',
            'detail-faktur.edit',
            'detail-faktur.update',
            'detail-faktur.destroy',
        ];

        foreach ($routes as $name) {
            $route = app('router')->getRoutes()->getByName($name);

            $this->assertNotNull($route, "Route {$name} must exist.");
            $this->assertContains(
                'lock.transaction',
                $route->middleware(),
                "Route {$name} must retain the lock middleware."
            );
        }
    }

    private function assertNotaMoveBlocked(
        DetailNota $detail,
        Nota $origin,
        Nota $target,
        Barang $barang,
    ): void {
        $detailBefore = $detail->fresh()->only([
            'id_nota',
            'id_barang',
            'banyaknya',
            'subtotal_nota',
        ]);
        $originTotalBefore = (int) $origin->fresh()->total_jumlah_nota;
        $targetTotalBefore = (int) $target->fresh()->total_jumlah_nota;
        $stockBefore = (int) $barang->fresh()->stok;
        $movementsBefore = $this->movementSnapshot();
        $backUrl = route('nota.show', $origin);

        $this->from($backUrl)->put(route('detail-nota.update', $detail), [
            'id_nota' => $target->id_nota,
            'id_barang' => $detail->id_barang,
            'banyaknya' => $detail->banyaknya,
            'diskon' => 0,
        ])->assertRedirect($backUrl)
            ->assertSessionHas(
                'error',
                'Nota ini sudah lebih dari 14 hari dan tidak bisa diubah lagi. Hanya dapat dilihat.'
            );

        $this->assertSame($detailBefore, $detail->fresh()->only([
            'id_nota',
            'id_barang',
            'banyaknya',
            'subtotal_nota',
        ]));
        $this->assertSame($originTotalBefore, (int) $origin->fresh()->total_jumlah_nota);
        $this->assertSame($targetTotalBefore, (int) $target->fresh()->total_jumlah_nota);
        $this->assertSame($stockBefore, (int) $barang->fresh()->stok);
        $this->assertSame($movementsBefore, $this->movementSnapshot());
    }

    private function assertFakturMoveBlocked(
        DetailFaktur $detail,
        Faktur $origin,
        Faktur $target,
        Barang $barang,
    ): void {
        $detailBefore = $detail->fresh()->only([
            'id_faktur',
            'id_barang',
            'quantity',
            'subtotal_faktur',
        ]);
        $originTotalBefore = (int) $origin->fresh()->total_jumlah_faktur;
        $targetTotalBefore = (int) $target->fresh()->total_jumlah_faktur;
        $stockBefore = (int) $barang->fresh()->stok;
        $movementsBefore = $this->movementSnapshot();
        $backUrl = route('faktur.show', $origin);

        $this->from($backUrl)->put(route('detail-faktur.update', $detail), [
            'id_faktur' => $target->id_faktur,
            'id_barang' => $detail->id_barang,
            'quantity' => $detail->quantity,
            'harga_beli' => $detail->harga_beli,
        ])->assertRedirect($backUrl)
            ->assertSessionHas(
                'error',
                'Faktur ini sudah lebih dari 14 hari dan tidak bisa diubah lagi. Hanya dapat dilihat.'
            );

        $this->assertSame($detailBefore, $detail->fresh()->only([
            'id_faktur',
            'id_barang',
            'quantity',
            'subtotal_faktur',
        ]));
        $this->assertSame($originTotalBefore, (int) $origin->fresh()->total_jumlah_faktur);
        $this->assertSame($targetTotalBefore, (int) $target->fresh()->total_jumlah_faktur);
        $this->assertSame($stockBefore, (int) $barang->fresh()->stok);
        $this->assertSame($movementsBefore, $this->movementSnapshot());
    }

    private function createSale(User $admin, Barang $barang, string $date): array
    {
        $nextId = 'NTA' . str_pad(
            (string) (Nota::withTrashed()->count() + 1),
            3,
            '0',
            STR_PAD_LEFT
        );

        $this->actingAs($admin)->post(route('nota.store'), [
            'tanggal_nota' => $date,
            'items' => [[
                'id_barang' => $barang->id_barang,
                'banyaknya' => 1,
                'diskon' => 0,
            ]],
        ])->assertRedirect();

        $nota = Nota::findOrFail($nextId);

        return [$nota, $nota->detailNota()->firstOrFail()];
    }

    private function createPurchase(User $admin, Barang $barang, string $date): array
    {
        $nextId = 'FKT' . str_pad(
            (string) (Faktur::withTrashed()->count() + 1),
            3,
            '0',
            STR_PAD_LEFT
        );

        $this->actingAs($admin)->post(route('faktur.store'), [
            'no_faktur' => 'LOCK-TEST-' . $nextId,
            'tanggal_faktur' => $date,
            'items' => [[
                'id_barang' => $barang->id_barang,
                'quantity' => 1,
                'harga_satuan' => 1000,
            ]],
        ])->assertRedirect();

        $faktur = Faktur::findOrFail($nextId);

        return [$faktur, $faktur->detailFaktur()->firstOrFail()];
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

    private function movementSnapshot(): array
    {
        return StokMovement::orderBy('id')
            ->get()
            ->map(fn (StokMovement $movement) => $movement->getAttributes())
            ->all();
    }
}
