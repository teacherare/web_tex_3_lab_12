<?php

namespace App\Services;

use Illuminate\Contracts\Session\Session;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Str;
use SensitiveParameter;

class ChatbotConversationService
{
    private const KEY = 'portfolio_chatbot';

    public function __construct(
        private readonly Session $session,
        private readonly PublicationIndexService $index,
        private readonly PublicPageLinkService $links,
    ) {}

    /** @return array<string, mixed> */
    public function snapshot(): array
    {
        return $this->session->get(self::KEY, []);
    }

    /** @param array<string, mixed> $snapshot */
    public function forSnapshot(array $snapshot): self
    {
        $session = new Store('chatbot', new ArraySessionHandler(1));
        $session->put(self::KEY, $snapshot);

        return new self($session, $this->index, $this->links);
    }

    public function forgetSnapshot(): void
    {
        $this->session->forget(self::KEY);
    }

    public function publicQuestion(#[SensitiveParameter] string $text): string
    {
        return $this->index->redact($text);
    }

    /** @return list<array{role: string, content: string}> */
    public function history(): array
    {
        return array_slice($this->session->get(self::KEY.'.history', []), -$this->messageLimit('history_messages'));
    }

    /** @return list<array{role: string, content: string}> */
    public function context(): array
    {
        $history = array_slice($this->history(), -$this->messageLimit('context_messages'));
        $remaining = max(2, (int) config('portfolio.chatbot.context_characters'));
        $context = [];

        foreach (array_reverse(array_chunk($history, 2)) as [$question, $answer]) {
            $length = mb_strlen($question['content']) + mb_strlen($answer['content']);
            if ($length > $remaining) {
                if ($context === []) {
                    $question['content'] = mb_substr($question['content'], 0, intdiv($remaining, 2));
                    $answer['content'] = mb_substr($answer['content'], 0, $remaining - mb_strlen($question['content']));
                    $context = [$question, $answer];
                }

                break;
            }

            array_unshift($context, $question, $answer);
            $remaining -= $length;
        }

        return $context;
    }

    /** @return list<int> */
    public function publicationIds(): array
    {
        $context = $this->session->get(self::KEY.'.publications', []);
        if (($context['expires_at'] ?? 0) <= now()->timestamp) {
            $this->session->forget(self::KEY.'.publications');

            return [];
        }

        return $context['ids'];
    }

    public function generation(): string
    {
        return $this->session->get(self::KEY.'.generation') ?? $this->startNew();
    }

    public function startNew(): string
    {
        $this->session->forget(self::KEY);
        $generation = (string) Str::uuid();
        $this->session->put(self::KEY.'.generation', $generation);

        return $generation;
    }

    /** @param list<int>|null $publicationIds Ordered IDs from the latest successful SearchPublications result. */
    public function saveCompletedTurn(
        string $generation,
        #[SensitiveParameter] string $question,
        #[SensitiveParameter] string $answer,
        ?array $publicationIds = null,
    ): bool {
        if ($this->session->get(self::KEY.'.generation') !== $generation || trim($question) === '' || trim($answer) === '') {
            return false;
        }

        $history = $this->history();
        foreach (['user' => $question, 'assistant' => $answer] as $role => $text) {
            $limit = max(1, (int) config('portfolio.chatbot.message_characters'));
            $clean = $role === 'assistant' ? $this->publicAnswer($text) : $this->index->redact($text);
            $history[] = ['role' => $role, 'content' => mb_substr($clean, 0, $limit)];
        }
        $this->session->put(self::KEY.'.history', array_slice($history, -$this->messageLimit('history_messages')));

        if ($publicationIds !== null) {
            $ids = array_values(array_unique(array_filter($publicationIds, static fn (mixed $id): bool => is_int($id) && $id > 0)));
            $this->session->put(self::KEY.'.publications', [
                'ids' => array_slice($ids, 0, PublicPortfolioService::MAX_RESULTS),
                'expires_at' => now()->timestamp + max(1, (int) config('portfolio.chatbot.publication_context_seconds')),
            ]);
        }

        return true;
    }

    public function publicAnswer(#[SensitiveParameter] string $text): string
    {
        $parts = preg_split('~(https?://[^\s<>()\[\]"]+)~iu', $text, -1, PREG_SPLIT_DELIM_CAPTURE);
        foreach ($parts as $position => $part) {
            if ($position % 2 === 0) {
                $parts[$position] = $this->index->redact($part);

                continue;
            }

            $url = rtrim($part, '.,!?;');
            $parts[$position] = ($this->links->canonicalPublicUrl($url) ?? '[...]').substr($part, strlen($url));
        }

        return implode('', $parts);
    }

    private function messageLimit(string $key): int
    {
        return max(1, intdiv((int) config('portfolio.chatbot.'.$key), 2)) * 2;
    }
}
