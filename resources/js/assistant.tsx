import { Sparkles, SquarePen, X } from 'lucide-react';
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
    /** The agent in the panel. */
    agent: AssistantAgentProps | null;
    selectAgent: (key: string) => void;
    settings: AssistantSettings | null;
    activity: Activity;
};

/** What the chat is doing, so a page change doesn't cut off an answer. */
type Activity = { answering: boolean; openedPage: boolean };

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
    agent: null,
    selectAgent: () => {},
    settings: null,
    activity: { answering: false, openedPage: false },
});

/**
 * Holds whether the chat column is open. Put it in the app's persistent
 * layout so the chat stays open (and keeps streaming) across page visits.
 *
 * The panel shows the page's own agent (`props.current`), or the one the
 * user picked until they reach a page with another agent. An agent that is
 * answering, or that opened the page itself, stays.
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

    const activity = useRef<Activity>({ answering: false, openedPage: false });
    const current = props?.current ?? props?.agents[0]?.key ?? null;
    const lastCurrent = useRef(current);
    const [selected, selectAgent] = useState(current);

    // `props` is new on every page visit.
    useEffect(() => {
        const { answering, openedPage } = activity.current;
        activity.current.openedPage = false;

        if (current === lastCurrent.current) {
            return;
        }

        lastCurrent.current = current;

        if (!answering && !openedPage) {
            selectAgent(current);
        }
    }, [props, current]);

    const agent = useStable(
        props?.agents.find(({ key }) => key === selected) ??
            props?.agents.find(({ key }) => key === current) ??
            props?.agents[0] ??
            null,
    );

    const value = useMemo(
        () => ({
            available,
            open: available && open,
            setOpen,
            agent,
            selectAgent,
            settings: { props, urls, page, onNavigate, onChanged },
            activity: activity.current,
        }),
        [
            available,
            open,
            setOpen,
            agent,
            props,
            urls,
            page,
            onNavigate,
            onChanged,
        ],
    );

    return (
        <AssistantContext.Provider value={value}>
            {children}
        </AssistantContext.Provider>
    );
}

/**
 * The panel's state, for buttons of your own. `selectAgent('media')` shows
 * that agent, if this user may use it.
 */
export function useAssistant(): Pick<
    AssistantState,
    'available' | 'open' | 'setOpen' | 'agent' | 'selectAgent'
> {
    const { available, open, setOpen, agent, selectAgent } =
        useContext(AssistantContext);

    return { available, open, setOpen, agent, selectAgent };
}

/**
 * The same object for as long as its content is the same. Page props are
 * parsed again on every visit, and a new agent object restarts the chat.
 */
function useStable<T>(value: T): T {
    const json = JSON.stringify(value);

    // eslint-disable-next-line react-hooks/exhaustive-deps
    return useMemo(() => value, [json]);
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

/**
 * The chat column, docked to the right of the page so maps and tables stay
 * in view (the page narrows). On small screens it covers the page instead.
 * Put it beside the page content, inside a flex row.
 */
export function AssistantDock() {
    const { open, setOpen, agent, selectAgent, settings, activity } =
        useContext(AssistantContext);

    if (!open || !settings || !agent) {
        return null;
    }

    return (
        <aside
            aria-label={agent.name}
            className="fixed inset-0 z-40 flex flex-col bg-background md:sticky md:top-0 md:z-auto md:h-svh md:w-[400px] md:shrink-0 md:border-l"
        >
            <AssistantChat
                key={`${settings.props.scope}:${agent.key}`}
                agent={agent}
                settings={settings}
                activity={activity}
                onSelect={selectAgent}
                onClose={() => setOpen(false)}
            />
        </aside>
    );
}

function AssistantChat({
    agent,
    settings,
    activity,
    onSelect,
    onClose,
}: {
    agent: AssistantAgentProps;
    settings: AssistantSettings;
    activity: Activity;
    onSelect: (key: string) => void;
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

        const ask = (
            url: string,
            body: unknown,
            signal?: AbortSignal | null,
        ) => {
            activity.answering = true;
            signal?.addEventListener('abort', () => {
                activity.answering = false;
            });

            return post(url, body, signal).then(
                (response) => {
                    // Errors come back as a stream too; 409 doesn't.
                    if (!response.ok) {
                        activity.answering = false;
                    }

                    return response;
                },
                (error) => {
                    activity.answering = false;

                    throw error;
                },
            );
        };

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
                        inputPlaceholder:
                            panel.placeholder ?? 'Ask a question…',
                    },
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

                        return ask(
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
                            ask(decide, {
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

                        if (type === 'execution_complete') {
                            activity.answering = false;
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
                            activity.openedPage = true;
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
            activity.answering = false;
            controller.current?.destroy();
            controller.current = null;
        };
    }, [
        host,
        stream,
        decide,
        conversationKey,
        transcriptKey,
        agent,
        panel,
        activity,
    ]);

    return (
        <>
            <div className="flex h-16 shrink-0 items-center justify-between gap-2 border-b px-4">
                <div className="flex min-w-0 items-center gap-2 font-medium">
                    <Sparkles className="size-4 shrink-0 text-primary" />
                    {settings.props.agents.length > 1 ? (
                        <select
                            aria-label="Assistant"
                            className="min-w-0 truncate rounded-md bg-transparent py-1 pr-1 text-foreground hover:bg-accent focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                            value={agent.key}
                            onChange={(event) => onSelect(event.target.value)}
                        >
                            {settings.props.agents.map(({ key, name }) => (
                                <option
                                    key={key}
                                    value={key}
                                    className="bg-background text-foreground"
                                >
                                    {name}
                                </option>
                            ))}
                        </select>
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
