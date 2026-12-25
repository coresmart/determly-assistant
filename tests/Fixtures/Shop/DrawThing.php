<?php

namespace Coresmart\DetermlyAssistant\Tests\Fixtures\Shop;

use Coresmart\DetermlyAssistant\Models;
use Coresmart\DetermlyAssistant\Tools\AssistantTool;
use Coresmart\DetermlyAssistant\UsageLimiter;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Image;
use Laravel\Ai\Tools\Request;

class DrawThing extends AssistantTool
{
    public function description(): string
    {
        return 'Draw a thing.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [];
    }

    public function jobs(): array
    {
        return [Models::IMAGES];
    }

    protected function run(Request $request): array
    {
        $model = $this->model(Models::IMAGES);

        $this->usage()->spend($this->scope(), UsageLimiter::IMAGES, fn () => Image::of('A thing')->generate($model->provider, $model->model));

        return ['drawn' => true];
    }
}
