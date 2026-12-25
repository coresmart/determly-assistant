<?php

namespace Coresmart\DetermlyAssistant\Tools;

use Carbon\CarbonImmutable;
use Coresmart\DetermlyAssistant\Contracts\Host;
use Coresmart\DetermlyAssistant\Exceptions\Refused;
use Coresmart\DetermlyAssistant\ModelChoice;
use Coresmart\DetermlyAssistant\Models;
use Coresmart\DetermlyAssistant\Scope;
use Coresmart\DetermlyAssistant\UsageLimiter;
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
 * back as "Not done: ..." so it can fix the call, and so does the message of a
 * Refused exception. Anything else is reported and becomes a plain message.
 */
abstract class AssistantTool implements Tool
{
    /**
     * Keeps names apart: "messaging" turns NoticeLog into
     * "messaging__notice_log". An AssistantPlugin sets it on its tools; the
     * host app's own tools leave it null.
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
     * Called for a plugin's tools, with the plugin's key.
     *
     * @internal
     */
    public function prefixWith(string $prefix): static
    {
        $this->prefix = $prefix;

        return $this;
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

    /**
     * The AI jobs the tool needs besides the chat (Models::READING, IMAGES or
     * AUDIO). It is only offered where all of them can be done.
     *
     * @return list<string>
     */
    public function jobs(): array
    {
        return [];
    }

    public function handle(Request $request): Stringable|string
    {
        try {
            return $this->json($this->run($request));
        } catch (ValidationException $e) {
            return $this->json(['error' => 'Not done: '.implode(' ', $e->validator->errors()->all())]);
        } catch (Throwable $e) {
            if (($reason = $this->refusal($e)) !== null) {
                return $this->json(['error' => "Not done: {$reason}"]);
            }

            report($e);

            return $this->json(['error' => 'This lookup failed. Tell the user it could not be checked right now.']);
        }
    }

    /**
     * What to tell the model when a call is refused, or null when the
     * exception is a failure to report. Override it to pass on the messages
     * of a package's own exceptions.
     */
    protected function refusal(Throwable $e): ?string
    {
        return $e instanceof Refused ? $e->getMessage() : null;
    }

    protected function scope(): Scope
    {
        return app(Host::class)->scope() ?? throw new LogicException('The assistant ran a tool outside a scope.');
    }

    /**
     * The provider and model for a job. A tool never names one itself.
     *
     * @throws Refused When nothing in this app can do it.
     */
    protected function model(string $job): ModelChoice
    {
        return app(Models::class)->for($job, $this->prefix) ?? throw new Refused(match ($job) {
            Models::READING => 'Reading with AI is not set up in this app.',
            Models::IMAGES => 'Making images is not set up in this app.',
            Models::AUDIO => 'Listening to audio is not set up in this app.',
            default => 'This is not set up in this app.',
        });
    }

    /**
     * Today's allowances. Use record() after a text model call, and spend()
     * around making an image or listening to audio.
     */
    protected function usage(): UsageLimiter
    {
        return app(UsageLimiter::class);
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
