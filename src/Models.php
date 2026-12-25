<?php

namespace Coresmart\DetermlyAssistant;

use InvalidArgumentException;
use Laravel\Ai\AiManager;
use Throwable;

/**
 * Which provider and model does each job, so that packages never choose one
 * themselves. For a job in a plugin, the first of these that is set wins:
 *
 * 1. what the tenant chose (AssistantPlugin::chosenModels())
 * 2. config('determly-assistant.plugins.{key}.models.{job}')
 * 3. config('determly-assistant.models.{job}')
 * 4. the app's defaults: the assistant's own provider and config/ai.php
 *
 * A tenant's choice whose provider is no longer set up is skipped. The app's
 * own choice is not: the job is off until it is fixed, instead of quietly
 * running somewhere else.
 */
class Models
{
    /** Talking to the user. Agents only. */
    public const CHAT = 'chat';

    /** Reading text, documents and images inside a tool. */
    public const READING = 'reading';

    /** Making and editing images. */
    public const IMAGES = 'images';

    /** Turning audio into text. */
    public const AUDIO = 'audio';

    public const JOBS = [self::CHAT, self::READING, self::IMAGES, self::AUDIO];

    /**
     * How the Laravel AI SDK finds a provider for each job, and its default.
     */
    private const RESOLVERS = [
        self::CHAT => ['textProvider', null],
        self::READING => ['textProvider', 'ai.default'],
        self::IMAGES => ['imageProvider', 'ai.default_for_images'],
        self::AUDIO => ['transcriptionProvider', 'ai.default_for_transcription'],
    ];

    public function __construct(private Registry $registry, private AiManager $ai) {}

    /**
     * The model for a job, or null when nothing in this app can do it.
     *
     * @param  string|null  $plugin  The key of the plugin that asks.
     */
    public function for(string $job, ?string $plugin = null): ?ModelChoice
    {
        return $this->chosen($job, $plugin) ?? $this->default($job, $plugin);
    }

    /**
     * What the tenant chose for a plugin's job, while it can still be used.
     */
    public function chosen(string $job, ?string $plugin): ?ModelChoice
    {
        $this->check($job);
        $chosen = $plugin === null ? null : ($this->registry->plugins()[$plugin] ?? null)?->chosenModels()[$job] ?? null;
        $provider = $chosen['provider'] ?? null;

        return filled($provider) && $this->ready($provider, $job)
            ? $this->choice($job, $provider, $chosen['model'] ?? null)
            : null;
    }

    /**
     * What the app uses for a job when the tenant has not chosen.
     */
    public function default(string $job, ?string $plugin = null): ?ModelChoice
    {
        $this->check($job);
        $provider = $this->option($job, 'provider', $plugin);
        $model = $this->option($job, 'model', $plugin);
        $assistant = config('determly-assistant.provider');
        $default = self::RESOLVERS[$job][1] === null ? null : config(self::RESOLVERS[$job][1]);

        $candidates = match (true) {
            filled($provider) => [$provider],
            // The assistant's own model already talks to the user, so let it read too.
            in_array($job, [self::CHAT, self::READING], true) => [$assistant, $default],
            default => [$default, $assistant],
        };

        foreach ($candidates as $candidate) {
            if (is_string($candidate) && $this->ready($candidate, $job)) {
                return $this->choice($job, $candidate, $model);
            }
        }

        return null;
    }

    /**
     * Has the app named a provider or model for this plugin's job?
     */
    public function isConfigured(string $job, string $plugin): bool
    {
        $options = (array) config("determly-assistant.plugins.{$plugin}.models.{$job}", []);

        return filled($options['provider'] ?? null) || filled($options['model'] ?? null);
    }

    /**
     * The providers a tenant can choose for a job: those that are set up and
     * can do it.
     *
     * @return list<string>
     */
    public function options(string $job, ?string $plugin = null): array
    {
        $this->check($job);

        // Some providers need no key, so they only count when the app names them.
        $named = [
            config('determly-assistant.provider'),
            $this->option($job, 'provider', $plugin),
            config('ai.default'),
            self::RESOLVERS[$job][1] === null ? null : config(self::RESOLVERS[$job][1]),
        ];

        return array_values(array_filter(
            array_map('strval', array_keys((array) config('ai.providers', []))),
            fn (string $provider) => (filled(config("ai.providers.{$provider}.key")) || in_array($provider, $named, true)) && $this->ready($provider, $job),
        ));
    }

    /**
     * Is the provider set up, and can it do the job?
     */
    public function ready(string $provider, string $job = self::CHAT): bool
    {
        $config = config("ai.providers.{$provider}");

        // Bedrock can sign in with an AWS role; the other two are often
        // servers of your own that need no key.
        if (! is_array($config) || (blank($config['key'] ?? null)
            && ! in_array($config['driver'] ?? null, ['bedrock', 'ollama', 'openai-compatible'], true))) {
            return false;
        }

        try {
            $this->ai->{self::RESOLVERS[$job][0]}($provider);

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * The plugin's setting, then the app's for every plugin. A plugin that
     * names a provider doesn't get the app's model, which belongs to another.
     */
    private function option(string $job, string $key, ?string $plugin): ?string
    {
        if ($plugin !== null && $this->isConfigured($job, $plugin)) {
            $options = (array) config("determly-assistant.plugins.{$plugin}.models.{$job}");

            if (filled($options['provider'] ?? null) || filled($options[$key] ?? null)) {
                return ($options[$key] ?? null) ?: null;
            }
        }

        return config("determly-assistant.models.{$job}.{$key}") ?: null;
    }

    private function choice(string $job, string $provider, ?string $model): ModelChoice
    {
        if (blank($model) && in_array($job, [self::CHAT, self::READING], true) && $provider === config('determly-assistant.provider')) {
            $model = config('determly-assistant.model');
        }

        return new ModelChoice($provider, $model ?: null);
    }

    private function check(string $job): void
    {
        if (! isset(self::RESOLVERS[$job])) {
            throw new InvalidArgumentException("There is no AI job called \"{$job}\". Use one of: ".implode(', ', self::JOBS).'.');
        }
    }
}
