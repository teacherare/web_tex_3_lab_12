<?php

namespace App\Services;

use App\Models\Publication;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

class PublicationFileService
{
    public const DIRECTORIES = [
        'pdf_file' => 'publications/pdf',
        'word_file' => 'publications/word',
        'translation_file' => 'publications/translations',
    ];

    public const FORMATS = [
        'pdf_file' => ['pdf'],
        'word_file' => ['doc', 'docx'],
        'translation_file' => ['pdf', 'doc', 'docx'],
    ];

    public function withoutDocumentLinks(?string $text): string
    {
        return trim(preg_replace_callback('~\S+~u', static function (array $match): string {
            $token = str_replace('\\', '/', rawurldecode($match[0]));

            return preg_match('~\bpublications/(?:pdf/|word/|translations/|\d+/files/)~i', $token)
                ? '' : $match[0];
        }, $text ?? '') ?? '');
    }

    public function validPath(string $field, string $path): bool
    {
        $directory = self::DIRECTORIES[$field] ?? null;

        if ($directory === null || ! str_starts_with($path, $directory.'/')
            || ! preg_match('~\A[^./\\\\:\x00-\x1f][^/\\\\:\x00-\x1f]*\z~u', substr($path, strlen($directory) + 1))
            || ! in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), self::FORMATS[$field], true)) {
            return false;
        }

        foreach (['local', 'public'] as $disk) {
            $storage = Storage::disk($disk);
            foreach (['publications', $directory, $path] as $part) {
                if (is_link($storage->path($part))) {
                    return false;
                }
            }
        }

        return true;
    }

    public function diskFor(string $field, string $path): ?FilesystemAdapter
    {
        if (! $this->validPath($field, $path)) {
            return null;
        }

        $local = Storage::disk('local');
        $public = Storage::disk('public');

        if ($local->fileExists($path)) {
            if ($public->fileExists($path) && $this->checksum($public, $path) !== $this->checksum($local, $path)) {
                return null;
            }

            return $local;
        }

        return $public->fileExists($path) ? $public : null;
    }

    /** @param  array<string, string>  $paths */
    public function deleteUnreferenced(array $paths): void
    {
        foreach ($paths as $field => $path) {
            try {
                if (! $this->validPath($field, $path) || Publication::where($field, $path)->exists()) {
                    continue;
                }

                $disk = $this->diskFor($field, $path);
                if ($disk === null) {
                    continue;
                }

                $public = Storage::disk('public');
                if ($disk !== $public && $public->fileExists($path) && ! $public->delete($path)) {
                    throw new RuntimeException('Could not remove the legacy publication file.');
                }

                if (! $disk->delete($path)) {
                    throw new RuntimeException('Could not remove the publication file.');
                }
            } catch (Throwable $exception) {
                report($exception);
            }
        }
    }

    public function secure(string $field, string $path, bool $dryRun): string
    {
        if (! $this->validPath($field, $path)) {
            throw new RuntimeException('Invalid document path.');
        }

        $public = Storage::disk('public');
        $local = Storage::disk('local');

        if (! $public->fileExists($path)) {
            if (! $local->fileExists($path)) {
                throw new RuntimeException('Missing on both disks.');
            }

            $this->checksum($local, $path);

            return 'Already private';
        }

        $sourceHash = $this->checksum($public, $path);
        $exists = $local->fileExists($path);

        if ($local->directoryExists($path) || $local->fileExists(dirname($path))) {
            throw new RuntimeException('Conflict: the private destination is blocked.');
        }

        if ($exists) {
            if (realpath($public->path($path)) === realpath($local->path($path))) {
                throw new RuntimeException('The public and private paths must be different.');
            }

            if ($this->checksum($local, $path) !== $sourceHash) {
                throw new RuntimeException('Conflict: the existing private file differs.');
            }
        }

        if ($dryRun) {
            return $exists ? 'Would remove verified public duplicate' : 'Would move';
        }

        if (! $exists) {
            $this->copyExclusively($public, $local, $path);
        }

        clearstatcache(true);
        if (! $this->validPath($field, $path)
            || ! $local->fileExists($path) || ! $public->fileExists($path)
            || realpath($public->path($path)) === realpath($local->path($path))
            || $this->checksum($local, $path) !== $sourceHash
            || $this->checksum($public, $path) !== $sourceHash) {
            throw new RuntimeException('Verification failed. Public file retained.');
        }

        if (! $public->delete($path)) {
            throw new RuntimeException('Verified private copy exists but public file removal failed.');
        }

        return $exists ? 'Removed verified public duplicate' : 'Moved';
    }

    private function checksum(FilesystemAdapter $disk, string $path): string
    {
        $hash = $disk->checksum($path, ['checksum_algo' => 'sha256']);
        if (! is_string($hash) || $hash === '' || $disk->size($path) <= 0) {
            throw new RuntimeException('Document is empty or unreadable.');
        }

        return $hash;
    }

    private function copyExclusively(FilesystemAdapter $source, FilesystemAdapter $target, string $path): void
    {
        if (! $target->makeDirectory(dirname($path))) {
            throw new RuntimeException('Private directory unavailable.');
        }

        $input = $source->readStream($path);
        if (! is_resource($input)) {
            throw new RuntimeException('Could not read public file.');
        }

        $output = null;
        $complete = false;
        try {
            $output = @fopen($target->path($path), 'xb');
            if ($output === false) {
                throw new RuntimeException('Could not exclusively create the private file.');
            }

            if (! $target->setVisibility($path, 'private')
                || stream_copy_to_stream($input, $output) !== $source->size($path) || ! fflush($output)) {
                throw new RuntimeException('Incomplete copy. Public file retained.');
            }
            $complete = true;
        } finally {
            fclose($input);
            if (is_resource($output)) {
                fclose($output);
                if (! $complete) {
                    $target->delete($path);
                }
            }
        }
    }
}
