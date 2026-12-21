<?php

namespace Coresmart\DetermlyAssistant\Tools;

use Coresmart\DetermlyAssistant\Registry;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Tools\Request;
use Stringable;

/**
 * The app's help articles, from every registered HelpSource, so how-to
 * answers match what the screens really do.
 */
class ReadHelp extends AssistantTool
{
    public function __construct(private Registry $registry) {}

    public function title(): ?string
    {
        return 'Read the help';
    }

    public function description(): Stringable|string
    {
        return 'Read the app\'s help articles. Without a slug it lists every article (slug, title, summary); '
            .'with a slug it returns that article\'s text. Use it to answer how-to questions about the app.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'slug' => $schema->string()->description('An article slug from the list. Omit to list articles.'),
        ];
    }

    protected function run(Request $request): array
    {
        $slug = trim((string) ($request['slug'] ?? ''));
        $sources = $this->registry->helpSources();

        if ($slug === '') {
            $articles = [];

            foreach ($sources as $source) {
                array_push($articles, ...$source->articles());
            }

            return ['articles' => $articles];
        }

        foreach ($sources as $source) {
            if ($article = $source->find($slug)) {
                return $article;
            }
        }

        return ['error' => 'No help article with that slug.'];
    }
}
