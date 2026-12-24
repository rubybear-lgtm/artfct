import { Link } from '@inertiajs/react';
import type { CSSProperties } from 'react';
import { useEffect, useRef, useState } from 'react';

import { AiToolIcon } from '@/components/ai-tool-icon';
import { CopyPrompt } from '@/components/connect/copy-prompt';
import Copyright from '@/components/copyright';
import { ToolOrbit, Problem, ClosingTitle } from '@/components/home/campaign';
import { Scene, progress, beat } from '@/components/home/scene';
import { ArtifactsDemo, PluginDemo } from '@/components/home/showcase';
import { StorySteps, StoryStage } from '@/components/home/story';
import { ThemeSwitch } from '@/components/home/theme-switch';
import { useAccountNav } from '@/components/site-chrome';
import { Button } from '@/components/ui/button';
import { backgroundPair } from '@/lib/backgrounds';
import { blog, docs, home, login, privacy, support, terms } from '@/routes';
import blogRoutes from '@/routes/blog';
import connectRoutes from '@/routes/connect';

const workflows = [
    {
        role: 'Product',
        change: 'The launch moves from June to May. Engineering updates the release plan.',
        frame: backgroundPair('light-05-dunes', 'dark-04-moon-dunes'),
        author: 'Product manager',
        writer: 'claude',
        reader: 'Engineer',
        tool: 'chatgpt',
        title: 'Q3 product brief',
        label: 'Launch date',
        before: 'June',
        after: 'May',
        ask: 'Plan the launch from the latest brief.',
        action: 'Release scheduled for',
        suffix: '.',
    },
    {
        role: 'Analysis',
        change: 'Annual plans take the lead. Marketing changes the renewal email.',
        frame: backgroundPair('light-02-beach', 'dark-05-black-sand'),
        author: 'Analyst',
        writer: 'chatgpt',
        reader: 'Marketer',
        tool: 'claude',
        title: 'Renewals by plan',
        label: 'Top plan',
        before: 'Monthly',
        after: 'Annual',
        ask: 'Draft a renewal email for our most popular plan.',
        action: 'Feature the',
        suffix: ' plan.',
    },
    {
        role: 'Design',
        change: 'Design changes the headline. Engineering uses the new copy.',
        frame: backgroundPair('light-06-lake', 'dark-10-fjord'),
        author: 'Designer',
        writer: 'claude',
        reader: 'Engineer',
        tool: 'cursor',
        title: 'Launch page mockup',
        label: 'Headline',
        before: 'Coming soon',
        after: 'Launch week is here',
        ask: 'Build the page from the latest mockup.',
        action: 'New headline:',
        suffix: '.',
    },
    {
        role: 'Marketing',
        change: 'The campaign gets a new subject line. The email draft follows.',
        frame: backgroundPair('light-10-ridges', 'dark-07-valley'),
        author: 'Campaign lead',
        writer: 'claude',
        reader: 'Marketer',
        tool: 'cursor',
        title: 'Spring campaign copy',
        label: 'Subject line',
        before: 'Spring is here',
        after: 'Fresh starts, one page at a time',
        ask: 'Draft the spring campaign email.',
        action: 'Email subject:',
        suffix: '.',
    },
    {
        role: 'Operations',
        change: 'A manager now signs off before procurement sends the contract.',
        frame: backgroundPair('light-01-meadow', 'dark-02-pines'),
        author: 'Operations lead',
        writer: 'chatgpt',
        reader: 'Procurement lead',
        tool: 'claude',
        title: 'Vendor onboarding steps',
        label: 'Step 3',
        before: 'Send contract',
        after: 'Manager approval',
        ask: 'What comes after checking the paperwork?',
        action: 'Next step:',
        suffix: '.',
    },
] as const;

function WorkflowScene({
    current,
    t,
}: {
    current: (typeof workflows)[number];
    t: number;
}) {
    const edit = progress(t, 0, beat);
    const shared = progress(t, beat, beat);
    const retrieve = progress(t, 1.8 * beat, 1.3 * beat);
    const apply = progress(t, 3 * beat, beat);

    return (
        <div
            className="workflow-stage"
            style={
                {
                    '--light': `url(${current.frame.light})`,
                    '--dark': `url(${current.frame.dark})`,
                    '--transfer': retrieve,
                } as CSSProperties
            }
        >
            <div
                className="workflow-window"
                style={{
                    transform: `translateY(${-8 * Math.sin(Math.PI * edit)}px)`,
                }}
            >
                <b>
                    <AiToolIcon tool={current.writer} size={23} />
                    {current.author}
                </b>
                <h3>{current.title}</h3>
                <p>
                    {current.label}{' '}
                    <del
                        style={{
                            textDecorationColor: `color-mix(in srgb, var(--ox) ${edit * 100}%, transparent)`,
                        }}
                    >
                        {current.before}
                    </del>{' '}
                    <strong style={{ opacity: edit }}>{current.after}</strong>
                </p>
                <small style={{ opacity: shared }}>✓ Shared in Artfct</small>
            </div>
            <div className="transfer" aria-hidden="true" />
            <div
                className="workflow-window"
                style={{
                    transform: `translateY(${-8 * Math.sin(Math.PI * apply)}px)`,
                }}
            >
                <b>
                    <AiToolIcon tool={current.tool} size={23} />
                    {current.reader}
                </b>
                <p className="question">{current.ask}</p>
                <small style={{ opacity: retrieve }}>
                    ✓ From {current.title}
                </small>
                <p
                    className="workflow-result"
                    style={{
                        opacity: apply,
                        transform: `translateY(${(1 - apply) * 8}px)`,
                    }}
                >
                    {current.action} <strong>{current.after}</strong>
                    {current.suffix}
                </p>
            </div>
        </div>
    );
}

function Workflows() {
    const [selected, select] = useState(0);
    const tabs = useRef<HTMLDivElement>(null);
    const current = workflows[selected];

    return (
        <div className="sticky-track">
            <section className="use pad rule" id="use">
                <h2>How teams use Artfct</h2>
                <div
                    role="tablist"
                    ref={tabs}
                    aria-label="Team workflows"
                    onKeyDown={(event) => {
                        const count = workflows.length;
                        const destinations: Record<string, number> = {
                            ArrowLeft: (selected + count - 1) % count,
                            ArrowRight: (selected + 1) % count,
                            Home: 0,
                            End: count - 1,
                        };
                        const index = destinations[event.key];

                        if (index === undefined) {
                            return;
                        }

                        event.preventDefault();
                        tabs.current
                            ?.querySelectorAll('button')
                            [index]?.focus();
                    }}
                >
                    {workflows.map(({ role }, index) => (
                        <button
                            type="button"
                            key={role}
                            role="tab"
                            aria-selected={selected === index}
                            tabIndex={selected === index ? 0 : -1}
                            id={'tab-' + role}
                            aria-controls={'panel-' + role}
                            onFocus={() => select(index)}
                            onClick={() => select(index)}
                        >
                            {role}
                        </button>
                    ))}
                </div>
                <p className="workflow-change">{current.change}</p>
                {workflows.map(({ role }, index) => (
                    <div
                        key={role}
                        role="tabpanel"
                        aria-labelledby={'tab-' + role}
                        id={'panel-' + role}
                        tabIndex={0}
                        hidden={index !== selected}
                    >
                        {index === selected && (
                            <Scene
                                name={role + ' workflow'}
                                duration={6 * beat}
                            >
                                {(t) => (
                                    <WorkflowScene current={current} t={t} />
                                )}
                            </Scene>
                        )}
                    </div>
                ))}
            </section>
        </div>
    );
}

type ConnectGuide = { id: string; label: string };

type LatestPost = { slug: string; title: string };

type LandingProps = {
    answers: Record<string, { question: string; answer: string }>;
    agentSetupPrompt: string;
    connectGuides: ConnectGuide[];
    latestPosts: LatestPost[];
    freePlanSummary: string;
};

/* Questions agent-native teams search for (RUB-494), each with the posts
   that answer it. */
const GUIDES: {
    title: string;
    text: string;
    posts: { label: string; slug: string }[];
}[] = [
    {
        title: 'Share context between Claude Code and Cursor',
        text: 'Connect both to the same Artfct team. Each one publishes there and searches what the other published.',
        posts: [
            {
                label: 'Stop them contradicting each other',
                slug: 'stop-ai-tools-contradicting-each-other',
            },
        ],
    },
    {
        title: 'Let ChatGPT read what you made in Claude',
        text: 'Connect both to your Artfct team. Share from Claude, and ChatGPT can search for it there.',
        posts: [],
    },
    {
        title: 'Search your team’s AI artifacts, with sources',
        text: 'Any connected agent can search your artifacts, read the right part and link back to where it came from.',
        posts: [
            {
                label: 'Finding what your AI already made',
                slug: 'finding-what-your-ai-already-made',
            },
            {
                label: 'What is an AI artifact?',
                slug: 'what-is-an-ai-artifact',
            },
        ],
    },
];

function PricingSection({
    accountLabel,
    accountUrl,
    signUpUrl,
    freePlanSummary,
}: {
    accountLabel: string;
    accountUrl: string;
    signUpUrl: string;
    freePlanSummary: string;
}) {
    const [yearly, setYearly] = useState(false);

    return (
        <section className="plansec pad rule" id="plans">
            <div className="eyebrow">Pricing</div>
            <h2>Start free. Add Pro or Team when you’re ready.</h2>
            <div
                className="billing-toggle"
                role="group"
                aria-label="Billing period"
            >
                <button
                    type="button"
                    className={!yearly ? 'on' : ''}
                    aria-pressed={!yearly}
                    onClick={() => setYearly(false)}
                >
                    Monthly
                </button>
                <button
                    type="button"
                    className={yearly ? 'on' : ''}
                    aria-pressed={yearly}
                    onClick={() => setYearly(true)}
                >
                    Yearly
                    <span className="save">2 months free</span>
                </button>
            </div>
            <div className="plans">
                <div className="plan">
                    <div className="nm">Free</div>
                    <div className="price">$0</div>
                    <div className="for">
                        One person with your own AI tools. A good way to try it.
                    </div>
                    <ul>
                        <li>Connect your AI tools</li>
                        <li>Publish what they make: {freePlanSummary}</li>
                    </ul>
                    <Button asChild className="btn btn-ghost">
                        <Link href={signUpUrl} data-testid="landing-free-plan">
                            Use Free
                        </Link>
                    </Button>
                </div>
                <div className="plan">
                    <div className="nm">Pro</div>
                    <div className="price">
                        {yearly ? '$50/year' : '$5/month'}
                    </div>
                    <p className="fine">
                        {yearly
                            ? 'or $5/month, billed monthly'
                            : 'or $50/year (2 months free)'}
                    </p>
                    <div className="for">
                        One person. Everything in Team except human teammates.
                    </div>
                    <ul>
                        <li>Search by describing what you need</li>
                        <li>Your own web address for your knowledge base</li>
                        <li>AI bot teammates</li>
                        <li>Connect your AI tools with sources</li>
                    </ul>
                    <p className="fine">
                        Free for 90 days, no card needed. After that, keep using
                        Free or upgrade.
                    </p>
                    <Button asChild className="btn btn-ghost">
                        <Link href={accountUrl}>Try Pro free for 90 days</Link>
                    </Button>
                </div>
                <div className="plan hl">
                    <div className="nm">Team</div>
                    <div className="price">
                        {yearly
                            ? '$490/year for up to 10 people, bots free'
                            : '$49/month for up to 10 people, bots free'}
                    </div>
                    <p className="fine">
                        {yearly
                            ? 'or $49/month, billed monthly'
                            : 'or $490/year (2 months free)'}
                    </p>
                    <div className="for">
                        Everything your team’s AI makes, shared and searchable.
                    </div>
                    <ul>
                        <li>
                            Every AI tool on your team can use what’s shared,
                            with sources
                        </li>
                        <li>AI bot teammates</li>
                        <li>Share from your AI tool to your team</li>
                        <li>
                            Search by describing what you need, in plain words
                        </li>
                        <li>
                            Your company’s own web address for your knowledge
                            base
                        </li>
                    </ul>
                    <p className="fine">
                        Free for 90 days, no card needed. After that, keep using
                        Free or upgrade.
                    </p>
                    <Button asChild className="btn btn-primary">
                        <Link
                            href={accountUrl}
                            data-testid="landing-pricing-cta"
                        >
                            {accountLabel}
                        </Link>
                    </Button>
                </div>
                <div className="plan">
                    <div className="nm">Business</div>
                    <div className="price">Contact us</div>
                    <div className="for">
                        For teams over 10 people, with security and compliance
                        needs.
                    </div>
                    <ul>
                        <li>More than 10 people</li>
                        <li>Single sign-on with your company login</li>
                        <li>A full record of who did what</li>
                    </ul>
                    <Button asChild className="btn btn-ghost">
                        <a href="mailto:support@artfct.dev">Contact us</a>
                    </Button>
                </div>
            </div>
        </section>
    );
}

export default function Landing({
    answers,
    agentSetupPrompt,
    connectGuides,
    latestPosts,
    freePlanSummary,
}: LandingProps) {
    const navMenu = useRef<HTMLDetailsElement>(null);
    const { isAuthenticated, accountLabel, accountUrl } = useAccountNav();
    const signUpUrl = isAuthenticated
        ? accountUrl
        : login.url({ query: { screen_hint: 'sign-up' } });

    // Keep :root.landing-page in sync on client navigations (RUB-476). Blade
    // only sets it on the first server render of this component.
    useEffect(() => {
        document.documentElement.classList.add('landing-page');

        return () => {
            document.documentElement.classList.remove('landing-page');
        };
    }, []);

    return (
        <div className="landing">
            <div className="frame">
                <nav className="pad">
                    <Link href={home.url()} className="logo">
                        Artfct
                    </Link>
                    <div className="navlinks">
                        <a href="#how">How it works</a>
                        <a href="#use">Use cases</a>
                        <a href="#plans">Pricing</a>
                        <Link href={connectRoutes.index().url}>Connect</Link>
                        <Link href={docs.url()}>Docs</Link>
                        <Link href={blog.url()}>Blog</Link>
                    </div>
                    <details ref={navMenu} className="navmenu">
                        <summary>Menu</summary>
                        <div
                            className="navmenu-links"
                            onClick={() => {
                                if (navMenu.current) {
                                    navMenu.current.open = false;
                                }
                            }}
                        >
                            <a href="#how">How it works</a>
                            <a href="#use">Use cases</a>
                            <a href="#plans">Pricing</a>
                            <Link href={connectRoutes.index().url}>
                                Connect
                            </Link>
                            <Link href={docs.url()}>Docs</Link>
                            <Link href={blog.url()}>Blog</Link>
                        </div>
                    </details>
                    <div className="navright" data-testid="landing-account">
                        <ThemeSwitch />
                        {!isAuthenticated && (
                            <Link
                                href={login.url()}
                                data-testid="landing-signin"
                            >
                                Sign in
                            </Link>
                        )}
                        <Button asChild className="btn btn-primary sm">
                            <Link
                                href={accountUrl}
                                data-testid="landing-account-cta"
                            >
                                {accountLabel}
                            </Link>
                        </Button>
                    </div>
                </nav>

                <main>
                    <div className="herosplit">
                        <header className="hero pad">
                            <div className="eyebrow">
                                Your agent makes it, Artfct keeps it
                            </div>
                            <h1 className="two">
                                Your team works together.{' '}
                                <span>Why don’t your AI tools?</span>
                            </h1>
                            <p className="lede">
                                A shared library for what your team’s AI tools
                                make: specs, reports, tables and mockups on one
                                versioned link. Teammates open it; connected
                                tools find and cite it.
                            </p>
                            <div className="cta">
                                <Button asChild className="btn btn-primary">
                                    <Link
                                        href={accountUrl}
                                        data-testid="landing-hero-cta"
                                    >
                                        {accountLabel}{' '}
                                        <span className="arrow">→</span>
                                    </Link>
                                </Button>
                                <a className="btn btn-ghost" href="#how">
                                    See how it works{' '}
                                    <span className="arrow">→</span>
                                </a>
                            </div>
                        </header>
                        <StoryStage />
                    </div>

                    <ToolOrbit />
                    <Problem />
                    <StorySteps />
                    <ArtifactsDemo />
                    <PluginDemo />
                    <Workflows />
                    <section className="control band rule" id="control">
                        <div>
                            <h2 className="two">
                                You control who can see your work.
                            </h2>
                            <p className="lede">
                                Your team can switch AI tools and keep its
                                knowledge base in Artfct.
                            </p>
                        </div>
                        <div className="r">
                            <ul>
                                <li>
                                    <svg viewBox="0 0 24 24" aria-hidden="true">
                                        <path d="M12 3l8 3v6c0 4.5-3.2 7.8-8 9-4.8-1.2-8-4.5-8-9V6z" />
                                    </svg>
                                    <div>
                                        <b>Sharing is your choice</b>
                                        <span>
                                            Nothing goes into the knowledge base
                                            unless someone shares it.
                                        </span>
                                    </div>
                                </li>
                                <li>
                                    <svg viewBox="0 0 24 24" aria-hidden="true">
                                        <circle cx="9" cy="8" r="3" />
                                        <path d="M3 20c0-3.3 2.7-6 6-6s6 2.7 6 6M16 11a3 3 0 100-6M21 20c0-2.5-1.5-4.6-3.6-5.5" />
                                    </svg>
                                    <div>
                                        <b>Admins manage access</b>
                                        <span>
                                            Team admins decide who is on the
                                            team.
                                        </span>
                                    </div>
                                </li>
                                <li>
                                    <svg viewBox="0 0 24 24" aria-hidden="true">
                                        <path d="M4 12h16M4 6h16M4 18h10" />
                                    </svg>
                                    <div>
                                        <b>Answers show their sources</b>
                                        <span>
                                            Team members with access can open
                                            the work an answer came from.
                                        </span>
                                    </div>
                                </li>
                            </ul>
                        </div>
                    </section>

                    <section
                        className="connect pad rule"
                        id="connect"
                        aria-labelledby="connect-title"
                    >
                        <h2 id="connect-title">Connect your agent</h2>
                        <p className="lede">
                            Paste one prompt into Claude Code, Codex, Cursor,
                            ChatGPT or any agent you use. It finds the steps for
                            that app, connects to your Artfct team and asks you
                            to approve the sign-in.
                        </p>
                        <div className="actions">
                            <CopyPrompt prompt={agentSetupPrompt} />
                            <Button asChild className="btn btn-ghost">
                                <Link href={connectRoutes.index().url}>
                                    Setup guides{' '}
                                    <span className="arrow">→</span>
                                </Link>
                            </Button>
                        </div>
                        <ol className="beats">
                            <li>
                                <b>Paste</b> into the agent you already use
                            </li>
                            <li>
                                <b>Approve</b> the sign-in in your browser
                            </li>
                            <li>
                                <b>Search</b> what every other agent made
                            </li>
                        </ol>
                    </section>

                    <PricingSection
                        accountLabel={accountLabel}
                        accountUrl={accountUrl}
                        signUpUrl={signUpUrl}
                        freePlanSummary={freePlanSummary}
                    />

                    <section className="close pad rule">
                        <ClosingTitle />
                        <p className="lede">
                            Sign up, connect your AI tools once, and share
                            what’s worth keeping.
                        </p>
                        <div className="cta">
                            <Button asChild className="btn btn-primary">
                                <Link
                                    href={accountUrl}
                                    data-testid="landing-closing-cta"
                                >
                                    {accountLabel}{' '}
                                    <span className="arrow">→</span>
                                </Link>
                            </Button>
                        </div>
                    </section>
                    <section
                        id="questions"
                        className="pad rule landing-questions"
                        aria-labelledby="questions-title"
                    >
                        <h2 id="questions-title">Questions about Artfct</h2>
                        <div>
                            {Object.entries(answers).map(
                                ([id, { question, answer }]) => (
                                    <article id={id} key={id}>
                                        <h3>{question}</h3>
                                        <p>{answer}</p>
                                    </article>
                                ),
                            )}
                            <p>
                                <Link href={connectRoutes.index().url}>
                                    Setup guides →
                                </Link>{' '}
                                <Link href={docs.url()}>Documentation →</Link>
                            </p>
                        </div>
                    </section>
                    <section className="guides pad rule" id="guides">
                        <div className="guide-list">
                            {GUIDES.map((guide) => (
                                <div key={guide.title} className="guide">
                                    <h2>{guide.title}</h2>
                                    <p>{guide.text}</p>
                                    {guide.posts.length > 0 && (
                                        <ul>
                                            {guide.posts.map((post) => (
                                                <li key={post.slug}>
                                                    <Link
                                                        href={
                                                            blogRoutes.show(
                                                                post.slug,
                                                            ).url
                                                        }
                                                    >
                                                        {post.label}{' '}
                                                        <span className="arrow">
                                                            →
                                                        </span>
                                                    </Link>
                                                </li>
                                            ))}
                                        </ul>
                                    )}
                                </div>
                            ))}
                        </div>
                    </section>
                </main>

                <nav className="sitemap pad" aria-label="Site">
                    <div>
                        <h3>Connect</h3>
                        <ul>
                            <li>
                                <Link href={connectRoutes.index().url}>
                                    All agents
                                </Link>
                            </li>
                            {connectGuides.map((guide) => (
                                <li key={guide.id}>
                                    <Link
                                        href={connectRoutes.show(guide.id).url}
                                    >
                                        {guide.label}
                                    </Link>
                                </li>
                            ))}
                        </ul>
                    </div>
                    <div>
                        <h3>Latest</h3>
                        <ul>
                            {latestPosts.map((post) => (
                                <li key={post.slug}>
                                    <Link href={blogRoutes.show(post.slug).url}>
                                        {post.title}
                                    </Link>
                                </li>
                            ))}
                        </ul>
                    </div>
                </nav>

                <footer className="pad">
                    <div className="l">
                        <span className="logo">Artfct</span>
                        <Copyright />
                    </div>
                    <div className="r">
                        <a href="#how">How it works</a>
                        <a href="#plans">Pricing</a>
                        <Link href={connectRoutes.index().url}>Connect</Link>
                        <Link href={docs.url()}>Docs</Link>
                        <Link href={blog.url()}>Blog</Link>
                        <Link href={support.url()}>Support</Link>
                        <Link href={privacy.url()}>Privacy</Link>
                        <Link href={terms.url()}>Terms</Link>
                    </div>
                </footer>
            </div>
        </div>
    );
}
