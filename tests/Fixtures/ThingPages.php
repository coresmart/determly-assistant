<?php

namespace Coresmart\DetermlyAssistant\Tests\Fixtures;

use Coresmart\DetermlyAssistant\Contracts\PageResolver;
use Coresmart\DetermlyAssistant\Scope;

class ThingPages implements PageResolver
{
    public function pages(): array
    {
        return ['thing' => 'One thing (id).', 'elsewhere' => 'A page off the site.'];
    }

    public function resolve(string $page, array $arguments, Scope $scope): ?string
    {
        return match ($page) {
            'thing' => Thing::query()->whereKey($arguments['id'] ?? 0)->exists() ? "/things/{$arguments['id']}" : null,
            'elsewhere' => 'https://evil.example/phish',
            default => null,
        };
    }
}
