<?php

namespace App\Services;

use App\Ai\Agents\PortfolioAssistant;
use App\Ai\Tools\SearchPublicationContent;
use App\Ai\Tools\SearchPublications;
use App\Models\Publication;
use Closure;
use Laravel\Ai\Enums\Lab;
use Laravel\Ai\Exceptions\ProviderOverloadedException;
use Laravel\Ai\Exceptions\RateLimitedException;
use Laravel\Ai\Responses\AgentResponse;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\TextUsage;
use Laravel\Ai\Responses\Data\ToolResult as Result;
use Laravel\Ai\Responses\StreamedAgentResponse;
use Laravel\Ai\Streaming\Events\Error;
use Laravel\Ai\Streaming\Events\StreamEnd;
use Laravel\Ai\Streaming\Events\TextDelta;
use Laravel\Ai\Streaming\Events\ToolResult;
use Laravel\Ai\Tools\Request as ToolRequest;
use RuntimeException;
use SensitiveParameter;

class ChatbotService
{
    public function __construct(
        private readonly GeminiModelFailover $failover,
        private readonly ChatbotConversationService $conversation,
        private readonly ChatbotPerformance $performance,
    ) {}

    public function prompt(#[SensitiveParameter] string $message): string
    {
        $generation = $this->conversation->generation();
        $context = $this->conversation->context();
        $publicationIds = $this->conversation->publicationIds();
        $response = $this->failover->run(
            $this->configuredModel('services.gemini.model'),
            $this->configuredModel('services.gemini.fallback_model'),
            fn (string $model, int $timeout): AgentResponse => app(PortfolioAssistant::class, [
                'recentPublicationIds' => $publicationIds,
            ])->withMessages($context)->prompt(
                $message,
                provider: Lab::Gemini,
                model: $model,
                timeout: $timeout,
            ),
            timeoutSeconds: PortfolioAssistant::TIMEOUT_SECONDS,
        );

        $response->text = $this->publicText($response->text, $response->toolResults
            ->flatMap(fn ($result): array => $this->evidence($result))->all());
        $this->remember($generation, $message, $response);

        return $response->text;
    }

    /**
     * @param  Closure(string): void  $emit
     * @param  Closure(): void|null  $checkProgress
     */
    public function stream(#[SensitiveParameter] string $message, Closure $emit, ?Closure $checkProgress = null): AgentResponse
    {
        $greeting = self::greeting($message);
        $local = $greeting === null
            ? $this->publicationsByYear($message)
            : new AgentResponse('greeting', $greeting, new TextUsage, new Meta);
        if ($local !== null) {
            $emit($local->text);

            return $local;
        }

        $context = $this->conversation->context();
        $ids = $this->conversation->publicationIds();

        return $this->failover->run(
            $this->configuredModel('services.gemini.model'),
            $this->configuredModel('services.gemini.fallback_model'),
            fn (string $model, int $timeout): AgentResponse => $this->performance->measure(
                'gemini_attempts', 'gemini_attempt_ms',
                function () use ($model, $timeout, $message, $context, $ids, $emit, $checkProgress): AgentResponse {
                    $buffer = $answer = '';
                    $sent = false;
                    $excerpts = [];
                    $end = null;
                    $completed = null;
                    $write = function (string $part) use ($emit, &$sent, &$answer, &$excerpts): void {
                        $part = $this->publicText($part, $excerpts);
                        if (trim($part) !== '') {
                            $sent = true;
                            $emit($part);
                            $answer .= $part;
                        }
                    };

                    try {
                        $stream = app(PortfolioAssistant::class, ['recentPublicationIds' => $ids])
                            ->withMessages($context)->stream($message, provider: Lab::Gemini, model: $model, timeout: $timeout)
                            ->then(static function (StreamedAgentResponse $response) use (&$completed): void {
                                $completed = $response;
                            });

                        foreach ($stream as $event) {
                            $checkProgress?->__invoke();
                            if ($event instanceof Error) {
                                throw new RuntimeException('Chat stream failed.');
                            }
                            if ($event instanceof ToolResult && ! $event->preliminary) {
                                array_push($excerpts, ...$this->evidence($event->toolResult));
                            }
                            if ($event instanceof TextDelta) {
                                $this->performance->first('gemini_first_delta_ms');
                                $buffer .= $event->delta;
                                if (strlen($buffer) + strlen($answer) > 24000) {
                                    throw new RuntimeException('Chat stream exceeded its size limit.');
                                }
                                $ready = '';
                                while (preg_match('/\A.*?[.!?…](?:[ \t]+|\r?\n+)/su', $buffer, $match)) {
                                    $buffer = substr($buffer, strlen($match[0]));
                                    $ready .= $this->publicText($match[0], $excerpts);
                                }
                                if (trim($ready) !== '') {
                                    $sent = true;
                                    $emit($ready);
                                    $answer .= $ready;
                                }
                            }
                            if ($event instanceof StreamEnd) {
                                $end = $event;
                            }
                        }
                    } catch (ProviderOverloadedException|RateLimitedException $exception) {
                        if ($sent) {
                            throw new RuntimeException('Chat stream interrupted.');
                        }

                        throw $exception;
                    }

                    if ($completed === null || $end === null || $completed->hasPendingApprovals()
                        || ! in_array($end->reason, ['stop', 'length'], true)) {
                        throw new RuntimeException('Chat stream did not finish.');
                    }

                    $write($buffer);
                    if (trim($answer) === '') {
                        throw new RuntimeException('Chat stream returned no text.');
                    }
                    $completed->text = $answer;

                    return $completed;
                },
            ),
            timeoutSeconds: PortfolioAssistant::TIMEOUT_SECONDS,
        );
    }

    public static function greeting(#[SensitiveParameter] string $message): ?string
    {
        $message = mb_strtolower(trim($message));
        $locale = match (true) {
            (bool) preg_match('/\A(?:salom|assalomu alaykum|assalom alaykum)[!.?]*\z/u', $message) => 'uz',
            (bool) preg_match('/\A(?:hello|hi|hey)[!.?]*\z/u', $message) => 'en',
            default => null,
        };

        return $locale === null ? null : __('chatbot.welcome', locale: $locale);
    }

    private function publicationsByYear(string $message): ?AgentResponse
    {
        $message = mb_strtolower(str_replace(['‘', '’', 'ʻ', 'ʼ'], "'", trim($message)));
        $uz = preg_match("/\A(\d{4})(?:-|\h+)yilda (?:chop etilgan )?(?:ilmiy )?(nashrlarni|maqolalarni) ko'rsat(?:ing)?[.!?]?\z/u", $message, $match);
        if (! $uz && ! preg_match('/\A(?:show|list)(?: me)? (?:the )?(?:scientific )?(publications|articles)(?: published)? (?:in|from) (\d{4})[.!?]?\z/u', $message, $match)) {
            return null;
        }

        $year = (int) $match[$uz ? 1 : 2];
        if ($year < 1901 || $year > 2155) {
            return null;
        }
        $articles = in_array($match[$uz ? 2 : 1], ['maqolalarni', 'articles'], true);
        $tool = app(SearchPublications::class);
        $rows = [];
        foreach ($articles ? ['international_journal', 'national_journal'] : [null] as $category) {
            $arguments = array_filter(['year' => $year, 'category' => $category, 'limit' => 5]);
            $result = $this->performance->measure('tools', 'tools_ms', fn (): string => $tool->handle(new ToolRequest($arguments)));
            array_push($rows, ...json_decode($result, true, flags: JSON_THROW_ON_ERROR));
        }
        $rows = $articles ? array_slice($rows, 0, 5) : $rows;
        $links = app(PublicPageLinkService::class);
        $lines = $rows === []
            ? [$uz ? "{$year}-yil bo‘yicha mos ommaviy nashr topilmadi." : "No matching public publications were found for {$year}."]
            : [$uz ? "{$year}-yil bo‘yicha topilgan natijalar" : "Matching results for {$year}"];
        foreach ($rows as $position => $row) {
            $lines[] = ($position + 1).'. '.($row['title'] ?? ($uz ? 'Sarlavha mavjud emas' : 'Title unavailable'));
        }
        $pageLinks = [];
        foreach ($rows as $row) {
            $scopus = str_contains(mb_strtolower($row['indexed_database'] ?? ''), 'scopus');
            foreach (Publication::PUBLIC_TABS as $tab => [$categories, $filter]) {
                if (in_array($row['category'], $categories, true) && ($filter === null || $filter === $scopus)) {
                    $pageLinks[$tab] = $links->link('pub', tab: $tab, year: $year);
                    break;
                }
            }
        }
        $lines[] = $uz ? 'Nashrlar sahifasi' : 'Publications page';
        array_push($lines, ...array_values($pageLinks ?: [$links->link('pub', year: $year)]));

        return (new AgentResponse('publications-by-year', $this->conversation->publicAnswer(implode("\n", $lines)), new TextUsage, new Meta))
            ->withToolCallsAndResults(collect(), collect([new Result('publications-by-year', class_basename(SearchPublications::class), [], $rows)]));
    }

    /** @param list<string> $excerpts */
    private function publicText(#[SensitiveParameter] string $text, array $excerpts): string
    {
        $normalize = static fn (string $value): string => trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ',
            mb_strtolower(preg_replace('/\p{Cf}/u', '', html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8')))));
        $sentence = $normalize($text);
        foreach ($excerpts as $excerpt) {
            $source = $normalize($excerpt);
            if ($source !== '' && (str_contains($sentence, $source)
                || (mb_strlen($sentence) >= 15 && str_contains($source, $sentence)))) {
                return '[...] ';
            }
            $words = explode(' ', $source);
            for ($offset = 0; $offset <= count($words) - 5; $offset++) {
                $phrase = implode(' ', array_slice($words, $offset, 5));
                if (str_contains(' '.$sentence.' ', ' '.$phrase.' ')) {
                    return '[...] ';
                }
            }
        }

        return $this->conversation->publicAnswer($text);
    }

    /** @return list<string> */
    private function evidence(Result $result): array
    {
        if (! $result->successful() || $result->name !== class_basename(SearchPublicationContent::class)) {
            return [];
        }

        $excerpts = json_decode($result->text(), true)['excerpts'] ?? [];

        return is_array($excerpts) ? array_values(array_filter($excerpts, 'is_string')) : [];
    }

    public function remember(string $generation, #[SensitiveParameter] string $message, #[SensitiveParameter] AgentResponse $response): bool
    {
        if ($response->hasPendingApprovals()) {
            return false;
        }

        $ids = null;
        $answer = $response->text;
        foreach ($response->toolResults as $result) {
            if (! $result->successful()) {
                continue;
            }

            if ($result->name === class_basename(SearchPublications::class)) {
                $rows = json_decode($result->text(), true);
                if (is_array($rows) && array_is_list($rows)) {
                    $ids = array_column(array_filter($rows, 'is_array'), 'id');
                }
            }

            if ($result->name === class_basename(SearchPublicationContent::class)) {
                $data = json_decode($result->text(), true);
                foreach (($data['excerpts'] ?? []) as $excerpt) {
                    if (is_string($excerpt) && trim($excerpt) !== '') {
                        $answer = str_ireplace($excerpt, '[...]', $answer);
                        $message = str_ireplace($excerpt, '[...]', $message);
                    }
                }
            }
        }

        return $this->conversation->saveCompletedTurn($generation, $message, $answer, $ids);
    }

    private function configuredModel(string $key): string
    {
        $model = config($key);

        if (! is_string($model) || trim($model) === '') {
            throw new RuntimeException(__('The AI service is temporarily unavailable. Please try again later.'));
        }

        return trim($model);
    }
}
