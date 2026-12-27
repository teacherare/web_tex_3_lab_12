<?php

namespace App\Console\Commands;

use App\Models\Publication;
use App\Services\PublicationFileService;
use App\Services\PublicationIndexService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

#[Signature('publications:index
    {--dry-run : Inspect checksums without changing the index or dispatching jobs}
    {--publication= : Only process this publication ID}
    {--force : Rebuild permitted documents even when the checksum is unchanged}')]
#[Description('Index documents of public publications with AI analysis enabled and remove obsolete chunks')]
class IndexPublications extends Command
{
    public function handle(PublicationIndexService $index): int
    {
        $id = $this->option('publication');
        $dryRun = (bool) $this->option('dry-run');
        $force = (bool) $this->option('force');
        $fields = array_keys(PublicationFileService::DIRECTORIES);
        $query = Publication::query()->select(['id', 'category', 'allow_ai_analysis', ...$fields]);

        if ($id !== null || $this->input->hasParameterOption('--publication')) {
            if (! filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])) {
                $this->error('Provide a positive publication ID.');

                return self::INVALID;
            }
            $query->whereKey((int) $id);
        }

        $count = $failed = 0;
        foreach ($query->lazyById(100) as $publication) {
            $count++;
            foreach ($fields as $field) {
                try {
                    $status = $index->schedule($publication, $field, $force, $dryRun);
                } catch (Throwable) {
                    $status = 'failed';
                }
                if ($status === 'denied' && ! $publication->{$field}) {
                    continue;
                }
                $this->line("Publication #{$publication->id} {$field}: {$status}");
                if (in_array($status, ['unavailable', 'failed'], true)) {
                    $failed++;
                }
            }
        }

        if ($id !== null && $count === 0) {
            $this->error('Publication not found.');

            return self::FAILURE;
        }

        $this->info("Publications: {$count}. Errors: {$failed}.");

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
