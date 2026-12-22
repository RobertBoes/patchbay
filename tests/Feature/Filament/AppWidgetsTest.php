<?php

namespace RobertBoes\Patchbay\Tests\Feature\Filament;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use RobertBoes\Patchbay\Filament\Widgets\AppConnectionsChart;
use RobertBoes\Patchbay\Filament\Widgets\AppStats;
use RobertBoes\Patchbay\Filament\Widgets\ConnectionsChart;
use RobertBoes\Patchbay\Models\App;
use RobertBoes\Patchbay\Models\Metric;
use RobertBoes\Patchbay\Tests\FilamentTestCase;

class AppWidgetsTest extends FilamentTestCase
{
    use RefreshDatabase;

    protected function sample(
        App $app,
        int $connections = 0,
        int $sent = 0,
        int $received = 0,
        ?Carbon $at = null,
        ?string $server = null,
    ): void {
        Metric::create([
            'app_id' => $app->id,
            'server' => $server,
            'connections' => $connections,
            'channels' => 1,
            'messages_sent' => $sent,
            'messages_received' => $received,
            'recorded_at' => $at ?? Carbon::now(),
        ]);
    }

    public function test_the_stats_count_only_the_application_being_viewed(): void
    {
        $app = App::factory()->create();
        $other = App::factory()->create();

        $this->sample($app, sent: 40, received: 2);
        $this->sample($other, sent: 9_000, received: 9_000);

        Livewire::test(AppStats::class, ['record' => $app])
            ->assertSee('40')
            ->assertDontSee('9,000');
    }

    public function test_messages_are_totalled_across_the_window(): void
    {
        $app = App::factory()->create();

        $this->sample($app, sent: 10, at: Carbon::now()->subHours(2));
        $this->sample($app, sent: 15, at: Carbon::now()->subHour());

        Livewire::test(AppStats::class, ['record' => $app])->assertSee('25');
    }

    public function test_samples_older_than_the_window_are_left_out(): void
    {
        $app = App::factory()->create();

        $this->sample($app, sent: 777, at: Carbon::now()->subDays(3));

        Livewire::test(AppStats::class, ['record' => $app])->assertDontSee('777');
    }

    public function test_peak_connections_is_the_fleet_total_at_a_moment(): void
    {
        $app = App::factory()->create();
        $at = Carbon::now()->subHour();

        // Two servers holding 6 and 7 at the same moment peaks at 13, not 7.
        $this->sample($app, connections: 6, at: $at, server: 'one');
        $this->sample($app, connections: 7, at: $at, server: 'two');
        $this->sample($app, connections: 9, at: Carbon::now(), server: 'one');

        Livewire::test(AppStats::class, ['record' => $app])->assertSee('13');
    }

    public function test_the_peak_adds_up_servers_that_sample_seconds_apart(): void
    {
        $app = App::factory()->create();
        $at = Carbon::now()->subHour()->startOfMinute();

        $this->sample($app, connections: 60, at: $at->copy()->addSeconds(5), server: 'one');
        $this->sample($app, connections: 73, at: $at->copy()->addSeconds(40), server: 'two');

        Livewire::test(AppStats::class, ['record' => $app])->assertSee('133');
    }

    public function test_the_peak_adds_up_servers_that_sample_minutes_apart(): void
    {
        config()->set('patchbay.metrics.interval', 300);

        $app = App::factory()->create();
        $at = Carbon::createFromTimestamp(intdiv(Carbon::now()->subHour()->getTimestamp(), 300) * 300);

        $this->sample($app, connections: 60_000, at: $at->copy()->addSeconds(30), server: 'one');
        $this->sample($app, connections: 73_000, at: $at->copy()->addSeconds(170), server: 'two');

        Livewire::test(AppStats::class, ['record' => $app])->assertSee('133,000');
    }

    public function test_the_stats_hold_their_shape_before_the_first_sample(): void
    {
        $app = App::factory()->create();

        Livewire::test(AppStats::class, ['record' => $app])
            ->assertOk()
            ->assertSee('—');
    }

    public function test_the_chart_is_scoped_to_the_application(): void
    {
        $app = App::factory()->create();
        $other = App::factory()->create();
        $at = Carbon::now()->subHour();

        $this->sample($app, connections: 4, at: $at);
        $this->sample($other, connections: 11, at: $at);

        $chart = $this->chart();
        $chart->record = $app;

        $this->assertSame([4], $chart->data()['datasets'][0]['data']);

        Livewire::test(AppConnectionsChart::class, ['record' => $app])->assertOk();
    }

    public function test_the_chart_counts_a_server_once_a_minute_however_often_it_samples(): void
    {
        $app = App::factory()->create();
        $other = App::factory()->create();
        $minute = Carbon::now()->subHour()->startOfMinute();

        foreach ([0, 20, 40] as $second) {
            $at = $minute->copy()->addSeconds($second);

            $this->sample($app, connections: 5, sent: 1, at: $at, server: 'one');
            $this->sample($other, connections: 2, sent: 1, at: $at, server: 'one');
            $this->sample($app, connections: 4, received: 1, at: $at->copy()->addSeconds(3), server: 'two');
        }

        $chart = new class extends ConnectionsChart {
            public function data(): array
            {
                return $this->getData();
            }
        };

        [$connections, $messages] = $chart->data()['datasets'];

        $this->assertSame([11], $connections['data'], 'A gauge read three times is not three times the clients.');
        $this->assertSame([9], $messages['data'], 'Messages are counters, so every sample adds up.');
    }

    /**
     * getData() is protected, and the chart renders its payload through
     * Livewire's lazy load rather than the initial response.
     */
    protected function chart(): AppConnectionsChart
    {
        return new class extends AppConnectionsChart {
            public function data(): array
            {
                return $this->getData();
            }
        };
    }

    public function test_the_widgets_are_hidden_when_metrics_are_disabled(): void
    {
        config()->set('patchbay.metrics.enabled', false);

        $this->assertFalse(AppStats::canView());
        $this->assertFalse(AppConnectionsChart::canView());
    }
}
