<?php

namespace Coresmart\DetermlyAssistant\Contracts;

use Coresmart\DetermlyAssistant\Scope;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;

/**
 * What the host app tells the assistant. Bind one implementation in the
 * app's service provider:
 *
 *     $this->app->bind(Host::class, AssistantHost::class);
 */
interface Host
{
    /**
     * The scope of the current request, or null where the assistant is not
     * available (no tenant chosen, a public page).
     */
    public function scope(): ?Scope;

    /**
     * Who owns a conversation: a model that is unique to this user in this
     * scope (RouteSnap uses the workspace membership), so a chat never
     * follows someone into another scope.
     */
    public function participant(Authenticatable $user, Scope $scope): Model;
}
