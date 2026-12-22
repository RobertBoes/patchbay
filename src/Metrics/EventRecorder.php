<?php

namespace RobertBoes\Patchbay\Metrics;

use Illuminate\Support\Carbon;
use Laravel\Reverb\Application;
use Laravel\Reverb\Loggers\Log;
use RobertBoes\Patchbay\Concerns\InsertsInChunks;
use RobertBoes\Patchbay\Models\Event;

/**
 * Keeps the last events an application carried, so a dashboard can answer
 * what went out and what came back rather than only how much did.
 *
 * Events are buffered and written together on the timers of the stats and the
 * metrics: a write per message would put the database in the path of every
 * frame the server handles. The buffer is capped, so a burst costs a bounded
 * amount of memory and drops the oldest rather than growing without end.
 */
class EventRecorder
{
    use InsertsInChunks;

    /** @var array<int, array<string, mixed>> */
    protected array $buffered = [];

    public function __construct(
        protected string $model,
        protected ?string $server = null,
        protected int $limit = 500,
        protected int $payloadLength = 1000,
        protected bool $recordsPayloads = true,
    ) {
        //
    }

    public function sent(Application $application, string $message): void
    {
        $this->record($application, Event::SENT, $message);
    }

    public function received(Application $application, string $message): void
    {
        $this->record($application, Event::RECEIVED, $message);
    }

    protected function record(Application $application, string $direction, string $message): void
    {
        $decoded = json_decode($message, associative: true);

        if (! is_array($decoded) || ! is_string($event = $decoded['event'] ?? null)) {
            return;
        }

        $channel = $decoded['channel'] ?? null;

        $this->buffered[] = [
            'app_id' => $application->id(),
            'server' => $this->server,
            'direction' => $direction,
            'event' => $this->text($event, 255),
            'channel' => is_string($channel) ? $this->text($channel, 255) : null,
            'payload' => $this->payload($decoded),
            'recorded_at' => Carbon::now(),
        ];

        // Dropping the oldest keeps a burst from growing the buffer without
        // end; the rows that survive are the ones nearest to now.
        if (count($this->buffered) > $this->limit) {
            array_shift($this->buffered);
        }
    }

    /**
     * @param  array<string, mixed>  $decoded
     */
    protected function payload(array $decoded): ?string
    {
        if (! $this->recordsPayloads || ! array_key_exists('data', $decoded)) {
            return null;
        }

        $data = is_string($decoded['data']) ? $decoded['data'] : json_encode($decoded['data']);

        if (! is_string($data)) {
            return null;
        }

        return $this->text($data, $this->payloadLength);
    }

    /**
     * Clients choose what is in here. PostgreSQL has no way to store a null
     * byte and refuses the whole statement, so one client could otherwise
     * keep every application's events out of the log.
     */
    protected function text(string $value, int $length): string
    {
        return mb_substr(str_replace("\0", '', $value), 0, $length);
    }

    public function flush(): int
    {
        if ($this->buffered === []) {
            return 0;
        }

        $rows = $this->buffered;
        $this->buffered = [];

        $this->insertInChunks($rows);

        Log::info('Patchbay Events Recorded', (string) count($rows));

        return count($rows);
    }
}
