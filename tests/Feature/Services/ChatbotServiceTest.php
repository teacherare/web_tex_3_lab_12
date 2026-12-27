<?php

namespace Tests\Feature\Services;

use App\Ai\Agents\PortfolioAssistant;
use App\Services\ChatbotService;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Laravel\Ai\Attributes\MaxSteps;
use Laravel\Ai\Attributes\MaxTokens;
use Laravel\Ai\Attributes\Timeout;
use Laravel\Ai\Exceptions\ProviderOverloadedException;
use Laravel\Ai\Exceptions\RateLimitedException;
use Laravel\Ai\Prompts\AgentPrompt;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionClass;
use RuntimeException;
use Tests\TestCase;

class ChatbotServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['services.gemini.model' => 'test-primary', 'services.gemini.fallback_model' => 'test-fallback']);
        Http::preventStrayRequests();
    }

    public function test_agent_resolves_all_thirteen_tools_and_configures_limits(): void
    {
        $expected = [
            'GetPublicProfile', 'GetEducation', 'GetExperience', 'SearchPublications',
            'GetPublicationStatistics', 'SearchTeachings', 'GetStudentStatistics',
            'GetPublicAchievements', 'GetScientificMetrics', 'SearchOnlineBooks',
            'GetPublicStatistics', 'GetPublicPageLinks', 'SearchPublicationContent',
        ];

        $classes = array_map(static fn (string $name): string => 'App\\Ai\\Tools\\'.$name, $expected);
        $instances = [];
        foreach ($classes as $class) {
            $this->app->instance($class, $instances[] = app($class));
        }

        $agent = app(PortfolioAssistant::class);
        $this->assertSame($instances, $agent->tools());
        $reflection = new ReflectionClass($agent);
        $this->assertSame([8], $reflection->getAttributes(MaxSteps::class)[0]->getArguments());
        $this->assertSame([800], $reflection->getAttributes(MaxTokens::class)[0]->getArguments());
        $this->assertSame([25], $reflection->getAttributes(Timeout::class)[0]->getArguments());

        app()->setLocale('uz');
        $this->assertStringContainsString('Use Uzbek as the initial language', $agent->instructions());
        app()->setLocale('en');
        $this->assertStringContainsString('Use English as the initial language', $agent->instructions());
    }

    public function test_prompt_returns_text_from_configured_primary_gemini_model(): void
    {
        PortfolioAssistant::fake(['Portfolio summary.'])->preventStrayPrompts();

        $this->assertSame('Portfolio summary.', app(ChatbotService::class)->prompt('What does the author teach?'));
        PortfolioAssistant::assertPrompted(static fn (AgentPrompt $prompt): bool => $prompt->model === 'test-primary' && $prompt->timeout === 25
            && $prompt->prompt === 'What does the author teach?'
        );
        Http::assertNothingSent();
    }

    #[TestWith([429])]
    #[TestWith([503])]
    public function test_capacity_errors_try_the_configured_fallback_once(int $status): void
    {
        $models = [];
        PortfolioAssistant::fake(function ($prompt, $attachments, $provider, string $model) use (&$models, $status): string {
            $models[] = $model;
            if ($model === 'test-primary') {
                $this->throwCapacityError($status);
            }

            return 'Fallback answer.';
        })->preventStrayPrompts();

        $this->assertSame('Fallback answer.', app(ChatbotService::class)->prompt('Salom'));
        $this->assertSame(['test-primary', 'test-fallback'], $models);
        Http::assertNothingSent();
    }

    #[TestWith(['test-primary', 1])]
    #[TestWith(['test-fallback', 2])]
    public function test_exhausted_models_are_not_retried(string $fallback, int $attempts): void
    {
        config(['services.gemini.fallback_model' => $fallback]);
        $count = 0;
        PortfolioAssistant::fake(function () use (&$count): never {
            $count++;
            $this->throwCapacityError(503);
        })->preventStrayPrompts();

        try {
            app(ChatbotService::class)->prompt('Salom');
            $this->fail('Expected the request to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame(503, $exception->getCode());
            $this->assertSame($attempts, $count);
        }
    }

    public function test_non_streaming_reply_uses_the_same_public_output_filter(): void
    {
        PortfolioAssistant::fake(['Read '.route('pub').' or /storage/private/paper.pdf.'])->preventStrayPrompts();

        $answer = app(ChatbotService::class)->prompt('Where can I find the publications?');

        $this->assertStringContainsString(route('pub'), $answer);
        $this->assertStringNotContainsString('paper.pdf', $answer);
        Http::assertNothingSent();
    }

    private function throwCapacityError(int $status): never
    {
        $exception = new RequestException(new Response(new PsrResponse($status)));
        $class = $status === 429 ? RateLimitedException::class : ProviderOverloadedException::class;

        throw $class::forProvider('gemini', $status, $exception);
    }
}
