<?php

namespace Coresmart\DetermlyAssistant\Tests\Fixtures\Shop;

use Coresmart\DetermlyAssistant\AssistantPlugin;
use Coresmart\DetermlyAssistant\Scope;
use Coresmart\DetermlyAssistant\Tests\Fixtures\AddThing;
use Coresmart\DetermlyAssistant\Tests\Fixtures\Manual;
use Coresmart\DetermlyAssistant\Tests\Fixtures\ThingPages;

class ShopPlugin extends AssistantPlugin
{
    /** @param  array<string, array{provider: string|null, model?: string|null}>  $chosen */
    public function __construct(public array $chosen = [], private bool $draws = false) {}

    public function key(): string
    {
        return 'shop';
    }

    public function tools(): array
    {
        return [CountThings::class, AddThing::class, ...($this->draws ? [DrawThing::class] : [])];
    }

    public function agents(): array
    {
        return [new ShopAgent];
    }

    public function instructions(Scope $scope): ?string
    {
        return "Shop rules for {$scope->name}.";
    }

    public function pages(): array
    {
        return [new ThingPages];
    }

    public function help(): array
    {
        return [new Manual];
    }

    public function routes(): array
    {
        return ['shop.*'];
    }

    public function chosenModels(): array
    {
        return $this->chosen;
    }
}
