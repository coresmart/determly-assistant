<?php

namespace Coresmart\DetermlyAssistant\Tests\Fixtures\Shop;

use Coresmart\DetermlyAssistant\AgentProfile;
use Coresmart\DetermlyAssistant\Scope;

class ShopAgent extends AgentProfile
{
    public function __construct(private string $key = 'shop', private ?string $provider = null) {}

    public function key(): string
    {
        return $this->key;
    }

    public function name(): string
    {
        return 'Shop assistant';
    }

    public function instructions(Scope $scope): string
    {
        return 'You run the shop.';
    }

    public function provider(): ?string
    {
        return $this->provider;
    }
}
