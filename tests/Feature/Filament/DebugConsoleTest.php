<?php

namespace RobertBoes\Patchbay\Tests\Feature\Filament;

use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use RobertBoes\Patchbay\Filament\Resources\AppResource;
use RobertBoes\Patchbay\Filament\Widgets\DebugConsole;
use RobertBoes\Patchbay\Models\App;
use RobertBoes\Patchbay\Tests\FilamentTestCase;
use RobertBoes\Patchbay\Tests\Fixtures\ReadOnlyAppPolicy;

class DebugConsoleTest extends FilamentTestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Http::fake(['*' => Http::response('{}', 200)]);
    }

    protected function notified(string $title): callable
    {
        return fn(string $event, array $params) => $params['notification']['title'] === $title;
    }

    public function test_it_sends_an_event_to_the_channel(): void
    {
        $app = App::factory()->create();

        Livewire::test(DebugConsole::class, ['record' => $app])
            ->set('channel', 'orders')
            ->set('event', 'shipped')
            ->set('payload', '{"id": 7}')
            ->call('send')
            ->assertHasNoErrors()
            ->assertDispatched('notificationSent', $this->notified('Sent shipped to orders.'));

        Http::assertSent(fn(Request $request) => str_contains($request->url(), "/apps/{$app->id}/events")
            && $request->data() === ['name' => 'shipped', 'channels' => ['orders'], 'data' => '{"id":7}']);
    }

    public function test_sending_and_signing_need_permission_to_update(): void
    {
        Gate::policy(App::class, ReadOnlyAppPolicy::class);
        $app = App::factory()->create(['name' => 'editable']);

        // Open when the permission went away, so the page alone cannot tell.
        $console = Livewire::test(DebugConsole::class, ['record' => $app]);
        $this->assertNotNull($console->instance()->authorizeChannel('123.456', 'private-orders'));

        $app->updateQuietly(['name' => 'look, do not touch']);

        $console->call('send')->assertForbidden();
        Http::assertNothingSent();

        // A signed subscription may send client events, and reads what is private.
        $this->assertNull(
            Livewire::test(DebugConsole::class, ['record' => $app])->instance()->authorizeChannel('123.456', 'private-orders'),
        );
    }

    public function test_a_resource_of_your_own_decides_who_may_use_it(): void
    {
        $app = App::factory()->create();
        $resource = new class extends AppResource {
            public static function canEdit(Model $record): bool
            {
                return false;
            }
        };

        $panel = Filament::getCurrentOrDefaultPanel();
        (fn() => $this->resources = [$resource::class])->call($panel);

        $console = Livewire::test(DebugConsole::class, ['record' => $app]);
        $this->assertNull($console->instance()->authorizeChannel('123.456', 'private-orders'));
        $console->call('send')->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_the_payload_must_be_json_structure(): void
    {
        $app = App::factory()->create();

        Livewire::test(DebugConsole::class, ['record' => $app])
            ->set('payload', 'not json')
            ->call('send')
            ->assertHasErrors(['payload' => 'json']);

        Livewire::test(DebugConsole::class, ['record' => $app])
            ->set('payload', '42')
            ->call('send')
            ->assertHasErrors('payload');

        Http::assertNothingSent();
    }

    public function test_a_payload_over_pushers_limit_is_refused(): void
    {
        Livewire::test(DebugConsole::class, ['record' => App::factory()->create()])
            ->set('payload', json_encode(['blob' => str_repeat('x', 11_000)]))
            ->call('send')
            ->assertHasErrors(['payload' => 'max']);

        Http::assertNothingSent();
    }

    public function test_a_channel_name_outside_pushers_rules_is_refused(): void
    {
        Livewire::test(DebugConsole::class, ['record' => App::factory()->create()])
            ->set('channel', 'has spaces')
            ->call('send')
            ->assertHasErrors(['channel' => 'regex']);
    }

    public function test_sending_is_rate_limited(): void
    {
        $app = App::factory()->create();
        $console = Livewire::test(DebugConsole::class, ['record' => $app]);

        for ($i = 0; $i < DebugConsole::SENDS_PER_MINUTE; $i++) {
            $console->call('send');
        }

        $console->call('send')
            ->assertDispatched('notificationSent', fn(string $event, array $params) => str_starts_with($params['notification']['title'], 'Slow down'));

        Http::assertSentCount(DebugConsole::SENDS_PER_MINUTE);
    }

    protected function authorize(App $app, string $socketId, string $channel): ?array
    {
        return Livewire::test(DebugConsole::class, ['record' => $app])
            ->instance()
            ->authorizeChannel($socketId, $channel);
    }

    public function test_it_signs_a_private_channel_the_way_the_server_checks_it(): void
    {
        $app = App::factory()->create();

        $auth = $this->authorize($app, '123.456', 'private-orders');

        $this->assertSame(
            $app->key . ':' . hash_hmac('sha256', '123.456:private-orders', $app->secret),
            $auth['auth'],
        );
        $this->assertArrayNotHasKey('channel_data', $auth);
    }

    public function test_a_presence_channel_is_signed_with_who_joined(): void
    {
        $app = App::factory()->create();

        $auth = $this->authorize($app, '123.456', 'presence-chat');

        $this->assertArrayHasKey('channel_data', $auth);
        $this->assertSame(
            $app->key . ':' . hash_hmac('sha256', '123.456:presence-chat:' . $auth['channel_data'], $app->secret),
            $auth['auth'],
        );
        $this->assertArrayHasKey('user_id', json_decode($auth['channel_data'], true));
    }

    public function test_a_public_channel_is_not_signed_for(): void
    {
        $app = App::factory()->create();

        $this->assertNull($this->authorize($app, '123.456', 'orders'));
    }

    public function test_a_socket_id_that_is_not_one_is_refused(): void
    {
        $app = App::factory()->create();

        $this->assertNull($this->authorize($app, 'not-a-socket', 'private-orders'));
        $this->assertNull($this->authorize($app, '1.2; DROP', 'private-orders'));
    }

    public function test_a_channel_name_outside_pushers_rules_is_not_signed_for(): void
    {
        $app = App::factory()->create();

        $this->assertNull($this->authorize($app, '123.456', 'private-with spaces'));
        $this->assertNull($this->authorize($app, '123.456', 'private-' . str_repeat('x', 200)));
    }

    public function test_an_inactive_application_is_not_signed_for(): void
    {
        $app = App::factory()->create(['active' => false]);

        $this->assertNull($this->authorize($app, '123.456', 'private-orders'));
    }

    public function test_signing_is_rate_limited(): void
    {
        $app = App::factory()->create();

        foreach (range(1, DebugConsole::SENDS_PER_MINUTE) as $ignored) {
            $this->assertNotNull($this->authorize($app, '123.456', 'private-orders'));
        }

        $this->assertNull($this->authorize($app, '123.456', 'private-orders'));
    }

    public function test_an_inactive_application_sends_nothing(): void
    {
        $app = App::factory()->inactive()->create();

        Livewire::test(DebugConsole::class, ['record' => $app])
            ->assertSee('Activate the application to use the console.')
            ->call('send')
            ->assertDispatched('notificationSent', $this->notified('Activate the application to send events.'));

        Http::assertNothingSent();
    }
}
