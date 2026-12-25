import { router, usePage } from '@inertiajs/react';
import { useCallback } from 'react';
import type { ReactNode } from 'react';
import { AssistantProvider } from './assistant';
import type { AssistantProps, AssistantUrls } from './types';

const NONE: AssistantProps = { enabled: false, scope: null, agents: [] };

/**
 * AssistantProvider for Inertia apps: reads the shared `assistant` prop,
 * sends the Inertia page component as the page name, follows open_page with
 * router.visit() and reloads the page's props after a change.
 */
export function InertiaAssistantProvider({
    urls,
    children,
}: {
    urls: AssistantUrls;
    children: ReactNode;
}) {
    const page = usePage();
    const props =
        (page.props as { assistant?: AssistantProps }).assistant ?? NONE;

    const onNavigate = useCallback((path: string) => router.visit(path), []);
    const onChanged = useCallback(() => router.reload(), []);

    return (
        <AssistantProvider
            props={props}
            urls={urls}
            page={page.component}
            onNavigate={onNavigate}
            onChanged={onChanged}
        >
            {children}
        </AssistantProvider>
    );
}
