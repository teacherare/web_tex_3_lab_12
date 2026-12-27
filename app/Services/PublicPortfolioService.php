<?php

namespace App\Services;

use App\Models\Education;
use App\Models\Experience;
use App\Models\OnlineBook;
use App\Models\Other;
use App\Models\Profile;
use App\Models\Publication;
use App\Models\ScientificMetric;
use App\Models\Student;
use App\Models\Teaching;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class PublicPortfolioService
{
    public const MAX_RESULTS = 10;

    public const ACTIVITY_CATEGORIES = ['main', 'additional'];

    public const ACHIEVEMENT_CATEGORIES = ['achievement', 'interest'];

    public function __construct(
        private readonly PortfolioStatisticsService $statistics,
        private readonly PublicPageLinkService $pages,
    ) {}

    /** @return array{position: ?string, short_intro: ?string}|null */
    public function getPublicProfile(): ?array
    {
        return $this->records(Profile::query()->whereKey(1), [], ['position', 'short_intro'], 1)[0] ?? null;
    }

    /** @return list<array{level: ?string, institution: ?string, speciality: ?string, start_year: int, end_year: ?int, description: ?string}> */
    public function getEducation(int $limit = self::MAX_RESULTS): array
    {
        return $this->records(
            Education::query()->orderBy('start_year')->orderBy('id'),
            ['level', 'start_year', 'end_year'],
            ['institution', 'speciality', 'description'],
            $limit,
        );
    }

    /** @return list<array{category: string, organization: ?string, position: ?string, start_date: ?string, end_date: ?string, is_current: bool, description: ?string}> */
    public function getExperience(?string $category = null, int $limit = self::MAX_RESULTS): array
    {
        $query = Experience::query()->whereIn('category', self::ACTIVITY_CATEGORIES);
        if ($category !== null) {
            $query->where('category', $category);
        }

        return $this->records(
            $query->orderByDesc('start_date')->orderByDesc('id'),
            ['category', 'start_date', 'end_date', 'is_current'],
            ['organization', 'position', 'description'],
            $limit,
        );
    }

    /** @return list<string> */
    public function publicationCategories(): array
    {
        $categories = array_merge(...array_column(Publication::PUBLIC_TABS, 0));

        return array_values(array_unique($categories));
    }

    /** @return list<array{id: int, category: string, title: ?string, source: ?string, year: ?int, pages: ?string, indexed_database: ?string, abstract: ?string}> */
    public function searchPublications(
        string $term = '',
        ?int $year = null,
        ?string $tab = null,
        ?string $indexedDatabase = null,
        int $limit = self::MAX_RESULTS,
        ?string $category = null,
    ): array {
        $term = trim($term);
        if (! $this->validSearch($term) || ($year !== null && ($year < 1901 || $year > 2155))) {
            return [];
        }

        $query = $this->publications($tab);
        if ($category !== null) {
            $query->where('category', $category);
        }
        if ($year !== null) {
            $query->where('year', $year);
        }
        if ($indexedDatabase !== null) {
            $index = trim($indexedDatabase);
            if ($index === '' || ! $this->validSearch($index)) {
                return [];
            }
            $query->whereLike('indexed_database', '%'.$index.'%');
        }

        return $this->records(
            $query->search($term, false)->orderByDesc('year')->orderByDesc('id'),
            ['id', 'category', 'source', 'year', 'pages', 'indexed_database'],
            ['title', 'abstract'],
            $limit,
        );
    }

    /** @return array{total: int, scopus: int, by_year: array<int, int>, by_category: array<string, int>, by_indexed_database: array<string, int>} */
    public function getPublicationStatistics(?string $tab = null): array
    {
        $query = $this->publications($tab);

        return [
            'total' => (clone $query)->count(),
            'scopus' => (clone $query)->whereLike('indexed_database', '%Scopus%')->count(),
            'by_year' => $this->countsBy(clone $query, 'year'),
            'by_category' => $this->countsBy(clone $query, 'category'),
            'by_indexed_database' => $this->countsBy(clone $query, 'indexed_database'),
        ];
    }

    /** @return list<array{category: string, subject_name: ?string, short_description: ?string}> */
    public function searchTeachings(string $term = '', ?string $category = null, int $limit = self::MAX_RESULTS): array
    {
        $query = Teaching::query()->whereIn('category', self::ACTIVITY_CATEGORIES);
        if ($category !== null) {
            $query->where('category', $category);
        }

        return $this->records(
            $query->orderBy('subject_name')->orderBy('id'),
            ['category'],
            ['subject_name', 'short_description'],
            $limit,
            $term,
        );
    }

    /** @return array{total: int, by_category: array{bachelor: int, master: int, other: int}} */
    public function getStudentStatistics(): array
    {
        $categories = ['bachelor' => 0, 'master' => 0, 'other' => 0];
        $query = Student::query()->where('status', 'approved')
            ->whereIn('category', array_keys($categories))
            ->where(function (Builder $students): void {
                $students->whereNull('user_id')
                    ->orWhereHas('user', function (Builder $users): void {
                        $users->where('is_active', true)->whereNotNull('email_verified_at');
                    });
            });
        $counts = array_replace($categories, $this->countsBy($query, 'category'));

        return ['total' => array_sum($counts), 'by_category' => $counts];
    }

    /** @return list<array{category: string, event_date: ?string, title: ?string, description: ?string}> */
    public function getPublicAchievements(?string $category = null, int $limit = self::MAX_RESULTS): array
    {
        $query = Other::query()->whereIn('category', self::ACHIEVEMENT_CATEGORIES);
        if ($category !== null) {
            $query->where('category', $category);
        }

        return $this->records(
            $query->orderByDesc('event_date')->orderByDesc('id'),
            ['category', 'event_date'],
            ['title', 'description'],
            $limit,
        );
    }

    /** @return list<array{platform: string, documents_count: ?int, citations_count: ?int, h_index: ?int, i10_index: ?int, yearly_citations: list<array{year: int, citations_count: int}>, last_successful_at: ?string}> */
    public function getScientificMetrics(?string $platform = null): array
    {
        $query = ScientificMetric::query()->where('is_active', true)
            ->whereIn('platform', ScientificMetric::PLATFORMS)->whereNotNull('profile_url');
        if ($platform !== null) {
            $query->where('platform', $platform);
        }

        $metrics = $query->get([
            'platform', 'profile_url', 'verified_profile_identifier', 'documents_count',
            'citations_count', 'h_index', 'i10_index', 'yearly_citations', 'last_successful_at',
        ])->keyBy('platform');

        $results = [];
        foreach (ScientificMetric::PLATFORMS as $name) {
            $metric = $metrics->get($name);
            if (! $metric) {
                continue;
            }

            $identifier = ScientificMetric::profileIdentifier($name, $metric->profile_url);
            if ($identifier === null || $identifier !== $metric->verified_profile_identifier) {
                continue;
            }

            $citations = [];
            $yearly = $metric->yearly_citations;
            foreach (is_array($yearly) ? $yearly : [] as $entry) {
                if (is_array($entry) && is_int($entry['year'] ?? null)
                    && $entry['year'] >= 1901 && $entry['year'] <= 2155
                    && is_int($entry['citations_count'] ?? null) && $entry['citations_count'] >= 0) {
                    $citations[$entry['year']] = ['year' => $entry['year'], 'citations_count' => $entry['citations_count']];
                }
            }
            ksort($citations);

            $results[] = [
                'platform' => $name,
                'documents_count' => $metric->documents_count,
                'citations_count' => $metric->citations_count,
                'h_index' => $metric->h_index,
                'i10_index' => $metric->i10_index,
                'yearly_citations' => array_values($citations),
                'last_successful_at' => $metric->last_successful_at?->toDateString(),
            ];
        }

        return $results;
    }

    /** @return list<array{title: ?string, store_name: ?string, description: ?string}> */
    public function searchOnlineBooks(string $term = '', int $limit = self::MAX_RESULTS): array
    {
        return $this->records(
            OnlineBook::query()->where('is_active', true)->orderBy('sort_order')->orderByDesc('id'),
            ['title', 'store_name'],
            ['description'],
            $limit,
            $term,
        );
    }

    /** @return array{last_update_date: ?string, message_count: int, site_launch_date: ?string, total_views: int, online_users: int} */
    public function getPublicStatistics(): array
    {
        return $this->statistics->getPublicCounters();
    }

    /** @return array<string, string> */
    public function getPublicPageLinks(): array
    {
        return $this->pages->links();
    }

    /** @return Builder<Publication> */
    private function publications(?string $tab): Builder
    {
        if ($tab === null) {
            $categories = $this->publicationCategories();
            $scopus = null;
        } else {
            [$categories, $scopus] = Publication::PUBLIC_TABS[$tab] ?? [[], null];
        }

        $query = Publication::query()->whereIn('category', $categories);
        if ($scopus === true) {
            $query->whereLike('indexed_database', '%Scopus%');
        } elseif ($scopus === false) {
            $query->where(function (Builder $query): void {
                $query->whereNull('indexed_database')->orWhereNotLike('indexed_database', '%Scopus%');
            });
        }

        return $query;
    }

    /**
     * @param  'category'|'year'|'indexed_database'  $field
     * @return array<int|string, int>
     */
    private function countsBy(Builder $query, string $field): array
    {
        $query->select($field)->selectRaw('count(*) as total')
            ->whereNotNull($field)->groupBy($field)->orderByDesc('total')->orderBy($field);

        $counts = [];
        foreach ($query->get() as $group) {
            $key = $this->publicText((string) $group->{$field});
            if ($key !== null) {
                $counts[$key] = (int) $group->total;
            }
        }

        return $counts;
    }

    /**
     * @param  list<string>  $fields
     * @param  list<string>  $translated
     * @return list<array<string, string|int|bool|null>>
     */
    private function records(Builder $query, array $fields, array $translated, int $limit, string $term = ''): array
    {
        $term = trim($term);
        if ($limit < 1 || ! $this->validSearch($term)) {
            return [];
        }

        $columns = array_merge($fields, $translated);
        $query->select($columns);
        $useTranslations = app()->isLocale('uz');
        if ($useTranslations) {
            foreach ($translated as $field) {
                $query->addSelect("translations->uz->{$field} as uz_{$field}");
            }
        }

        if ($term !== '') {
            $query->where(function (Builder $search) use ($columns, $translated, $term): void {
                foreach ($columns as $column) {
                    $search->orWhereLike($column, '%'.$term.'%');
                }
                foreach ($translated as $field) {
                    $search->orWhereLike("translations->uz->{$field}", '%'.$term.'%');
                }
            });
        }

        return $query->limit(min($limit, self::MAX_RESULTS))->get()
            ->map(function (Model $record) use ($columns, $translated, $useTranslations): array {
                if ($useTranslations) {
                    $translations = [];
                    foreach ($translated as $field) {
                        $translations[$field] = $record->getAttribute('uz_'.$field);
                    }
                    $record->translations = ['uz' => $translations];
                }

                $result = [];
                foreach ($columns as $field) {
                    $value = in_array($field, $translated, true)
                        ? $record->translated($field)
                        : $record->getAttribute($field);

                    $result[$field] = match ($field) {
                        'id', 'start_year', 'end_year', 'year' => $value === null ? null : (int) $value,
                        'start_date', 'end_date', 'event_date' => $value?->toDateString(),
                        'is_current' => (bool) $value,
                        'description', 'short_description', 'short_intro', 'abstract' => $this->publicText($value, true),
                        default => $this->publicText($value),
                    };
                }

                return $result;
            })->all();
    }

    private function validSearch(string $term): bool
    {
        return mb_strlen($term) <= 150 && ! Str::contains($term, ['%', '_', '\\']);
    }

    private function publicText(mixed $value, bool $summary = false): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $text = Str::squish(strip_tags(html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        if ($text === '' || preg_match('~@|://|www\.|\\\\|(?:^|[\s(])/(?:\w|/)|\b(?:storage|publications|private|files)/~iu', $text)
            || preg_match('~\b[\w-]+\.(?:pdf|docx?|pptx?|xlsx?|zip|png|jpe?g|txt|mp4|uz|com|net|org|edu|gov|io|ru)\b~iu', $text)
            || preg_match('~\+?\d(?:[ ().-]?\d){6,}|\b(?:authors?|muallif(?:lar)?|phone|tel(?:efon)?|e-mail|email|address|manzil|ism|familiya|name)\s*:~iu', $text)) {
            return null;
        }

        if ($summary) {
            $text = preg_split('/(?<=[.!?])\s+/u', $text, 2)[0];
        }

        return Str::limit($text, $summary ? 240 : 300);
    }
}
