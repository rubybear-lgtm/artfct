import { Link } from '@inertiajs/react';
import { useEffect } from 'react';
import type { ComponentType } from 'react';

import { BreakFigure, LoopFigure } from '@/components/contradicting-figures';
import {
    PluginHandoffFigure,
    PluginMcpLibrarianFigure,
    PstackPipelineFigure,
    PstackPyramidFigure,
} from '@/components/launch-figures';
import { SitePage } from '@/components/site-chrome';
import { bindContentCtaTracking } from '@/lib/analytics';
import { formatCalendarDay } from '@/lib/local-date';
import { blog, docs } from '@/routes';
import blogRoutes from '@/routes/blog';
import connectRoutes from '@/routes/connect';

/** The closed set the renderer emits; a name outside it is a server bug. */
const FIGURES: Record<string, ComponentType> = {
    break: BreakFigure,
    loop: LoopFigure,
    'plugin-handoff': PluginHandoffFigure,
    'plugin-mcp-librarian': PluginMcpLibrarianFigure,
    'pstack-pyramid': PstackPyramidFigure,
    'pstack-pipeline': PstackPipelineFigure,
};

type Block = { type: 'html'; html: string } | { type: 'figure'; name: string };

interface RelatedPost {
    slug: string;
    title: string;
    description: string;
    date: string;
    tag: string;
}

interface BlogShowProps {
    post: {
        slug: string;
        title: string;
        description: string;
        date: string;
        updated?: string | null;
        tag: string;
        blocks: Block[];
    };
    relatedPosts?: RelatedPost[];
}

/**
 * The article body arrives as ordered blocks rather than one HTML string,
 * because a figure is a React component and cannot be mounted inside
 * server-rendered markup.
 */
function ArticleBody({ blocks, slug }: { blocks: Block[]; slug: string }) {
    return (
        <>
            {blocks.map((block, index) => {
                if (block.type === 'figure') {
                    const Figure = FIGURES[block.name];

                    if (!Figure) {
                        throw new Error(
                            `Unknown figure block "${block.name}" in post "${slug}".`,
                        );
                    }

                    return <Figure key={index} />;
                }

                return (
                    <div
                        key={index}
                        dangerouslySetInnerHTML={{ __html: block.html }}
                    />
                );
            })}
        </>
    );
}

export default function BlogShow({ post, relatedPosts = [] }: BlogShowProps) {
    useEffect(() => {
        return bindContentCtaTracking();
    }, []);

    return (
        <SitePage active="blog">
            <main className="mx-auto max-w-[680px] px-5 py-14">
                <Link
                    href={blog.url()}
                    className="group inline-flex gap-2 text-sm font-semibold text-muted-foreground transition-colors hover:text-primary"
                >
                    <span
                        aria-hidden="true"
                        className="transition-transform group-hover:-translate-x-1"
                    >
                        ←
                    </span>
                    All posts
                </Link>

                <article className="mt-10">
                    <header className="border-b border-border pb-10">
                        <p className="mb-4 flex flex-wrap items-center gap-3 text-xs">
                            <time
                                dateTime={post.date}
                                className="font-semibold tracking-[0.08em] text-[var(--ink-quiet)] uppercase"
                            >
                                {formatCalendarDay(post.date, 'en-GB', {
                                    day: 'numeric',
                                    month: 'long',
                                    year: 'numeric',
                                })}
                            </time>
                            {post.updated && (
                                <time
                                    dateTime={post.updated}
                                    className="font-semibold tracking-[0.08em] text-[var(--ink-quiet)] uppercase"
                                >
                                    Last updated{' '}
                                    {formatCalendarDay(post.updated, 'en-GB', {
                                        day: 'numeric',
                                        month: 'long',
                                        year: 'numeric',
                                    })}
                                </time>
                            )}
                            <span className="rounded-[5px] bg-primary/10 px-2 py-0.5 font-semibold text-primary">
                                {post.tag}
                            </span>
                        </p>
                        <h1 className="break-words">{post.title}</h1>
                        <p className="mt-5 text-lg leading-relaxed text-muted-foreground">
                            {post.description}
                        </p>
                    </header>

                    <div className="min-w-0 pt-10 break-words">
                        <ArticleBody blocks={post.blocks} slug={post.slug} />
                    </div>
                </article>

                {relatedPosts.length > 0 && (
                    <nav
                        aria-label="Related posts"
                        className="mt-16 border-t border-border pt-10"
                    >
                        <h2 className="font-serif text-2xl font-normal">
                            Related reading
                        </h2>
                        <ul className="mt-5 grid gap-4">
                            {relatedPosts.map((related) => (
                                <li
                                    key={related.slug}
                                    className="rounded-xl border border-border bg-paper p-4 transition-colors hover:border-primary/40"
                                >
                                    <Link
                                        href={blogRoutes.show(related.slug).url}
                                        className="group block"
                                    >
                                        <span className="font-semibold text-foreground transition-colors group-hover:text-primary">
                                            {related.title}
                                        </span>
                                        <p className="mt-1 text-sm text-muted-foreground">
                                            {related.description}
                                        </p>
                                    </Link>
                                </li>
                            ))}
                        </ul>
                    </nav>
                )}

                <div className="mt-12 flex flex-wrap items-center justify-between gap-4 border-t border-border pt-8 text-sm font-semibold">
                    <Link
                        href={blog.url()}
                        className="group inline-flex gap-2 text-primary"
                    >
                        <span
                            aria-hidden="true"
                            className="transition-transform group-hover:-translate-x-1"
                        >
                            ←
                        </span>
                        All posts
                    </Link>
                    <div className="flex flex-wrap gap-5">
                        <Link
                            href={connectRoutes.index().url}
                            className="text-muted-foreground transition-colors hover:text-primary"
                        >
                            Connect your AI tools
                        </Link>
                        <Link
                            href={docs.url()}
                            className="text-muted-foreground transition-colors hover:text-primary"
                        >
                            Documentation
                        </Link>
                    </div>
                </div>
            </main>
        </SitePage>
    );
}
