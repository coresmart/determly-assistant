<?php

namespace Coresmart\DetermlyAssistant\Tests\Fixtures;

use Coresmart\DetermlyAssistant\AgentProfile;
use Coresmart\DetermlyAssistant\Scope;

class ManagerAgent extends AgentProfile
{
    public function key(): string
    {
        return 'manager';
    }

    public function name(): string
    {
        return 'Manager assistant';
    }

    public function instructions(Scope $scope): string
    {
        return 'You help managers.';
    }

    public function ability(): ?string
    {
        return 'manage';
    }
}
