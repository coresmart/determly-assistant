<?php

namespace Coresmart\DetermlyAssistant;

use Coresmart\DetermlyAssistant\Contracts\Host;
use Coresmart\DetermlyAssistant\Http\AssistantController;
use Coresmart\DetermlyAssistant\Tools\AssistantAction;
use Coresmart\DetermlyAssistant\Tools\AssistantTool;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Route;

/**
 * The two things a host app calls: routes() inside its authenticated route
 * group, and props() to share the chat panel's settings with the page.
 */
final class DetermlyAssistant
{
    /**
     * POST {group}/assistant/stream and {group}/assistant/approvals, named
     * assistant.stream and assistant.decide. Call inside the group that sets
     * the scope (auth, tenant middleware).
     */
    public static function routes(): void
    {
        Route::post('assistant/stream', [AssistantController::class, 'stream'])
            ->middleware('throttle:determly-assistant')
            ->name('assistant.stream');

        Route::post('assistant/approvals', [AssistantController::class, 'decide'])
            ->middleware('throttle:determly-assistant')
            ->name('assistant.decide');
    }

    /**
     * What the chat panel needs, for the current user in the current scope:
     * share it as the `assistant` page prop. `current` is the agent for the
     * page: a plugin's own on its pages, the default agent elsewhere.
     *
     * @return array{enabled: bool, scope: string|null, current: string|null, agents: list<array{key: string, name: string, panel: array<string, mixed>, tools: array<string, string>, changes: list<string>}>}
     */
    public static function props(?Authenticatable $user): array
    {
        $assistants = app(Assistants::class);
        $scope = app(Host::class)->scope();

        if ($user === null || $scope === null || ! $assistants->enabled()) {
            return ['enabled' => false, 'scope' => null, 'current' => null, 'agents' => []];
        }

        $agents = array_map(function (AgentProfile $agent) use ($assistants, $scope, $user) {
            $tools = $assistants->tools($agent, $scope, $user);
            $titles = [];

            foreach ($tools as $tool) {
                if ($title = $tool->title()) {
                    $titles[$tool->name()] = $title;
                }
            }

            return [
                'key' => $agent->key(),
                'name' => $agent->name(),
                'panel' => $agent->panel($scope),
                'tools' => $titles,
                'changes' => array_values(array_map(
                    fn (AssistantTool $tool) => $tool->name(),
                    array_filter($tools, fn (AssistantTool $tool) => $tool instanceof AssistantAction),
                )),
            ];
        }, $assistants->available($user, $scope));

        $keys = array_column($agents, 'key');
        $page = app(Registry::class)->agentForPage(request());

        return [
            'enabled' => $agents !== [],
            'scope' => $scope->key,
            'current' => in_array($page, $keys, true) ? $page : $keys[0] ?? null,
            'agents' => $agents,
        ];
    }
}
