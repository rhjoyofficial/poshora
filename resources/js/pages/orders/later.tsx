import { Link, router } from '@inertiajs/react';
import { ArrowLeftIcon, PhoneIcon } from '@phosphor-icons/react';
import { Badge, Nothing, Pages } from '@/kit/lists';
import { Button } from '@/kit/parts';
import { day, useShared, useText } from '@/kit/shared';
import { Shell } from '@/kit/shell';
import { type State, tones } from './kinds';

type Row = { id: number; number: number; name: string; phone: string; state: State; day: string; note: string | null; by: string | null };

export default function Later({ rows, today, before, after }: { rows: Row[]; today: string; before: string | null; after: string | null }) {
    const { shop, locale } = useShared();
    const t = useText();
    const base = `/s/${shop?.slug}/orders`;
    const parts = [
        ['later_late', rows.filter((row) => row.day < today)], ['later_today', rows.filter((row) => row.day === today)], ['later_soon', rows.filter((row) => row.day > today)],
    ] as const;

    return (
        <Shell title={t('order/later_title')}>
            <Link href={base} className="-mt-2 inline-flex min-h-11 items-center gap-2 text-small font-semibold underline underline-offset-4"><ArrowLeftIcon size={18} aria-hidden />{t('orders')}</Link>
            <p className="mb-4 max-w-xl text-muted">{t('order/later_lead')}</p>
            {rows.length === 0 && <Nothing title={t('order/later_none')} hint={t('order/later_none_hint')} />}
            <div className="grid max-w-3xl gap-7">
                {parts.map(([name, some]) => some.length > 0 && (
                    <section key={name}>
                        <h2 className={`border-b border-ink pb-2 text-h3 font-semibold ${name === 'later_late' ? 'text-bad' : ''}`}>{t(`order/${name}`)}</h2>
                        <ul>
                            {some.map((row) => (
                                <li key={row.id} className="grid gap-3 border-b border-line py-3.5 lg:grid-cols-[1fr_auto] lg:items-center">
                                    <div className="min-w-0">
                                        <p className="flex flex-wrap items-center gap-x-3"><Link href={`${base}/${row.id}`} className="font-semibold underline underline-offset-4 wrap-anywhere">{row.name}</Link><Badge tone={tones[row.state]}>{t(`order/tabs/${row.state}`)}</Badge></p>
                                        {row.note && <p className="wrap-anywhere">{row.note}</p>}
                                        <p className="text-small text-muted">{[day(row.day, locale), t('order/number', { number: row.number }), row.by].filter(Boolean).join(', ')}</p>
                                    </div>
                                    <div className="flex flex-wrap gap-2.5">
                                        <a href={`tel:+88${row.phone}`} className="inline-flex min-h-12 items-center gap-2 rounded-box bg-bar px-5 font-semibold text-on-bar tabular-nums"><PhoneIcon size={20} aria-hidden />{row.phone}</a>
                                        <Button type="button" look="plain" onClick={() => router.delete(`${base}/${row.id}/later`, { data: { list: true }, preserveScroll: true })}>{t('order/later_done')}</Button>
                                    </div>
                                </li>
                            ))}
                        </ul>
                    </section>
                ))}
            </div>
            <div className="max-w-3xl"><Pages before={before} after={after} /></div>
        </Shell>
    );
}
