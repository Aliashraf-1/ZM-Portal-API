<?php

return [

    /*
    |--------------------------------------------------------------------------
    | OpenAI-compatible API (AI test generation)
    |--------------------------------------------------------------------------
    |
    | Used by the admin "Generate test" feature. Configure the base URL, key,
    | and model in .env. Any OpenAI-compatible chat-completions endpoint works
    | (OpenAI, OpenRouter, LM Studio, Ollama, etc.). When OPENAI_API_KEY is
    | empty, AI generation is disabled and admins create questions manually.
    |
    */

    'openai' => [
        'url' => env('OPENAI_BASE_URL', 'https://api.openai.com/v1'),
        'key' => env('OPENAI_API_KEY'),
        'model' => env('OPENAI_MODEL', 'gpt-4o-mini'),
    ],

];
