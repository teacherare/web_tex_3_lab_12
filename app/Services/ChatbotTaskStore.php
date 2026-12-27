<?php

namespace App\Services;

use App\Jobs\GenerateChatbotResponse;
use Closure;
use Illuminate\Cache\Repository;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use RuntimeException;
use SensitiveParameter;
use Throwable;

class ChatbotTaskStore
{
    private const QUEUE_SECONDS = 120;

    private const TASK_SECONDS = 300;

    public static function owner(string $sessionId): string
    {
        return hash('sha256', $sessionId);
    }

    /** @return array{id: string, status: string, conflict: bool} */
    public function submit(
        string $owner,
        ChatbotConversationService $conversation,
        #[SensitiveParameter] string $message,
        string $locale,
        string $rootUrl,
        ?string $submission,
        float $acceptedAt,
        ?string $localAnswer,
    ): array {
        return $this->locked($owner, function () use ($owner, $conversation, $message, $locale, $rootUrl, $submission, $acceptedAt, $localAnswer): array {
            $state = $this->state($owner, $conversation);
            if ($submission !== null && isset($state['submissions'][$submission])) {
                $id = $state['submissions'][$submission];

                return ['id' => $id, 'status' => $this->status($owner, $id, 0)['status'] ?? 'cancelled', 'conflict' => false];
            }
            if ($this->isActive($state['latest'])) {
                return ['id' => $state['latest']['id'], 'status' => $state['latest']['status'], 'conflict' => true];
            }

            $id = (string) Str::uuid();
            $status = $localAnswer === null ? 'queued' : 'completed';
            $message = $conversation->publicQuestion($message);
            $state['latest'] = [
                'id' => $id, 'status' => $status, 'deadline' => now()->timestamp + self::QUEUE_SECONDS,
                'submission_id' => $submission,
            ];
            if ($submission !== null) {
                $state['submissions'][$submission] = $id;
                $state['submissions'] = array_slice($state['submissions'], -30, preserve_keys: true);
            }
            if ($localAnswer !== null) {
                $snapshot = $conversation->forSnapshot($state['conversation']);
                $snapshot->saveCompletedTurn($snapshot->generation(), $message, $localAnswer);
                $state['conversation'] = $snapshot->snapshot();
                $state['latest_answer'] = $id;
            }

            $this->writeTask($owner, $id, [
                'message' => $message, 'locale' => $locale, 'root' => $rootUrl,
                'chunks' => $localAnswer === null ? [] : [$localAnswer],
            ]);
            $this->writeState($owner, $state);
            $conversation->forgetSnapshot();

            if ($localAnswer !== null) {
                return ['id' => $id, 'status' => $status, 'conflict' => false];
            }

            try {
                Bus::dispatch(new GenerateChatbotResponse($owner, $id, $acceptedAt, microtime(true)));
            } catch (Throwable) {
                $state['latest']['status'] = 'failed';
                $this->writeState($owner, $state);

                return ['id' => $id, 'status' => 'failed', 'conflict' => false];
            }

            return ['id' => $id, 'status' => $status, 'conflict' => false];
        });
    }

    /** @return array{messages: list<array{role: string, content: string}>, task: array|null, latest_answer: string|null, submission_id: string|null} */
    public function history(string $owner, ChatbotConversationService $conversation): array
    {
        $state = $this->state($owner, $conversation);
        $id = $state['latest']['id'] ?? null;

        return [
            'messages' => $conversation->forSnapshot($state['conversation'])->history(),
            'task' => $id !== null && $state['latest']['status'] !== 'completed'
                ? $this->readStatus($owner, $state['latest'], 0, includeMessage: true)
                : null,
            'latest_answer' => $state['latest_answer'],
            'submission_id' => $state['latest']['submission_id'] ?? null,
        ];
    }

    public function reset(string $owner, ChatbotConversationService $conversation): void
    {
        $this->locked($owner, function () use ($owner, $conversation): void {
            $state = $this->state($owner, $conversation);
            $fresh = $conversation->forSnapshot([]);
            $fresh->startNew();
            $id = $state['latest']['id'] ?? null;
            $state['conversation'] = $fresh->snapshot();
            $state['latest'] = null;
            $state['latest_answer'] = null;
            $this->writeState($owner, $state);
            $conversation->forgetSnapshot();
            if ($id !== null) {
                $this->cache()->forget($this->taskKey($owner));
            }
        });
    }

    /** @return array{id: string, status: string, cursor: int, text: string, reason?: string, message?: string}|null */
    public function status(string $owner, string $id, int $cursor): ?array
    {
        $latest = $this->state($owner)['latest'];

        return ($latest['id'] ?? null) === $id ? $this->readStatus($owner, $latest, $cursor) : null;
    }

    public function isRunning(string $owner, string $id): bool
    {
        return $this->matches($this->state($owner), $id, 'running');
    }

    /** @return array{message: string, locale: string, root: string, conversation: array}|null */
    public function claim(string $owner, string $id): ?array
    {
        return $this->locked($owner, function () use ($owner, $id): ?array {
            $state = $this->state($owner);
            if (! $this->matches($state, $id, 'queued')) {
                return null;
            }

            $task = $this->readTask($owner, $id);
            if ($task === null) {
                return null;
            }

            $state['latest']['status'] = 'running';
            $state['latest']['deadline'] = now()->timestamp + GenerateChatbotResponse::TIMEOUT_SECONDS;
            $this->writeState($owner, $state);

            return [
                'message' => $task['message'], 'locale' => $task['locale'], 'root' => $task['root'],
                'conversation' => $state['conversation'],
            ];
        });
    }

    public function append(string $owner, string $id, #[SensitiveParameter] string $text): bool
    {
        return $this->locked($owner, function () use ($owner, $id, $text): bool {
            if (! $this->matches($this->state($owner), $id, 'running')) {
                return false;
            }
            $task = $this->readTask($owner, $id);
            if ($task === null) {
                return false;
            }

            $task['chunks'][] = $text;
            $this->writeTask($owner, $id, $task);

            return true;
        });
    }

    public function finish(string $owner, string $id, string $status, ?ChatbotConversationService $conversation = null): bool
    {
        return $this->locked($owner, function () use ($owner, $id, $status, $conversation): bool {
            $state = $this->state($owner);
            if (! $this->matches($state, $id, 'running') && ! $this->matches($state, $id, 'queued')) {
                return false;
            }

            $state['latest']['status'] = $status;
            if ($conversation !== null) {
                $state['conversation'] = $conversation->snapshot();
                $state['latest_answer'] = $id;
            }
            $this->writeState($owner, $state);

            if ($status === 'cancelled') {
                $this->cache()->forget($this->taskKey($owner));
            }

            return true;
        });
    }

    private function readStatus(string $owner, array $latest, int $cursor, bool $includeMessage = false): ?array
    {
        $status = $latest['status'];
        $queueTimedOut = false;
        if (in_array($status, ['queued', 'running'], true) && ! $this->isActive($latest)) {
            $queueTimedOut = $status === 'queued';
            $status = 'failed';
        }
        $task = $this->readTask($owner, $latest['id']);
        if ($task === null && $status !== 'cancelled') {
            return null;
        }
        $chunks = $task['chunks'] ?? [];

        return [
            'id' => $latest['id'],
            'status' => $status,
            'cursor' => count($chunks),
            'text' => implode('', array_slice($chunks, $cursor)),
        ] + ($queueTimedOut ? ['reason' => 'queue_timeout'] : [])
            + ($includeMessage && isset($task['message']) ? ['message' => $task['message']] : []);
    }

    /** @param array{id: string, status: string, deadline: int, submission_id: string|null}|null $latest */
    private function isActive(?array $latest): bool
    {
        return $latest !== null && $latest['deadline'] > now()->timestamp
            && in_array($latest['status'], ['queued', 'running'], true);
    }

    private function matches(array $state, string $id, string $status): bool
    {
        return $this->isActive($state['latest'])
            && $state['latest']['id'] === $id && $state['latest']['status'] === $status;
    }

    private function state(string $owner, ?ChatbotConversationService $conversation = null): array
    {
        return $this->read('portfolio:chatbot:'.$owner) ?? [
            'conversation' => $conversation?->snapshot() ?? [],
            'latest' => null,
            'latest_answer' => null,
            'submissions' => [],
        ];
    }

    private function read(string $key): ?array
    {
        $value = $this->cache()->get($key);

        return $value === null ? null : Crypt::decrypt($value);
    }

    private function writeState(string $owner, #[SensitiveParameter] array $state): void
    {
        $this->write('portfolio:chatbot:'.$owner, $state, max(self::TASK_SECONDS, 60 * (int) config('session.lifetime')));
    }

    private function writeTask(string $owner, string $id, #[SensitiveParameter] array $task): void
    {
        $this->write($this->taskKey($owner), ['id' => $id] + $task, self::TASK_SECONDS);
    }

    private function readTask(string $owner, string $id): ?array
    {
        $task = $this->read($this->taskKey($owner));

        return ($task['id'] ?? null) === $id ? $task : null;
    }

    private function write(string $key, #[SensitiveParameter] array $value, int $seconds): void
    {
        if (! $this->cache()->put($key, Crypt::encrypt($value), $seconds)) {
            throw new RuntimeException('Chatbot state could not be saved.');
        }
    }

    private function taskKey(string $owner): string
    {
        return 'portfolio:chatbot:'.$owner.':task';
    }

    private function locked(string $owner, Closure $callback): mixed
    {
        return $this->cache()->lock('portfolio:chatbot:'.$owner.':lock', 10)->block(2, $callback);
    }

    private function cache(): Repository
    {
        return Cache::store(config('portfolio.chatbot.cache_store'));
    }
}
