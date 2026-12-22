<?php

namespace RobertBoes\Patchbay\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Laravel\Reverb\Application;
use Laravel\Reverb\Protocols\Pusher\ConnectionRegistry;
use Laravel\Reverb\Protocols\Pusher\Contracts\ChannelManager;
use Mockery;
use RobertBoes\Patchbay\ConnectionTerminator;
use RobertBoes\Patchbay\Models\App;
use RobertBoes\Patchbay\Registry;
use RobertBoes\Patchbay\Reload\AppChange;
use RobertBoes\Patchbay\Reloader;
use RobertBoes\Patchbay\Tests\Fixtures\FakeConnection;
use RobertBoes\Patchbay\Tests\TestCase;
use RuntimeException;

class ConnectionTerminatorTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @param  array<int, string>  $connectionIds
     */
    protected function fakeChannelManager(array $connectionIds, array &$disconnected): void
    {
        $connections = [];

        foreach ($connectionIds as $id) {
            $connection = Mockery::mock();
            $connection->shouldReceive('disconnect')->andReturnUsing(
                function () use ($id, &$disconnected) {
                    $disconnected[] = $id;
                },
            );
            $connections[$id] = $connection;
        }

        $channels = Mockery::mock(ChannelManager::class);
        $channels->shouldReceive('for')->andReturn($channels);
        $channels->shouldReceive('connections')->andReturn($connections);

        $this->app->instance(ChannelManager::class, $channels);
    }

    public function test_it_disconnects_every_connection_for_the_application(): void
    {
        $disconnected = [];
        $this->fakeChannelManager(['a', 'b'], $disconnected);

        $app = App::create(['name' => 'test']);
        $application = $this->app->make(\RobertBoes\Patchbay\Contracts\AppSource::class)->loadById($app->id);

        $closed = $this->app->make(ConnectionTerminator::class)->terminate($application);

        $this->assertSame(2, $closed);
        $this->assertSame(['a', 'b'], $disconnected);
    }

    public function test_a_client_that_fails_to_close_does_not_spare_the_rest(): void
    {
        Exceptions::fake();

        $failing = Mockery::mock();
        $failing->shouldReceive('disconnect')->andThrow(new RuntimeException('A listener failed.'));
        $other = Mockery::mock();
        $other->shouldReceive('disconnect')->once();

        $channels = Mockery::mock(ChannelManager::class);
        $channels->shouldReceive('for')->andReturn($channels);
        $channels->shouldReceive('connections')->andReturn(['a' => $failing, 'b' => $other]);
        $this->app->instance(ChannelManager::class, $channels);

        $app = App::create(['name' => 'test']);
        $application = $this->app->make(\RobertBoes\Patchbay\Contracts\AppSource::class)->loadById($app->id);

        $this->app->make(ConnectionTerminator::class)->terminate($application);

        Exceptions::assertReported(RuntimeException::class);
    }

    public function test_it_does_nothing_outside_the_running_server(): void
    {
        $app = App::create(['name' => 'test']);
        $application = $this->app->make(\RobertBoes\Patchbay\Contracts\AppSource::class)->loadById($app->id);

        $this->assertFalse($this->app->bound(ChannelManager::class));
        $this->assertSame(0, $this->app->make(ConnectionTerminator::class)->terminate($application));
    }

    public function test_revoking_an_application_disconnects_its_clients(): void
    {
        $disconnected = [];
        $this->fakeChannelManager(['live-client'], $disconnected);

        $app = App::create(['name' => 'test']);
        $reloader = $this->app->make(Reloader::class);
        $reloader->reloadAll();

        $reloader->apply(AppChange::delete($app->id));

        $this->assertSame(['live-client'], $disconnected, 'Revoking must end access, not just refuse new connections.');
        $this->assertNull($this->app->make(Registry::class)->findById($app->id));
    }

    public function test_termination_can_be_turned_off(): void
    {
        config()->set('patchbay.terminate_on_revoke', false);
        $this->app->forgetInstance(Reloader::class);

        $disconnected = [];
        $this->fakeChannelManager(['live-client'], $disconnected);

        $app = App::create(['name' => 'test']);
        $reloader = $this->app->make(Reloader::class);
        $reloader->reloadAll();

        $reloader->apply(AppChange::delete($app->id));

        $this->assertSame([], $disconnected);
    }

    public function test_an_application_missing_from_a_full_reload_loses_its_clients(): void
    {
        $disconnected = [];
        $this->fakeChannelManager(['live-client'], $disconnected);

        $app = App::create(['name' => 'revoked']);
        App::create(['name' => 'kept']);

        $reloader = $this->app->make(Reloader::class);
        $reloader->reloadAll();
        $reloader->reloadAll();

        $this->assertSame([], $disconnected, 'Applications that are still there keep their clients.');

        // The signal never arrives, which is what a full reload is for.
        $app->updateQuietly(['active' => false]);
        $reloader->reloadAll();

        $this->assertSame(['live-client'], $disconnected);
    }

    public function test_a_client_that_subscribed_to_nothing_is_disconnected_too(): void
    {
        if (! class_exists(ConnectionRegistry::class)) {
            $this->markTestSkipped('Reverb 1.13 keeps no list of these connections.');
        }

        $disconnected = [];
        $this->fakeChannelManager(['1.1'], $disconnected);

        $app = App::create(['name' => 'test']);
        $application = $this->app->make(\RobertBoes\Patchbay\Contracts\AppSource::class)->loadById($app->id);

        foreach (['1.1', '2.2'] as $id) {
            $this->app->make(ConnectionRegistry::class)->add($this->connection($application, $id, $disconnected));
        }

        $closed = $this->app->make(ConnectionTerminator::class)->terminate($application);

        $this->assertSame(2, $closed, 'A subscribed client is on both lists and counts once.');
        $this->assertSame(['1.1', '2.2'], $disconnected);
    }

    /**
     * @param  array<int, string>  $disconnected
     */
    protected function connection(Application $application, string $id, array &$disconnected): FakeConnection
    {
        return new class ($application, $id, $disconnected) extends FakeConnection {
            public function __construct(Application $application, protected string $socketId, protected array &$disconnected)
            {
                parent::__construct($application);
            }

            public function id(): string
            {
                return $this->socketId;
            }

            public function terminate(): void
            {
                $this->disconnected[] = $this->socketId;
            }
        };
    }
}
