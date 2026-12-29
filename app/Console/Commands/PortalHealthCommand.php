<?php

namespace App\Console\Commands;

use App\Services\PortalHealthCheck;
use Illuminate\Console\Command;

class PortalHealthCommand extends Command
{
    protected $signature = 'portal:health';
    protected $description = 'Check LMS readiness without changing any database records or schema';

    public function handle(PortalHealthCheck $health): int
    {
        $report = $health->inspect();
        $this->info('LMS release: '.$report['release']);
        foreach ($report['checks'] as $name => $ready) {
            $this->line(($ready ? 'PASS' : 'FAIL').' '.str_replace('_', ' ', $name));
        }
        foreach ($report['missing_schema'] as $item) $this->warn('Missing schema: '.$item);
        $this->line('AI provider: '.($report['ai_configured'] ? 'configured (no request sent)' : 'not configured'));
        if (!$report['checks']['schema']) {
            $this->warn('Inspect migration status and take a backup before planning any schema repair. This command changes nothing.');
        }
        return $report['ready'] ? self::SUCCESS : self::FAILURE;
    }
}
