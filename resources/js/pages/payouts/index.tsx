import { Link } from '@inertiajs/react';
import { CaretRightIcon } from '@phosphor-icons/react';
import { Badge, Nothing, Pages } from '@/kit/lists';
import { buttonClass } from '@/kit/parts';
import { day, useShared, useText } from '@/kit/shared';
import { Shell } from '@/kit/shell';
import { count, taka } from '@/kit/shop';

type Due = { courier: string; label: string; owed: number; parcels: number; take_off: number; unsaid: number; oldest: number | null; late: number };
type Row = { id: number; courier: string; reference: string; day: string; received: number; state: 'open' | 'closed' | 'turned' };

export default function Payouts({ dues, rows, before, after }: { dues: Due[]; rows: Row[]; before: string | null; after: string | null }) {
    const { shop, locale } = useShared();
    const t = useText();
    const base = `/s/${shop?.slug}/payouts`;
    const add = <Link href={`${base}/new`} className={buttonClass()}>{t('payouts/new')}</Link>;
    const all = dues.reduce((sum, due) => sum + due.owed, 0);

    if (dues.length === 0 && rows.length === 0 && !before) {
        return <Shell title={t('payouts/title')}><Nothing title={t('payouts/none')} hint={t('payouts/none_hint')} action={add} /></Shell>;
    }

    return (
        <Shell title={t('payouts/title')} action={add}>
            <div className="grid max-w-4xl gap-9">
                <section>
                    <h2 className="flex items-baseline justify-between gap-4 pb-2.5 text-h3 font-semibold"><span>{t('payouts/owed')}</span><span className="tabular-nums">৳ {taka(all)}</span></h2>
                    {dues.length === 0 && <p className="border-t border-line pt-3 text-muted">{t('payouts/all_paid')}</p>}
                    <ul className="border-t border-ink empty:hidden">
                        {dues.map((due) => (
                            <li key={due.courier} className="border-b border-line">
                                <Link href={`${base}/owed?courier=${encodeURIComponent(due.courier)}`} className="grid min-h-17 grid-cols-[1fr_auto_auto] items-center gap-x-3 py-2.5 hover:bg-sunken">
                                    <span className="min-w-0">
                                        <b className="block font-semibold wrap-anywhere">{due.label}</b>
                                        <span className="block text-small text-muted">{[due.parcels > 0 && t('payouts/parcels', { count: count(due.parcels) }), due.oldest !== null && due.oldest > 0 && t('payouts/oldest', { days: count(due.oldest) })].filter(Boolean).join(', ')}</span>
                                        {due.take_off > 0 && <span className="block text-small text-muted">{t('payouts/take_off', { amount: taka(due.take_off) })}</span>}
                                        {due.unsaid > 0 && <span className="block text-small text-warn">{t('payouts/unsaid', { count: count(due.unsaid) })}</span>}
                                    </span>
                                    <span className="grid justify-items-end gap-1"><b className="font-semibold tabular-nums">{due.owed < 0 ? '- ' : ''}{taka(Math.abs(due.owed))}</b>{due.late > 0 && <Badge tone="bad">{t('payouts/late', { amount: taka(due.late) })}</Badge>}</span>
                                    <CaretRightIcon size={20} className="text-muted" aria-hidden />
                                </Link>
                            </li>
                        ))}
                    </ul>
                </section>

                <section>
                    <h2 className="pb-2.5 text-h3 font-semibold">{t('payouts/came')}</h2>
                    {rows.length === 0 && <p className="border-t border-line pt-3 text-muted">{t('payouts/none_came')}</p>}
                    <ul className="border-t border-ink empty:hidden">
                        {rows.map((row) => (
                            <li key={row.id} className="border-b border-line">
                                <Link href={`${base}/${row.id}`} className="grid min-h-17 grid-cols-[1fr_auto_auto] items-center gap-x-3 py-2.5 hover:bg-sunken">
                                    <span className="min-w-0"><b className="block font-semibold wrap-anywhere">{row.courier}</b><span className="text-small text-muted wrap-anywhere">{day(row.day, locale)}, {row.reference}</span></span>
                                    <span className="grid justify-items-end gap-1"><span className={`font-semibold tabular-nums ${row.state === 'turned' ? 'text-muted line-through' : ''}`}>{taka(row.received)}</span>{row.state !== 'closed' && <Badge tone={row.state === 'open' ? 'warn' : 'quiet'}>{t(`payouts/is_${row.state}`)}</Badge>}</span>
                                    <CaretRightIcon size={20} className="text-muted" aria-hidden />
                                </Link>
                            </li>
                        ))}
                    </ul>
                    <Pages before={before} after={after} />
                </section>
            </div>
        </Shell>
    );
}
