<?php

namespace RobertBoes\Patchbay\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * @property string $app_id
 * @property string|null $server
 * @property int $connections
 * @property int $channels
 * @property int $messages_sent
 * @property int $messages_received
 */
class Metric extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    public function getTable(): string
    {
        return config('patchbay.metrics.table', 'patchbay_metrics');
    }

    public function getConnectionName(): ?string
    {
        return config('patchbay.connection') ?? parent::getConnectionName();
    }

    protected function casts(): array
    {
        return [
            'recorded_at' => 'datetime',
            'connections' => 'integer',
            'channels' => 'integer',
            'messages_sent' => 'integer',
            'messages_received' => 'integer',
        ];
    }

    /**
     * The minute a sample belongs to, or the interval when that is longer.
     * Servers sample on timers of their own, so within one interval every
     * server has been seen, though not at the same second.
     */
    public function moment(): string
    {
        $length = max(60, (int) config('patchbay.metrics.interval', 60));
        $at = $this->recorded_at;

        return $at->copy()->subSeconds($at->getTimestamp() % $length)->format('Y-m-d H:i');
    }

    /**
     * What the servers held between them across a set of samples. Connections
     * are a gauge, so several samples from one server are the same clients
     * seen again: each server counts once, at its highest.
     *
     * @param  Collection<int, self>  $samples
     */
    public static function connectionsHeld(Collection $samples): int
    {
        return (int) $samples
            ->groupBy('server')
            ->sum(fn(Collection $server) => $server->max('connections'));
    }
}
