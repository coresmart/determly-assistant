<?php

namespace Coresmart\DetermlyAssistant\Tests\Fixtures;

use Coresmart\DetermlyAssistant\AgentProfile;
use Coresmart\DetermlyAssistant\Scope;

class ClerkAgent extends AgentProfile
{
    public function key(): string
    {
        return 'clerk';
    }

    public function name(): string
    {
        return 'Shop clerk';
    }

    public function instructions(Scope $scope): string
    {
        return 'You help shop staff keep track of things.';
    }

    public function panel(Scope $scope): array
    {
        return ['title' => 'Ask about things', 'starters' => ['How many things do we have?']];
    }
}
