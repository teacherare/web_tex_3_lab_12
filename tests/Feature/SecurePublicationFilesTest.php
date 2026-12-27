<?php

namespace Tests\Feature;

use App\Models\Publication;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\TestCase;

class SecurePublicationFilesTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const DATA = ['title' => 'Publication', 'category' => 'book'];

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Storage::fake('local');
    }

    public function test_dry_run_and_repeated_moves_preserve_paths_contents_and_unrelated_public_files(): void
    {
        $paths = [
            'pdf_file' => 'publications/pdf/article.pdf',
            'word_file' => 'publications/word/paper.docx',
            'translation_file' => 'publications/translations/tarjima.doc',
        ];
        $publication = Publication::create(self::DATA + $paths);
        $original = $publication->refresh()->getAttributes();
        $public = Storage::disk('public');
        $local = Storage::disk('local');
        foreach ($paths as $field => $path) {
            $public->put($path, $field."\0data");
        }
        $public->put('covers/book.jpg', 'cover');
        $public->put('publications/pdf/unreferenced.pdf', 'other');

        $this->artisan('publications:secure-files --dry-run')
            ->expectsOutputToContain('Would move')->assertSuccessful();
        $public->assertExists(array_values($paths));
        $this->assertSame([], $local->allFiles());

        $this->artisan('publications:secure-files')->expectsOutput('Checked: 3. Failed: 0.')->assertSuccessful();
        $this->artisan('publications:secure-files')->expectsOutputToContain('Already private')->assertSuccessful();
        foreach ($paths as $field => $path) {
            $public->assertMissing($path);
            $this->assertSame($field."\0data", $local->get($path));
        }
        $this->assertSame($original, $publication->refresh()->getAttributes());
        $public->assertExists(['covers/book.jpg', 'publications/pdf/unreferenced.pdf']);
    }

    public function test_only_identical_duplicates_are_removed_and_conflicts_are_never_overwritten(): void
    {
        $conflict = 'publications/pdf/conflict.pdf';
        $duplicate = 'publications/word/duplicate.doc';
        Publication::create(self::DATA + ['pdf_file' => $conflict, 'word_file' => $duplicate]);
        $public = Storage::disk('public');
        $local = Storage::disk('local');
        $public->put($conflict, 'abcdef');
        $local->put($conflict, 'fedcba');
        $public->put($duplicate, 'verified');
        $local->put($duplicate, 'verified');

        $this->artisan('publications:secure-files --dry-run')
            ->expectsOutputToContain('Conflict')->expectsOutputToContain('Would remove verified public duplicate')
            ->assertFailed();
        $public->assertExists($duplicate);
        $this->artisan('publications:secure-files')->expectsOutput('Checked: 2. Failed: 1.')->assertFailed();

        $this->assertSame('abcdef', $public->get($conflict));
        $this->assertSame('fedcba', $local->get($conflict));
        $public->assertMissing($duplicate);
        $this->assertSame('verified', $local->get($duplicate));
    }

    public function test_failed_post_copy_verification_preserves_the_public_source(): void
    {
        $path = 'publications/pdf/paper.pdf';
        Publication::create(self::DATA + ['pdf_file' => $path]);
        Storage::disk('public')->put($path, 'original');

        $local = Storage::disk('local');
        $disk = Mockery::mock(FilesystemAdapter::class, [
            $local->getDriver(), $local->getAdapter(), $local->getConfig(),
        ])->makePartial();
        $disk->shouldReceive('checksum')->once()->with($path, ['checksum_algo' => 'sha256'])
            ->andReturn(hash('sha256', 'corrupt'));
        Storage::set('local', $disk);

        $this->artisan('publications:secure-files')->expectsOutputToContain('Verification failed')->assertFailed();
        $this->assertSame('original', Storage::disk('public')->get($path));
    }

    public function test_a_blocked_destination_does_not_remove_the_public_file(): void
    {
        $path = 'publications/pdf/paper.pdf';
        Publication::create(self::DATA + ['pdf_file' => $path]);
        Storage::disk('public')->put($path, 'original');
        Storage::disk('local')->makeDirectory($path);

        $this->artisan('publications:secure-files --dry-run')->expectsOutputToContain('blocked')->assertFailed();
        $this->artisan('publications:secure-files')->assertFailed();
        $this->assertSame('original', Storage::disk('public')->get($path));
        $this->assertTrue(Storage::disk('local')->directoryExists($path));
    }

    public function test_invalid_missing_or_empty_files_are_reported_and_preserved(): void
    {
        $empty = 'publications/pdf/empty.pdf';
        Publication::create(self::DATA + [
            'word_file' => 'publications/word/missing.doc',
            'translation_file' => 'publications/translations/../../other.pdf',
            'pdf_file' => $empty,
        ]);
        Storage::disk('public')->put($empty, '');
        Storage::disk('public')->put('other.pdf', 'other');

        $this->artisan('publications:secure-files')
            ->expectsOutputToContain('empty or unreadable')
            ->expectsOutputToContain('Missing on both disks')
            ->expectsOutputToContain('Invalid document path')
            ->expectsOutput('Checked: 3. Failed: 3.')->assertFailed();

        Storage::disk('public')->assertExists([$empty, 'other.pdf']);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }
}
