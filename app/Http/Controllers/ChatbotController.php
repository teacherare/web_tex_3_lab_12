<?php

namespace App\Http\Controllers;

use App\Services\ChatbotConversationService;
use App\Services\ChatbotPerformance;
use App\Services\ChatbotService;
use App\Services\ChatbotTaskStore;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class ChatbotController extends Controller
{
    public function history(Request $request, ChatbotTaskStore $tasks, ChatbotConversationService $conversation): JsonResponse
    {
        return $this->json($tasks->history($this->owner($request), $conversation));
    }

    public function reset(Request $request, ChatbotTaskStore $tasks, ChatbotConversationService $conversation): JsonResponse
    {
        try {
            $tasks->reset($this->owner($request), $conversation);
        } catch (LockTimeoutException) {
            return $this->json(['message' => __('chatbot.busy')], 409);
        }

        return $this->history($request, $tasks, $conversation);
    }

    public function send(Request $request, ChatbotTaskStore $tasks, ChatbotConversationService $conversation, ChatbotPerformance $performance): JsonResponse
    {
        $startedAt = microtime(true);
        if ($request->allFiles() !== [] || array_diff(array_keys($request->except('_token')), ['message', 'submission_id']) !== []) {
            throw ValidationException::withMessages(['message' => __('chatbot.invalid')]);
        }
        $input = $request->validate([
            'message' => ['required', 'string', 'max:2000'],
            'submission_id' => ['sometimes', 'required', 'uuid'],
        ]);

        try {
            $task = $tasks->submit(
                $this->owner($request), $conversation, $input['message'],
                app()->getLocale(), $request->root(), $input['submission_id'] ?? null, $startedAt,
                localAnswer: ChatbotService::greeting($input['message']),
            );
        } catch (LockTimeoutException) {
            return $this->json(['message' => __('chatbot.busy')], 409);
        }

        if ($task['conflict']) {
            return $this->json(['message' => __('chatbot.busy')], 409);
        }
        if ($task['status'] === 'failed') {
            return $this->json(['id' => $task['id'], 'message' => __('chatbot.failed')], 503);
        }
        $performance->accepted($task['id'], $startedAt);

        return $this->json([
            'id' => $task['id'],
            'status' => $task['status'],
        ], 202);
    }

    public function status(Request $request, string $id, ChatbotTaskStore $tasks): JsonResponse
    {
        $input = $request->validate(['cursor' => ['sometimes', 'integer', 'min:0', 'max:24000']]);
        $task = $tasks->status($this->owner($request), $id, (int) ($input['cursor'] ?? 0));

        return $task === null ? $this->json([], 404) : $this->json($task);
    }

    public function cancel(Request $request, string $id, ChatbotTaskStore $tasks): JsonResponse
    {
        $owner = $this->owner($request);
        if ($tasks->status($owner, $id, 24000) === null) {
            return $this->json([], 404);
        }

        try {
            $tasks->finish($owner, $id, 'cancelled');
        } catch (LockTimeoutException) {
            return $this->json(['message' => __('chatbot.busy')], 409);
        }

        $task = $tasks->status($owner, $id, 24000);

        return $task === null ? $this->json([], 404) : $this->json(['id' => $id, 'status' => $task['status']]);
    }

    private function owner(Request $request): string
    {
        return ChatbotTaskStore::owner($request->session()->getId());
    }

    /** @param array<string, mixed> $payload */
    private function json(array $payload, int $status = 200): JsonResponse
    {
        return response()->json($payload, $status, ['Cache-Control' => 'no-store']);
    }
}
