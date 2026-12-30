<?php

// Register scheduled commands here if the portal adds background work later.


\Illuminate\Support\Facades\Artisan::command('portal:prepare-video-progress {--if-configured}', function () {
    if ($this->option('if-configured') && (!app()->environment('production') || !config('app.key'))) {
        $this->info('Video schema preparation skipped outside a configured production installation.');
        return 0;
    }
    if (!app(\App\Services\VideoProgressSchema::class)->tryPrepare()) {
        $this->error('Video schema preparation did not succeed. Existing tables were not changed.');
        return 1;
    }
    $this->info('Video progress table is ready.');
    return 0;
})->purpose('Prepare only the additive video progress table');
