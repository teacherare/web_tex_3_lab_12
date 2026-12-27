<?php

namespace Tests\Feature\Jobs;

use App\Ai\Agents\PortfolioAssistant;
use App\Ai\Tools\SearchPublicationContent;
use App\Jobs\GenerateChatbotResponse;
use App\Models\Publication;
use App\Models\PublicationChunk;
use App\Services\ChatbotConversationService;
use App\Services\ChatbotExecutionContext;
use App\Services\ChatbotTaskStore;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\TextUsage;
use Laravel\Ai\Responses\StreamableAgentResponse;
use Laravel\Ai\Streaming\Events\StreamEnd;
use Laravel\Ai\Streaming\Events\TextDelta;
use Laravel\Ai\Tools\Request;
use Tests\TestCase;

class GenerateChatbotResponseTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        config([
            'services.gemini.model' => 'test-primary',
            'services.gemini.fallback_model' => 'test-fallback',
        ]);
        $this->withCredentials()->withCookie(config('session.cookie'), str_repeat('a', 40));
    }

    public function test_database_worker_uses_the_dedicated_queue_and_does_not_serialize_conversation_text(): void
    {
        $id = null;
        PortfolioAssistant::fake(function () use (&$id): string {
            $this->get(route('edu'))->assertOk();
            $this->getJson(route('chatbot.status', $id))->assertOk()->assertJsonPath('status', 'running');

            return 'A public answer.';
        })->preventStrayPrompts();
        $id = $this->postJson(route('chatbot.send'), ['message' => 'Synthetic research question'])->assertAccepted()->json('id');
        PortfolioAssistant::assertNeverPrompted();

        $this->getJson(route('chatbot.status', $id))->assertOk()->assertJsonPath('status', 'queued');
        PortfolioAssistant::assertNeverPrompted();

        $queue = Queue::connection('chatbot');
        $this->assertSame(0, $queue->size('default'));
        $job = $queue->pop('chatbot');
        $this->assertNotNull($job);
        $this->assertStringNotContainsString('Synthetic research question', $job->getRawBody());
        $job->fire();

        $this->assertSame(0, $queue->size('chatbot'));
        $this->getJson(route('chatbot.status', $id))
            ->assertOk()->assertJsonPath('status', 'completed')->assertJsonPath('text', 'A public answer.');
    }

    public function test_provider_http_requests_only_get_the_remaining_generation_time(): void
    {
        Queue::fake([GenerateChatbotResponse::class]);
        $seen = [];
        Http::fake(function ($request, array $options) use (&$seen) {
            $seen[] = [$options['timeout'], $options['connect_timeout'], $options['read_timeout'] ?? null];

            return Http::response();
        });

        PortfolioAssistant::fake(static function (): string {
            Http::timeout(120)->connectTimeout(8)->get('https://gemini.test/interactions');
            app(ChatbotExecutionContext::class)->generationDeadline = hrtime(true) - 1;
            Http::timeout(120)->get('https://gemini.test/interactions');

            return 'This answer arrived after the deadline.';
        })->preventStrayPrompts();

        $id = $this->postJson(route('chatbot.send'), ['message' => 'Synthetic research question'])
            ->assertAccepted()->json('id');
        $job = Queue::pushed(GenerateChatbotResponse::class)->sole();
        $this->app->call([$job, 'handle']);

        $this->getJson(route('chatbot.status', $id))->assertJsonPath('status', 'failed')->assertJsonPath('text', '');
        $this->assertCount(1, $seen);
        $this->assertGreaterThan(0, $seen[0][0]);
        $this->assertLessThanOrEqual(60, $seen[0][0]);
        $this->assertSame(min(8.0, $seen[0][0]), $seen[0][1]);
        $this->assertSame($seen[0][0], $seen[0][2]);

        Http::timeout(120)->get('https://gemini.test/unrelated');
        $this->assertSame(120, $seen[1][0]);
    }

    public function test_running_job_cannot_publish_more_chunks_or_save_history_after_reset(): void
    {
        Queue::fake([GenerateChatbotResponse::class]);
        $tasks = app(ChatbotTaskStore::class);
        $conversation = app(ChatbotConversationService::class);
        $owner = ChatbotTaskStore::owner(str_repeat('a', 40));
        $id = $this->postJson(route('chatbot.send'), ['message' => 'Research question'])->assertAccepted()->json('id');
        $agent = $this->mock(PortfolioAssistant::class);
        $agent->shouldReceive('withMessages')->once()->andReturnSelf();
        $agent->shouldReceive('stream')->once()->andReturn(new StreamableAgentResponse('running-test', function () use ($tasks, $conversation, $owner, $id): iterable {
            yield new TextDelta('first', 'answer', 'First visible sentence. ', time());
            $this->assertSame('First visible sentence. ', $tasks->status($owner, $id, 0)['text']);
            $this->assertSame('', $tasks->status($owner, $id, 1)['text']);
            $tasks->reset($owner, $conversation);
            yield new TextDelta('second', 'answer', 'Old sentence after reset. ', time());
            yield new StreamEnd('end', 'stop', new TextUsage, time());
        }, new Meta));
        $this->app->bind(PortfolioAssistant::class, static fn () => $agent);

        $job = Queue::pushed(GenerateChatbotResponse::class)->sole();
        $this->app->call([$job, 'handle']);

        $this->getJson(route('chatbot.status', $id))->assertNotFound();
        $this->getJson(route('chatbot.history'))->assertJsonPath('messages', [])->assertJsonPath('task', null);
    }

    public function test_failed_job_hook_releases_the_conversation_for_the_next_request(): void
    {
        Queue::fake([GenerateChatbotResponse::class]);
        $id = $this->postJson(route('chatbot.send'), ['message' => 'Worker failed'])->assertAccepted()->json('id');
        Queue::pushed(GenerateChatbotResponse::class)->sole()->failed();

        $this->getJson(route('chatbot.status', $id))->assertJsonPath('status', 'failed')->assertJsonPath('text', '');
        $this->postJson(route('chatbot.send'), ['message' => 'Next question'])->assertAccepted();
    }

    public function test_document_budget_survives_reset_in_jobs_without_an_http_session(): void
    {
        Queue::fake([GenerateChatbotResponse::class]);
        Storage::fake('local')->put('publications/word/budget.docx', 'synthetic document');
        $paper = Publication::create(['category' => 'book', 'title' => 'Budget test', 'word_file' => 'publications/word/budget.docx']);
        $paper->updateQuietly(['allow_ai_analysis' => true]);
        PublicationChunk::factory()->for($paper)->create([
            'chunk_index' => 0, 'text' => 'AI supports experiments. Separate context follows.',
            'file_hash' => hash('sha256', 'synthetic document'),
        ]);
        config(['portfolio.chatbot.publication_evidence_characters_per_day' => 30]);
        $outcomes = [];
        PortfolioAssistant::fake(function () use ($paper, &$outcomes): string {
            $request = new Request(['publication_id' => $paper->id, 'query' => 'AI']);
            $outcomes[] = json_decode(app(SearchPublicationContent::class)->handle($request), true)['status'];

            return 'Synthetic response.';
        })->preventStrayPrompts();

        $first = $this->postJson(route('chatbot.send'), ['message' => 'Read the paper'])->assertAccepted()->json('id');
        request()->setLaravelSession(new Store('unrelated', new ArraySessionHandler(1)));
        $job = Queue::pushed(GenerateChatbotResponse::class, fn ($job): bool => $job->requestId === $first)->sole();
        $this->app->call([$job, 'handle']);
        $this->postJson(route('chatbot.reset'))->assertOk();
        $second = $this->postJson(route('chatbot.send'), ['message' => 'Read another section'])->assertAccepted()->json('id');
        request()->setLaravelSession(new Store('another', new ArraySessionHandler(1)));
        $job = Queue::pushed(GenerateChatbotResponse::class, fn ($job): bool => $job->requestId === $second)->sole();
        $this->app->call([$job, 'handle']);

        $this->assertSame(['ok', 'budget_exhausted'], $outcomes);
    }
}
