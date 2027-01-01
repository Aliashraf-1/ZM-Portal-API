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

    'video_analysis' => [
        'ffmpeg' => env('AI_VIDEO_FFMPEG', '/usr/bin/ffmpeg'),
        'ffprobe' => env('AI_VIDEO_FFPROBE', '/usr/bin/ffprobe'),
        'provider' => env('AI_TRANSCRIPTION_PROVIDER', 'auto'),
        'key' => env('AI_TRANSCRIPTION_API_KEY'),
        'model' => env('AI_TRANSCRIPTION_MODEL'),
        'visual' => (bool) env('AI_VIDEO_VISUAL_ANALYSIS', false),
        'native_upload_timeout' => (int) env('AI_VIDEO_NATIVE_UPLOAD_TIMEOUT', 170),
        'native_clip_seconds' => (int) env('AI_VIDEO_NATIVE_CLIP_SECONDS', 180),
        'max_minutes' => (int) env('AI_VIDEO_MAX_MINUTES', 120),
        'max_calls' => (int) env('AI_VIDEO_MAX_CALLS', 80),
        'daily_calls' => (int) env('AI_VIDEO_DAILY_CALLS_PER_ADMIN', 80),
    ],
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
        'daily_review_calls' => (int) env('AI_DAILY_REVIEW_CALLS_PER_ADMIN', 20),
        'ocr_enabled' => (bool) env('AI_OCR_ENABLED', false),
        'ocr_pdfinfo' => env('AI_OCR_PDFINFO', '/usr/bin/pdfinfo'),
        'ocr_pdftoppm' => env('AI_OCR_PDFTOPPM', '/usr/bin/pdftoppm'),
        'ocr_tesseract' => env('AI_OCR_TESSERACT', '/usr/bin/tesseract'),
        'ocr_languages' => env('AI_OCR_LANGUAGES', 'eng'),
        'ocr_max_pages' => (int) env('AI_OCR_MAX_PAGES', 10),
        'ocr_timeout' => (int) env('AI_OCR_TIMEOUT_SECONDS', 45),
        'max_pdf_bytes' => (int) env('AI_MAX_PDF_BYTES', 20 * 1024 * 1024),
    ],

];
