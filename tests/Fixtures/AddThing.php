<?php

namespace Coresmart\DetermlyAssistant\Tests\Fixtures;

use Coresmart\DetermlyAssistant\Tools\AssistantAction;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Stringable;

class AddThing extends AssistantAction
{
    public function title(): ?string
    {
        return 'Added a thing';
    }

    public function ability(): ?string
    {
        return 'manage';
    }

    public function description(): Stringable|string
    {
        return 'Add a thing.';
    }

    public function schema(JsonSchema $schema): array
    {
        return ['name' => $schema->string()->required()];
    }

    protected function rules(): array
    {
        return ['name' => ['required', 'string', 'max:20']];
    }

    protected function summary(array $data): string
    {
        return "Add a thing called {$data['name']}.";
    }

    protected function perform(array $data): array
    {
        $thing = Thing::query()->create(['scope' => $this->scope()->key, 'name' => $data['name']]);

        return ['done' => true, 'id' => $thing->id];
    }
}
