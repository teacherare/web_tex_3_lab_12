@inject('portfolioLinks', 'App\Services\PublicPageLinkService')
<aside class="portfolio-chat" data-chatbot
    data-history="{{ route('chatbot.history') }}" data-send="{{ route('chatbot.send') }}"
    data-reset="{{ route('chatbot.reset') }}" data-token="{{ csrf_token() }}"
    data-status="{{ route('chatbot.status', ['id' => '__id__']) }}"
    data-cancel="{{ route('chatbot.cancel', ['id' => '__id__']) }}"
    data-links="{{ json_encode(array_values($portfolioLinks->links()), JSON_THROW_ON_ERROR) }}"
    data-failed="{{ __('chatbot.failed') }}" data-limited="{{ __('chatbot.limited') }}"
    data-incomplete="{{ __('chatbot.incomplete') }}" data-busy="{{ __('chatbot.busy') }}"
    data-queue-timeout="{{ __('chatbot.queue_timeout') }}"
    data-expired="{{ __('chatbot.expired') }}" data-invalid="{{ __('chatbot.invalid') }}">
    <button type="button" class="btn btn-primary portfolio-chat-launch" data-chat-open
        aria-label="{{ __('chatbot.open') }}" data-unread-label="{{ __('chatbot.unread') }}"
        aria-controls="portfolio-chat-panel" aria-expanded="false">
        <svg viewBox="0 0 24 24" width="26" height="26" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true">
            <path d="M4 5h16v11H9l-5 4V5Z" stroke-linejoin="round"/>
            <path d="M8 10h8m-8 3h5" stroke-linecap="round"/>
        </svg>
        <span class="portfolio-chat-unread" data-chat-unread aria-hidden="true" hidden></span>
    </button>
    <section id="portfolio-chat-panel" class="portfolio-chat-panel" data-chat-panel
        aria-labelledby="portfolio-chat-title" hidden>
        <span class="portfolio-chat-resize" data-chat-resize aria-hidden="true"></span>
        <header class="portfolio-chat-header">
            <span class="portfolio-chat-avatar" aria-hidden="true">✦</span>
            <div class="flex-grow-1">
                <h2 id="portfolio-chat-title">{{ __('chatbot.title') }}</h2>
                <p>{{ __('chatbot.subtitle') }}</p>
            </div>
            <button type="button" data-chat-reset title="{{ __('chatbot.reset') }}" aria-label="{{ __('chatbot.reset') }}">＋</button>
            <button type="button" data-chat-maximize title="{{ __('chatbot.maximize') }}" aria-label="{{ __('chatbot.maximize') }}">
                <svg viewBox="0 0 20 20" aria-hidden="true"><rect x="4" y="4" width="12" height="12" rx="1"/></svg>
            </button>
            <button type="button" data-chat-restore title="{{ __('chatbot.restore') }}" aria-label="{{ __('chatbot.restore') }}" hidden>
                <svg viewBox="0 0 20 20" aria-hidden="true"><path d="M7 6V4h9v9h-2"/><rect x="4" y="7" width="9" height="9" rx="1"/></svg>
            </button>
            <button type="button" data-chat-minimize title="{{ __('chatbot.minimize') }}" aria-label="{{ __('chatbot.minimize') }}">
                <svg viewBox="0 0 20 20" aria-hidden="true"><path d="M4 13h12"/></svg>
            </button>
            <button type="button" data-chat-close title="{{ __('chatbot.close') }}" aria-label="{{ __('chatbot.close') }}">×</button>
        </header>
        <div class="portfolio-chat-thread" data-chat-thread>
            <div data-chat-welcome>
                <p class="portfolio-chat-bubble">{{ __('chatbot.welcome') }}</p>
                <div class="portfolio-chat-suggestions">
                    @foreach (__('chatbot.questions') as $question)
                        <button type="button" class="btn btn-sm btn-outline-primary" data-chat-question>{{ $question }}</button>
                    @endforeach
                </div>
            </div>
            <div data-chat-messages></div>
        </div>
        <div class="portfolio-chat-status" role="status">
            <span data-chat-working hidden>
                <span class="spinner-border spinner-border-sm" aria-hidden="true"></span>
                <span data-chat-queued-label hidden>{{ __('chatbot.queued') }}</span>
                <span data-chat-working-label>{{ __('chatbot.working') }}</span>
            </span>
            <span data-chat-error></span>
            <button type="button" class="btn btn-sm btn-outline-primary" data-chat-retry hidden>{{ __('chatbot.retry') }}</button>
            <button type="button" class="btn btn-sm btn-outline-secondary" data-chat-cancel-button hidden>{{ __('chatbot.cancel') }}</button>
        </div>
        <form class="portfolio-chat-form" data-chat-form>
            <textarea class="form-control" rows="2" maxlength="2000" required
                aria-label="{{ __('chatbot.placeholder') }}" placeholder="{{ __('chatbot.placeholder') }}"></textarea>
            <button class="btn btn-primary" type="submit">{{ __('chatbot.send') }}</button>
        </form>
    </section>
</aside>
