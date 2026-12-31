import { Head, Link } from '@inertiajs/react';

import { CodeBlock } from '@/components/code-block';
import { AgentTile } from '@/components/connect/agent-tile';
import { CopyPrompt } from '@/components/connect/copy-prompt';
import { AGENT_GROUPS, agentName } from '@/components/connect/types';
import type { AgentCard } from '@/components/connect/types';
import { SitePage } from '@/components/site-chrome';
import blogRoutes from '@/routes/blog';
import connectRoutes from '@/routes/connect';

const PSTACK_GUIDES = [
    {
        slug: 'artfct-pstack',
        title: 'artfct-pstack: pstack proof your whole team can see',
        summary:
            'Publish pstack decision logs, feature maps and browser proof to your team’s Artfct library.',
    },
    {
        slug: 'pstack-without-cursor',
        title: 'Using pstack without Cursor: Claude Code and ports',
        summary:
            'Where official pstack runs, what gets skipped outside Cursor, and the community ports for Codex and OMP.',
    },
    {
        slug: 'where-pstack-artifacts-live',
        title: 'pstack verification skills: where the proof lives',
        summary:
            'Where pstack writes decision logs, verification skills and captures—and how teammates’ agents find them.',
    },
] as const;

interface ConnectIndexProps {
    meta: { title: string; description: string };
    guides: AgentCard[];
    prompt: string;
    pluginRepoUrl: string;
}

/**
 * The agent setup hub (RUB-502): one prompt for any agent first, then every
 * guide grouped by where the agent runs. Groups are headings rather than
 * filter chips, so the page reads in one pass and each group is a real
 * section for search engines.
 */
export default function ConnectIndex({
    meta,
    guides,
    prompt,
    pluginRepoUrl,
}: ConnectIndexProps) {
    const groups = AGENT_GROUPS.map((group) => ({
        ...group,
        guides: guides.filter((guide) => guide.kind === group.kind),
    })).filter((group) => group.guides.length > 0);

    return (
        <SitePage active="connect">
            <Head title={meta.title}>
                <meta
                    head-key="description"
                    name="description"
                    content={meta.description}
                />
            </Head>

            <main className="mx-auto max-w-[1120px] px-5 pb-20">
                <header className="grid justify-items-center gap-3.5 pt-[72px] pb-10 text-center">
                    <p className="text-xs font-bold tracking-[0.14em] text-primary uppercase">
                        Agent setup
                    </p>
                    <h1 className="font-serif text-[clamp(42px,6.4vw,72px)] leading-none font-normal tracking-[-0.02em] text-balance">
                        Every agent, one workspace
                    </h1>
                    <p className="max-w-[34em] text-lg text-balance text-muted-foreground">
                        Install the Artfct plugin in each AI tool your team
                        uses, all on the same workspace. Then what one agent
                        publishes, the others can find.
                    </p>
                    <div className="mt-5 w-full sm:w-auto">
                        <CopyPrompt prompt={prompt} />
                    </div>
                </header>

                <nav
                    aria-label="Jump to"
                    className="flex flex-wrap justify-center gap-x-6 gap-y-1.5 border-y border-border py-3.5 text-[14.5px]"
                >
                    {groups.map((group) => (
                        <a
                            key={group.kind}
                            href={`#${group.kind}`}
                            className="text-muted-foreground hover:text-foreground"
                        >
                            {group.title}
                        </a>
                    ))}
                </nav>

                {groups.map((group) => (
                    <section
                        key={group.kind}
                        id={group.kind}
                        aria-labelledby={`${group.kind}-title`}
                        className="grid scroll-mt-24 gap-4 pt-14 lg:grid-cols-[240px_minmax(0,1fr)] lg:gap-8"
                    >
                        <div>
                            <h2
                                id={`${group.kind}-title`}
                                className="font-serif text-[28px] leading-tight font-normal"
                            >
                                {group.title}
                            </h2>
                            <p className="mt-2 text-[14.5px] text-muted-foreground">
                                {group.note}
                            </p>
                        </div>
                        <ul className="grid border-t border-border sm:grid-cols-2">
                            {group.guides.map((guide) => (
                                <li
                                    key={guide.id}
                                    className="border-b border-border sm:odd:pr-7 sm:even:border-l sm:even:pl-7"
                                >
                                    <Link
                                        href={connectRoutes.show(guide.id).url}
                                        className="group grid grid-cols-[48px_minmax(0,1fr)_auto] items-start gap-x-4 gap-y-1 py-5"
                                    >
                                        <AgentTile
                                            icon={guide.icon}
                                            label={guide.label}
                                            className="row-span-2"
                                        />
                                        <span className="font-serif text-[21px] leading-tight transition-colors group-hover:text-primary">
                                            {agentName(guide.label)}
                                            {guide.maker && (
                                                <small className="ml-2 align-[2px] font-sans text-[11.5px] font-medium tracking-[0.1em] text-muted-foreground uppercase">
                                                    {guide.maker}
                                                </small>
                                            )}
                                        </span>
                                        <span
                                            aria-hidden="true"
                                            className="text-muted-foreground transition-transform group-hover:translate-x-1 group-hover:text-primary"
                                        >
                                            →
                                        </span>
                                        <span className="col-start-2 text-[15px] text-muted-foreground">
                                            {guide.summary}
                                        </span>
                                        <span className="col-start-2 mt-2 text-[13px] font-semibold text-primary">
                                            {guide.method}
                                        </span>
                                    </Link>
                                </li>
                            ))}
                        </ul>
                    </section>
                ))}

                <section className="mt-16 grid grid-cols-1 items-center gap-7 rounded-[14px] border border-border bg-paper p-7 lg:grid-cols-[minmax(0,1fr)_minmax(0,1.3fr)]">
                    <div>
                        <h2 className="font-serif text-[26px] leading-tight font-normal">
                            Agent not listed?
                        </h2>
                        <p className="mt-1.5 text-muted-foreground">
                            If it installs{' '}
                            <a
                                href="https://agent-plugins.org/compatible-clients"
                                target="_blank"
                                rel="noreferrer"
                                className="text-primary underline-offset-4 hover:underline"
                            >
                                Agent Plugins
                            </a>
                            , add the Artfct plugin from this repository with
                            its own plugin install. One install brings the
                            skills and the connection.
                        </p>
                    </div>
                    <CodeBlock code={pluginRepoUrl} />
                </section>
                <section
                    aria-labelledby="pstack-workflows-title"
                    className="mt-16 border-t border-border pt-12"
                >
                    <h2
                        id="pstack-workflows-title"
                        className="font-serif text-[28px] leading-tight font-normal"
                    >
                        Verification workflows with pstack
                    </h2>
                    <p className="mt-2 max-w-[46em] text-[15px] text-muted-foreground">
                        Using pstack to verify agent work? Publish each run’s
                        decision log, feature maps and browser proof to your
                        team’s Artfct library.
                    </p>
                    <ul className="mt-6 grid gap-4 md:grid-cols-3">
                        {PSTACK_GUIDES.map((post) => (
                            <li
                                key={post.slug}
                                className="rounded-xl border border-border bg-paper p-5 transition-colors hover:border-primary/40"
                            >
                                <Link
                                    href={blogRoutes.show(post.slug).url}
                                    className="group block"
                                >
                                    <span className="font-serif text-[19px] leading-snug text-foreground transition-colors group-hover:text-primary">
                                        {post.title}
                                    </span>
                                    <p className="mt-2 text-sm text-muted-foreground">
                                        {post.summary}
                                    </p>
                                </Link>
                            </li>
                        ))}
                    </ul>
                </section>

                <section
                    aria-labelledby="connect-guides-title"
                    className="mt-12 border-t border-border pt-8"
                >
                    <h2
                        id="connect-guides-title"
                        className="font-serif text-[22px] leading-tight font-normal"
                    >
                        Further reading
                    </h2>
                    <ul className="mt-3 flex flex-wrap gap-x-6 gap-y-2 text-[15px]">
                        <li>
                            <Link
                                href={blogRoutes.show('artfct-plugin-v1-5').url}
                                className="font-semibold text-primary underline-offset-4 hover:underline"
                            >
                                The Artfct plugin: when your AI tools share work
                            </Link>
                        </li>
                        <li>
                            <Link
                                href={
                                    blogRoutes.show('what-is-an-ai-artifact')
                                        .url
                                }
                                className="font-semibold text-primary underline-offset-4 hover:underline"
                            >
                                What is an AI artifact?
                            </Link>
                        </li>
                        <li>
                            <Link
                                href={
                                    blogRoutes.show('ai-artifact-management')
                                        .url
                                }
                                className="font-semibold text-primary underline-offset-4 hover:underline"
                            >
                                AI artifact management
                            </Link>
                        </li>
                        <li>
                            <Link
                                href={
                                    blogRoutes.show(
                                        'share-claude-code-codex-output-with-team',
                                    ).url
                                }
                                className="font-semibold text-primary underline-offset-4 hover:underline"
                            >
                                Share Claude Code or Codex output with your team
                            </Link>
                        </li>
                        <li>
                            <Link
                                href={
                                    blogRoutes.show(
                                        'share-github-copilot-output-with-team',
                                    ).url
                                }
                                className="font-semibold text-primary underline-offset-4 hover:underline"
                            >
                                Share GitHub Copilot output with your team
                            </Link>
                        </li>
                    </ul>
                </section>
            </main>
        </SitePage>
    );
}
