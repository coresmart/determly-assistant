<?php

namespace Coresmart\DetermlyAssistant\Contracts;

use Coresmart\DetermlyAssistant\Scope;

/**
 * Pages the open_page tool can take the user to. Register with
 * Registry::pages(). Each resolver owns its page keys.
 */
interface PageResolver
{
    /**
     * Page keys and what each shows, for the model:
     * ['planner' => 'The day planner for a date (date).'].
     *
     * @return array<string, string>
     */
    public function pages(): array;

    /**
     * A same-site path for the page ("/acme/planner?date=2026-12-21"), or
     * null when the page or record does not exist in this scope.
     *
     * @param  array{id?: int|string|null, date?: string|null}  $arguments
     */
    public function resolve(string $page, array $arguments, Scope $scope): ?string;
}
