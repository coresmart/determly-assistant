<?php

namespace Coresmart\DetermlyAssistant\Tools;

use Coresmart\DetermlyAssistant\Registry;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Tools\Request;
use Stringable;

/**
 * Takes the user to a page beside the chat. The pages come from the
 * registered PageResolvers; the chat panel follows the returned `navigate`
 * path as soon as the tool completes. Only moves around the app, so it needs
 * no approval.
 */
class OpenPage extends AssistantTool
{
    public function __construct(private Registry $registry) {}

    public function title(): ?string
    {
        return 'Opened a page';
    }

    public function description(): Stringable|string
    {
        $pages = [];

        foreach ($this->registry->pageResolvers() as $resolver) {
            foreach ($resolver->pages() as $key => $about) {
                $pages[] = "{$key}: {$about}";
            }
        }

        return 'Open a page for the user, next to the chat. Use it when the user asks to see or open something, or after a change so they can check it. '
            .'Pages: '.implode('; ', $pages);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'page' => $schema->string()->enum($this->keys())->required(),
            'id' => $schema->string()->description('The record id, for pages that show one record.'),
            'date' => $schema->string()->description('Y-m-d, for pages that show a date. Default today.'),
        ];
    }

    protected function run(Request $request): array
    {
        $page = (string) ($request['page'] ?? '');
        $arguments = [
            'id' => $request['id'] ?? null,
            'date' => $this->date($request),
        ];

        foreach ($this->registry->pageResolvers() as $resolver) {
            if (! array_key_exists($page, $resolver->pages())) {
                continue;
            }

            $path = $resolver->resolve($page, $arguments, $this->scope());

            // Same-site paths only: the browser follows this link.
            if (is_string($path) && str_starts_with($path, '/') && ! str_starts_with($path, '//')) {
                return ['opened' => true, 'navigate' => $path];
            }

            break;
        }

        return ['error' => 'That page or record wasn\'t found.'];
    }

    /**
     * @return list<string>
     */
    private function keys(): array
    {
        $keys = [];

        foreach ($this->registry->pageResolvers() as $resolver) {
            array_push($keys, ...array_keys($resolver->pages()));
        }

        return array_values(array_unique($keys));
    }
}
