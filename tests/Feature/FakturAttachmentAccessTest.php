<?php

namespace Tests\Feature;

use App\Models\Faktur;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class FakturAttachmentAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_guests_cannot_access_new_or_legacy_invoice_attachment_urls(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        $faktur = $this->createFaktur('faktur/private.pdf');
        Storage::disk('local')->put($faktur->file_faktur, 'private invoice');
        Storage::disk('public')->put('faktur/legacy.pdf', 'legacy invoice');
        $legacyFaktur = $this->createFaktur('faktur/legacy.pdf', 'FILE002');

        $this->get(route('faktur.file', $faktur))
            ->assertRedirect(route('login'));
        $this->get(route('faktur.file.legacy', ['path' => 'legacy.pdf']))
            ->assertRedirect(route('login'));
        $this->get(route('faktur.file', $legacyFaktur))
            ->assertRedirect(route('login'));
    }

    public function test_cashiers_cannot_access_private_or_legacy_invoice_attachment_urls(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        $faktur = $this->createFaktur('faktur/private.pdf');
        Storage::disk('local')->put($faktur->file_faktur, 'private invoice');
        Storage::disk('public')->put('faktur/legacy.pdf', 'legacy invoice');
        $legacyFaktur = $this->createFaktur('faktur/legacy.pdf', 'FILE002');
        $cashier = User::factory()->create(['role' => 'kasir']);

        $this->actingAs($cashier)->get(route('faktur.file', $faktur))
            ->assertForbidden();
        $this->actingAs($cashier)->get(route('faktur.file.legacy', ['path' => 'legacy.pdf']))
            ->assertForbidden();
        $this->actingAs($cashier)->get(route('faktur.file', $legacyFaktur))
            ->assertForbidden();
    }

    public function test_admin_can_preview_download_and_access_legacy_invoice_attachments(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        $faktur = $this->createFaktur('faktur/private.pdf');
        Storage::disk('local')->put($faktur->file_faktur, 'private invoice');
        Storage::disk('public')->put('faktur/legacy.pdf', 'legacy invoice');
        $this->createFaktur('faktur/legacy.pdf', 'FILE002');
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)->get(route('faktur.file', $faktur))
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->actingAs($admin)->get(route('faktur.file.download', $faktur))
            ->assertDownload('private.pdf');
        $this->actingAs($admin)->get(route('faktur.file.legacy', ['path' => 'legacy.pdf']))
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff');
    }

    public function test_uploads_are_private_and_replacing_a_legacy_file_does_not_remove_it(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        $faktur = $this->createFaktur('faktur/legacy.pdf');
        Storage::disk('public')->put($faktur->file_faktur, 'legacy invoice');
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)->post(route('faktur.upload', $faktur), [
            'file_faktur' => UploadedFile::fake()->create('replacement.pdf', 10, 'application/pdf'),
        ])->assertRedirect();

        $newPath = $faktur->fresh()->file_faktur;
        $this->assertNotSame('faktur/legacy.pdf', $newPath);
        Storage::disk('local')->assertExists($newPath);
        Storage::disk('public')->assertExists('faktur/legacy.pdf');

        $this->actingAs($admin)->delete(route('faktur.delete-file', $faktur->fresh()))
            ->assertRedirect();
        $this->assertNull($faktur->fresh()->file_faktur);
        Storage::disk('local')->assertMissing($newPath);
        Storage::disk('public')->assertExists('faktur/legacy.pdf');
    }

    public function test_locked_invoice_attachments_cannot_be_replaced_or_deleted(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        $faktur = $this->createFaktur('faktur/locked.pdf');
        $faktur->update(['tanggal_faktur' => now()->subDays(15)->toDateString()]);
        Storage::disk('local')->put($faktur->file_faktur, 'locked invoice');
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)
            ->from(route('faktur.index'))
            ->post(route('faktur.upload', $faktur), [
                'file_faktur' => UploadedFile::fake()->create('replacement.pdf', 10, 'application/pdf'),
            ])
            ->assertRedirect(route('faktur.index'))
            ->assertSessionHas('error');
        $this->actingAs($admin)
            ->from(route('faktur.index'))
            ->delete(route('faktur.delete-file', $faktur))
            ->assertRedirect(route('faktur.index'))
            ->assertSessionHas('error');

        $this->assertSame('faktur/locked.pdf', $faktur->fresh()->file_faktur);
        Storage::disk('local')->assertExists('faktur/locked.pdf');
    }

    private function createFaktur(string $filePath, string $id = 'FILE001'): Faktur
    {
        return Faktur::create([
            'id_faktur' => $id,
            'no_faktur' => 'INV-'.$id,
            'tanggal_faktur' => now()->toDateString(),
            'total_jumlah_faktur' => 0,
            'file_faktur' => $filePath,
            'status' => 'draft',
        ]);
    }
}
