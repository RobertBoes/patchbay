<?php

namespace RobertBoes\Patchbay\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Reverb\Application;
use Laravel\Reverb\Protocols\Pusher\ClientEvent;
use Laravel\Reverb\Protocols\Pusher\Contracts\ChannelConnectionManager;
use Laravel\Reverb\Protocols\Pusher\Contracts\ChannelManager;
use Laravel\Reverb\Protocols\Pusher\Managers\ArrayChannelConnectionManager;
use Laravel\Reverb\Protocols\Pusher\Managers\ArrayChannelManager;
use RobertBoes\Patchbay\Contracts\AppSource;
use RobertBoes\Patchbay\Models\App;
use RobertBoes\Patchbay\Tests\Fixtures\FakeConnection;
use RobertBoes\Patchbay\Tests\TestCase;

class ClientEventTest extends TestCase
{
    use RefreshDatabase;

    protected function connection(Application $application, string $id): FakeConnection
    {
        return new class ($application, $id) extends FakeConnection {
            /** @var array<int, array<string, mixed>> */
            public array $received = [];

            public function __construct(Application $application, protected string $socketId)
            {
                parent::__construct($application);
            }

            public function id(): string
            {
                return $this->socketId;
            }

            public function identifier(): string
            {
                return $this->socketId;
            }

            public function send(string $message): void
            {
                $this->received[] = json_decode($message, associative: true);
            }
        };
    }

    /**
     * Reverb shares one channel manager between every application and scopes
     * it per call. Before 1.13 the membership check for a client event used
     * whichever application it was scoped to last, so on a server with more
     * than one application a whisper was refused with 4009.
     */
    public function test_a_whisper_reaches_its_channel_after_another_application_was_served(): void
    {
        // As the running server binds them.
        $this->app->singleton(ChannelManager::class, fn() => new ArrayChannelManager());
        $this->app->bind(ChannelConnectionManager::class, fn() => new ArrayChannelConnectionManager());

        $source = $this->app->make(AppSource::class);
        $first = $source->loadById(App::factory()->create(['accept_client_events_from' => 'members'])->id);
        $second = $source->loadById(App::factory()->create()->id);

        $sender = $this->connection($first, '1.1');
        $listener = $this->connection($first, '1.2');

        $channels = $this->app->make(ChannelManager::class);
        $channels->for($first)->findOrCreate('room')->subscribe($sender);
        $channels->for($first)->findOrCreate('room')->subscribe($listener);

        // Any traffic for the other application leaves the manager scoped to it.
        $channels->for($second)->findOrCreate('elsewhere');

        ClientEvent::handle($sender, ['event' => 'client-typing', 'channel' => 'room', 'data' => ['typing' => true]]);

        $this->assertSame([], $sender->received, 'The sender is a member of the channel and must not be refused.');
        $this->assertSame('client-typing', $listener->received[0]['event'] ?? null);
    }
}
