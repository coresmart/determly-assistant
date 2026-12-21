<?php

namespace Coresmart\DetermlyAssistant\Contracts;

/**
 * Help articles the read_help tool searches. Register with Registry::help().
 * Slugs must be unique across all sources.
 */
interface HelpSource
{
    /**
     * @return list<array{slug: string, title: string, summary: string}>
     */
    public function articles(): array;

    /**
     * The article's plain text, or null when this source doesn't have it.
     *
     * @return array{slug: string, title: string, text: string}|null
     */
    public function find(string $slug): ?array;
}
