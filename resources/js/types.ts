/** The `assistant` page prop: DetermlyAssistant::props() in PHP. */
export type AssistantProps = {
    enabled: boolean;
    /** The scope's key; conversations and transcripts are kept per scope. */
    scope: string | null;
    /** The key of the agent for this page. Default: the first agent. */
    current?: string | null;
    agents: AssistantAgentProps[];
};

export type AssistantAgentProps = {
    key: string;
    name: string;
    panel: {
        title?: string;
        subtitle?: string;
        placeholder?: string;
        notice?: string;
        starters?: string[];
    };
    /** Tool name => the title of its row in the chat. */
    tools: Record<string, string>;
    /** Tools that change data: the page reloads after one runs. */
    changes: string[];
};

export type AssistantUrls = {
    /** POST assistant/stream in the current scope. */
    stream: string;
    /** POST assistant/approvals in the current scope. */
    decide: string;
};
