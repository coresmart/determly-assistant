<?php

namespace Coresmart\DetermlyAssistant;

/**
 * Where the assistant is working right now: a RouteSnap workspace, a DelivIQ
 * store, any tenant an app has. The package never knows what it is; it only
 * keys conversations, limits and prompts by it.
 */
final readonly class Scope
{
    /**
     * @param  string  $key  Stable id, unique across the app ("workspace:12").
     * @param  string  $name  Shown to the model ("Acme Deliveries").
     * @param  string  $timezone  Dates and times the assistant uses.
     * @param  string  $noun  What the app calls a scope ("workspace", "store").
     */
    public function __construct(
        public string $key,
        public string $name,
        public string $timezone = 'UTC',
        public string $noun = 'workspace',
    ) {}
}
