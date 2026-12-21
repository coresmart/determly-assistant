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
    |                            Empty: the first one registered.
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
];
