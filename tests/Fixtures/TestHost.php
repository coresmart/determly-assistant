<?php

namespace Coresmart\DetermlyAssistant\Tests\Fixtures;

use Coresmart\DetermlyAssistant\Contracts\Host;
use Coresmart\DetermlyAssistant\Scope;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;

/**
 * The scope is the first URL segment ("/acme/assistant/stream"); in tests
 * without a request it is "acme". A conversation belongs to the user.
 */
class TestHost implements Host
{
    public function scope(): ?Scope
    {
        $tenant = request()->route('tenant') ?? 'acme';

        return $tenant === 'none' ? null : new Scope("tenant:{$tenant}", ucfirst($tenant), 'America/New_York', 'store');
    }

    public function participant(Authenticatable $user, Scope $scope): Model
    {
        /** @var Model $user */
        return $user;
    }
}
