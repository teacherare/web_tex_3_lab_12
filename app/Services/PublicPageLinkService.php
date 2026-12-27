<?php

namespace App\Services;

use App\Models\Publication;

class PublicPageLinkService
{
    public function __construct(private readonly ChatbotExecutionContext $chatbot) {}

    public const FRAGMENTS = [
        'home' => ['online-books', 'scientific-metrics-title'],
        'edu' => ['maktab', 'kollej', 'bakalavr', 'magistr', 'phd'],
        'exp' => ['asosiy_1', 'qoshimcha_1'],
        'pub' => [],
        'teach' => ['asosiy_2', 'qoshimcha_2'],
        'stud' => ['bakalavr_1', 'magistr_1', 'boshqa'],
        'other' => ['yutuqlar', 'qiziqishlar'],
        'conn' => [],
    ];

    /** @return array<string, string> */
    public function links(): array
    {
        $links = [];
        foreach (array_keys(self::FRAGMENTS) as $page) {
            $links[$page] = $this->pageUrl($page);
        }

        return $links;
    }

    public function canonicalPublicUrl(string $url): ?string
    {
        $parts = parse_url($url);
        if ($parts === false) {
            return null;
        }

        $base = preg_split('/[?#]/', $url, 2)[0];
        $page = array_search($base, $this->links(), true);
        if ($page === false) {
            return null;
        }

        parse_str($parts['query'] ?? '', $params);
        if (array_diff(array_keys($params), ['tab', 'year', 'q']) || array_filter($params, 'is_array')) {
            return null;
        }
        if (isset($params['year']) && ! preg_match('/\A\d{4}\z/', $params['year'])) {
            return null;
        }

        $canonical = $this->link($page, $parts['fragment'] ?? null, $params['tab'] ?? null,
            isset($params['year']) ? (int) $params['year'] : null, $params['q'] ?? null);

        return $canonical === $url ? $canonical : null;
    }

    public function link(string $page, ?string $fragment = null, ?string $tab = null, ?int $year = null, ?string $q = null): ?string
    {
        if (! isset(self::FRAGMENTS[$page])) {
            return null;
        }

        if ($page !== 'pub') {
            if ($tab !== null || $year !== null || $q !== null
                || ($fragment !== null && ! in_array($fragment, self::FRAGMENTS[$page], true))) {
                return null;
            }

            return $this->pageUrl($page).($fragment === null ? '' : '#'.$fragment);
        }

        $tab ??= $fragment;
        if (($tab !== null && ! isset(Publication::PUBLIC_TABS[$tab]))
            || ($fragment !== null && $tab !== $fragment)
            || ($year !== null && ($year < 1901 || $year > 2155))) {
            return null;
        }

        if ($q !== null) {
            $q = trim($q);
            if (! preg_match('/\A[\pL\pM\pN ,’‘ʻʼ\'()–-]{1,150}\z/u', $q) || preg_match('/\d(?:[ -]?\d){6}/', $q)) {
                return null;
            }
        }

        return $this->pageUrl('pub', array_filter(compact('tab', 'year', 'q'), static fn (mixed $value): bool => $value !== null))
            .($tab === null ? '' : '#'.$tab);
    }

    /** @param array<string, int|string> $parameters */
    private function pageUrl(string $page, array $parameters = []): string
    {
        return $this->chatbot->rootUrl === null
            ? route($page, $parameters)
            : $this->chatbot->rootUrl.route($page, $parameters, absolute: false);
    }
}
