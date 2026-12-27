<?php

namespace App\Console;

use App\Jobs\GenerateChatbotResponse;
use Illuminate\Foundation\Console\ServeCommand;
use Illuminate\Process\InvokedProcess;
use Illuminate\Support\Facades\Process;
use RuntimeException;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Process\Process as ServerProcess;

class ServePortfolio extends ServeCommand
{
    private ?InvokedProcess $chatbotWorker = null;

    private bool $registeredCleanup = false;

    protected function configureDefaults(): void
    {
        parent::configureDefaults();

        $this->getDefinition()->addOption(new InputOption(
            'without-chatbot', mode: InputOption::VALUE_NONE, description: 'Use an independently managed chatbot queue worker',
        ));
    }

    public function handle(): int
    {
        try {
            return parent::handle() ?? self::SUCCESS;
        } finally {
            $this->stopChatbotWorker();
        }
    }

    protected function startProcess($hasEnvironment): ServerProcess
    {
        $this->stopChatbotWorker();
        $server = parent::startProcess($hasEnvironment);

        if (! app()->environment('local') || $this->option('without-chatbot')) {
            return $server;
        }

        $command = [
            PHP_BINARY, base_path('artisan'), 'queue:work', 'chatbot', '--queue=chatbot',
            '--sleep=0.25', '--timeout='.GenerateChatbotResponse::TIMEOUT_SECONDS, '--tries=1', '--no-interaction',
        ];
        if ($environment = $this->option('env')) {
            $command[] = '--env='.$environment;
        }

        try {
            $this->chatbotWorker = Process::path(base_path())->forever()->quietly()->start($command);
            $this->components->info('Chatbot queue worker started.');
        } catch (RuntimeException) {
            $this->components->warn('Chatbot queue worker could not start. Check the application log.');
        }

        // ServeCommand may exit from a signal handler without reaching the finally block.
        if (! $this->registeredCleanup) {
            register_shutdown_function($this->stopChatbotWorker(...));
            $this->registeredCleanup = true;
        }

        return $server;
    }

    protected function handleProcessOutput(): callable
    {
        $handleServerOutput = parent::handleProcessOutput();

        return function (string $type, string $output) use ($handleServerOutput): void {
            $handleServerOutput($type, $output);

            if ($this->chatbotWorker !== null && ! $this->chatbotWorker->running()) {
                $this->chatbotWorker = null;
                $this->components->warn('Chatbot queue worker stopped. Restart the development server to start it again.');
            }
        };
    }

    private function stopChatbotWorker(): void
    {
        $this->chatbotWorker?->stop(1);
        $this->chatbotWorker = null;
    }
}
