<?php

use App\Services\VideoProgressSchema;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration {
    public function up(): void
    {
        // Shared, idempotent initializer also supports a Git-only rollout.
        app(VideoProgressSchema::class)->ensure();
    }

    public function down(): void
    {
        // A code rollback must not erase newly earned progress.
        throw new \RuntimeException('Do not drop saved video progress during a code rollback.');
    }
};
