import { Link, router } from '@inertiajs/react';
import { useState } from 'react';
import { Pages } from '@/kit/lists';
import { Button } from '@/kit/parts';
import { useShared, useText, when } from '@/kit/shared';

export type Look = { until: string | null; parts: Record<string, number>; seen: { id: number; at: string; by: string | null; page: string; part: string }[]; before: string | null; after: string | null };

/** The owner opens the shop for us, ends it, and sees what we looked at. */
export function LetIn({ look }: { look: Look }) {
    const { shop, locale } = useShared();
    const t = useText();
    const [busy, setBusy] = useState(0);
    const base = `/s/${shop?.slug}`;
    const wait = (which: number) => ({ preserveScroll: true, onStart: () => setBusy(which), onFinish: () => setBusy(0) });

    return (
        <section className="mt-9 max-w-2xl border-t border-line pt-6">
            <h2 className="text-h3 font-semibold">{t('help/look/title')}</h2>
            <p className="mt-1">{t('help/look/what')}</p>
            {look.until ? (
                <div className="mt-4 rounded-box bg-warn-soft p-4">
                    <p className="mb-3 font-semibold">{t('help/look/open', { when: when(look.until, locale) })}</p>
                    <Button type="button" look="plain" busy={busy === 2} onClick={() => router.delete(`${base}/help/look`, wait(2))}>{t('help/look/end')}</Button>
                </div>
            ) : (
                <>
                    <p className="mt-2 text-small text-muted">{t('help/look/asked')}</p>
                    <div className="mt-4 flex flex-wrap gap-3">
                        {([1, 24] as const).map((hours) => (
                            <Button key={hours} type="button" look="plain" busy={busy === hours} onClick={() => router.post(`${base}/help/look`, { hours }, wait(hours))}>{t(hours === 1 ? 'help/look/hour' : 'help/look/day')}</Button>
                        ))}
                    </div>
                </>
            )}
            {(look.until !== null || look.seen.length > 0) && (
                <>
                    <h3 className="mt-6 font-semibold">{t('help/look/seen')}</h3>
                    {look.seen.length === 0 && <p className="mt-1 text-muted">{t('help/look/none')}</p>}
                    {look.seen.length > 0 && <p className="mt-1 text-small text-muted">{t('help/look/sums')} {Object.entries(look.parts).map(([part, times]) => `${t(part)} ${times}`).join(', ')}</p>}
                    <ul>
                        {look.seen.map((one) => (
                            <li key={one.id} className="flex flex-wrap items-center justify-between gap-x-4 border-b border-line py-1">
                                <Link href={`${base}${one.page}`} className="inline-flex min-h-11 min-w-11 items-center underline underline-offset-4">{t(one.part)}</Link>
                                <span className="text-small text-muted">{t('help/look/by', { who: one.by ?? '' })}, {when(one.at, locale)}</span>
                            </li>
                        ))}
                    </ul>
                    <Pages before={look.before} after={look.after} />
                </>
            )}
        </section>
    );
}
