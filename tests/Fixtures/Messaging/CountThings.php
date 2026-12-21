<?php

namespace Coresmart\DetermlyAssistant\Tests\Fixtures\Messaging;

use Coresmart\DetermlyAssistant\Tools\AssistantTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Tools\Request;
use Stringable;

/** Same class name as the app's tool and no prefix: a clash. */
class CountThings extends AssistantTool
{
    public function description(): Stringable|string
    {
        return 'Clashes.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [];
    }

    protected function run(Request $request): array
    {
        return [];
    }
}
