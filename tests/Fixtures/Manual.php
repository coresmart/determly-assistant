<?php

namespace Coresmart\DetermlyAssistant\Tests\Fixtures;

use Coresmart\DetermlyAssistant\Contracts\HelpSource;

class Manual implements HelpSource
{
    public function articles(): array
    {
        return [['slug' => 'adding-things', 'title' => 'Adding things', 'summary' => 'How to add a thing.']];
    }

    public function find(string $slug): ?array
    {
        return $slug === 'adding-things' ? ['slug' => $slug, 'title' => 'Adding things', 'text' => 'Click Add.'] : null;
    }
}
