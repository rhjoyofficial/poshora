import { Link, router } from '@inertiajs/react';
import { ImageSquareIcon, MagnifyingGlassIcon } from '@phosphor-icons/react';
import { type ReactNode, useEffect, useRef, useState } from 'react';
import { saying, useText } from './shared';

const tones = {
    good: 'bg-good-soft text-good', warn: 'bg-warn-soft text-warn', bad: 'bg-bad-soft text-bad', quiet: 'bg-sunken text-muted',
};

export function Badge({ tone, children }: { tone: keyof typeof tones; children: ReactNode }) {
    return <span className={`inline-block whitespace-nowrap rounded-box px-2 py-0.5 text-small font-semibold ${tones[tone]}`}>{children}</span>;
}

/** A product photo, or a quiet box of the same size if there is none. */
export function Thumb({ src, className }: { src: string | null; className: string }) {
    return src
        ? <img src={src} alt="" loading="lazy" decoding="async" className={`shrink-0 rounded-box bg-sunken object-cover ${className}`} />
        : <span className={`grid shrink-0 place-items-center rounded-box bg-sunken text-muted ${className}`}><ImageSquareIcon size={24} aria-hidden /></span>;
}

/** Stands in the page header: beside the button on a computer, under it on a phone. Looks after a short pause in typing. */
export function Search({ value, label, hint, keep = {} }: { value: string; label: string; hint: string; keep?: Record<string, string> }) {
    const [text, setText] = useState(value);
    const sent = useRef(value);

    useEffect(() => {
        if (text.trim() === sent.current) return;
        const timer = setTimeout(() => {
            sent.current = text.trim();
            // A phone number never stands in an address. The server seals it.
            const quiet = /\p{Nd}{5}/u.test(sent.current.replace(/[\s+-]/g, ''));
            router.get(window.location.pathname, { ...keep, ...(sent.current && !quiet ? { q: sent.current } : {}) }, { preserveState: true, preserveScroll: true, replace: true, headers: quiet ? saying(sent.current) : {} });
        }, 300);

        return () => clearTimeout(timer);
    }, [text, keep]);

    return (
        <label className="order-last flex min-h-12 w-full items-center gap-2.5 rounded-box border border-line bg-surface px-3.5 focus-within:border-ink focus-within:ring-1 focus-within:ring-ink lg:order-none lg:ml-auto lg:w-70">
            <MagnifyingGlassIcon size={20} className="shrink-0 text-muted" aria-hidden />
            <span className="sr-only">{label}</span>
            <input type="search" value={text} placeholder={hint} maxLength={60} onChange={(event) => setText(event.target.value)} className="w-full min-w-0 bg-transparent py-2.5 outline-none placeholder:text-muted" />
        </label>
    );
}

export function Pages({ before, after }: { before: string | null; after: string | null }) {
    const t = useText();
    const look = 'inline-flex min-h-12 items-center rounded-box border border-ink bg-surface px-4 font-semibold hover:bg-sunken';

    return (before || after) && (
        <nav className="mt-5 flex justify-between gap-3">
            {before ? <Link href={before} className={look}>{t('newer')}</Link> : <span />}
            {after && <Link href={after} className={look}>{t('older')}</Link>}
        </nav>
    );
}

/** What a list says while there is nothing in it. */
export function Nothing({ title, hint, action }: { title: string; hint?: string; action?: ReactNode }) {
    return (
        <div className="max-w-md border-t border-line py-8">
            <h2 className="text-h3 font-semibold">{title}</h2>
            {hint && <p className="mt-1 text-muted">{hint}</p>}
            {action && <div className="mt-4">{action}</div>}
        </div>
    );
}
