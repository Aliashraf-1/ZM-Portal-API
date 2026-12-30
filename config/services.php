<?php

return [

    /*
    |--------------------------------------------------------------------------
    | OpenAI-compatible API (AI test generation)
    |--------------------------------------------------------------------------
    |
    | Used by the admin "Generate from PDFs / videos" feature. Configure the base URL, key,
    | and model in .env. Any OpenAI-compatible chat-completions endpoint works
    | (OpenAI, OpenRouter, LM Studio, Ollama, etc.). When OPENAI_API_KEY is
    | empty, AI generation is disabled and admins create questions manually.
    |
    */

    'openai' => [
        'url' => env('OPENAI_BASE_URL', 'https://api.openai.com/v1'),
        'key' => env('OPENAI_API_KEY'),
        'model' => env('OPENAI_MODEL', 'gpt-4o-mini'),
        'timeout_seconds' => (int) env('OPENAI_TIMEOUT_SECONDS', 60),
        'max_source_characters' => (int) env('AI_MAX_SOURCE_CHARACTERS', 60000),
        'max_questions' => (int) env('AI_MAX_QUESTIONS', 200),
        'batch_size' => (int) env('AI_BATCH_SIZE', 5),
        'daily_calls' => (int) env('AI_DAILY_CALLS_PER_ADMIN', 100),
        'engine_source_characters' => (int) env('AI_ENGINE_SOURCE_CHARACTERS', 120000),
        'output_tokens' => (int) env('AI_BATCH_OUTPUT_TOKENS', 6000),
        'batch_timeout' => (int) env('AI_BATCH_TIMEOUT_SECONDS', 25),
        'max_pdf_bytes' => (int) env('AI_MAX_PDF_BYTES', 20 * 1024 * 1024),
    ],

];
