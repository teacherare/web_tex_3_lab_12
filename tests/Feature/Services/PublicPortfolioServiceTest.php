<?php

namespace Tests\Feature\Services;

use App\Models\Education;
use App\Models\Experience;
use App\Models\OnlineBook;
use App\Models\Other;
use App\Models\PageView;
use App\Models\Profile;
use App\Models\Publication;
use App\Models\ScientificMetric;
use App\Models\Teaching;
use App\Models\User;
use App\Services\PublicPortfolioService;
use Database\Factories\Lab7MessageFactory;
use Database\Factories\Lab7StudentFactory;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PublicPortfolioServiceTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_returns_only_public_profile_fields_and_suppresses_embedded_contact_details(): void
    {
        $service = app(PublicPortfolioService::class);
        $this->assertNull($service->getPublicProfile());
        Profile::create([
            'name' => 'Private Person', 'phone' => '998901234567', 'position' => 'Professor',
            'short_intro' => 'Email me at private@example.org',
            'translations' => ['uz' => ['position' => 'O‘qituvchi', 'short_intro' => 'Tadqiqotchi. Qo‘shimcha matn.']],
        ]);
        Profile::create(['position' => 'Other']);

        app()->setLocale('en');
        $this->assertSame(['position' => 'Professor', 'short_intro' => null], $service->getPublicProfile());
        app()->setLocale('uz');
        $this->assertSame(['position' => 'O‘qituvchi', 'short_intro' => 'Tadqiqotchi.'], $service->getPublicProfile());
    }

    public function test_education_uses_chronological_order_and_falls_back_for_missing_translations(): void
    {
        Education::create(['level' => 'master', 'institution' => 'University', 'start_year' => 2020]);
        Education::create([
            'level' => 'bachelor', 'institution' => 'College', 'start_year' => 2015, 'speciality' => 'IT',
            'translations' => ['uz' => ['institution' => 'Kollej', 'speciality' => '']],
        ]);
        app()->setLocale('uz');

        $this->assertSame([[
            'level' => 'bachelor', 'start_year' => 2015, 'end_year' => null,
            'institution' => 'Kollej', 'speciality' => 'IT', 'description' => null,
        ]], app(PublicPortfolioService::class)->getEducation(1));
    }

    public function test_experience_includes_only_public_categories_and_formats_dates(): void
    {
        foreach (['main', 'additional', 'hidden'] as $category) {
            Experience::create([
                'category' => $category, 'organization' => 'Institute', 'position' => 'Teacher',
                'start_date' => '2020-04-01', 'is_current' => true, 'description' => 'Tel: +998901234567',
            ]);
        }

        $service = app(PublicPortfolioService::class);

        $this->assertCount(2, $service->getExperience());
        $this->assertSame([[
            'category' => 'main', 'start_date' => '2020-04-01', 'end_date' => null, 'is_current' => true,
            'organization' => 'Institute', 'position' => 'Teacher', 'description' => null,
        ]], $service->getExperience('main'));
    }

    public function test_publication_search_returns_id_and_localized_metadata_without_author_or_files(): void
    {
        $paper = Publication::create([
            'category' => 'international_journal', 'title' => 'Trees', 'year' => 2025,
            'authors' => 'Hidden Author', 'pages' => '8-14', 'source' => 'Journal', 'indexed_database' => 'Scopus',
            'word_file' => 'original.docx', 'translation_file' => 'translated.doc', 'pdf_file' => 'article.pdf',
            'citation' => 'Hidden Citation', 'abstract' => 'First. Second.',
            'translations' => ['uz' => ['title' => 'Daraxtlar', 'abstract' => 'Qisqa mazmun. Davomi.']],
        ]);
        app()->setLocale('uz');
        $service = app(PublicPortfolioService::class);

        $results = $service->searchPublications('Daraxt', 2025, 'scopus_j', 'Scopus');

        $this->assertSame([[
            'id' => $paper->id, 'category' => 'international_journal', 'source' => 'Journal', 'year' => 2025,
            'pages' => '8-14', 'indexed_database' => 'Scopus', 'title' => 'Daraxtlar', 'abstract' => 'Qisqa mazmun.',
        ]], $results);
        $this->assertSame([], $service->searchPublications('Hidden Author'));
        $this->assertTrue(Publication::query()->search('Hidden Author')->exists());
        $this->assertSame([], $service->searchPublications('Journal', 2024));
        $this->assertSame([], $service->searchPublications('Trees', indexedDatabase: 'Other'));
        $this->assertSame([], $service->searchPublications(tab: 'invalid'));
        $this->assertSame([], $service->searchPublications('%'));
        $this->assertSame([], $service->searchPublications("' OR 1=1 --"));
    }

    public function test_publication_statistics_and_search_follow_public_scopus_and_category_filters(): void
    {
        Publication::create(['title' => 'Local', 'year' => 2023, 'category' => 'national_journal']);
        Publication::create(['title' => 'Indexed', 'year' => 2024, 'category' => 'national_journal', 'indexed_database' => 'Scopus, WoS']);
        Publication::create(['title' => 'Book', 'year' => 2024, 'category' => 'book']);
        Publication::create(['title' => 'Restricted', 'category' => 'hidden']);
        $service = app(PublicPortfolioService::class);

        $this->assertSame(['Local'], array_column($service->searchPublications(tab: 'respublika_j'), 'title'));
        $this->assertSame(['Book'], array_column($service->searchPublications(tab: 'qullanma'), 'title'));
        $this->assertSame([
            'total' => 3, 'scopus' => 1, 'by_year' => [2024 => 2, 2023 => 1],
            'by_category' => ['national_journal' => 2, 'book' => 1], 'by_indexed_database' => ['Scopus, WoS' => 1],
        ], $service->getPublicationStatistics());
        $this->assertSame(1, $service->getPublicationStatistics('scopus_j')['total']);
    }

    public function test_search_limits_records_without_truncating_annual_totals_or_leaking_file_paths(): void
    {
        foreach (range(2010, 2020) as $year) {
            Publication::create([
                'title' => 'Example', 'year' => $year, 'category' => 'monograph',
                'abstract' => 'See publications/word/private.docx',
            ]);
        }
        $service = app(PublicPortfolioService::class);

        $results = $service->searchPublications(limit: 100);

        $this->assertCount(10, $results);
        $this->assertSame(2020, $results[0]['year']);
        $this->assertNull($results[0]['abstract']);
        $this->assertCount(11, $service->getPublicationStatistics()['by_year']);
    }

    public function test_teaching_search_is_bounded_and_keeps_materials_private(): void
    {
        Teaching::create([
            'category' => 'main', 'subject_name' => 'Algorithms', 'short_description' => 'Lecture notes.',
            'full_description' => 'Hidden details', 'book_files' => ['private.pdf'],
            'translations' => ['uz' => ['subject_name' => 'Algoritmlar', 'video_lessons' => 'private.mp4']],
        ]);
        Teaching::create(['category' => 'hidden', 'subject_name' => 'Algoritmlar']);
        app()->setLocale('uz');
        $service = app(PublicPortfolioService::class);

        $this->assertSame([[
            'category' => 'main', 'subject_name' => 'Algoritmlar', 'short_description' => 'Lecture notes.',
        ]], $service->searchTeachings('Algoritm'));
        $this->assertSame([], $service->searchTeachings('Algorithms', 'additional'));
        $this->assertSame([], $service->searchTeachings('Hidden details'));
        $this->assertSame([], $service->searchTeachings(limit: 0));
    }

    public function test_student_counts_exclude_unapproved_inactive_and_unverified_profiles(): void
    {
        $approved = Lab7StudentFactory::new()->state(['status' => 'approved', 'category' => 'master']);
        $approved->create(['category' => 'bachelor']);
        $approved->for(User::factory(), 'user')->create();
        $approved->for(User::factory()->unverified(), 'user')->create();
        $approved->for(User::factory()->state(['is_active' => false]), 'user')->create();
        $approved->create(['category' => 'hidden']);
        Lab7StudentFactory::new()->create(['status' => 'pending']);

        $this->assertSame([
            'total' => 2, 'by_category' => ['bachelor' => 1, 'master' => 1, 'other' => 0],
        ], app(PublicPortfolioService::class)->getStudentStatistics());
    }

    public function test_achievements_never_expose_family_entries_or_image_paths(): void
    {
        Other::create(['category' => 'family', 'title' => 'Private']);
        Other::create(['category' => 'interest', 'title' => 'Chess', 'image' => 'photo.jpg']);
        Other::create(['category' => 'achievement', 'title' => 'Prize', 'event_date' => '2024-01-01']);
        $service = app(PublicPortfolioService::class);

        $this->assertSame(['Prize', 'Chess'], array_column($service->getPublicAchievements(), 'title'));
        $this->assertSame([], $service->getPublicAchievements('family'));
        $this->assertSame([[
            'category' => 'interest', 'event_date' => null, 'title' => 'Chess', 'description' => null,
        ]], $service->getPublicAchievements('interest'));
    }

    public function test_only_verified_active_metrics_and_valid_yearly_counts_are_returned(): void
    {
        ScientificMetric::factory()->create([
            'is_active' => true, 'verified_profile_identifier' => 'scopus:123',
            'documents_count' => 4, 'citations_count' => 8, 'h_index' => 2, 'last_error' => 'Internal',
            'last_successful_at' => '2025-01-01 10:00:00',
            'yearly_citations' => [
                ['year' => 2024, 'citations_count' => 3, 'secret' => 'Internal'],
                ['year' => 2023, 'citations_count' => -1],
                ['year' => 2022, 'citations_count' => 0],
            ],
        ]);
        ScientificMetric::factory()->create([
            'platform' => 'google_scholar', 'profile_url' => 'https://scholar.google.com/citations?user=test',
            'verified_profile_identifier' => 'google_scholar:old', 'is_active' => true,
        ]);
        ScientificMetric::factory()->create([
            'platform' => 'web_of_science', 'profile_url' => 'https://www.webofscience.com/wos/author/record/XYZ',
            'verified_profile_identifier' => 'web_of_science:XYZ', 'is_active' => false,
        ]);

        $this->assertSame([[
            'platform' => 'scopus', 'documents_count' => 4, 'citations_count' => 8, 'h_index' => 2, 'i10_index' => null,
            'yearly_citations' => [['year' => 2022, 'citations_count' => 0], ['year' => 2024, 'citations_count' => 3]],
            'last_successful_at' => '2025-01-01',
        ]], app(PublicPortfolioService::class)->getScientificMetrics());
    }

    public function test_active_books_are_limited_and_searchable_without_author_or_store_links(): void
    {
        OnlineBook::factory()->create(['title' => 'Private']);
        OnlineBook::factory()->count(11)->create(['is_active' => true, 'title' => 'Graph', 'description' => 'Study. More.']);
        $service = app(PublicPortfolioService::class);

        $this->assertSame([], $service->searchOnlineBooks('Private'));
        $this->assertCount(10, $service->searchOnlineBooks(limit: 500));
        $this->assertSame([[
            'title' => 'Graph', 'store_name' => 'Example Books', 'description' => 'Study.',
        ]], $service->searchOnlineBooks('Graph', 1));
    }

    public function test_public_counters_do_not_load_the_latest_message_author(): void
    {
        config(['portfolio.site_launch_date' => '2025-01-01', 'session.driver' => 'array']);
        Lab7MessageFactory::new()->create(['show_author' => true, 'ism' => 'Private']);
        PageView::query()->whereKey(1)->update(['views' => 34]);
        DB::enableQueryLog();

        $statistics = app(PublicPortfolioService::class)->getPublicStatistics();

        $this->assertSame([
            'last_update_date' => null, 'message_count' => 1, 'site_launch_date' => '2025-01-01',
            'total_views' => 34, 'online_users' => 0,
        ], $statistics);
        $this->assertStringNotContainsString('show_author', implode(' ', array_column(DB::getQueryLog(), 'query')));
    }
}
