<?php

namespace Tests\Feature\Http\Controllers;

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class PortfolioImageControllerTest extends TestCase
{
    public function test_signed_public_images_work_without_a_storage_link_and_private_files_are_denied(): void
    {
        $disk = Storage::fake('public');
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aB3sAAAAASUVORK5CYII=');
        $disk->put('profiles/photo.png', $png);
        $disk->put('publications/pdf/private.png', $png);
        $disk->put('profiles/wrong.png', '%PDF-1.4');

        $this->get(URL::signedRoute('portfolio.image', ['path' => 'profiles/photo.png']))
            ->assertOk()->assertHeader('Content-Type', 'image/png')->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->get(route('portfolio.image', ['path' => 'profiles/photo.png']))->assertForbidden();
        foreach (['publications/pdf/private.png', 'profiles/../publications/pdf/private.png', 'profiles/wrong.png'] as $path) {
            $this->get(URL::signedRoute('portfolio.image', ['path' => $path]))->assertNotFound();
        }
    }
}
