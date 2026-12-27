<?php

namespace App\Console\Commands;

use App\Models\Publication;
use App\Services\PublicationFileService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

#[Signature('publications:secure-files {--dry-run : Inspect the files without copying or deleting them}')]
#[Description('Move referenced publication documents to the private local disk after integrity checks')]
class SecurePublicationFiles extends Command
{
    public function handle(PublicationFileService $files): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $fields = array_keys(PublicationFileService::DIRECTORIES);
        $checked = 0;
        $failed = 0;

        if ($dryRun) {
            $this->info('Dry run: no files will be changed.');
        }

        $publications = Publication::query()->select(['id', ...$fields])->lazyById();
        foreach ($publications as $publication) {
            foreach ($fields as $field) {
                $path = $publication->{$field};
                if ($path === null || $path === '') {
                    continue;
                }

                $checked++;
                $label = "Publication #{$publication->id} {$field}";
                try {
                    $this->line($label.': '.$files->secure($field, $path, $dryRun));
                } catch (Throwable $exception) {
                    $failed++;
                    $this->error($label.': '.$exception->getMessage());
                }
            }
        }

        $this->info("Checked: {$checked}. Failed: {$failed}.");

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
