<?php

namespace RobertBoes\Patchbay\Tests\Feature\Filament;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use RobertBoes\Patchbay\Filament\PatchbayPlugin;
use RobertBoes\Patchbay\Filament\Resources\AppResource;
use RobertBoes\Patchbay\Filament\Resources\AppResource\Pages\CreateApp;
use RobertBoes\Patchbay\Filament\Resources\AppResource\Pages\EditApp;
use RobertBoes\Patchbay\Filament\Resources\AppResource\Pages\ListApps;
use RobertBoes\Patchbay\Filament\Resources\AppResource\Pages\ViewApp;
use RobertBoes\Patchbay\Filament\Widgets\DebugConsole;
use RobertBoes\Patchbay\Filament\Widgets\EventLog;
use RobertBoes\Patchbay\Models\App;
use RobertBoes\Patchbay\Tests\FilamentTestCase;
use RobertBoes\Patchbay\Tests\Fixtures\FlippableAppPolicy;
use RobertBoes\Patchbay\Tests\Fixtures\ReadOnlyAppPolicy;

class AppResourceTest extends FilamentTestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // The panel reads live figures from the running server. Tests must not
        // reach whatever happens to be listening on the machine running them.
        Http::preventStrayRequests();
        Http::fake([
            '*/up' => Http::response('', 200),
            '*/channels*' => Http::response(['channels' => ['orders' => []]]),
            '*/connections*' => Http::response(['connections' => 4]),
        ]);
    }

    /**
     * Replace what the running server is pretending to answer.
     *
     * Http::fake adds to the stubs rather than replacing them, and the first
     * match wins, so the one setUp registered would answer for every test
     * that wants different figures. The factory is rebuilt instead.
     *
     * @param  array<string, array<string, int>>  $channels
     */
    protected function fakeServer(array $channels, int $connections = 4): void
    {
        $this->app->forgetInstance(HttpFactory::class);
        Http::clearResolvedInstances();

        Http::preventStrayRequests();
        Http::fake([
            '*/up' => Http::response('', 200),
            '*/channels*' => Http::response(['channels' => $channels]),
            '*/connections*' => Http::response(['connections' => $connections]),
            '*/terminate_connections*' => Http::response('{}', 200),
        ]);
    }

    public function test_the_list_page_renders(): void
    {
        App::factory()->count(3)->create();

        Livewire::test(ListApps::class)->assertOk();
    }

    public function test_the_create_page_renders(): void
    {
        Livewire::test(CreateApp::class)->assertOk();
    }

    public function test_the_edit_page_renders(): void
    {
        $app = App::create(['name' => 'editable']);

        Livewire::test(EditApp::class, ['record' => $app->id])->assertOk();
    }

    public function test_creating_an_application_mints_credentials(): void
    {
        Livewire::test(CreateApp::class)
            ->fillForm(['name' => 'minted', 'active' => true])
            ->call('create')
            ->assertHasNoFormErrors();

        $app = App::where('name', 'minted')->firstOrFail();

        $this->assertSame(20, strlen($app->key));
        $this->assertSame(40, strlen($app->secret));
    }

    public function test_a_configured_connection_limit_bounds_the_form(): void
    {
        PatchbayPlugin::current()->connectionLimit(fn() => 5);

        Livewire::test(CreateApp::class)
            ->assertSee('Up to 5.')
            ->fillForm(['name' => 'capped', 'max_connections' => 50])
            ->call('create')
            ->assertHasFormErrors(['max_connections' => 'max']);

        PatchbayPlugin::current()->connectionLimit(null);
    }

    public function test_a_limit_reached_after_the_page_opened_is_explained_not_forbidden(): void
    {
        Gate::policy(App::class, FlippableAppPolicy::class);

        $page = Livewire::test(CreateApp::class)->assertOk();

        // Reached from another tab while this one was open.
        FlippableAppPolicy::$refusal = 'All 3 of your applications are in use.';

        $page->fillForm(['name' => 'one too many'])
            ->call('create')
            ->assertDispatched(
                'notificationSent',
                fn(string $event, array $params) => $params['notification']['title'] === 'All 3 of your applications are in use.',
            );

        $this->assertDatabaseMissing(App::class, ['name' => 'one too many']);

        FlippableAppPolicy::$refusal = null;
    }

    public function test_the_secret_is_hidden_until_revealed(): void
    {
        $app = App::create(['name' => 'secretive']);

        Livewire::test(ViewApp::class, ['record' => $app->id])
            ->assertDontSee($app->secret)
            ->callAction('reveal')
            ->assertSee($app->secret);
    }

    public function test_the_secret_needs_permission_to_update(): void
    {
        Gate::policy(App::class, ReadOnlyAppPolicy::class);
        $app = App::create(['name' => 'look, do not touch']);

        Livewire::test(ViewApp::class, ['record' => $app->id])
            ->assertOk()
            ->assertActionHidden('reveal')
            ->call('mountAction', 'reveal')
            ->assertSet('secretRevealed', false)
            // Livewire lets a browser set a public property without the button.
            ->set('secretRevealed', true)
            ->assertDontSee($app->secret)
            ->assertDontSee('Reveal the secret to see this snippet.')
            ->assertSee('You need permission to edit this application to see this snippet.');

        // What creating an application leaves behind for the view page.
        session()->put('patchbay.reveal', $app->id);
        Livewire::test(ViewApp::class, ['record' => $app->id])->assertDontSee($app->secret);

        $app->updateQuietly(['name' => 'editable']);

        Livewire::test(ViewApp::class, ['record' => $app->id])
            ->callAction('reveal')
            ->assertSee($app->secret);
    }

    public function test_the_debug_console_is_left_out_without_permission_to_update(): void
    {
        Gate::policy(App::class, ReadOnlyAppPolicy::class);
        $app = App::create(['name' => 'look, do not touch']);

        Livewire::test(ViewApp::class, ['record' => $app->id])
            ->assertDontSeeLivewire(DebugConsole::class)
            ->assertSeeLivewire(EventLog::class);

        $app->updateQuietly(['name' => 'editable']);

        Livewire::test(ViewApp::class, ['record' => $app->id])
            ->assertSeeLivewire(DebugConsole::class);
    }

    public function test_the_reveal_button_flips_on_the_first_click(): void
    {
        $app = App::create(['name' => 'togglable']);

        Livewire::test(ViewApp::class, ['record' => $app->id])
            ->assertActionHasLabel('reveal', 'Reveal secret')
            ->callAction('reveal')
            ->assertActionHasLabel('reveal', 'Hide secret')
            ->callAction('reveal')
            ->assertActionHasLabel('reveal', 'Reveal secret');
    }

    public function test_the_activation_button_flips_on_the_first_click(): void
    {
        $app = App::create(['name' => 'activatable']);

        Livewire::test(ViewApp::class, ['record' => $app->id])
            ->assertActionHasLabel('activation', 'Deactivate')
            ->assertActionHasColor('activation', 'warning')
            ->callAction('activation')
            ->assertActionHasLabel('activation', 'Activate')
            ->assertActionHasColor('activation', 'success');

        $this->assertFalse($app->fresh()->active);
    }

    public function test_the_env_block_appears_once_revealed(): void
    {
        $app = App::create(['name' => 'enveloped']);

        Livewire::test(ViewApp::class, ['record' => $app->id])
            ->callAction('reveal')
            ->assertSee('REVERB_APP_ID=' . $app->id)
            ->assertSee('VITE_REVERB_APP_KEY', escape: false);
    }

    public function test_rotating_the_secret_replaces_it(): void
    {
        $app = App::create(['name' => 'rotatable']);
        $original = $app->secret;

        Livewire::test(ViewApp::class, ['record' => $app->id])
            ->callAction('rotateSecret')
            ->assertSet('secretRevealed', true);

        $this->assertNotSame($original, $app->fresh()->secret);
    }

    public function test_the_handover_from_creation_is_consumed_once(): void
    {
        $app = App::create(['name' => 'fresh']);

        session()->put('patchbay.reveal', $app->id);

        Livewire::test(ViewApp::class, ['record' => $app->id])
            ->assertSet('secretRevealed', true);

        Livewire::test(ViewApp::class, ['record' => $app->id])
            ->assertSet('secretRevealed', false);
    }

    public function test_the_view_page_shows_how_many_are_on_each_channel(): void
    {
        $this->fakeServer([
            'orders' => ['subscription_count' => 3],
            'presence-chat' => ['user_count' => 2],
        ], connections: 5);

        $app = App::factory()->create();

        Livewire::test(ViewApp::class, ['record' => $app->getKey()])
            ->assertSee('orders')
            ->assertSee('3 subscribers')
            ->assertSee('presence-chat')
            ->assertSee('2 members');
    }

    public function test_a_channel_with_one_on_it_is_not_described_in_the_plural(): void
    {
        $this->fakeServer(['orders' => ['subscription_count' => 1]], connections: 1);

        $app = App::factory()->create();

        Livewire::test(ViewApp::class, ['record' => $app->getKey()])
            ->assertSee('1 subscriber')
            ->assertDontSee('1 subscribers');
    }

    public function test_an_application_with_no_open_channels_says_so(): void
    {
        $this->fakeServer([], connections: 0);

        $app = App::factory()->create();

        Livewire::test(ViewApp::class, ['record' => $app->getKey()])->assertSee('None');
    }

    public function test_disconnecting_a_user_asks_the_server_to_close_their_connections(): void
    {
        $this->fakeServer(['presence-chat' => ['user_count' => 1]]);

        $app = App::factory()->create();

        Livewire::test(ViewApp::class, ['record' => $app->getKey()])
            ->callAction('disconnectUser', ['user' => '7'])
            ->assertHasNoActionErrors();

        Http::assertSent(fn(Request $request) => $request->method() === 'POST'
            && str_contains($request->url(), "/apps/{$app->getKey()}/users/7/terminate_connections"));
    }

    public function test_a_user_is_required_to_disconnect_one(): void
    {
        $this->fakeServer([]);

        $app = App::factory()->create();

        Livewire::test(ViewApp::class, ['record' => $app->getKey()])
            ->callAction('disconnectUser', ['user' => ''])
            ->assertHasActionErrors(['user' => 'required']);
    }

    public function test_a_deactivated_application_offers_nothing_to_disconnect(): void
    {
        $this->fakeServer([]);

        $app = App::factory()->create(['active' => false]);

        Livewire::test(ViewApp::class, ['record' => $app->getKey()])
            ->assertActionHidden('disconnectUser');
    }

    public function test_a_deactivated_application_does_not_read_as_an_outage(): void
    {
        $app = App::create(['name' => 'paused', 'active' => false]);

        Livewire::test(ViewApp::class, ['record' => $app->id])
            ->assertSee('Inactive')
            ->assertDontSee('Server unreachable');
    }

    public function test_an_unreachable_server_is_named_as_such(): void
    {
        Http::fake(fn() => throw new \Illuminate\Http\Client\ConnectionException('refused'));

        $app = App::create(['name' => 'orphaned']);

        Livewire::test(ViewApp::class, ['record' => $app->id])
            ->assertSee('Server unreachable');
    }

    public function test_rate_limits_are_left_off_the_form_unless_the_plugin_allows_them(): void
    {
        $app = App::factory()->create(['rate_limiting' => ['enabled' => true, 'max_attempts' => 5, 'decay_seconds' => 10]]);

        Livewire::test(EditApp::class, ['record' => $app->id])
            ->assertDontSee('Off for this application')
            // Not trusted to the hidden field alone: whatever the request
            // carries, a save without permission keeps the stored limit.
            ->set('data.rate_limit', 'off')
            ->set('data.rate_limiting', ['enabled' => false])
            ->fillForm(['name' => 'renamed'])
            ->call('save')
            ->assertHasNoFormErrors();

        $app->refresh();

        $this->assertSame('renamed', $app->name);
        $this->assertSame(['enabled' => true, 'max_attempts' => 5, 'decay_seconds' => 10], $app->rate_limiting);
    }

    public function test_a_save_without_permission_drops_any_rate_limit_it_carries(): void
    {
        // The save path on its own, apart from the form hiding the fields.
        $data = AppResource::applyRateLimit([
            'name' => 'renamed',
            'rate_limit' => 'off',
            'rate_limiting' => ['enabled' => false],
        ], App::factory()->create());

        $this->assertSame(['name' => 'renamed'], $data);

        PatchbayPlugin::current()->rateLimits();

        $this->assertSame(
            ['name' => 'renamed', 'rate_limiting' => ['enabled' => false]],
            AppResource::applyRateLimit(['name' => 'renamed', 'rate_limit' => 'off'], null),
        );
    }

    public function test_the_server_default_is_named_on_the_form(): void
    {
        PatchbayPlugin::current()->rateLimits();

        config()->set('patchbay.defaults.rate_limiting', ['enabled' => true, 'max_attempts' => 60, 'decay_seconds' => 60]);
        Livewire::test(CreateApp::class)->assertSee('Server default: 60 messages per 60 seconds');

        config()->set('patchbay.defaults.rate_limiting', ['enabled' => false]);
        Livewire::test(CreateApp::class)->assertSee('Server default: off');
    }

    public function test_a_new_application_takes_the_server_default(): void
    {
        PatchbayPlugin::current()->rateLimits();

        Livewire::test(CreateApp::class)
            ->assertFormSet(['rate_limit' => 'default'])
            ->fillForm(['name' => 'defaulted'])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertNull(App::where('name', 'defaulted')->firstOrFail()->rate_limiting);
    }

    public function test_a_custom_rate_limit_is_stored_as_numbers(): void
    {
        PatchbayPlugin::current()->rateLimits();

        $app = App::factory()->create();

        Livewire::test(EditApp::class, ['record' => $app->id])
            ->fillForm([
                'rate_limit' => 'custom',
                'rate_limiting.max_attempts' => '20',
                'rate_limiting.decay_seconds' => '30',
                'rate_limiting.terminate_on_limit' => true,
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(
            ['enabled' => true, 'max_attempts' => 20, 'decay_seconds' => 30, 'terminate_on_limit' => true],
            $app->fresh()->rate_limiting,
        );

        Livewire::test(EditApp::class, ['record' => $app->id])
            ->assertFormSet(['rate_limit' => 'custom', 'rate_limiting.max_attempts' => 20]);
    }

    public function test_a_rate_limit_must_be_whole_numbers_of_at_least_one(): void
    {
        PatchbayPlugin::current()->rateLimits();

        $app = App::factory()->create();

        Livewire::test(EditApp::class, ['record' => $app->id])
            ->fillForm(['rate_limit' => 'custom', 'rate_limiting.max_attempts' => '0', 'rate_limiting.decay_seconds' => '1.5'])
            ->call('save')
            ->assertHasFormErrors(['rate_limiting.max_attempts' => 'min', 'rate_limiting.decay_seconds' => 'integer']);

        Livewire::test(EditApp::class, ['record' => $app->id])
            ->fillForm(['rate_limit' => 'custom'])
            ->call('save')
            ->assertHasFormErrors(['rate_limiting.max_attempts' => 'required', 'rate_limiting.decay_seconds' => 'required']);

        $this->assertNull($app->fresh()->rate_limiting);
    }

    public function test_turning_the_limit_off_and_back_to_the_default(): void
    {
        PatchbayPlugin::current()->rateLimits();

        $app = App::factory()->create(['rate_limiting' => ['enabled' => true, 'max_attempts' => 5, 'decay_seconds' => 10]]);

        Livewire::test(EditApp::class, ['record' => $app->id])
            ->fillForm(['rate_limit' => 'off'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(['enabled' => false], $app->fresh()->rate_limiting);

        Livewire::test(EditApp::class, ['record' => $app->id])
            ->assertFormSet(['rate_limit' => 'off'])
            ->fillForm(['rate_limit' => 'default'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertNull($app->fresh()->rate_limiting);
    }

    public function test_the_rate_limit_permission_is_decided_per_application(): void
    {
        PatchbayPlugin::current()->rateLimits(fn(?Model $application) => $application?->name === 'managed');

        $managed = App::factory()->create(['name' => 'managed']);
        $other = App::factory()->create(['name' => 'other']);

        Livewire::test(EditApp::class, ['record' => $managed->id])->assertSee('Off for this application');
        Livewire::test(EditApp::class, ['record' => $other->id])->assertDontSee('Off for this application');
        Livewire::test(CreateApp::class)->assertDontSee('Off for this application');
    }

    public function test_the_view_page_shows_the_rate_limit_to_everyone(): void
    {
        config()->set('patchbay.defaults.rate_limiting', ['enabled' => false]);

        $default = App::factory()->create();
        $off = App::factory()->create(['rate_limiting' => ['enabled' => false]]);
        $custom = App::factory()->create(['rate_limiting' => [
            'enabled' => true, 'max_attempts' => 1, 'decay_seconds' => 30, 'terminate_on_limit' => true,
        ]]);

        Livewire::test(ViewApp::class, ['record' => $default->id])->assertSee('Server default: off');
        Livewire::test(ViewApp::class, ['record' => $off->id])->assertSee('Rate limit')->assertDontSee('Server default');
        Livewire::test(ViewApp::class, ['record' => $custom->id])->assertSee('1 message per 30 seconds, then disconnected');
    }
}
