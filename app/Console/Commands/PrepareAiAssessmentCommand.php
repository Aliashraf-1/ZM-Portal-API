<?php

namespace App\Console\Commands;

use App\Services\AiAssessmentSchema;
use Illuminate\Console\Command;

class PrepareAiAssessmentCommand extends Command
{
    protected $signature = 'portal:prepare-ai-assessments';
    protected $description = 'Prepare only the additive AI job table without modifying existing records';

    public function handle(AiAssessmentSchema $schema): int
    {
        try {
            $schema->ensure();
            $this->info('AI assessment job storage is ready.');
            return self::SUCCESS;
        } catch (\Throwable) {
            $this->error('AI job storage could not be prepared. Check database privileges and existing schema. No historical migration was run.');
            return self::FAILURE;
        }
    }
}
