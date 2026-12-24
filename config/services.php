<?php

return [
    'training_ai' => [
        // OpenAI-compatible chat-completions endpoint. All values stay server-side.
        'url' => env('TRAINING_AI_API_URL'),
        'key' => env('TRAINING_AI_API_KEY'),
        'model' => env('TRAINING_AI_MODEL'),
    ],
    'training_pdf' => [
        'pdftotext_binary' => env('PDFTOTEXT_BINARY', 'pdftotext'),
    ],
];
