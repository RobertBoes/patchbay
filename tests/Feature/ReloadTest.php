<?php

namespace RobertBoes\Patchbay\Tests\Feature;

use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use React\EventLoop\LoopInterface;
use React\EventLoop\TimerInterface;
use RobertBoes\Patchbay\ApplicationFactory;
use RobertBoes\Patchbay\Contracts\AppSource;
use RobertBoes\Patchbay\Contracts\ReloadDriver;
use RobertBoes\Patchbay\Models\App;
use RobertBoes\Patchbay\Internal\InternalApp;
use RobertBoes\Patchbay\Registry;
use RobertBoes\Patchbay\Reload\AppChange;
use RobertBoes\Patchbay\Reload\CacheReloadDriver;
use RobertBoes\Patchbay\Reloader;
use RobertBoes\Patchbay\Tests\TestCase;
use RuntimeException;

class ReloadTest extends TestCase
{
    use RefreshDatabase;

    protected function driver(): CacheReloadDriver
    {
        return $this->app->make(ReloadDriver::class);
    }

    protected function reloader(): Reloader
    {
        return $this->app->make(Reloader::class);
    }

    /**
     * @return array{changes: array<int, AppChange>, desynced: bool}
     */
    protected function drain(): array
    {
        $changes = [];
        $desynced = false;

        $this->driver()->drain(
            function (AppChange $change) use (&$changes) {
                $changes[] = $change;
            },
            function () use (&$desynced) {
                $desynced = true;
            },
        );

        return ['changes' => $changes, 'desynced' => $desynced];
    }

    public function test_listening_drains_changes_on_the_loop_it_was_given(): void
    {
        config()->set('patchbay.reload.drivers.cache.interval', 0);
        config()->set('patchbay.reload.reconcile_every', null);
        $this->app->forgetInstance(ReloadDriver::class);

        $changes = [];

        $this->driver()->listen(
            function (AppChange $change) use (&$changes) {
                $changes[] = $change;
                $this->loop->stop();
            },
            fn() => null,
        );

        $app = App::create(['name' => 'test']);

        $this->loop->addTimer(1, fn() => $this->loop->stop());
        $this->loop->run();

        $this->assertCount(1, $changes);
        $this->assertSame($app->id, $changes[0]->id);
    }

    public function test_a_failing_reload_does_not_stop_the_server(): void
    {
        Exceptions::fake();
        config()->set('patchbay.reload.drivers.cache.interval', 0);
        config()->set('patchbay.reload.reconcile_every', null);
        $this->app->forgetInstance(ReloadDriver::class);

        $this->driver()->listen(
            function () {
                $this->loop->futureTick(fn() => $this->loop->stop());

                throw new RuntimeException('The database went away.');
            },
            fn() => null,
        );

        App::create(['name' => 'test']);

        // Escaping the timer, the exception would surface from run() and, in
        // a real server, take every connection down with it.
        $this->loop->addTimer(1, fn() => $this->loop->stop());
        $this->loop->run();

        Exceptions::assertReported(RuntimeException::class);
    }

    public function test_a_change_that_could_not_be_applied_is_made_good_later(): void
    {
        Exceptions::fake();
        $app = App::create(['name' => 'test']);

        $driver = new class implements ReloadDriver {
            public \Closure $onChange;

            public function publish(AppChange $change): void
            {
                //
            }

            public function listen(callable $onChange, callable $onDesync): void
            {
                $this->onChange = $onChange(...);
            }

            public function stopListening(): void
            {
                //
            }
        };

        $timers = [];
        $loop = Mockery::mock(LoopInterface::class);
        $loop->shouldReceive('addPeriodicTimer')->andReturn(Mockery::mock(TimerInterface::class));
        $loop->shouldReceive('addTimer')->andReturnUsing(function ($interval, $callback) use (&$timers) {
            $timers[] = $callback;

            return Mockery::mock(TimerInterface::class);
        });

        $this->app->instance(ReloadDriver::class, $driver);
        $this->app->instance(LoopInterface::class, $loop);

        $this->reloader()->start();
        $this->assertNotNull($this->app->make(Registry::class)->findById($app->id));

        $app->updateQuietly(['active' => false]);

        // The database is gone for as long as the table has another name.
        Schema::rename('patchbay_apps', 'elsewhere');
        ($driver->onChange)(AppChange::upsert($app->id));
        ($driver->onChange)(AppChange::upsert($app->id));

        $this->assertCount(1, $timers, 'One retry covers every change that failed.');
        array_shift($timers)();
        $this->assertCount(1, $timers, 'A retry that fails is tried again.');

        Schema::rename('elsewhere', 'patchbay_apps');
        array_shift($timers)();

        $this->assertCount(0, $timers);
        $this->assertNull($this->app->make(Registry::class)->findById($app->id));
    }

    public function test_a_change_published_while_the_server_loads_is_not_missed(): void
    {
        $app = App::create(['name' => 'test']);

        $source = Mockery::mock(AppSource::class);
        $source->shouldReceive('load')->andReturnUsing(function () use ($app) {
            $applications = new Collection([$this->app->make(ApplicationFactory::class)->make($app->makeVisible('secret')->toArray())]);

            // Read already, so the server holds it as it was.
            $app->update(['active' => false]);

            return $applications;
        });
        $this->app->instance(AppSource::class, $source);

        $this->reloader()->start();

        $changes = $this->drain()['changes'];
        $this->assertCount(1, $changes);
        $this->assertTrue($changes[0]->isDelete());
    }

    public function test_a_log_that_could_not_be_read_is_read_again(): void
    {
        $failing = true;

        $store = Mockery::mock(Cache::class);
        $store->shouldReceive('get')->andReturnUsing(function (string $key) use (&$failing) {
            if ($key === 'patchbay:version') {
                return 1;
            }

            return $failing
                ? throw new RuntimeException('The cache went away.')
                : [AppChange::delete('app-1', 1)->toArray()];
        });

        $cache = Mockery::mock(CacheFactory::class);
        $cache->shouldReceive('store')->andReturn($store);

        $driver = new CacheReloadDriver($cache, $this->loop);
        $changes = [];
        $onChange = function (AppChange $change) use (&$changes) {
            $changes[] = $change->id;
        };

        try {
            $driver->drain($onChange, fn() => null);
        } catch (RuntimeException) {
            $failing = false;
        }

        $driver->drain($onChange, fn() => null);

        $this->assertSame(['app-1'], $changes);
    }

    #[DataProvider('reconcileIntervals')]
    public function test_reconciling_can_be_turned_off(mixed $interval, int $timers): void
    {
        config()->set('patchbay.reload.reconcile_every', $interval);

        $loop = Mockery::mock(LoopInterface::class);
        $loop->shouldReceive('addPeriodicTimer')->times($timers)->andReturn(Mockery::mock(TimerInterface::class));
        $this->app->instance(LoopInterface::class, $loop);

        $this->driver()->listen(fn() => null, fn() => null);

        $this->addToAssertionCount(1);
    }

    /**
     * @return array<string, array{mixed, int}>
     */
    public static function reconcileIntervals(): array
    {
        return [
            'off' => [null, 1],
            'zero' => [0, 1],
            'blank in the environment' => ['', 1],
            'on' => ['300', 2],
        ];
    }

    public function test_creating_an_application_publishes_an_upsert(): void
    {
        $app = App::create(['name' => 'test']);

        $result = $this->drain();

        $this->assertFalse($result['desynced']);
        $this->assertCount(1, $result['changes']);
        $this->assertSame($app->id, $result['changes'][0]->id);
        $this->assertSame(AppChange::UPSERT, $result['changes'][0]->operation);
    }

    public function test_a_change_is_published_once_its_transaction_commits(): void
    {
        $app = App::create(['name' => 'test']);
        $this->drain();

        DB::transaction(function () use ($app) {
            $app->update(['ping_interval' => 90]);

            // Told now, the server would read the row as it still is to
            // everyone else and keep the old limit.
            $this->assertCount(0, $this->drain()['changes']);
        });

        $this->assertCount(1, $this->drain()['changes']);
    }

    public function test_a_transaction_on_another_connection_does_not_hold_a_change_back(): void
    {
        config()->set('database.connections.patchbay', ['driver' => 'sqlite', 'database' => ':memory:']);
        config()->set('patchbay.connection', 'patchbay');

        $default = DB::getDefaultConnection();
        DB::setDefaultConnection('patchbay');
        (require __DIR__ . '/../../database/migrations/create_patchbay_apps_table.php')->up();
        DB::setDefaultConnection($default);

        DB::beginTransaction();
        App::create(['name' => 'saved whatever the other connection does']);
        DB::rollBack();

        $this->assertSame(1, App::query()->count());
        $this->assertCount(1, $this->drain()['changes']);
    }

    public function test_a_change_that_is_rolled_back_is_not_published(): void
    {
        DB::beginTransaction();
        App::create(['name' => 'test']);
        DB::rollBack();

        $this->assertCount(0, $this->drain()['changes']);
    }

    public function test_renaming_an_application_publishes_nothing(): void
    {
        $app = App::create(['name' => 'test']);
        $this->drain();

        $app->update(['name' => 'renamed']);

        $this->assertCount(0, $this->drain()['changes'], 'A name is not read by the server.');
    }

    public function test_changing_a_setting_the_server_reads_publishes_an_upsert(): void
    {
        $app = App::create(['name' => 'test']);
        $this->drain();

        $app->update(['ping_interval' => 90]);

        $this->assertCount(1, $this->drain()['changes']);
    }

    public function test_deactivating_an_application_publishes_a_delete(): void
    {
        $app = App::create(['name' => 'test']);
        $this->drain();

        $app->update(['active' => false]);

        $changes = $this->drain()['changes'];
        $this->assertCount(1, $changes);
        $this->assertTrue($changes[0]->isDelete());
    }

    public function test_nothing_is_drained_when_nothing_changed(): void
    {
        App::create(['name' => 'test']);
        $this->drain();

        $result = $this->drain();

        $this->assertCount(0, $result['changes']);
        $this->assertFalse($result['desynced']);
    }

    public function test_it_asks_for_a_full_reload_when_changes_fall_off_the_backlog(): void
    {
        config()->set('patchbay.reload.drivers.cache.backlog', 3);
        $this->app->forgetInstance(ReloadDriver::class);

        $driver = $this->driver();
        $driver->drain(fn() => null, fn() => null);

        // More changes than the backlog can hold, so the log no longer covers
        // everything that happened since the last check.
        foreach (range(1, 6) as $i) {
            $driver->publish(AppChange::upsert("app-{$i}"));
        }

        $desynced = false;
        $driver->drain(fn() => null, function () use (&$desynced) {
            $desynced = true;
        });

        $this->assertTrue($desynced, 'A truncated log must trigger a full reload, not a partial replay.');
    }

    public function test_the_reloader_applies_a_delete_without_touching_the_database(): void
    {
        $app = App::create(['name' => 'test']);
        $reloader = $this->reloader();
        $reloader->reloadAll();

        DB::enableQueryLog();
        $reloader->apply(AppChange::delete($app->id));

        $this->assertCount(0, DB::getQueryLog(), 'A delete is already known; it needs no load.');
        $this->assertNull($this->app->make(Registry::class)->findById($app->id));
    }

    public function test_the_reloader_loads_only_the_changed_application(): void
    {
        App::factory()->count(5)->create();
        $app = App::create(['name' => 'changed']);

        $reloader = $this->reloader();
        $reloader->reloadAll();

        $app->update(['ping_interval' => 120]);

        DB::enableQueryLog();
        $reloader->apply(AppChange::upsert($app->id));
        $queries = DB::getQueryLog();

        $this->assertCount(1, $queries, 'A single change should cost a single load.');
        $this->assertSame(
            120,
            $this->app->make(Registry::class)->findById($app->id)->pingInterval(),
        );
    }

    public function test_an_upsert_for_a_now_inactive_application_removes_it(): void
    {
        $app = App::create(['name' => 'test']);
        $reloader = $this->reloader();
        $reloader->reloadAll();

        // Deactivated between the signal being published and it being applied.
        $app->updateQuietly(['active' => false]);

        $reloader->apply(AppChange::upsert($app->id));

        $this->assertNull($this->app->make(Registry::class)->findById($app->id));
    }

    public function test_reloading_all_marks_the_registry_complete(): void
    {
        App::factory()->count(3)->create();

        $this->reloader()->reloadAll();

        $registry = $this->app->make(Registry::class);
        $this->assertTrue($registry->isComplete());
        $this->assertSame(3, $this->reloader()->applicationCount());
    }

    public function test_the_panel_has_an_application_of_its_own_that_is_not_counted_as_one(): void
    {
        App::factory()->count(3)->create();

        $this->reloader()->reloadAll();

        $registry = $this->app->make(Registry::class);
        $internal = $this->app->make(InternalApp::class);

        // Reverb has to be able to resolve it, or the panel cannot connect.
        $this->assertNotNull($registry->findById(InternalApp::ID));
        $this->assertNotNull($registry->findByKey($internal->key()));

        // A server holding none of yours is degraded, and this must not hide it.
        $this->assertSame(4, $registry->count());
        $this->assertSame(3, $this->reloader()->applicationCount());
    }

    public function test_it_survives_a_reload_that_would_otherwise_drop_it(): void
    {
        $this->reloader()->reloadAll();
        $this->reloader()->reloadAll();

        $this->assertNotNull($this->app->make(Registry::class)->findById(InternalApp::ID));
    }

    public function test_turning_it_off_leaves_the_registry_to_your_applications(): void
    {
        config()->set('patchbay.internal.enabled', false);

        App::factory()->count(3)->create();

        $this->reloader()->reloadAll();

        $registry = $this->app->make(Registry::class);
        $this->assertNull($registry->findById(InternalApp::ID));
        $this->assertSame(3, $registry->count());
        $this->assertSame(3, $this->reloader()->applicationCount());
    }
}
