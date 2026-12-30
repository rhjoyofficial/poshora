import { Link } from '@inertiajs/react';
import { CaretRightIcon } from '@phosphor-icons/react';
import { Badge, Nothing, Pages } from '@/kit/lists';
import { shortly, useShared, useText } from '@/kit/shared';
import { Shell } from '@/kit/shell';
import { count } from '@/kit/shop';

type Row = { id: number; number: number; name: string; at: string | null; goods: string[]; pieces: number; bad: number; kind?: 'return' | 'exchange' };
type Tab = 'wait' | 'done' | 'asked';

export default function Returns({ tab, waiting, asking, rows, before, after }: { tab: Tab; waiting: number; asking: number | null; rows: Row[]; before: string | null; after: string | null }) {
    const { shop, locale } = useShared();
    const t = useText();
    const base = `/s/${shop?.slug}/returns`;
    const link = (to: Tab) => `inline-flex min-h-11 min-w-11 items-center border-b-2 ${tab === to ? 'border-ink font-semibold' : 'border-transparent text-muted hover:text-ink'}`;

    return (
        <Shell title={t('returns/title')}>
            <nav className="mb-4 flex max-w-4xl gap-5 border-b border-line">
                <Link href={base} aria-current={tab === 'wait' ? 'page' : undefined} className={link('wait')}>{t('returns/wait')} {waiting > 0 && count(waiting)}</Link>
                <Link href={`${base}?tab=done`} aria-current={tab === 'done' ? 'page' : undefined} className={link('done')}>{t('returns/done')}</Link>
                {asking !== null && <Link href={`${base}?tab=asked`} aria-current={tab === 'asked' ? 'page' : undefined} className={link('asked')}>{t('returns/asked')} {asking > 0 && count(asking)}</Link>}
            </nav>
            {rows.length === 0 && { wait: <Nothing title={t('returns/none')} hint={t('returns/none_hint')} />, done: <Nothing title={t('returns/none_done')} />, asked: <Nothing title={t('returns/none_asked')} hint={t('returns/none_asked_hint')} /> }[tab]}
            {rows.length > 0 && (
                <ul className="max-w-4xl border-t border-ink">
                    {rows.map((row) => (
                        <li key={row.id} className="border-b border-line">
                            <Link href={tab === 'asked' ? `/s/${shop?.slug}/orders/${row.id}` : `${base}/${row.id}`} className="grid min-h-17 grid-cols-[1fr_auto_auto] items-center gap-x-3 py-2.5 hover:bg-sunken">
                                <span className="min-w-0">
                                    <b className="block font-semibold wrap-anywhere">{row.number}, {row.name}</b>
                                    <span className="text-small text-muted wrap-anywhere">{row.goods.join(', ')}, {t('returns/pieces', { count: count(row.pieces) })}</span>
                                </span>
                                <span className="grid justify-items-end gap-1 text-small text-muted">
                                    {row.at && <span>{shortly(row.at, locale)}</span>}
                                    {row.kind && <Badge tone="quiet">{t(`returns/ask/${row.kind}`)}</Badge>}
                                    {tab === 'done' && (row.bad > 0 ? <Badge tone="bad">{t('returns/bad', { count: count(row.bad) })}</Badge> : <Badge tone="quiet">{t('returns/all_good')}</Badge>)}
                                </span>
                                <CaretRightIcon size={20} className="text-muted" aria-hidden />
                            </Link>
                        </li>
                    ))}
                </ul>
            )}
            <div className="max-w-4xl"><Pages before={before} after={after} /></div>
        </Shell>
    );
}
