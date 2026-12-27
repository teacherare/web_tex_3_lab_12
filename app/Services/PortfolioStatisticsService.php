<?php

namespace App\Services;

use App\Models\Education;
use App\Models\Experience;
use App\Models\Message;
use App\Models\Other;
use App\Models\PageView;
use App\Models\Profile;
use App\Models\Publication;
use App\Models\Student;
use App\Models\Teaching;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class PortfolioStatisticsService
{
    public const CACHE_KEY = 'portfolio.statistics';

    public function getStatistics(): array
    {
        return Cache::remember(self::CACHE_KEY, 30, function (): array {
            $statistics = $this->getPublicCounters();

            return [
                'last_update_date' => $statistics['last_update_date'],
                'message_count' => $statistics['message_count'],
                'latest_commenter' => $this->latestCommenter(),
                'site_launch_date' => $statistics['site_launch_date'],
                'total_views' => $statistics['total_views'],
                'online_users' => $statistics['online_users'],
            ];
        });
    }

    /** @return array{last_update_date: ?string, message_count: int, site_launch_date: ?string, total_views: int, online_users: int} */
    public function getPublicCounters(): array
    {
        return [
            'last_update_date' => $this->lastUpdateDate(),
            'message_count' => Message::count(),
            'site_launch_date' => config('portfolio.site_launch_date'),
            'total_views' => (int) (PageView::whereKey(1)->value('views') ?? 0),
            'online_users' => $this->onlineUsers(),
        ];
    }

    public function forgetStatistics(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    private function lastUpdateDate(): ?string
    {
        $dates = Profile::query()->toBase()->selectRaw('MAX(updated_at) AS updated_at');
        foreach ([Education::class, Experience::class, Publication::class, Teaching::class, Other::class] as $model) {
            $dates->unionAll($model::query()->toBase()->selectRaw('MAX(updated_at)'));
        }
        $dates->unionAll(Student::where('status', 'approved')->toBase()->selectRaw('MAX(updated_at)'));

        $latestTimestamp = $dates->get()->pluck('updated_at')->filter()
            ->map(fn (string $date): int => Carbon::parse($date)->getTimestamp())
            ->max();

        return $latestTimestamp
            ? Carbon::createFromTimestamp((int) $latestTimestamp, config('app.display_timezone'))->toDateString()
            : null;
    }

    private function latestCommenter(): ?string
    {
        $message = Message::query()
            ->where('show_author', true)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->first(['ism', 'fam']);

        if (! $message) {
            return null;
        }

        $name = trim(trim((string) $message->ism).' '.trim((string) ($message->fam ?? '')));

        return $name !== '' ? $name : null;
    }

    private function onlineUsers(): int
    {
        if (config('session.driver') !== 'database') {
            return 0;
        }

        $table = config('session.table', 'sessions');
        $connection = config('session.connection');

        $threshold = now()->subMinutes(5)->timestamp;

        $query = DB::connection($connection)->table($table)
            ->where('last_activity', '>=', $threshold);

        return (int) $query->count();
    }
}
