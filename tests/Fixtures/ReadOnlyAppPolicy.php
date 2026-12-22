<?php

namespace RobertBoes\Patchbay\Tests\Fixtures;

use RobertBoes\Patchbay\Models\App;

/** Lets anyone look and only change applications whose name says so. */
class ReadOnlyAppPolicy
{
    public function update(User $user, App $app): bool
    {
        return $app->name === 'editable';
    }
}
