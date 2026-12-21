<?php

namespace Coresmart\DetermlyAssistant\Tools;

use Carbon\CarbonImmutable;
use Coresmart\DetermlyAssistant\Contracts\Host;
use Coresmart\DetermlyAssistant\Scope;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use LogicException;
use Stringable;
use Throwable;

/**
 * Base for every assistant tool that reads data.
 *
 * A tool runs as the signed-in user inside the current scope, so it must
 * only query that scope's data. Results go to the model provider: leave out
 * contact details and anything else the assistant doesn't need.
 *
 * Errors never reach the model as stack traces or SQL: validation errors come
 * back as "Not done: ..." so it can fix the call, anything else is reported
 * and becomes a plain message.
 */
abstract class AssistantTool implements Tool
{
    /**
     * Set by a package's tools to keep names apart: "messaging" turns
     * NoticeLog into "messaging__notice_log". The host app's own tools leave
     * it null.
     */
    protected ?string $prefix = null;

    /**
     * @return array<string, mixed>
     */
    abstract protected function run(Request $request): array;

    /**
     * The name the model sees: list_jobs, messaging__notice_log, ...
     */
    public function name(): string
    {
        $name = Str::snake(class_basename($this));

        return $this->prefix ? "{$this->prefix}__{$name}" : $name;
    }

    /**
     * The tool row's title in the chat ("Looked up jobs"), or null for the name.
     */
    public function title(): ?string
    {
        return null;
    }

    /**
     * The ability (Laravel Gate) a user needs for the model to get this tool
     * at all, or null when anyone who may use the agent may use it.
     */
    public function ability(): ?string
    {
        return null;
    }

    public function handle(Request $request): Stringable|string
    {
        try {
            return $this->json($this->run($request));
        } catch (ValidationException $e) {
            return $this->json(['error' => 'Not done: '.implode(' ', $e->validator->errors()->all())]);
        } catch (Throwable $e) {
            report($e);

            return $this->json(['error' => 'This lookup failed. Tell the user it could not be checked right now.']);
        }
    }

    protected function scope(): Scope
    {
        return app(Host::class)->scope() ?? throw new LogicException('The assistant ran a tool outside a scope.');
    }

    protected function timezone(): string
    {
        return $this->scope()->timezone;
    }

    /**
     * A Y-m-d date from the request, defaulting to today in the scope.
     */
    protected function date(Request $request, string $key = 'date'): string
    {
        $value = $request[$key] ?? null;

        if (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return $value;
        }

        return CarbonImmutable::now($this->timezone())->toDateString();
    }

    protected function limit(Request $request, int $default, int $max): int
    {
        return max(1, min($max, (int) ($request['limit'] ?? $default)));
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function json(array $data): string
    {
        return (string) json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }
}
