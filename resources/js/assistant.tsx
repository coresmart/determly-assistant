import { ChevronDown, Sparkles, SquarePen, X } from 'lucide-react';
import {
    createContext,
    useCallback,
    useContext,
    useEffect,
    useMemo,
    useRef,
    useState,
} from 'react';
import type { ReactNode } from 'react';
import type {
    AssistantAgentProps,
    AssistantProps,
    AssistantUrls,
} from './types';

type PersonaController = { destroy: () => void; clearChat: () => void };

type PayloadMessage = { role: string; content: unknown };

const OPEN_KEY = 'determly-assistant-open';

type AssistantState = {
    available: boolean;
    open: boolean;
    setOpen: (open: boolean) => void;
    settings: AssistantSettings | null;
};

type AssistantSettings = {
    props: AssistantProps;
    urls: AssistantUrls;
    page: string;
    onNavigate: (path: string) => void;
    onChanged: () => void;
};

const AssistantContext = createContext<AssistantState>({
    available: false,
    open: false,
    setOpen: () => {},
    settings: null,
});

/**
 * Holds whether the chat column is open. Put it in the app's persistent
 * layout so the chat stays open (and keeps streaming) across page visits.
 *
 * Framework-agnostic: the app passes the `assistant` prop, the two endpoint
 * URLs, the current page name, and how to navigate and reload. Inertia apps
 * use InertiaAssistantProvider from './inertia' instead.
 */
export function AssistantProvider({
    props,
    urls,
    page,
    onNavigate,
    onChanged,
    children,
}: AssistantSettings & { children: ReactNode }) {
    const available = Boolean(props?.enabled && props.agents.length > 0);
    const [open, setOpenState] = useState(
        () =>
            typeof window !== 'undefined' &&
            localStorage.getItem(OPEN_KEY) === '1',
    );

    const setOpen = useCallback((value: boolean) => {
        setOpenState(value);
        localStorage.setItem(OPEN_KEY, value ? '1' : '0');
    }, []);

    const value = useMemo(
        () => ({
            available,
            open: available && open,
            setOpen,
            settings: { props, urls, page, onNavigate, onChanged },
        }),
        [available, open, setOpen, props, urls, page, onNavigate, onChanged],
    );

    return (
        <AssistantContext.Provider value={value}>
            {children}
        </AssistantContext.Provider>
    );
}

export function useAssistant(): Pick<
    AssistantState,
    'available' | 'open' | 'setOpen'
> {
    const { available, open, setOpen } = useContext(AssistantContext);

    return { available, open, setOpen };
}

/** Header button that opens and closes the chat column. */
export function AssistantButton({ label = 'Assistant' }: { label?: string }) {
    const { available, open, setOpen } = useContext(AssistantContext);

    if (!available) {
        return null;
    }

    return (
        <button
            type="button"
            aria-pressed={open}
            onClick={() => setOpen(!open)}
            className={`inline-flex h-8 items-center gap-1.5 rounded-md px-3 text-sm font-medium text-muted-foreground transition-colors hover:bg-accent hover:text-accent-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none ${open ? 'bg-secondary text-secondary-foreground' : ''}`}
        >
            <Sparkles className="size-4" />
            {label}
        </button>
    );
}

const agentKey = (scope: string | null) =>
    `determly-assistant:${scope ?? 'none'}:agent`;

/**
 * The chat column, docked to the right of the page so maps and tables stay
 * in view (the page narrows). On small screens it covers the page instead.
 * Put it beside the page content, inside a flex row.
 *
 * With more than one agent, the header has a picker. Each agent keeps its own
 * conversation, and the choice is remembered per scope.
 */
export function AssistantDock() {
    const { open, setOpen, settings } = useContext(AssistantContext);
    const [chosen, setChosen] = useState<Record<string, string>>({});

    if (!open || !settings) {
        return null;
    }

    const { agents, scope } = settings.props;
    const wanted =
        chosen[scope ?? 'none'] ?? localStorage.getItem(agentKey(scope));
    // The default agent comes first; a remembered one may no longer be allowed.
    const agent = agents.find((a) => a.key === wanted) ?? agents[0];

    return (
        <aside
            aria-label={agent.name}
            className="fixed inset-0 z-40 flex flex-col bg-background md:sticky md:top-0 md:z-auto md:h-svh md:w-[400px] md:shrink-0 md:border-l"
        >
            <AssistantChat
                key={`${scope}:${agent.key}`}
                agent={agent}
                settings={settings}
                onAgent={(key) => {
                    localStorage.setItem(agentKey(scope), key);
                    setChosen((all) => ({ ...all, [scope ?? 'none']: key }));
                }}
                onClose={() => setOpen(false)}
            />
        </aside>
    );
}

function AssistantChat({
    agent,
    settings,
    onAgent,
    onClose,
}: {
    agent: AssistantAgentProps;
    settings: AssistantSettings;
    onAgent: (key: string) => void;
    onClose: () => void;
}) {
    const [host, setHost] = useState<HTMLDivElement | null>(null);
    const controller = useRef<PersonaController | null>(null);
    // Read at send time, so a page change doesn't restart the chat.
    const latest = useRef(settings);

    useEffect(() => {
        latest.current = settings;
    }, [settings]);

    const scope = settings.props.scope ?? 'none';
    const conversationKey = `determly-assistant:${scope}:${agent.key}:conversation`;
    const transcriptKey = `determly-assistant:${scope}:${agent.key}:transcript`;
    const { stream, decide } = settings.urls;
    const panel = agent.panel;

    useEffect(() => {
        if (!host) {
            return;
        }

        let cancelled = false;

        // Loaded on first open, so pages that never open the chat don't pay for it.
        void Promise.all([
            import('@runtypelabs/persona'),
            import('@runtypelabs/persona/widget.css'),
        ]).then(
            ([
                {
                    createAgentExperience,
                    createLocalStorageAdapter,
                    markdownPostprocessor,
                    preprocessStreamingMarkdown,
                },
            ]) => {
                if (cancelled) {
                    return;
                }

                controller.current = createAgentExperience(host, {
                    apiUrl: stream,
                    launcher: { enabled: false },
                    layout: { embedded: true },
                    colorScheme: 'auto',
                    theme: {
                        semantic: { colors: { accent: 'var(--primary)' } },
                    },
                    welcome: {
                        title: panel.title ?? agent.name,
                        subtitle: panel.subtitle ?? '',
                    },
                    suggestions: {
                        starters: { items: panel.starters ?? [] },
                    },
                    copy: {
                        inputPlaceholder: panel.placeholder ?? 'Ask a question…',
                    },
                    // A bar that appears on press narrows the chat, moves the
                    // Approve button and loses the click.
                    features: { scrollBehavior: { scrollbar: 'auto' } },
                    storageAdapter: createLocalStorageAdapter(transcriptKey),
                    postprocessMessage: ({ text, streaming }) =>
                        markdownPostprocessor(
                            preprocessStreamingMarkdown(text, streaming),
                        ),
                    // Send only the new question: the server keeps the conversation.
                    customFetch: (target, init, payload) => {
                        const messages = (payload.messages ??
                            []) as PayloadMessage[];
                        const fresh =
                            messages.filter((m) => m.role === 'user').length <=
                            1;

                        if (fresh) {
                            localStorage.removeItem(conversationKey);
                        }

                        return post(
                            target,
                            {
                                message: lastUserText(messages),
                                conversation_id: fresh
                                    ? null
                                    : localStorage.getItem(conversationKey),
                                agent: agent.key,
                                page: latest.current.page,
                            },
                            init.signal,
                        );
                    },
                    toolCall: {
                        resolveActionTitle: (call) =>
                            agent.tools[call.name ?? ''] ?? null,
                    },
                    // A change the agent proposes shows as a card; the answer resumes the paused run.
                    approval: {
                        title: 'Approve this change?',
                        approveLabel: 'Approve',
                        denyLabel: 'Decline',
                        detailsDisplay: 'collapsed',
                        formatDescription: ({ description }) => description,
                        onDecision: ({ approvalId }, decision) =>
                            post(decide, {
                                conversation_id:
                                    localStorage.getItem(conversationKey),
                                approval_id: approvalId,
                                decision,
                                agent: agent.key,
                                page: latest.current.page,
                            }),
                    },
                    onSSEEvent: (type, payload) => {
                        const id = (payload as { conversationId?: string })
                            ?.conversationId;

                        if (
                            (type === 'execution_start' ||
                                type === 'execution_complete') &&
                            id
                        ) {
                            localStorage.setItem(conversationKey, id);
                        }

                        if (type !== 'tool_complete') {
                            return;
                        }

                        const tool = payload as {
                            toolName?: string;
                            result?: { navigate?: string; done?: boolean };
                        };
                        const target = tool.result?.navigate;

                        // open_page: show the page beside the chat (same-site paths only).
                        if (
                            tool.toolName === 'open_page' &&
                            target?.startsWith('/') &&
                            !target.startsWith('//')
                        ) {
                            latest.current.onNavigate(target);
                        } else if (
                            agent.changes.includes(tool.toolName ?? '') &&
                            tool.result?.done
                        ) {
                            latest.current.onChanged();
                        }
                    },
                }) as PersonaController;
            },
        );

        return () => {
            cancelled = true;
            controller.current?.destroy();
            controller.current = null;
        };
    }, [host, stream, decide, conversationKey, transcriptKey, agent, panel]);

    return (
        <>
            <div className="flex h-16 shrink-0 items-center justify-between gap-2 border-b px-4">
                <div className="flex min-w-0 items-center gap-2 font-medium">
                    <Sparkles className="size-4 shrink-0 text-primary" />
                    {settings.props.agents.length > 1 ? (
                        <div className="relative min-w-0">
                            <select
                                aria-label="Choose an assistant"
                                value={agent.key}
                                onChange={(event) =>
                                    onAgent(event.target.value)
                                }
                                className="h-8 w-full cursor-pointer appearance-none truncate rounded-md bg-background pr-7 pl-2 font-medium hover:bg-accent hover:text-accent-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                            >
                                {settings.props.agents.map((option) => (
                                    <option key={option.key} value={option.key}>
                                        {option.name}
                                    </option>
                                ))}
                            </select>
                            <ChevronDown className="pointer-events-none absolute top-2 right-2 size-4 text-muted-foreground" />
                        </div>
                    ) : (
                        <span className="truncate">{agent.name}</span>
                    )}
                </div>
                <div className="flex shrink-0 items-center gap-1">
                    <button
                        type="button"
                        className="inline-flex h-8 items-center gap-1.5 rounded-md px-3 text-sm font-medium hover:bg-accent hover:text-accent-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                        onClick={() => {
                            localStorage.removeItem(conversationKey);
                            controller.current?.clearChat();
                        }}
                    >
                        <SquarePen className="size-4" />
                        New chat
                    </button>
                    <button
                        type="button"
                        aria-label="Close assistant"
                        className="inline-flex size-8 items-center justify-center rounded-md hover:bg-accent hover:text-accent-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                        onClick={onClose}
                    >
                        <X className="size-4" />
                    </button>
                </div>
            </div>
            {panel.notice ? (
                <p className="border-b px-4 py-2 text-xs text-muted-foreground">
                    {panel.notice}
                </p>
            ) : null}
            <div ref={setHost} className="min-h-0 flex-1" />
        </>
    );
}

/** The text of the last user message in Persona's request payload. */
function lastUserText(messages: PayloadMessage[]): string {
    const last = [...messages].reverse().find((m) => m.role === 'user');

    if (!last) {
        return '';
    }

    if (typeof last.content === 'string') {
        return last.content;
    }

    if (Array.isArray(last.content)) {
        return last.content
            .map((part: { type?: string; text?: string }) =>
                part?.type === 'text' ? (part.text ?? '') : '',
            )
            .join('');
    }

    return '';
}

function xsrfToken(): string {
    const match = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]*)/);

    return match ? decodeURIComponent(match[1]) : '';
}

/**
 * A JSON error (daily limit, validation) as the two SSE events Persona
 * shows as one error line.
 */
async function asStream(response: Response): Promise<Response> {
    // 409: the approval was already answered; Persona handles that code itself.
    if (response.ok || response.status === 409) {
        return response;
    }

    const body = await response.json().catch(() => ({}));
    const error = body?.message ?? 'The assistant is unavailable right now.';

    return new Response(
        `data: ${JSON.stringify({ type: 'execution_error', error })}\n\n` +
            `data: ${JSON.stringify({ type: 'execution_complete', kind: 'agent', success: false })}\n\n`,
        { headers: { 'Content-Type': 'text/event-stream' } },
    );
}

function post(url: string, body: unknown, signal?: AbortSignal | null) {
    return fetch(url, {
        method: 'POST',
        signal,
        credentials: 'same-origin',
        headers: {
            'Content-Type': 'application/json',
            Accept: 'text/event-stream',
            'X-Requested-With': 'XMLHttpRequest',
            'X-XSRF-TOKEN': xsrfToken(),
        },
        body: JSON.stringify(body),
    }).then(asStream);
}
