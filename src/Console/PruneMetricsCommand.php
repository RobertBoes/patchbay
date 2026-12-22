<?php

namespace RobertBoes\Patchbay\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

class PruneMetricsCommand extends Command
{
    protected $signature = 'patchbay:prune-metrics {--days= : Override the configured retention}';

    protected $description = 'Delete metric samples older than the configured retention';

    public function handle(): int
    {
        $days = $this->option('days') ?? config('patchbay.metrics.retain_days');

        if ($days === null) {
            $this->components->info('Retention is disabled, so nothing was pruned.');

            return self::SUCCESS;
        }

        // Cast, anything that is not a number is zero days, which is every row.
        $days = filter_var($days, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);

        if ($days === false) {
            $this->components->error('The retention must be a whole number of days, so nothing was pruned.');

            return self::FAILURE;
        }

        $model = config('patchbay.metrics.model', \RobertBoes\Patchbay\Models\Metric::class);
        $before = Carbon::now()->subDays($days);

        $deleted = $model::query()->where('recorded_at', '<', $before)->delete();

        $this->components->info("Pruned {$deleted} sample(s) recorded before {$before->toDateTimeString()}.");

        return self::SUCCESS;
    }
}
