<?php

namespace App\Jobs;

use App\Services\ChatbotConversationService;
use App\Services\ChatbotExecutionContext;
use App\Services\ChatbotPerformance;
use App\Services\ChatbotService;
use App\Services\ChatbotTaskStore;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Laravel\Ai\Responses\StreamedAgentResponse;
use Laravel\Ai\Streaming\Events\StreamEnd;
use RuntimeException;
use Throwable;

class GenerateChatbotResponse implements ShouldQueue
{
    use Queueable;

    public const TIMEOUT_SECONDS = 150;

    private const GENERATION_SECONDS = 60;

    public int $timeout = self::TIMEOUT_SECONDS;

    public int $tries = 1;

    public bool $failOnTimeout = true;

    public function __construct(
        public readonly string $owner,
        public readonly string $requestId,
        public readonly float $acceptedAt,
        public readonly float $dispatchedAt,
    ) {
        $this->onConnection('chatbot')->onQueue('chatbot');
    }

    public function handle(
        ChatbotTaskStore $tasks,
        ChatbotConversationService $conversation,
        ChatbotExecutionContext $context,
        ChatbotPerformance $performance,
    ): void {
        $performance->start($this->requestId, $this->acceptedAt, $this->dispatchedAt);
        $outcome = 'skipped';
        $locale = app()->getLocale();
        $previousOwner = $context->owner;
        $previousRoot = $context->rootUrl;
        $previousDeadline = $context->generationDeadline;

        try {
            $task = $tasks->claim($this->owner, $this->requestId);
            if ($task === null) {
                return;
            }

            $outcome = 'failed';
            $context->owner = $this->owner;
            $context->rootUrl = $task['root'];
            $context->generationDeadline = hrtime(true) + self::GENERATION_SECONDS * 1_000_000_000;
            app()->setLocale($task['locale']);
            $snapshot = $conversation->forSnapshot($task['conversation']);
            $generation = $snapshot->generation();
            $chatbot = app(ChatbotService::class, ['conversation' => $snapshot]);
            $checkAt = hrtime(true) + 1_000_000_000;
            $response = $chatbot->stream($task['message'], function (string $text) use ($tasks, $performance, &$outcome): void {
                if (! $tasks->append($this->owner, $this->requestId, $text)) {
                    $outcome = 'stopped';

                    throw new RuntimeException('Chatbot task is no longer active.');
                }

                $performance->first('ttft_ms');
            }, function () use ($tasks, $context, &$checkAt, &$outcome): void {
                $now = hrtime(true);
                if ($now >= $context->generationDeadline) {
                    throw new RuntimeException('Chatbot generation reached its time limit.');
                }

                if ($now >= $checkAt) {
                    $checkAt = $now + 1_000_000_000;
                    if (! $tasks->isRunning($this->owner, $this->requestId)) {
                        $outcome = 'stopped';

                        throw new RuntimeException('Chatbot task is no longer active.');
                    }
                }
            });

            if ($response instanceof StreamedAgentResponse && $response->events->whereInstanceOf(StreamEnd::class)->last()?->reason === 'length') {
                $outcome = 'incomplete';
                $tasks->finish($this->owner, $this->requestId, $outcome);
            } elseif ($chatbot->remember($generation, $task['message'], $response)) {
                $outcome = $tasks->finish($this->owner, $this->requestId, 'completed', $snapshot) ? 'completed' : 'stopped';
            } else {
                $tasks->finish($this->owner, $this->requestId, $outcome);
            }
        } catch (Throwable) {
            if ($outcome !== 'stopped') {
                $tasks->finish($this->owner, $this->requestId, 'failed');
                $outcome = 'failed';
            }
        } finally {
            $context->owner = $previousOwner;
            $context->rootUrl = $previousRoot;
            $context->generationDeadline = $previousDeadline;
            app()->setLocale($locale);
            $performance->finish($outcome);
        }
    }

    public function failed(): void
    {
        try {
            app(ChatbotTaskStore::class)->finish($this->owner, $this->requestId, 'failed');
        } catch (Throwable) {
            // An abandoned task also becomes terminal when its deadline expires.
        }
    }
}
