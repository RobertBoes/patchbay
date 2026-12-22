<?php

namespace RobertBoes\Patchbay\Tests\Unit;

use Laravel\Reverb\Application;
use ReflectionMethod;
use RobertBoes\Patchbay\ApplicationFactory;
use RobertBoes\Patchbay\Tests\TestCase;

class ApplicationFactoryTest extends TestCase
{
    protected function factory(): ApplicationFactory
    {
        return $this->app->make(ApplicationFactory::class);
    }

    protected function attributes(array $overrides = []): array
    {
        return array_merge([
            'id' => '01HZY0000000000000000000AA',
            'key' => 'test-key',
            'secret' => 'test-secret',
        ], $overrides);
    }

    public function test_it_maps_the_required_credentials(): void
    {
        $application = $this->factory()->make($this->attributes());

        $this->assertSame('01HZY0000000000000000000AA', $application->id());
        $this->assertSame('test-key', $application->key());
        $this->assertSame('test-secret', $application->secret());
    }

    public function test_it_falls_back_to_configured_defaults(): void
    {
        config()->set('patchbay.defaults.ping_interval', 45);
        config()->set('patchbay.defaults.activity_timeout', 25);
        config()->set('patchbay.defaults.allowed_origins', ['example.test']);

        $application = $this->factory()->make($this->attributes());

        $this->assertSame(45, $application->pingInterval());
        $this->assertSame(25, $application->activityTimeout());
        $this->assertSame(['example.test', 'localhost'], $application->allowedOrigins());
    }

    public function test_an_empty_origin_list_falls_back_to_the_defaults(): void
    {
        config()->set('patchbay.defaults.allowed_origins', ['*']);

        // What the form saves when the field is left empty. Passed through,
        // it would reach Reverb as an allowlist that admits nothing.
        $application = $this->factory()->make($this->attributes(['allowed_origins' => []]));

        $this->assertSame(['*'], $application->allowedOrigins());
    }

    public function test_an_origin_written_as_a_url_is_reduced_to_its_host(): void
    {
        // Reverb compares hosts only; a URL here would refuse every client.
        $application = $this->factory()->make($this->attributes([
            'allowed_origins' => ['https://app.example.com', 'http://localhost:5173', '*.example.org'],
        ]));

        $this->assertSame(['app.example.com', 'localhost', '*.example.org'], $application->allowedOrigins());
    }

    public function test_an_origin_with_a_port_a_path_or_capitals_is_reduced_to_its_host(): void
    {
        $application = $this->factory()->make($this->attributes([
            'allowed_origins' => ['localhost:3000', '*.Example.com:8443', ' example.org/ ', 'HTTPS://App.example.net'],
        ]));

        $this->assertSame(
            ['localhost', '*.example.com', 'example.org', 'app.example.net'],
            $application->allowedOrigins(),
        );
    }

    public function test_an_origin_that_names_no_host_admits_nobody(): void
    {
        // Reverb matches '' against a client that sends no origin.
        $application = $this->factory()->make($this->attributes([
            'allowed_origins' => ['https://', ' ', '*:3000', 'example.com'],
        ]));

        $this->assertSame(['example.com', 'localhost'], $application->allowedOrigins());
    }

    public function test_a_panel_origin_that_names_no_host_is_left_out(): void
    {
        foreach (['https://', 'dash.example.com:*'] as $origin) {
            config()->set('patchbay.panel_origin', $origin);

            $application = $this->factory()->make($this->attributes(['allowed_origins' => ['example.com']]));

            $this->assertSame(['example.com'], $application->allowedOrigins());
        }
    }

    public function test_the_panel_may_connect_to_an_application_that_restricts_its_origins(): void
    {
        config()->set('patchbay.panel_origin', 'dash.example.com');

        $application = $this->factory()->make($this->attributes(['allowed_origins' => ['app.example.com']]));

        $this->assertSame(['app.example.com', 'dash.example.com'], $application->allowedOrigins());
    }

    public function test_the_panel_origin_falls_back_to_the_host_of_the_app_url(): void
    {
        config()->set('patchbay.panel_origin', null);
        config()->set('app.url', 'https://patchbay.example.com');

        $application = $this->factory()->make($this->attributes(['allowed_origins' => ['app.example.com']]));

        $this->assertSame(['app.example.com', 'patchbay.example.com'], $application->allowedOrigins());
    }

    public function test_the_panel_origin_is_not_added_twice_or_to_an_open_application(): void
    {
        config()->set('patchbay.panel_origin', 'dash.example.com');

        $listed = $this->factory()->make($this->attributes(['allowed_origins' => ['https://dash.example.com']]));
        $open = $this->factory()->make($this->attributes(['allowed_origins' => ['*']]));

        $this->assertSame(['dash.example.com'], $listed->allowedOrigins());
        $this->assertSame(['*'], $open->allowedOrigins());
    }

    public function test_an_application_overrides_the_defaults(): void
    {
        config()->set('patchbay.defaults.ping_interval', 45);

        $application = $this->factory()->make($this->attributes(['ping_interval' => 90]));

        $this->assertSame(90, $application->pingInterval());
    }

    public function test_it_omits_rate_limiting_unless_enabled(): void
    {
        config()->set('patchbay.defaults.rate_limiting', ['enabled' => false, 'max_attempts' => 60]);

        $this->assertNull($this->factory()->make($this->attributes())->rateLimiting());

        $application = $this->factory()->make($this->attributes([
            'rate_limiting' => ['enabled' => true, 'max_attempts' => 10, 'decay_seconds' => 30],
        ]));

        $this->assertSame(10, $application->rateLimiting()['max_attempts']);
    }

    public function test_an_application_turned_off_overrides_a_server_default_that_is_on(): void
    {
        config()->set('patchbay.defaults.rate_limiting', ['enabled' => true, 'max_attempts' => 60, 'decay_seconds' => 60]);

        $this->assertNotNull($this->factory()->make($this->attributes())->rateLimiting());
        $this->assertNotNull($this->factory()->make($this->attributes(['rate_limiting' => null]))->rateLimiting());

        // What the form stores for "off": filled, so it is not the default.
        $this->assertNull($this->factory()->make($this->attributes(['rate_limiting' => ['enabled' => false]]))->rateLimiting());
    }

    public function test_rate_limits_reach_reverb_as_numbers_and_booleans(): void
    {
        // What env() hands over for PATCHBAY_RATE_LIMIT_DECAY_SECONDS=60, and
        // what a form can save. Reverb passes decay_seconds straight to Carbon,
        // which refuses a string and fails every message on the connection.
        config()->set('patchbay.defaults.rate_limiting', [
            'enabled' => '1',
            'max_attempts' => '60',
            'decay_seconds' => '60',
            'terminate_on_limit' => '0',
        ]);

        $this->assertSame([
            'enabled' => true,
            'max_attempts' => 60,
            'decay_seconds' => 60,
            'terminate_on_limit' => false,
        ], $this->factory()->make($this->attributes())->rateLimiting());
    }

    public function test_a_blank_connection_limit_is_no_limit(): void
    {
        config()->set('patchbay.defaults.max_connections', '');

        $this->assertNull($this->factory()->make($this->attributes())->maxConnections());
    }

    public function test_the_limit_on_channels_reaches_reverb(): void
    {
        if (! method_exists(Application::class, 'maxChannelsPerConnection')) {
            $this->markTestSkipped('Reverb 1.13 has no such limit.');
        }

        // As env() hands it over.
        config()->set('patchbay.defaults.max_channels_per_connection', '25');
        $this->assertSame(25, $this->factory()->make($this->attributes())->maxChannelsPerConnection());

        // A blank line in .env. Taken as zero, no client could subscribe.
        config()->set('patchbay.defaults.max_channels_per_connection', '');
        $this->assertSame(1000, $this->factory()->make($this->attributes())->maxChannelsPerConnection());

        // A config published before the setting existed.
        config()->set('patchbay.defaults', ['ping_interval' => 60]);
        $this->assertSame(1000, $this->factory()->make($this->attributes())->maxChannelsPerConnection());
    }

    public function test_it_merges_connection_options_over_the_configured_ones(): void
    {
        config()->set('patchbay.options', ['host' => 'ws.example.test', 'port' => 443]);

        $application = $this->factory()->make($this->attributes([
            'options' => ['port' => 8080],
        ]));

        $this->assertSame('ws.example.test', $application->options()['host']);
        $this->assertSame(8080, $application->options()['port']);
    }

    /**
     * Reverb's Application constructor has three times gained a parameter before
     * $options, so positional arguments shift silently on upgrade. Asserting the
     * names we pass by makes a future insertion fail here, not at a connection.
     */
    public function test_it_passes_every_argument_by_a_name_reverb_still_defines(): void
    {
        $parameters = collect((new ReflectionMethod(Application::class, '__construct'))->getParameters())
            ->map->getName()
            ->all();

        foreach ([
            'id', 'key', 'secret', 'pingInterval', 'activityTimeout',
            'allowedOrigins', 'maxMessageSize', 'maxConnections',
            'acceptClientEventsFrom', 'rateLimiting', 'options',
        ] as $name) {
            $this->assertContains($name, $parameters, "Reverb's Application no longer accepts \${$name}.");
        }
    }
}
