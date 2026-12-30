<?php
namespace App\Services;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class AiAssessmentSchema
{
    public const TABLE = 'training_ai_generation_jobs';

    public function ensure(): void
    {
        if (Schema::hasTable(self::TABLE)) { $this->verify(); return; }
        $db = DB::connection();
        $driver = $db->getDriverName();
        $name = 'zd:ai:'.substr(hash('sha256', $db->getDatabaseName()), 0, 40);
        $locked = false;
        if (in_array($driver, ['mysql','mariadb'], true)) {
            if ($db->transactionLevel() > 0) throw new \RuntimeException('Prepare AI schema outside transactions.');
            $lock = $db->selectOne('SELECT GET_LOCK(?, 5) AS acquired', [$name], false);
            if ((int) ($lock->acquired ?? 0) !== 1) throw new \RuntimeException('AI schema preparation is busy.');
            $locked = true;
        } elseif ($driver !== 'sqlite') throw new \RuntimeException('Unsupported database.');
        try {
            if (!Schema::hasTable(self::TABLE)) {
                if (!Schema::hasColumns('users', ['id']) || !Schema::hasColumns('training_tests', ['id']) || !Schema::hasColumns('training_courses', ['id'])) throw new \RuntimeException('Portal schema not ready.');
                Schema::create(self::TABLE, function (Blueprint $table): void {
                    $table->uuid('id')->primary();
                    $table->foreignId('user_id')->constrained()->cascadeOnDelete();
                    $table->foreignId('course_id')->constrained('training_courses')->cascadeOnDelete();
                    $table->foreignId('test_id')->nullable()->constrained('training_tests')->nullOnDelete();
                    $table->string('status', 24);
                    $table->json('settings');
                    $table->json('sources');
                    $table->json('plan');
                    $table->json('state');
                    $table->timestamps();
                    $table->index(['user_id','created_at']);
                    $table->index(['course_id','status']);
                });
            }
            $this->verify();
        } finally {
            if ($locked) $db->selectOne('SELECT RELEASE_LOCK(?) AS released', [$name], false);
        }
    }

    private function verify(): void
    {
        if (!Schema::hasColumns(self::TABLE, ['id','user_id','course_id','test_id','status','settings','sources','plan','state','created_at','updated_at'])) throw new \RuntimeException('Unexpected AI job schema. No repair performed.');
    }
}
