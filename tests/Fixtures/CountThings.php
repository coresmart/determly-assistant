<?php

namespace Coresmart\DetermlyAssistant\Tests\Fixtures;

use Coresmart\DetermlyAssistant\Tools\AssistantTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Tools\Request;
use RuntimeException;
use Stringable;

class CountThings extends AssistantTool
{
    public function title(): ?string
    {
        return 'Counted things';
    }

    public function description(): Stringable|string
    {
        return 'Count the things in this store.';
    }

    public function schema(JsonSchema $schema): array
    {
        return ['explode' => $schema->boolean()];
    }

    protected function run(Request $request): array
    {
        if ($request['explode'] ?? false) {
            throw new RuntimeException('SQLSTATE[42P01]: secret table name');
        }

        return ['count' => Thing::query()->where('scope', $this->scope()->key)->count()];
    }
}
