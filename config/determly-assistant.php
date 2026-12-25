<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Determly assistant
    |--------------------------------------------------------------------------
    |
    | The agent runs in Laravel on the provider in config/ai.php; Persona, in
    | the browser, only draws the chat.
    |
    | enabled                    On once the provider has a key. false is a
    |                            kill switch that also hides the chat button.
    | provider                   A provider name from config/ai.php.
    | model                      Model id at the provider. An agent's model()
    |                            wins. Empty uses the provider's default.
    | default_agent              The agent used when a request names none.
    |                            Empty: the first one the app registered.
    |                            A package's agent is only the default when
    |                            it is named here.
    | daily_token_limit          Input + output tokens one scope may use per
    |                            day (in the scope's timezone). 0 = no limit.
    | max_steps                  Model calls per question, tool calls included.
    | max_conversation_messages  History sent with each question.
    | rate_limit                 Requests per user per minute.
    |
    */

    'enabled' => (bool) env('AI_ASSISTANT_ENABLED', true),

    'provider' => env('AI_ASSISTANT_PROVIDER', env('AI_DEFAULT_PROVIDER', 'openrouter')),

    'model' => env('AI_ASSISTANT_MODEL'),

    'default_agent' => env('AI_ASSISTANT_DEFAULT_AGENT'),

    'daily_token_limit' => (int) env('AI_ASSISTANT_DAILY_TOKEN_LIMIT', 200000),

    'max_steps' => (int) env('AI_ASSISTANT_MAX_STEPS', 8),

    'max_conversation_messages' => (int) env('AI_ASSISTANT_MAX_MESSAGES', 40),

    'rate_limit' => (int) env('AI_ASSISTANT_RATE_LIMIT', 20),

    /*
    |--------------------------------------------------------------------------
    | Models for other jobs
    |--------------------------------------------------------------------------
    |
    | Tools ask for a job, never for a provider. provider is a name from
    | config/ai.php; name the model's provider when you name a model.
    |
    | reading  Text, documents and images read inside a tool. Empty: the
    |          assistant's provider and model above, then ai.default.
    | images   Making and editing images. Empty: ai.default_for_images, then
    |          the assistant's provider.
    | audio    Turning audio into text. Empty: ai.default_for_transcription,
    |          then the assistant's provider.
    |
    | A tool that needs a job nothing here can do is not offered.
    |
    */

    'models' => [
        'reading' => [
            'provider' => env('AI_ASSISTANT_READING_PROVIDER'),
            'model' => env('AI_ASSISTANT_READING_MODEL'),
        ],
        'images' => [
            'provider' => env('AI_ASSISTANT_IMAGE_PROVIDER'),
            'model' => env('AI_ASSISTANT_IMAGE_MODEL'),
        ],
        'audio' => [
            'provider' => env('AI_ASSISTANT_AUDIO_PROVIDER'),
            'model' => env('AI_ASSISTANT_AUDIO_MODEL'),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Daily limits
    |--------------------------------------------------------------------------
    |
    | Per scope, for every package together, on top of daily_token_limit.
    | images counts AI images, audio counts audio files. 0 = no limit.
    |
    */

    'daily_limits' => [
        'images' => (int) env('AI_ASSISTANT_DAILY_IMAGES', 50),
        'audio' => (int) env('AI_ASSISTANT_DAILY_AUDIO', 50),
    ],

    /*
    |--------------------------------------------------------------------------
    | Plugins
    |--------------------------------------------------------------------------
    |
    | What the packages in this app may give the assistant, by plugin key.
    | Everything is optional, and a plugin that isn't listed is on.
    |
    | 'media' => [
    |     'enabled' => true,
    |     'agents'  => ['dispatcher'],       // agents that get its tools, besides
    |                                        // its own. Leave out for the default
    |                                        // agent, ['*'] for all, [] for none.
    |     'except'  => [TrashMedia::class],  // tools to leave out
    |     'models'  => [                     // instead of the models below;
    |         'chat'   => ['model' => '...'],                       // its agent
    |         'images' => ['provider' => 'openai', 'model' => '...'],
    |     ],
    | ],
    |
    */

    'plugins' => [],

    /*
    |--------------------------------------------------------------------------
    | Name conflicts
    |--------------------------------------------------------------------------
    |
    | Two registrations of one name: true throws, false reports it and keeps
    | the first. Empty throws in the local and testing environments only.
    | `php artisan assistant:check` finds them either way.
    |
    */

    'strict' => env('AI_ASSISTANT_STRICT'),
];
