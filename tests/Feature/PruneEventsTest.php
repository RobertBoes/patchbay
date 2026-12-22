<?php

namespace RobertBoes\Patchbay\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use RobertBoes\Patchbay\Models\Event;
use RobertBoes\Patchbay\Models\Metric;
use RobertBoes\Patchbay\Tests\TestCase;

class PruneEventsTest extends TestCase
{
    use RefreshDatabase;

    protected function event(string $name, Carbon $at): void
    {
        Event::create([
            'app_id' => '01m2sxpmj9wvk8jfmbwjq7k1kc',
            'direction' => Event::SENT,
            'event' => $name,
            'recorded_at' => $at,
        ]);
    }

    public function test_it_removes_events_past_the_retention(): void
    {
        config()->set('patchbay.events.retain_days', 1);

        $this->event('old', Carbon::now()->subDays(3));
        $this->event('recent', Carbon::now()->subMinutes(5));

        $this->artisan('patchbay:prune-events')->assertSuccessful();

        $this->assertSame(['recent'], Event::query()->pluck('event')->all());
    }

    public function test_the_retention_can_be_overridden(): void
    {
        config()->set('patchbay.events.retain_days', 30);

        $this->event('old', Carbon::now()->subDays(3));

        $this->artisan('patchbay:prune-events', ['--days' => 1])->assertSuccessful();

        $this->assertSame(0, Event::query()->count());
    }

    public function test_nothing_is_pruned_when_retention_is_disabled(): void
    {
        config()->set('patchbay.events.retain_days', null);

        $this->event('old', Carbon::now()->subYears(2));

        $this->artisan('patchbay:prune-events')->assertSuccessful();

        $this->assertSame(1, Event::query()->count());
    }

    #[DataProvider('retentionsThatAreNotDays')]
    public function test_a_retention_that_is_not_a_number_of_days_prunes_nothing(string $days): void
    {
        $this->event('kept', Carbon::now()->subYears(2));
        Metric::create(['app_id' => '01m2sxpmj9wvk8jfmbwjq7k1kc', 'recorded_at' => Carbon::now()->subYears(2)]);

        $this->artisan('patchbay:prune-events', ['--days' => $days])->assertFailed();
        $this->artisan('patchbay:prune-metrics', ['--days' => $days])->assertFailed();

        $this->assertSame(1, Event::query()->count());
        $this->assertSame(1, Metric::query()->count());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function retentionsThatAreNotDays(): array
    {
        return [
            'blank' => [''],
            'a word' => ['week'],
            'with a unit' => ['7d'],
            'a fraction' => ['0.5'],
            'negative' => ['-7'],
        ];
    }

    public function test_the_environment_hands_over_a_string(): void
    {
        config()->set('patchbay.events.retain_days', '1');

        $this->event('old', Carbon::now()->subDays(3));

        $this->artisan('patchbay:prune-events')->assertSuccessful();

        $this->assertSame(0, Event::query()->count());
    }
}
