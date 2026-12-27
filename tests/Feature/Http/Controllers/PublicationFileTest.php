<?php

namespace Tests\Feature\Http\Controllers;

use App\Ai\Tools\SearchPublications;
use App\Models\Publication;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Laravel\Ai\Tools\Request;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class PublicationFileTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const DATA = ['title' => 'Graph Theory', 'category' => 'book'];

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Storage::fake('local');
        Http::preventStrayRequests();
    }

    public function test_admin_uploads_and_views_all_three_private_documents(): void
    {
        $this->actingAs($this->admin());
        $this->get(route('admin.publications.create'))->assertOk()->assertSee('accept=".pdf"', false);
        $this->post(route('admin.publications.store'), self::DATA + [
            'pdf_file' => UploadedFile::fake()->createWithContent('paper.pdf', 'paper'),
            'word_file' => UploadedFile::fake()->createWithContent('source.doc', 'source'),
            'translation_file' => UploadedFile::fake()->createWithContent('translation.docx', 'translation'),
        ])->assertSessionHasNoErrors()->assertRedirectToRoute('admin.publications.index');

        $publication = Publication::sole();
        $edit = $this->get(route('admin.publications.edit', $publication))->assertOk();
        foreach ([
            'pdf_file' => ['pdf', 'paper', 'application/pdf'],
            'word_file' => ['word', 'source', 'application/msword'],
            'translation_file' => ['translations', 'translation', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'],
        ] as $field => [$directory, $content, $mime]) {
            $path = $publication->{$field};
            $this->assertStringStartsWith("publications/{$directory}/", $path);
            Storage::disk('local')->assertExists($path);
            Storage::disk('public')->assertMissing($path);
            $url = route('admin.publications.file', [$publication, $field]);
            $edit->assertSee($url)->assertSee('name="remove_'.$field.'"', false)->assertDontSee($path);
            $response = $this->get($url)->assertOk()->assertHeader('Content-Type', $mime);
            $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
            $this->assertSame($content, $response->streamedContent());
        }
    }

    public function test_admin_can_keep_replace_remove_and_delete_files_without_affecting_other_records(): void
    {
        $this->actingAs($this->admin());
        $old = 'publications/pdf/old.pdf';
        $legacy = 'publications/word/old.doc';
        $shared = 'publications/translations/shared.pdf';
        Storage::disk('local')->put($old, 'old');
        Storage::disk('public')->put($legacy, 'legacy');
        Storage::disk('local')->put($shared, 'shared');
        $publication = Publication::create(self::DATA + [
            'pdf_file' => $old, 'word_file' => $legacy, 'translation_file' => $shared,
        ]);
        Publication::create(self::DATA + ['translation_file' => $shared]);
        $update = route('admin.publications.update', $publication);
        $response = $this->get(route('admin.publications.file', [$publication, 'word_file']))->assertOk();
        $this->assertSame('legacy', $response->streamedContent());

        $this->put($update, self::DATA + ['pdf_file' => null])->assertSessionHasNoErrors();
        $this->assertSame($old, $publication->refresh()->pdf_file);
        $this->put($update, self::DATA + [
            'pdf_file' => UploadedFile::fake()->createWithContent('new.pdf', 'new'),
            'remove_word_file' => '1',
        ])->assertSessionHasNoErrors()->assertRedirectToRoute('admin.publications.index');

        $new = $publication->refresh()->pdf_file;
        $this->assertNull($publication->word_file);
        Storage::disk('public')->assertMissing($legacy);
        Storage::disk('local')->assertMissing($old)->assertExists($new);
        $this->delete(route('admin.publications.destroy', $publication))->assertRedirectToRoute('admin.publications.index');
        Storage::disk('local')->assertMissing($new)->assertExists($shared);
        $this->assertModelMissing($publication);
    }

    public function test_invalid_or_conflicting_uploads_preserve_the_original(): void
    {
        $this->actingAs($this->admin());
        $path = 'publications/pdf/original.pdf';
        Storage::disk('local')->put($path, 'original');
        $publication = Publication::create(self::DATA + ['pdf_file' => $path]);
        $url = route('admin.publications.update', $publication);
        $this->put($url, self::DATA + [
            'pdf_file' => UploadedFile::fake()->create('wrong.docx'),
            'word_file' => UploadedFile::fake()->create('wrong.pdf'),
            'translation_file' => UploadedFile::fake()->create('large.pdf', 10241),
        ])->assertSessionHasErrors(['pdf_file', 'word_file', 'translation_file']);
        $this->put($url, self::DATA + [
            'pdf_file' => UploadedFile::fake()->create('paper.pdf'), 'remove_pdf_file' => '1',
        ])->assertSessionHasErrors('remove_pdf_file');

        $this->assertSame($path, $publication->refresh()->pdf_file);
        $this->assertSame([$path], Storage::disk('local')->allFiles());
    }

    public function test_failed_database_update_discards_the_new_file_and_keeps_the_original(): void
    {
        $this->actingAs($this->admin());
        $path = 'publications/pdf/old.pdf';
        Storage::disk('local')->put($path, 'original');
        $publication = Publication::create(self::DATA + ['pdf_file' => $path]);
        Publication::updating(static fn (Publication $paper): bool => false);

        $this->put(route('admin.publications.update', $publication), self::DATA + [
            'pdf_file' => UploadedFile::fake()->createWithContent('new.pdf', 'new'),
        ])->assertServerError();
        $this->assertSame($path, $publication->refresh()->pdf_file);
        $this->assertSame([$path], Storage::disk('local')->allFiles());
        $this->assertSame('original', Storage::disk('local')->get($path));
    }

    public function test_guest_and_inactive_admin_cannot_read_a_document(): void
    {
        $path = 'publications/pdf/private.pdf';
        Storage::disk('local')->put($path, 'private');
        $publication = Publication::create(self::DATA + ['pdf_file' => $path]);
        $url = route('admin.publications.file', [$publication, 'pdf_file']);

        $this->get($url)->assertRedirectToRoute('login');
        $this->get('/storage/'.$path)->assertNotFound();
        $signed = URL::temporarySignedRoute('storage.local', now()->addMinute(), ['path' => $path], absolute: false);
        $this->get($signed)->assertNotFound();
        $this->actingAs(User::factory()->create(['role' => 'admin', 'is_active' => false]))
            ->get($url)->assertRedirectToRoute('login');
    }

    #[TestWith(['standard_user'])]
    #[TestWith(['extended_user'])]
    public function test_non_admin_cannot_read_replace_or_delete_documents(string $role): void
    {
        $this->actingAs(User::factory()->create(['role' => $role, 'is_active' => true]));
        $path = 'publications/pdf/secret.pdf';
        Storage::disk('local')->put($path, 'secret');
        $publication = Publication::create(self::DATA + ['pdf_file' => $path]);

        $this->get(route('admin.publications.file', [$publication, 'pdf_file']))->assertForbidden();
        $this->put(route('admin.publications.update', $publication), self::DATA + [
            'pdf_file' => UploadedFile::fake()->create('new.pdf'),
        ])->assertForbidden();
        $this->delete(route('admin.publications.destroy', $publication))->assertForbidden();
        $this->assertSame($path, $publication->refresh()->pdf_file);
        $this->assertSame('secret', Storage::disk('local')->get($path));
    }

    public function test_missing_and_out_of_scope_files_are_never_served_or_deleted(): void
    {
        $this->actingAs($this->admin());
        Storage::disk('public')->put('covers/book.pdf', 'unrelated');
        $publication = Publication::create(self::DATA + [
            'word_file' => 'publications/word/missing.doc',
            'pdf_file' => 'publications/pdf/../../covers/book.pdf',
            'source' => 'covers/book.pdf',
        ]);
        foreach (['word_file', 'pdf_file', 'translation_file', 'source'] as $field) {
            $this->get(route('admin.publications.file', [$publication, $field]))->assertNotFound();
        }
        $this->delete(route('admin.publications.destroy', $publication))->assertRedirect();
        Storage::disk('public')->assertExists('covers/book.pdf');
    }

    public function test_public_page_chatbot_and_serialization_never_expose_the_documents(): void
    {
        $fields = [
            'pdf_file' => 'publications/pdf/secret.pdf',
            'word_file' => 'publications/word/source.doc',
            'translation_file' => 'publications/translations/private.docx',
        ];
        $publication = Publication::create(self::DATA + $fields + [
            'source' => 'https://journal.example/paper/42', 'doi' => '10.1234/abc',
        ]);
        Publication::create(self::DATA + [
            'citation' => 'Journal 2025 /storage/publications/pdf/secret.pdf https://journal.example/article/20 '
                .route('admin.publications.file', [$publication, 'word_file']).' publications%2Ftranslations%2Fprivate.docx',
        ]);
        $page = $this->get(route('pub', ['tab' => 'qullanma']))->assertOk()
            ->assertSee('Journal 2025')->assertSee('https://journal.example/article/20')->assertDontSee('private.docx')
            ->assertSee('Graph Theory')->assertSee('10.1234/abc')->assertSee('https://journal.example/paper/42');
        $result = app(SearchPublications::class)->handle(new Request(['keyword' => 'Graph']));
        $this->assertStringContainsString('Graph Theory', $result);
        foreach ($fields as $field => $path) {
            $this->assertArrayNotHasKey($field, $publication->toArray());
            $page->assertDontSee($path)->assertDontSee(route('admin.publications.file', [$publication, $field]));
            $this->assertStringNotContainsString($field, $result);
            $this->assertStringNotContainsString(basename($path), $result);
        }
        Http::assertNothingSent();
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => 'admin', 'is_active' => true]);
    }
}
