<?php
namespace App\Services;

use App\Exceptions\AiGenerationException;

class AiAssessmentSettings
{
    public const TYPES = ['multiple_choice','multiple_select','true_false','fill_blank','short_answer','long_answer','scenario','case_study','practical','analytical'];
    public const MANUAL = ['long_answer','scenario','case_study','practical','analytical'];

    public static function limits(): array
    {
        return [
            'maxQuestions' => max(25, min(500, (int) config('services.openai.max_questions', 200))),
            'batchSize' => max(1, min(10, (int) config('services.openai.batch_size', 5))),
            'dailyCalls' => max(1, min(500, (int) config('services.openai.daily_calls', 100))),
            'sourceCharacters' => max(6000, min(240000, (int) config('services.openai.engine_source_characters', 120000))),
            'outputTokens' => max(1000, min(12000, (int) config('services.openai.output_tokens', 6000))),
        ];
    }

    public static function provider(): array
    {
        $key = trim((string) config('services.openai.key'));
        $url = rtrim(trim((string) config('services.openai.url')), '/');
        $model = trim((string) config('services.openai.model'));
        if ($key === '' || $model === '' || !filter_var($url, FILTER_VALIDATE_URL) || parse_url($url, PHP_URL_SCHEME) !== 'https' || parse_url($url, PHP_URL_USER) || parse_url($url, PHP_URL_QUERY) || parse_url($url, PHP_URL_FRAGMENT)) {
            throw new AiGenerationException('Configure a valid backend OPENAI_API_KEY, HTTPS OPENAI_BASE_URL and OPENAI_MODEL. No provider key is available to the browser.', 503, 'ai_not_configured');
        }
        return [$key, $url, $model];
    }
}
