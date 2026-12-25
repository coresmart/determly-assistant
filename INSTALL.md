# Installing coresmart/determly-assistant

For a Laravel 12 or 13 app on Inertia + React. RouteSnap is the worked example.

## 1. Require it

```bash
composer config repositories.determly-assistant vcs https://github.com/coresmart/determly-assistant
composer require coresmart/determly-assistant:dev-main
npm install @runtypelabs/persona lucide-react
```

The repo is public, so Composer needs no token. The service provider is
discovered automatically. It requires `laravel/ai`; publish and run its
conversation tables if the app doesn't have them yet:

```bash
php artisan vendor:publish --provider="Laravel\Ai\AiServiceProvider"
php artisan migrate
```

## 2. Config

```bash
php artisan vendor:publish --tag=determly-assistant-config
```

Set the provider key in `.env` (`OPENROUTER_API_KEY` for the default
`openrouter` provider in `config/ai.php`). Optional: `AI_ASSISTANT_MODEL`,
`AI_ASSISTANT_DAILY_TOKEN_LIMIT`, `AI_ASSISTANT_ENABLED=false` (kill switch).
Images and audio can have a provider and a daily limit of their own: see
"Models" in the README.

## 3. Tell it about the app

Implement `Coresmart\DetermlyAssistant\Contracts\Host` and bind it:

```php
class AssistantHost implements Host
{
    public function scope(): ?Scope
    {
        $workspace = app(Tenant::class)->get();

        return $workspace ? new Scope("workspace:{$workspace->id}", $workspace->name, $workspace->timezone()) : null;
    }

    public function participant(Authenticatable $user, Scope $scope): Model
    {
        return Membership::forCurrentWorkspace($user); // unique per user per scope
    }
}

// AppServiceProvider::register()
$this->app->bind(Host::class, AssistantHost::class);
```

Register an agent and its tools in `boot()` (see the README). Packages in the
app register themselves; `php artisan assistant:check` lists them and fails on
name conflicts, so run it in CI.

## 4. Routes and the page prop

```php
// Inside the authenticated group that sets the scope:
DetermlyAssistant::routes();

// HandleInertiaRequests::share()
'assistant' => fn () => DetermlyAssistant::props($request->user()),
```

## 5. The chat panel

Add a Vite alias and let Tailwind see the package's classes:

```ts
// vite.config.ts → resolve.alias
'@determly-assistant': fileURLToPath(new URL('./vendor/coresmart/determly-assistant/resources/js', import.meta.url)),
```

```css
/* resources/css/app.css */
@source '../../vendor/coresmart/determly-assistant/resources/js';
```

```tsx
import { AssistantButton, AssistantDock } from '@determly-assistant/index';
import { InertiaAssistantProvider } from '@determly-assistant/inertia';

// The persistent app layout:
<InertiaAssistantProvider urls={{ stream: url('assistant/stream'), decide: url('assistant/approvals') }}>
    <div className="flex">
        <main className="min-w-0 flex-1">{children}</main>
        <AssistantDock />
    </div>
</InertiaAssistantProvider>

// The header:
<AssistantButton />
```

The panel uses the app's shadcn theme tokens (`bg-background`, `text-muted-foreground`, ...).
