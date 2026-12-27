<?php

namespace App\Models;

use App\Services\PublicationFileService;
use App\Services\PublicationIndexService;
use App\Traits\HasTranslations;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Hidden(['pdf_file', 'word_file', 'translation_file', 'allow_ai_analysis', 'chunks'])]
class Publication extends Model
{
    use HasTranslations;

    protected $attributes = ['allow_ai_analysis' => false];

    /** @var array<string, array{0: list<string>, 1: bool|null}> Public tab categories and optional Scopus filter. */
    public const PUBLIC_TABS = [
        'scopus_j' => [['international_journal', 'national_journal'], true],
        'scopus_k' => [['international_conference', 'national_conference'], true],
        'xalqaro_j' => [['international_journal'], false],
        'respublika_j' => [['national_journal'], false],
        'xalqaro_k' => [['international_conference'], false],
        'respublika_k' => [['national_conference'], false],
        'dgu' => [['software_license'], null],
        'qullanma' => [['handbook', 'monograph', 'book'], null],
        'monograph' => [['monograph'], null],
        'book_chapter' => [['book_chapter'], null],
        'other' => [['other'], null],
    ];

    public function chunks(): HasMany
    {
        return $this->hasMany(PublicationChunk::class);
    }

    protected static function booted(): void
    {
        static::saved(static function (Publication $publication): void {
            if ($publication->isDirty('allow_ai_analysis') && ! $publication->allow_ai_analysis) {
                $publication->chunks()->delete();
                $publication->unsetRelation('chunks');

                return;
            }

            $accessChanged = $publication->isDirty(['category', 'allow_ai_analysis']);
            $fields = [];
            foreach (array_keys(PublicationFileService::DIRECTORIES) as $field) {
                if ($publication->isDirty($field) || ($accessChanged && $publication->{$field})) {
                    $fields[] = $field;
                }
            }

            if ($fields !== []) {
                $publication->getConnection()->afterCommit(static function () use ($publication, $fields): void {
                    $current = $publication->fresh();
                    if ($current === null) {
                        return;
                    }
                    $index = app(PublicationIndexService::class);
                    foreach ($fields as $field) {
                        $index->schedule($current, $field);
                    }
                });
            }
        });
    }

    protected function casts(): array
    {
        return ['translations' => 'array', 'allow_ai_analysis' => 'boolean'];
    }

    protected $fillable = [
        'allow_ai_analysis',
        'translations',
        'category',
        'title',
        'abstract',
        'authors',
        'source',
        'year',
        'academic_year',
        'pages',
        'doi',
        'language',
        'pdf_file',
        'word_file',
        'translation_file',
        'indexed_database',
        'citation',
        'citation_format',
    ];

    #[Scope]
    protected function search(Builder $query, string $term, bool $includeAuthors = true): void
    {
        if ($term !== '') {
            $pattern = '%'.$term.'%';
            $query->where(function (Builder $query) use ($pattern, $includeAuthors): void {
                $query->where('title', 'like', $pattern)
                    ->orWhere('source', 'like', $pattern)
                    ->orWhere('translations->uz->title', 'like', $pattern);

                if ($includeAuthors) {
                    $query->orWhere('authors', 'like', $pattern);
                }
            });
        }
    }
}
