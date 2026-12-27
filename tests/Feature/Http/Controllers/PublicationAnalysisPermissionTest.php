<?php

namespace Tests\Feature\Http\Controllers;

use App\Ai\Tools\SearchPublications;
use App\Jobs\IndexPublicationDocument;
use App\Models\Publication;
use App\Models\PublicationChunk;
use App\Models\User;
use App\Services\PublicationIndexService;
use App\Services\PublicationTextExtractor;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Laravel\Ai\Tools\Request;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class PublicationAnalysisPermissionTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const DATA = ['title' => 'Number theory', 'category' => 'book'];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Storage::fake('public');
        Http::preventStrayRequests();
    }

    public function test_admin_can_create_a_publication_without_consent_and_grant_it_later(): void
    {
        $this->actingAs($this->admin())->withSession(['locale' => 'en']);
        $create = $this->get(route('admin.publications.create'))->assertOk()
            ->assertSee('Allow the AI assistant to analyse publication documents')
            ->assertSee('Turning this off removes the index and keeps the files.');
        $this->assertDoesNotMatchRegularExpression('/id="allow_ai_analysis"[^>]*\bchecked\b/', $create->getContent());
        Queue::fake();

        $this->post(route('admin.publications.store'), self::DATA + [
            'word_file' => UploadedFile::fake()->createWithContent('source.docx', 'source'),
            'translation_file' => UploadedFile::fake()->createWithContent('translated.doc', 'translation'),
            'pdf_file' => UploadedFile::fake()->createWithContent('paper.pdf', 'paper'),
        ])->assertRedirectToRoute('admin.publications.index');
        $paper = Publication::sole();
        $this->assertFalse($paper->allow_ai_analysis);
        Queue::assertNothingPushed();

        $url = route('admin.publications.update', $paper);
        $this->put($url, self::DATA + ['allow_ai_analysis' => '1'])->assertRedirectToRoute('admin.publications.index');
        $this->assertTrue($paper->refresh()->allow_ai_analysis);
        $this->assertArrayNotHasKey('allow_ai_analysis', $paper->toArray());
        $edit = $this->withSession(['locale' => 'uz'])->get(route('admin.publications.edit', $paper))
            ->assertOk()->assertSee('AI yordamchisiga nashr hujjatlarini tahlil qilishga ruxsat berish');
        $this->assertMatchesRegularExpression('/id="allow_ai_analysis"[^>]*\bchecked\b/', $edit->getContent());
        $this->put($url, self::DATA + ['allow_ai_analysis' => '1'])->assertRedirect();
        $jobs = Queue::pushed(IndexPublicationDocument::class);
        $this->assertEqualsCanonicalizing(['word_file', 'translation_file', 'pdf_file'], $jobs->pluck('field')->all());
        foreach ($jobs as $job) {
            $this->assertTrue($job->afterCommit);
            $this->assertSame($paper->id, $job->publicationId);
        }

        $this->put($url, self::DATA + ['allow_ai_analysis' => '0'])->assertRedirect();
        $this->assertFalse($paper->refresh()->allow_ai_analysis);
        $this->mock(PublicationTextExtractor::class, static function (MockInterface $mock): void {
            $mock->shouldNotReceive('extract');
        });
        foreach ($jobs as $job) {
            $job->handle(app(PublicationIndexService::class));
            Storage::disk('local')->assertExists($paper->{$job->field});
        }
        $this->assertDatabaseCount('publication_chunks', 0);
        Http::assertNothingSent();
    }

    public function test_admin_opt_in_on_creation_queues_only_attached_documents(): void
    {
        Queue::fake();
        $this->actingAs($this->admin())->post(route('admin.publications.store'), self::DATA + [
            'allow_ai_analysis' => '1',
            'pdf_file' => UploadedFile::fake()->createWithContent('paper.pdf', 'private'),
        ])->assertRedirectToRoute('admin.publications.index');

        $paper = Publication::sole();
        $this->assertTrue($paper->allow_ai_analysis);
        Queue::assertPushed(IndexPublicationDocument::class, 1);
        Queue::assertPushed(IndexPublicationDocument::class, static fn (IndexPublicationDocument $job): bool => $job->publicationId === $paper->id && $job->field === 'pdf_file'
        );
    }

    public function test_an_unreadable_document_does_not_undo_the_admin_save_or_publish_partial_content(): void
    {
        $this->actingAs($this->admin())->post(route('admin.publications.store'), self::DATA + [
            'allow_ai_analysis' => '1',
            'pdf_file' => UploadedFile::fake()->createWithContent('paper.pdf', '%PDF-1.4 incomplete'),
        ])->assertRedirectToRoute('admin.publications.index');

        $paper = Publication::sole();
        $this->assertTrue($paper->allow_ai_analysis);
        Storage::disk('local')->assertExists($paper->pdf_file);
        $this->assertDatabaseCount('publication_chunks', 0);
    }

    public function test_revocation_purges_only_this_publication_and_keeps_public_metadata_available(): void
    {
        $files = [
            'pdf_file' => 'publications/pdf/source.pdf',
            'word_file' => 'publications/word/original.docx',
            'translation_file' => 'publications/translations/translation.doc',
        ];
        $paper = Publication::create(self::DATA + $files + [
            'allow_ai_analysis' => true, 'abstract' => 'Public summary.', 'year' => 2026,
        ]);
        $index = app(PublicationIndexService::class);
        foreach ($files as $field => $path) {
            Storage::disk('local')->put($path, 'original data');
            PublicationChunk::factory()->for($paper)->create([
                'document_type' => $field, 'file_hash' => hash('sha256', 'original data'), 'text' => 'Private evidence',
            ]);
            $this->assertTrue($index->currentChunks($paper->id, $field)->exists());
        }
        $other = PublicationChunk::factory()->create();

        $this->actingAs($this->admin())->put(route('admin.publications.update', $paper), self::DATA)
            ->assertRedirectToRoute('admin.publications.index');

        $this->assertFalse($paper->refresh()->allow_ai_analysis);
        $this->assertSame(0, $paper->chunks()->count());
        $this->assertModelExists($other);
        foreach ($files as $field => $path) {
            $this->assertFalse($index->currentChunks($paper->id, $field)->exists());
            $this->assertSame($path, $paper->{$field});
            $this->assertSame('original data', Storage::disk('local')->get($path));
        }
        $result = app(SearchPublications::class)->handle(new Request(['keyword' => 'Number theory']));
        $metadata = json_decode($result, true, flags: JSON_THROW_ON_ERROR)[0];
        $this->assertSame('Number theory', $metadata['title']);
        $this->assertSame('Public summary.', $metadata['abstract']);
        $this->assertSame(2026, $metadata['year']);
        $this->assertArrayNotHasKey('allow_ai_analysis', $metadata);
        $this->assertStringNotContainsString('Private evidence', $result);
        Http::assertNothingSent();
    }

    public function test_invalid_permission_does_not_change_consent_or_schedule_jobs(): void
    {
        $paper = Publication::create(self::DATA);
        Queue::fake();
        $this->actingAs($this->admin())->put(route('admin.publications.update', $paper), self::DATA + [
            'allow_ai_analysis' => 'yes',
        ])->assertSessionHasErrors('allow_ai_analysis');
        $this->post(route('admin.publications.store'), self::DATA + [
            'allow_ai_analysis' => ['1'],
        ])->assertSessionHasErrors('allow_ai_analysis');

        $this->assertFalse($paper->refresh()->allow_ai_analysis);
        $this->assertDatabaseCount('publications', 1);
        Queue::assertNothingPushed();
    }

    #[TestWith(['standard_user'])]
    #[TestWith(['extended_user'])]
    public function test_non_admin_cannot_grant_or_revoke_permission(string $role): void
    {
        $paper = Publication::create(self::DATA);
        $this->actingAs(User::factory()->create(['role' => $role, 'is_active' => true]));
        $this->post(route('admin.publications.store'), self::DATA + ['allow_ai_analysis' => 1])->assertForbidden();
        $url = route('admin.publications.update', $paper);
        $this->put($url, self::DATA + ['allow_ai_analysis' => 1])->assertForbidden();
        $this->assertFalse($paper->refresh()->allow_ai_analysis);
        $paper->update(['allow_ai_analysis' => true]);
        $this->patch($url, self::DATA + ['allow_ai_analysis' => 0])->assertForbidden();
        $this->assertTrue($paper->refresh()->allow_ai_analysis);
        $this->assertDatabaseCount('publications', 1);
    }

    public function test_guests_and_inactive_admins_cannot_grant_consent(): void
    {
        $paper = Publication::create(self::DATA);
        $url = route('admin.publications.update', $paper);
        $this->put($url, self::DATA + ['allow_ai_analysis' => 1])->assertRedirectToRoute('login');
        $this->actingAs(User::factory()->create(['role' => 'admin', 'is_active' => false]))
            ->put($url, self::DATA + ['allow_ai_analysis' => 1])->assertRedirectToRoute('login');
        $this->assertFalse($paper->refresh()->allow_ai_analysis);
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => 'admin', 'is_active' => true]);
    }
}
