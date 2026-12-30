<?php
use App\Services\AiAssessmentSchema;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration {
    public function up(): void { app(AiAssessmentSchema::class)->ensure(); }
    public function down(): void { throw new \RuntimeException('AI job history must survive code rollback.'); }
};
