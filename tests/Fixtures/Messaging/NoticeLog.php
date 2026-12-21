<?php

namespace Coresmart\DetermlyAssistant\Tests\Fixtures\Messaging;

use Coresmart\DetermlyAssistant\Tools\AssistantTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Tools\Request;
use Stringable;

/** A package's tool: prefixed so its name can't clash with the app's. */
class NoticeLog extends AssistantTool
{
    protected ?string $prefix = 'messaging';

    public function description(): Stringable|string
    {
        return 'Recent notices.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [];
    }

    protected function run(Request $request): array
    {
        return ['notices' => []];
    }
}
