import { Link, router } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import { Button, buttonClass } from './parts';
import { useShared, useText, when } from './shared';
import { count } from './shop';

export type DataFile = { id: number | null; state: 'waiting' | 'making' | 'ready' | 'failed' | 'gone' | null; size: number | null; left_out: number; until: string | null; next: string | null; key: boolean };

const size = (bytes: number) => (bytes < 1_000_000 ? `${Math.max(1, Math.round(bytes / 1000))} KB` : `${(bytes / 1_000_000).toFixed(1)} MB`);

/** All data of the shop in one file: ask for it, wait for it, take it. */
export function TakeAll({ file }: { file: DataFile }) {
    const { shop, locale } = useShared();
    const t = useText();
    const [busy, setBusy] = useState(false);
    const working = file.state === 'waiting' || file.state === 'making';
    const base = `/s/${shop?.slug}/data`;

    useEffect(() => {
        if (!working) return;
        const timer = setInterval(() => { if (!document.hidden) router.reload({ only: ['file'] }); }, 4000);

        return () => clearInterval(timer);
    }, [working]);

    return (
        <div aria-live="polite">
            {working && <p className="rounded-box bg-sunken p-4">{t('leaving/working')}</p>}
            {file.state === 'failed' && <p className="mb-3 text-bad">{t('leaving/failed')}</p>}
            {file.state === 'ready' && (
                <>
                    {/* A file, so the browser fetches it by itself. */}
                    <a href={`${base}/${file.id}`} className={buttonClass()}>{t('leaving/take', { size: size(file.size ?? 0) })}</a>
                    <p className="mt-2 text-small text-muted">{t('leaving/take_until', { when: when(file.until ?? '', locale) })}</p>
                    {file.left_out > 0 && <p className="mt-1 text-small text-warn">{t('leaving/left_out', { count: count(file.left_out) })}</p>}
                </>
            )}
            {!working && file.state !== 'ready' && (file.next
                ? <p className="text-small text-muted">{t('leaving/next', { when: when(file.next, locale) })}</p>
                : <Button type="button" look="plain" busy={busy} onClick={() => router.post(base, {}, { preserveScroll: true, onStart: () => setBusy(true), onFinish: () => setBusy(false) })}>{t('leaving/ask')}</Button>)}
            {!file.key && <p className="mt-2 text-small text-muted">{t('leaving/needs_key')}<br /><Link href="/me/security" className="inline-flex min-h-11 items-center underline underline-offset-4">{t('second/page')}</Link></p>}
        </div>
    );
}
