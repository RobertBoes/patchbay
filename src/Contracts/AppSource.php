<?php

namespace RobertBoes\Patchbay\Contracts;

use Illuminate\Support\Collection;
use Laravel\Reverb\Application;

interface AppSource
{
    /**
     * Every active application. Throw rather than return only some of them:
     * clients of an application that is missing are disconnected.
     *
     * @return Collection<int, Application>
     */
    public function load(): Collection;

    public function loadById(string $id): ?Application;

    public function loadByKey(string $key): ?Application;
}
