<?php

namespace Tests\Feature\Services;

use App\Jobs\IndexPublicationDocument;
use App\Models\Publication;
use App\Models\PublicationChunk;
use App\Services\PublicationIndexService;
use App\Services\PublicationTextExtractor;
use Database\Seeders\PublicationChunkSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Mockery\MockInterface;
use PhpOffice\PhpWord\IOFactory;
use PhpOffice\PhpWord\PhpWord;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class PublicationIndexServiceTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const PATH = 'publications/word/sample.docx';

    protected function setUp(): void
    {
        parent::setUp();
        config(['portfolio.publication_index' => ['chunk_words' => 300, 'overlap_words' => 50]]);
        Storage::fake('local');
        Storage::fake('public');
        Http::preventStrayRequests();
    }

    public function test_default_words_and_overlap_preserve_the_last_words(): void
    {
        $index = app(PublicationIndexService::class);
        $parts = $index->split(implode(' ', range(1, 651)));

        $this->assertSame([
            implode(' ', range(1, 300)),
            implode(' ', range(251, 550)),
            implode(' ', range(501, 651)),
        ], $parts);
        $this->assertSame([], $index->split(" \n\t"));
    }

    public function test_nearby_paragraph_and_sentence_ends_are_preferred(): void
    {
        config(['portfolio.publication_index.chunk_words' => 10, 'portfolio.publication_index.overlap_words' => 2]);
        $index = app(PublicationIndexService::class);
        foreach (["\n\n", ' '] as $break) {
            $text = 'Bir ikki uch to‘rt besh olti yetti sakkiz to‘qqiz.'.$break.'Русский English test';
            $this->assertSame([
                'Bir ikki uch to‘rt besh olti yetti sakkiz to‘qqiz.',
                'sakkiz to‘qqiz.'.$break.'Русский English test',
            ], $index->split($text));
        }
        config(['portfolio.publication_index.overlap_words' => 0]);
        $this->assertSame(['1 2 3 4 5 6 7 8 9 10', '11'], $index->split(implode(' ', range(1, 11))));
    }

    #[TestWith([0, 0])]
    #[TestWith([10, 10])]
    #[TestWith([20, -1])]
    public function test_invalid_chunk_limits_fail_without_looping(int $size, int $overlap): void
    {
        config(['portfolio.publication_index.chunk_words' => $size, 'portfolio.publication_index.overlap_words' => $overlap]);
        $this->expectException(InvalidArgumentException::class);
        app(PublicationIndexService::class)->split('One sentence.');
    }

    public function test_private_docx_is_indexed_without_disclosing_text_in_serialization_logs_or_public_pages(): void
    {
        $paper = $this->publication();
        $this->writeDocument('ConfidentialContent O‘zbekcha Привет author@example.org +998901234567');
        $this->grant($paper);
        DB::enableQueryLog();

        $this->artisan('publications:index')->expectsOutputToContain('queued')
            ->doesntExpectOutputToContain('ConfidentialContent')->assertSuccessful();

        $this->assertStringNotContainsString('ConfidentialContent', json_encode(DB::getQueryLog(), JSON_THROW_ON_ERROR));
        DB::disableQueryLog();
        $chunk = $paper->chunks()->sole();
        $this->assertSame('ConfidentialContent O‘zbekcha Привет [...] [...]', $chunk->text);
        $this->assertSame(0, $chunk->chunk_index);
        $this->assertSame('word_file', $chunk->document_type);
        $this->assertSame(hash('sha256', Storage::disk('local')->get(self::PATH)), $chunk->file_hash);
        $this->assertTrue($paper->is($chunk->publication));
        $this->assertArrayNotHasKey('text', $chunk->toArray());
        $this->assertArrayNotHasKey('file_hash', $chunk->toArray());
        $this->assertArrayNotHasKey('chunks', $paper->load('chunks')->toArray());
        $this->get(route('pub', ['tab' => 'qullanma']))->assertOk()->assertSee('Test book')->assertDontSee('ConfidentialContent');
        Http::assertNothingSent();
        $this->assertFalse(Schema::hasIndex('publication_chunks', ['text'], 'fulltext'));
        $paper->delete();
        $this->assertDatabaseCount('publication_chunks', 0);
    }

    public function test_dry_run_force_and_unchanged_files_do_not_accidentally_rebuild(): void
    {
        $paper = $this->publication();
        $this->grant($paper);
        $this->writeDocument('First version.');
        $this->artisan('publications:index --dry-run')->expectsOutputToContain('would queue')->assertSuccessful();
        $this->assertDatabaseCount('publication_chunks', 0);
        $this->artisan('publications:index')->assertSuccessful();
        $original = $paper->chunks()->sole();

        $this->artisan('publications:index')->expectsOutputToContain('unchanged')->assertSuccessful();
        $this->artisan('publications:index --force --dry-run')->expectsOutputToContain('would queue')->assertSuccessful();
        $this->assertTrue($original->is($paper->chunks()->sole()));
        $this->artisan('publications:index --force')->assertSuccessful();
        $this->assertFalse($original->is($paper->chunks()->sole()));
    }

    public function test_selection_and_queued_payload_include_only_authorized_documents(): void
    {
        $first = $this->publication();
        $other = $this->publication();
        $this->grant($first, $other);
        Storage::disk('local')->put(self::PATH, 'private data');
        Queue::fake([IndexPublicationDocument::class]);

        $this->artisan('publications:index --publication='.$first->id)->assertSuccessful();
        Queue::assertPushed(IndexPublicationDocument::class, 1);
        Queue::assertPushed(IndexPublicationDocument::class, static fn (IndexPublicationDocument $job): bool => $job->publicationId === $first->id && $job->field === 'word_file'
            && $job->fileHash === hash('sha256', 'private data') && $job->afterCommit
            && ! str_contains(serialize($job), 'private data') && ! str_contains(serialize($job), self::PATH)
        );
        $this->assertDatabaseCount('publication_chunks', 0);
    }

    public function test_database_queue_indexes_a_new_attachment_once_and_does_not_include_document_content(): void
    {
        config([
            'queue.default' => 'database',
            'queue.connections.database.connection' => 'sqlite',
            'queue.connections.database.queue' => 'index-test',
            'queue.connections.database.table' => 'jobs',
        ]);
        $paper = Publication::create(['category' => 'book', 'title' => 'New book']);
        $this->grant($paper);
        $this->writeDocument('PrivateFileContents');

        $paper->update(['word_file' => self::PATH]);
        $this->seed(PublicationChunkSeeder::class);
        $this->assertDatabaseCount('publication_chunks', 0);
        $this->assertDatabaseCount('jobs', 1);
        $job = Queue::connection('database')->pop('index-test');
        $this->assertStringNotContainsString('PrivateFileContents', $job->getRawBody());
        $this->assertStringNotContainsString(self::PATH, $job->getRawBody());
        $job->fire();

        $this->assertDatabaseCount('jobs', 0);
        $this->assertSame('PrivateFileContents', $paper->chunks()->sole()->text);
    }

    public function test_removal_purges_every_chunk_of_only_the_affected_document(): void
    {
        $paper = $this->publication();
        PublicationChunk::factory()->for($paper)->count(3)->sequence(
            ['chunk_index' => 0], ['chunk_index' => 1], ['chunk_index' => 2],
        )->create(['file_hash' => hash('sha256', 'old file')]);
        $other = PublicationChunk::factory()->for($paper)->create(['document_type' => 'translation_file']);

        $paper->update(['word_file' => null]);

        $this->assertTrue($other->is($paper->chunks()->sole()));
    }

    public function test_invalid_or_unknown_selection_never_falls_back_to_all_publications(): void
    {
        $this->grant($this->publication());
        Storage::disk('local')->put(self::PATH, 'private data');
        Queue::fake();
        $this->artisan('publications:index --publication=abc')->assertExitCode(2);
        $this->artisan('publications:index --publication=0')->assertExitCode(2);
        $this->artisan('publications:index --publication=999999')->assertFailed();
        Queue::assertNothingPushed();
    }

    public function test_force_cannot_bypass_grants_categories_or_private_storage(): void
    {
        $paper = $this->publication();
        Queue::fake();
        Storage::disk('public')->put(self::PATH, 'legacy');
        $this->artisan('publications:index --force')->expectsOutputToContain('denied')->assertSuccessful();
        $this->grant($paper);
        $this->artisan('publications:index --force')->expectsOutputToContain('unavailable')->assertFailed();
        $paper->update(['word_file' => 'publications/word/../../sample.docx']);
        $this->artisan('publications:index --force')->assertFailed();
        Storage::disk('local')->put(self::PATH, 'private');
        $paper->update(['category' => 'private', 'word_file' => self::PATH]);
        $this->artisan('publications:index --force')->expectsOutputToContain('denied')->assertSuccessful();
        Queue::assertNothingPushed();
    }

    public function test_replacement_invalidates_immediately_and_an_old_job_cannot_restore_chunks(): void
    {
        $paper = $this->publication();
        $this->grant($paper);
        $this->writeDocument('Initial text.');
        $this->artisan('publications:index')->assertSuccessful();
        $old = $paper->chunks()->sole();
        $path = 'publications/word/updated.docx';
        $this->writeDocument('Updated text.', $path);
        Queue::fake([IndexPublicationDocument::class]);

        $paper->update(['word_file' => $path]);

        $this->assertModelMissing($old);
        Queue::assertPushed(IndexPublicationDocument::class, 1);
        $index = app(PublicationIndexService::class);
        (new IndexPublicationDocument($paper->id, 'word_file', $old->file_hash))->handle($index);
        $this->assertDatabaseCount('publication_chunks', 0);
        $job = Queue::pushed(IndexPublicationDocument::class)->first();
        $job->handle($index);
        $this->assertSame('Updated text.', $index->currentChunks($paper->id, 'word_file')->sole()->text);
        $paper->update(['word_file' => null]);
        $job->handle($index);
        $this->assertDatabaseCount('publication_chunks', 0);
    }

    public function test_external_file_and_permission_changes_are_checked_before_reading_stale_rows(): void
    {
        $paper = $this->publication();
        $this->grant($paper);
        $this->writeDocument('Old content');
        $this->artisan('publications:index')->assertSuccessful();
        $index = app(PublicationIndexService::class);
        $this->writeDocument('New content');
        $this->assertFalse($index->currentChunks($paper->id, 'word_file')->exists());
        $this->artisan('publications:index')->assertSuccessful();
        $this->assertSame('New content', $paper->chunks()->sole()->text);
        $pendingQuery = $index->currentChunks($paper->id, 'word_file');
        $paper->updateQuietly(['allow_ai_analysis' => false]);
        $this->assertFalse($pendingQuery->exists());
        $this->assertFalse($index->currentChunks($paper->id, 'word_file')->exists());
        $this->artisan('publications:index --dry-run')->expectsOutputToContain('would remove')->assertSuccessful();
        $this->assertDatabaseCount('publication_chunks', 1);
        $this->artisan('publications:index')->assertSuccessful();
        $this->assertDatabaseCount('publication_chunks', 0);
    }

    public function test_broken_and_deleted_files_cannot_leave_searchable_content(): void
    {
        $paper = $this->publication();
        $this->grant($paper);
        $this->writeDocument('Before');
        $this->artisan('publications:index')->assertSuccessful();
        Storage::disk('local')->put(self::PATH, 'broken file');
        $this->artisan('publications:index')->assertFailed();
        $this->assertDatabaseCount('publication_chunks', 0);

        $this->writeDocument('Recovered');
        $this->artisan('publications:index')->assertSuccessful();
        Storage::disk('local')->delete(self::PATH);
        $this->artisan('publications:index')->assertFailed();
        $this->assertDatabaseCount('publication_chunks', 0);
    }

    public function test_a_file_changed_during_extraction_is_not_committed(): void
    {
        $paper = $this->publication();
        $this->grant($paper);
        Storage::disk('local')->put(self::PATH, 'original');
        $this->mock(PublicationTextExtractor::class, function (MockInterface $mock): void {
            $mock->shouldReceive('extract')->once()->andReturnUsing(static function (): array {
                Storage::disk('local')->put(self::PATH, 'replaced');

                return ['status' => 'ok', 'text' => 'Obsolete content'];
            });
        });

        $this->artisan('publications:index')->assertSuccessful();
        $this->assertDatabaseCount('publication_chunks', 0);
    }

    public function test_revocation_during_extraction_blocks_the_final_write(): void
    {
        $paper = $this->publication();
        $this->grant($paper);
        Storage::disk('local')->put(self::PATH, 'unchanged file');
        $this->mock(PublicationTextExtractor::class, static function (MockInterface $mock) use ($paper): void {
            $mock->shouldReceive('extract')->once()->andReturnUsing(static function () use ($paper): array {
                $paper->update(['allow_ai_analysis' => false]);

                return ['status' => 'ok', 'text' => 'Revoked while parsing'];
            });
        });

        $this->artisan('publications:index')->assertSuccessful();

        $this->assertFalse($paper->refresh()->allow_ai_analysis);
        $this->assertDatabaseCount('publication_chunks', 0);
        $this->assertSame('unchanged file', Storage::disk('local')->get(self::PATH));
    }

    public function test_insert_failure_rolls_back_every_chunk_and_removes_the_old_version(): void
    {
        $paper = $this->publication();
        $this->grant($paper);
        $this->writeDocument('Old version');
        $this->artisan('publications:index')->assertSuccessful();
        config(['portfolio.publication_index.chunk_words' => 3, 'portfolio.publication_index.overlap_words' => 1]);
        $this->writeDocument('Secret one two three four five six');
        DB::statement("CREATE TRIGGER reject_chunk BEFORE INSERT ON publication_chunks
            WHEN NEW.chunk_index = 1 BEGIN SELECT RAISE(ABORT, 'test failure'); END");
        try {
            $this->artisan('publications:index')->doesntExpectOutputToContain('Secret')->assertFailed();
            $this->assertDatabaseCount('publication_chunks', 0);
        } finally {
            DB::statement('DROP TRIGGER reject_chunk');
        }
    }

    private function publication(): Publication
    {
        return Publication::create(['category' => 'book', 'title' => 'Test book', 'word_file' => self::PATH]);
    }

    /** Prepare previously approved records without dispatching jobs before the command under test. */
    private function grant(Publication ...$papers): void
    {
        foreach ($papers as $paper) {
            $paper->updateQuietly(['allow_ai_analysis' => true]);
        }
    }

    private function writeDocument(string $text, string $path = self::PATH): void
    {
        Storage::disk('local')->makeDirectory(dirname($path));
        $word = new PhpWord;
        $word->addSection()->addText($text);
        IOFactory::createWriter($word, 'Word2007')->save(Storage::disk('local')->path($path));
    }
}
