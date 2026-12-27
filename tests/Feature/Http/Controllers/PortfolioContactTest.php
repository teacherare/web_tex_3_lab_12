<?php

namespace Tests\Feature\Http\Controllers;

use App\Models\Message;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PortfolioContactTest extends TestCase
{
    use RefreshDatabase;

    public function test_contact_submission_stores_an_attachment_and_updates_cached_public_statistics(): void
    {
        Storage::fake('public');
        $upload = UploadedFile::fake()->create('notes.pdf');
        $this->getJson(route('api.portfolio.statistics'))->assertOk()->assertJsonPath('message_count', 0);

        $this->from(route('conn'))->post(route('xabar.saqla'), [
            'ism' => 'Ali',
            'ij_tarmoq_1' => 'Website',
            'ij_tarmoq' => 'https://example.test',
            'xabar' => 'Portfolio feedback',
            'fayl' => $upload,
        ])->assertRedirectToRoute('conn')->assertSessionHasNoErrors();

        $message = Message::sole();
        $this->assertSame('Portfolio feedback', $message->xabar);
        $this->assertSame('xabar-fayllar/'.$upload->hashName(), $message->file);
        Storage::disk('public')->assertExists($message->file);
        $this->getJson(route('api.portfolio.statistics'))->assertOk()
            ->assertJsonPath('message_count', 1)
            ->assertJsonPath('latest_commenter', null);
    }

    public function test_invalid_contact_submission_preserves_the_form_errors_without_storing_data(): void
    {
        Storage::fake('public');

        $this->from(route('conn'))->post(route('xabar.saqla'), [
            'ij_tarmoq_1' => 'Website',
            'ij_tarmoq' => 'invalid-url',
            'xabar' => 'Portfolio feedback',
            'fayl' => UploadedFile::fake()->create('notes.txt'),
        ])->assertRedirectToRoute('conn')->assertSessionHasErrorsIn('xabarForma', ['ism', 'ij_tarmoq', 'fayl']);

        $this->assertDatabaseCount('messages', 0);
        $this->assertSame([], Storage::disk('public')->allFiles());
    }
}
