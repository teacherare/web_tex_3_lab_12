<?php

return [
    'site_launch_date' => env('SITE_LAUNCH_DATE'),
    'chatbot' => [
        'cache_store' => env('CHATBOT_CACHE_STORE', 'database'),
        'performance' => env('CHATBOT_PERFORMANCE', false),
        'history_messages' => 20,
        'context_messages' => 10,
        'context_characters' => 6000,
        'message_characters' => 3000,
        'publication_context_seconds' => 600,
        'publication_evidence_characters_per_day' => 3000,
    ],
    'publication_index' => [
        'chunk_words' => (int) env('PUBLICATION_CHUNK_WORDS', 300),
        'overlap_words' => (int) env('PUBLICATION_OVERLAP_WORDS', 50),
    ],
];
