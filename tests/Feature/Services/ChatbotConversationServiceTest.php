<?php

namespace Tests\Feature\Services;

use App\Ai\Agents\PortfolioAssistant;
use App\Models\User;
use App\Services\ChatbotConversationService;
use App\Services\ChatbotService;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Http;
use Laravel\Ai\Prompts\AgentPrompt;
use Laravel\Ai\Responses\AgentResponse;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\TextUsage;
use Laravel\Ai\Responses\Data\ToolResult;
use RuntimeException;
use Tests\TestCase;

class ChatbotConversationServiceTest extends TestCase
{
    public function test_two_guest_sessions_keep_separate_histories_across_requests(): void
    {
        $handler = new ArraySessionHandler(120);
        $first = new Store('site', $handler);
        $first->start();
        $chat = $this->usingSession($first);
        $chat->saveCompletedTurn($chat->generation(), 'First guest question', 'First guest answer');
        $first->save();

        $second = new Store('site', $handler);
        $second->start();
        $other = $this->usingSession($second);
        $this->assertGuest();
        $this->assertSame([], $other->history());
        $other->saveCompletedTurn($other->generation(), 'Second guest question', 'Second guest answer');
        $second->save();

        $nextRequest = new Store('site', $handler, $first->getId());
        $nextRequest->start();
        $this->assertSame(['First guest question', 'First guest answer'], array_column($this->usingSession($nextRequest)->history(), 'content'));
    }

    public function test_history_and_context_have_separate_limits(): void
    {
        $chat = app(ChatbotConversationService::class);
        $generation = $chat->generation();
        for ($turn = 1; $turn <= 12; $turn++) {
            $chat->saveCompletedTurn($generation, "Question {$turn}", "Answer {$turn}");
        }

        $this->assertCount(20, $chat->history());
        $this->assertCount(10, $chat->context());
        $this->assertSame('Question 3', $chat->history()[0]['content']);
        $this->assertSame('Question 8', $chat->context()[0]['content']);

        config(['portfolio.chatbot.context_characters' => 8]);
        $this->assertSame(['Ques', 'Answ'], array_column($chat->context(), 'content'));
    }

    public function test_new_conversation_preserves_session_state_and_rejects_old_completions(): void
    {
        session()->put(['locale' => 'uz', '_token' => 'csrf', 'login_state' => 12, 'request_count' => 4]);
        $chat = app(ChatbotConversationService::class);
        $generation = $chat->generation();
        $chat->saveCompletedTurn($generation, 'Question', 'Answer /storage/private/paper.pdf', [19, 4, 19]);
        $this->assertSame([19, 4], $chat->publicationIds());
        $this->assertStringNotContainsString('paper.pdf', $chat->history()[1]['content']);

        $this->assertNotSame($generation, $chat->startNew());
        $this->assertFalse($chat->saveCompletedTurn($generation, 'Old question', 'Late answer', [99]));
        $this->assertSame([], $chat->history());
        $this->assertSame([], $chat->publicationIds());
        $this->assertSame(['locale' => 'uz', '_token' => 'csrf', 'login_state' => 12, 'request_count' => 4],
            session()->only(['locale', '_token', 'login_state', 'request_count']));
    }

    public function test_publication_order_expires_without_clearing_history(): void
    {
        $chat = app(ChatbotConversationService::class);
        $chat->saveCompletedTurn($chat->generation(), 'Publications', 'Here are the results.', [32, 11]);
        $this->travel(601)->seconds();
        $this->assertSame([], $chat->publicationIds());
        $this->assertCount(2, $chat->history());
    }

    public function test_sdk_receives_previous_messages_and_saves_only_completed_turns(): void
    {
        Http::preventStrayRequests();
        config(['services.gemini.model' => 'test-primary', 'services.gemini.fallback_model' => 'test-secondary']);
        $chat = app(ChatbotConversationService::class);
        $chat->saveCompletedTurn($chat->generation(), 'Previous question', 'Previous answer', [12, 5]);
        PortfolioAssistant::fake(['New answer'])->preventStrayPrompts();
        $service = app(ChatbotService::class);

        $this->assertSame('New answer', $service->prompt('New question'));
        PortfolioAssistant::assertPrompted(static fn (AgentPrompt $prompt): bool => $prompt->prompt === 'New question'
            && array_column($prompt->messages, 'content') === ['Previous question', 'Previous answer']
            && str_contains($prompt->agent->instructions(), '[12, 5]')
        );
        $this->assertCount(4, $chat->history());

        PortfolioAssistant::fake(static fn () => throw new RuntimeException('Simulated failure'))->preventStrayPrompts();
        try {
            $service->prompt('Failed question');
            $this->fail('The simulated request must fail.');
        } catch (RuntimeException) {
            $this->assertCount(4, $chat->history());
            $this->assertSame('New answer', $chat->history()[3]['content']);
        }
        Http::assertNothingSent();
    }

    public function test_completed_result_keeps_publication_order_and_excludes_tool_payloads(): void
    {
        $this->actingAs(new User);
        $chat = app(ChatbotConversationService::class);
        $excerpt = 'Raw document passage.';
        $response = (new AgentResponse('test', 'Summary. '.$excerpt, new TextUsage, new Meta))
            ->withToolCallsAndResults(collect(), collect([
                new ToolResult('search', 'SearchPublications', [], [
                    ['id' => 18, 'title' => 'Internal result payload'],
                    ['id' => 7],
                ]),
                new ToolResult('content', 'SearchPublicationContent', [], ['excerpts' => [$excerpt]]),
            ]));

        app(ChatbotService::class)->remember($chat->generation(), 'Question', $response);

        $this->assertSame([18, 7], $chat->publicationIds());
        $this->assertSame(['Question', 'Summary. [...]'], array_column($chat->history(), 'content'));
        $this->assertStringNotContainsString('Internal result payload', json_encode(session()->all(), JSON_THROW_ON_ERROR));
        $chat->startNew();
        $this->assertAuthenticated();
    }

    private function usingSession(Store $store): ChatbotConversationService
    {
        $this->app->instance('session.store', $store);

        return app(ChatbotConversationService::class);
    }
}
