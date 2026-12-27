<?php

namespace Tests\Feature\Services;

use App\Models\Publication;
use App\Models\PublicationChunk;
use App\Services\PublicationContentSearchService;
use App\Services\PublicationIndexService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpWord\IOFactory;
use PhpOffice\PhpWord\PhpWord;
use Tests\TestCase;

class PublicationIndexMySqlTest extends TestCase
{
    public function test_fulltext_finds_only_committed_private_chunks_on_an_empty_test_database(): void
    {
        $port = getenv('PUBLICATION_TEST_MYSQL_PORT');
        if (! $port) {
            $this->markTestSkipped('Set PUBLICATION_TEST_MYSQL_PORT to run the isolated MySQL test.');
        }
        $this->assertTrue(app()->environment('testing'));
        $this->assertNotFalse(filter_var($port, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]));
        $database = 'publication_index_test';
        config([
            'database.connections.'.$database => [
                'driver' => 'mysql', 'host' => '127.0.0.1', 'port' => (int) $port,
                'database' => $database, 'username' => $database,
                'password' => getenv('PUBLICATION_TEST_MYSQL_PASSWORD') ?: '',
                'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci',
            ],
            'queue.default' => 'sync',
        ]);
        $original = DB::getDefaultConnection();
        DB::setDefaultConnection($database);
        Storage::fake('local');
        Storage::fake('public');
        $created = [];

        try {
            $this->assertSame([], Schema::connection($database)->getTableListing(), 'Use an empty publication_index_test database.');
            foreach ([
                '2026_11_10_111047_create_publications_table.php',
                '2026_12_25_152715_create_publication_chunks_table.php',
            ] as $file) {
                $migration = require database_path('migrations/'.$file);
                $migration->up();
                $created[] = $migration;
            }
            $this->assertTrue(Schema::hasIndex('publication_chunks', ['text'], 'fulltext'));

            $path = 'publications/word/mysql.docx';
            $id = DB::table('publications')->insertGetId(['title' => 'MySQL test', 'category' => 'book', 'word_file' => $path]);
            $permission = require database_path('migrations/2026_12_25_162157_add_allow_ai_analysis_to_publications_table.php');
            $permission->up();
            $created[] = $permission;
            $paper = Publication::findOrFail($id);
            $this->assertFalse($paper->allow_ai_analysis);
            $this->assertSame('MySQL test', $paper->title);
            $this->assertSame($path, $paper->word_file);
            Storage::disk('local')->makeDirectory(dirname($path));
            $word = new PhpWord;
            $word->addSection()->addText('Algebraic topology. Ilmiy tadqiqot.');
            IOFactory::createWriter($word, 'Word2007')->save(Storage::disk('local')->path($path));

            $this->artisan('publications:index --force --publication='.$paper->id)->expectsOutputToContain('denied')->assertSuccessful();
            $this->assertDatabaseCount('publication_chunks', 0);
            $paper->update(['allow_ai_analysis' => true]);
            $index = app(PublicationIndexService::class);
            $this->assertSame(1, $index->currentChunks($paper->id, 'word_file')->whereFullText('text', 'topology')->count());
            $this->assertSame(0, $index->currentChunks($paper->id, 'word_file')->whereFullText('text', 'geometry')->count());
            $hash = $paper->chunks()->sole()->file_hash;
            PublicationChunk::factory()->for($paper)->create([
                'chunk_index' => 1, 'file_hash' => $hash,
                'text' => 'Topology topology algebraic methods. AI and ML support classification. Separate context follows.',
            ]);
            $search = app(PublicationContentSearchService::class);
            $ranked = $search->search($paper->id, 'topology algebraic');
            $this->assertSame('ok', $ranked['status']);
            $this->assertStringStartsWith('Topology topology', $ranked['excerpts'][0]);
            $this->assertSame('AI and ML support classification.', $search->search($paper->id, 'AI ML')['excerpts'][0]);
            $paper->update(['allow_ai_analysis' => false]);
            $this->assertSame('denied', $search->search($paper->id, 'topology')['status']);
            $this->assertDatabaseCount('publication_chunks', 0);
            Storage::disk('local')->assertExists($path);
            $paper->update(['allow_ai_analysis' => true]);
            $this->assertDatabaseCount('publication_chunks', 1);
            $paper->delete();
            $this->assertDatabaseCount('publication_chunks', 0);
        } finally {
            foreach (array_reverse($created) as $migration) {
                $migration->down();
            }
            DB::disconnect($database);
            DB::setDefaultConnection($original);
        }
    }
}
