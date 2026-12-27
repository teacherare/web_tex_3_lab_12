<?php

namespace App\Services;

use App\Jobs\IndexPublicationDocument;
use App\Models\Publication;
use App\Models\PublicationChunk;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use RuntimeException;
use SensitiveParameter;
use Throwable;

class PublicationIndexService
{
    public function __construct(
        private readonly PublicationFileService $files,
        private readonly PublicationTextExtractor $extractor,
        private readonly PublicPortfolioService $portfolio,
        private readonly ChatbotPerformance $performance,
    ) {}

    public function schedule(Publication $publication, string $field, bool $force = false, bool $dryRun = false): string
    {
        if (! isset(PublicationFileService::DIRECTORIES[$field]) || ! $publication->exists) {
            return 'denied';
        }

        $chunks = $publication->chunks()->where('document_type', $field);
        $previous = (clone $chunks)->value('file_hash');
        $path = $publication->getAttribute($field);
        $allowed = $this->allowsAnalysis($publication);
        $hash = $allowed && $path ? $this->checksum($field, $path) : null;

        if ($hash !== null && ! $force && $previous === $hash) {
            return 'unchanged';
        }

        if (! $dryRun && $previous !== null) {
            $chunks->where('file_hash', $previous)->delete();
        }

        if ($hash === null) {
            if ($allowed && $path) {
                return 'unavailable';
            }

            return $previous !== null ? ($dryRun ? 'would remove' : 'removed') : 'denied';
        }

        if ($dryRun) {
            return 'would queue';
        }

        try {
            IndexPublicationDocument::dispatch($publication->id, $field, $hash)->afterCommit();
        } catch (Throwable) {
            return 'failed';
        }

        return 'queued';
    }

    public function index(int $publicationId, string $field, string $fileHash): void
    {
        $publication = Publication::find($publicationId);
        if (! $publication || $this->currentHash($publication, $field) !== $fileHash
            || $publication->chunks()->where('document_type', $field)->where('file_hash', $fileHash)->exists()) {
            return;
        }

        try {
            $result = $this->extractor->extract($publication, $field);
            if ($result['status'] !== 'ok' || ! is_string($result['text'])) {
                throw new RuntimeException;
            }

            $parts = $this->split($this->redact($result['text']));
            if ($parts === []) {
                throw new RuntimeException;
            }

            DB::transaction(function () use ($publicationId, $field, $fileHash, $parts): void {
                $current = Publication::query()->lockForUpdate()->find($publicationId);
                if (! $current || $this->currentHash($current, $field) !== $fileHash) {
                    return;
                }

                $current->chunks()->where('document_type', $field)->delete();
                $this->insertChunks($publicationId, $field, $fileHash, $parts);
            });
        } catch (Throwable) {
            throw new RuntimeException('Publication indexing failed.');
        }
    }

    /** @return Builder<PublicationChunk> */
    public function currentChunks(int $publicationId, string $field, ?Publication $publication = null): Builder
    {
        $publication ??= Publication::find($publicationId);
        $hash = $publication?->id === $publicationId ? $this->currentHash($publication, $field) : null;

        $chunks = PublicationChunk::query()
            ->where('publication_id', $publicationId)
            ->where('document_type', $field);

        if ($hash === null) {
            return $chunks->whereRaw('1 = 0');
        }

        return $chunks
            ->where('file_hash', $hash)
            ->whereHas('publication', fn (Builder $query): Builder => $query
                ->where('allow_ai_analysis', true)
                ->whereIn('category', $this->portfolio->publicationCategories())
                ->where($field, $publication?->getAttribute($field)));
    }

    /** @return list<string> */
    public function split(#[SensitiveParameter] string $text): array
    {
        $size = (int) config('portfolio.publication_index.chunk_words');
        $overlap = (int) config('portfolio.publication_index.overlap_words');
        if ($size < 1 || $size > 2000 || $overlap < 0 || $overlap > intdiv($size, 2)) {
            throw new InvalidArgumentException('Invalid publication chunk size or overlap.');
        }

        $text = trim(preg_replace('/\h+/u', ' ', $text));
        $parts = [];
        $offset = 0;
        $length = strlen($text);
        $minimum = max($overlap + 1, (int) ceil($size * 0.85));

        while ($offset < $length) {
            $start = $offset;
            $positions = [];
            $paragraph = $sentence = null;
            while (count($positions) < $size && preg_match('/\S+\s*/', $text, $match, 0, $offset)) {
                $positions[] = $offset;
                $offset += strlen($match[0]);
                $count = count($positions);
                if ($count >= $minimum) {
                    if (str_contains($match[0], "\n")) {
                        $paragraph = $count;
                    } elseif (preg_match('/[.!?…][»”"\')]*\s*$/u', $match[0])) {
                        $sentence = $count;
                    }
                }
            }

            if ($positions === []) {
                break;
            }

            $last = $offset === $length;
            $end = $last ? count($positions) : ($paragraph ?? $sentence ?? count($positions));
            $parts[] = trim(substr($text, $start, ($positions[$end] ?? $offset) - $start));
            if ($last) {
                break;
            }

            $offset = $positions[$end - $overlap] ?? $offset;
        }

        return $parts;
    }

    public function allowsAnalysis(Publication $publication): bool
    {
        return $publication->allow_ai_analysis === true
            && in_array($publication->category, $this->portfolio->publicationCategories(), true);
    }

    private function currentHash(Publication $publication, string $field): ?string
    {
        if (! isset(PublicationFileService::DIRECTORIES[$field]) || ! $this->allowsAnalysis($publication)) {
            return null;
        }

        $path = $publication->getAttribute($field);

        return $path ? $this->checksum($field, $path) : null;
    }

    private function checksum(string $field, string $path): ?string
    {
        try {
            clearstatcache(true);
            $disk = Storage::disk('local');
            if (! $this->files->validPath($field, $path) || ! $disk->fileExists($path)) {
                return null;
            }
            $size = $disk->size($path);
            if ($size < 1 || $size > PublicationTextExtractor::MAX_FILE_BYTES) {
                return null;
            }

            $hash = $this->performance->measure(
                'sha256_checks', 'sha256_ms',
                fn (): string => $disk->checksum($path, ['checksum_algo' => 'sha256']),
            );

            return is_string($hash) && strlen($hash) === 64 ? $hash : null;
        } catch (Throwable) {
            return null;
        }
    }

    public function redact(#[SensitiveParameter] string $text): string
    {
        $text = strip_tags(html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $text = preg_replace('/\p{Cf}/u', '', $text);
        $text = preg_replace_callback('~\S+~u', static function (array $match): string {
            $token = str_replace('\\', '/', rawurldecode($match[0]));

            return preg_match('~@|://|www\.|(?:storage|publications|private|admin)/|(?:^|[(:=])[/]|[a-z]:/|\.(?:pdf|docx?|zip|xlsx?|txt|env)\b|[a-f0-9]{64}|\b(?:word_file|translation_file|pdf_file|file_hash|chunk_index|document_type|allow_ai_analysis)\b~i', $token)
                ? '[...]' : $match[0];
        }, $text);

        return preg_replace('~(?<!\d)\+?\d(?:[ ().-]?\d){8,14}(?!\d)~u', '[...]', $text);
    }

    /**
     * Bind private text directly so Laravel query listeners and query logs never receive it.
     *
     * @param  list<string>  $parts
     */
    private function insertChunks(int $id, string $field, string $hash, #[SensitiveParameter] array $parts): void
    {
        $connection = DB::connection();
        $table = $connection->getQueryGrammar()->wrapTable('publication_chunks');
        $statement = $connection->getPdo()->prepare(
            "INSERT INTO {$table} (publication_id, document_type, chunk_index, text, file_hash, created_at, updated_at)
            VALUES (?, ?, ?, ?, ?, ?, ?)"
        );
        $now = now()->toDateTimeString();
        foreach ($parts as $position => $part) {
            if (! $statement->execute([$id, $field, $position, $part, $hash, $now, $now])) {
                throw new RuntimeException('Could not write publication chunk.');
            }
        }
    }
}
