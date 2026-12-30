<?php

namespace App\Services;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Log;

class VideoProgressSchema
{
    public const TABLE = 'training_video_progress';

    /** This initializer is deliberately limited to one new table. No backfills, drops,
     * ALTERs, migration ledger writes or unrelated migrations. Safe on repeated calls. */
    public function ensure(): void
    {
        if (Schema::hasTable(self::TABLE)) {
            $this->assertReady();
            return;
        }

        $connection = DB::connection();
        $driver = $connection->getDriverName();
        $lockName = 'zd:video:'.substr(hash('sha256', $connection->getDatabaseName()), 0, 40);
        $locked = false;

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            // MySQL DDL implicitly commits: never run inside a business transaction.
            if ($connection->transactionLevel() > 0) {
                throw new \RuntimeException('Video table preparation requires a separate transaction.');
            }
            $lock = $connection->selectOne('SELECT GET_LOCK(?, 5) AS acquired', [$lockName], false);
            if ((int) ($lock->acquired ?? 0) !== 1) {
                throw new \RuntimeException('Video table preparation is busy.');
            }
            $locked = true;
        } elseif ($driver !== 'sqlite') {
            throw new \RuntimeException('Unsupported database for video table preparation.');
        }

        try {
            // Another worker or the explicit migration may have created it.
            if (!Schema::hasTable(self::TABLE)) {
                if (!Schema::hasColumns('users', ['id']) || !Schema::hasColumns('training_resources', ['id'])) {
                    throw new \RuntimeException('Existing portal schema is not ready.');
                }

                Schema::create(self::TABLE, function (Blueprint $table): void {
                    $table->id();
                    $table->foreignId('user_id')->constrained()->cascadeOnDelete();
                    $table->foreignId('resource_id')->constrained('training_resources')->cascadeOnDelete();
                    $table->json('watched_ranges');
                    $table->unsignedInteger('position_ms')->default(0);
                    $table->timestamps();
                    $table->unique(['user_id', 'resource_id']);
                });
            }
            $this->assertReady();
        } finally {
            if ($locked) {
                $connection->selectOne('SELECT RELEASE_LOCK(?) AS released', [$lockName], false);
            }
        }
    }

    private function assertReady(): void
    {
        if (!Schema::hasColumns(self::TABLE, ['id', 'user_id', 'resource_id', 'watched_ranges', 'position_ms', 'created_at', 'updated_at'])
            || !Schema::hasIndex(self::TABLE, ['user_id', 'resource_id'], 'unique')) {
            throw new \RuntimeException('The video table has an unexpected schema. No repair was attempted.');
        }
    }

    public function tryPrepare(): bool
    {
        try {
            $this->ensure();
            return true;
        } catch (\Throwable $exception) {
            // Avoid logging SQL, paths, credentials or learner data.
            try {
                Log::warning('video_progress_schema_not_ready', ['exception_type' => get_class($exception)]);
            } catch (\Throwable) {
                // A logging failure must not interrupt login.
            }
            return false;
        }
    }
}
