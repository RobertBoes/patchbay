<?php

namespace RobertBoes\Patchbay;

use Illuminate\Contracts\Container\Container;
use Laravel\Reverb\Application;
use Laravel\Reverb\Protocols\Pusher\ConnectionRegistry;
use Laravel\Reverb\Protocols\Pusher\Contracts\ChannelManager;
use RobertBoes\Patchbay\Concerns\SurvivesFailures;

class ConnectionTerminator
{
    use SurvivesFailures;

    public function __construct(protected Container $container)
    {
        //
    }

    public function terminate(Application $application): int
    {
        // Only bound inside the running server, where the Pusher router built it.
        if (! $this->container->bound(ChannelManager::class)) {
            return 0;
        }

        $connections = $this->container->make(ChannelManager::class)
            ->for($application)
            ->connections();

        // Reverb 1.14 and up also tracks clients that have subscribed to
        // nothing yet, by the same socket id. Before that there is no such list.
        if ($this->container->bound(ConnectionRegistry::class)) {
            $connections += $this->container->make(ConnectionRegistry::class)->for($application);
        }

        foreach ($connections as $connection) {
            // Closing runs whatever listens for it. One of those failing must
            // not leave the clients after it connected, as nothing retries.
            $this->survive('disconnect', fn() => $connection->disconnect());
        }

        return count($connections);
    }
}
