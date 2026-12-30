import { Link } from '@inertiajs/react';
import { CaretRightIcon } from '@phosphor-icons/react';
import { Badge, Nothing, Pages, Search } from '@/kit/lists';
import { buttonClass } from '@/kit/parts';
import { day, useShared, useText } from '@/kit/shared';
import { Shell } from '@/kit/shell';
import { count, taka } from '@/kit/shop';

type Row = { id: number; day: string; supplier: string | null; total: number; undone: boolean; goods: string[]; pieces: number };

export default function Purchases({ search, due, rows, before, after }: { search: string; due: number; rows: Row[]; before: string | null; after: string | null }) {
    const { shop, locale } = useShared();
    const t = useText();
    const base = `/s/${shop?.slug}/purchases`;
    const suppliers = <Link href={`${base}/suppliers`} className={buttonClass('plain')}>{t('buying/suppliers')}</Link>;
    const add = <Link href={`${base}/new`} className={buttonClass()}>{t('buying/new')}</Link>;

    if (rows.length === 0 && !search && !before) {
        return <Shell title={t('buying/title')} action={suppliers}><Nothing title={t('buying/none')} hint={t('buying/none_hint')} action={add} /></Shell>;
    }

    return (
        <Shell title={t('buying/title')} action={<><Search value={search} label={t('search')} hint={t('buying/search_hint')} />{suppliers}{add}</>}>
            {due > 0 && <p className="mb-4 flex max-w-4xl items-baseline justify-between gap-4"><span>{t('buying/you_owe')}</span><b className="text-h3 font-semibold tabular-nums">৳ {taka(due)}</b></p>}
            {rows.length === 0 && <Nothing title={t('order/none_found')} />}
            {rows.length > 0 && (
                <ul className="max-w-4xl border-t border-ink">
                    {rows.map((row) => (
                        <li key={row.id} className="border-b border-line">
                            <Link href={`${base}/${row.id}`} className="grid min-h-17 grid-cols-[1fr_auto_auto] items-center gap-x-3 py-2.5 hover:bg-sunken lg:grid-cols-[9rem_1fr_8rem_auto]">
                                <span className="hidden lg:block">{day(row.day, locale)}</span>
                                <span className="min-w-0">
                                    <b className="block font-semibold wrap-anywhere">{row.supplier ?? t('buying/market')}</b>
                                    <span className="text-small text-muted wrap-anywhere"><span className="lg:hidden">{day(row.day, locale)}, </span>{row.goods.join(', ')}, {t('buying/pieces_all', { count: count(row.pieces) })}</span>
                                </span>
                                <span className="grid justify-items-end gap-1"><span className={`font-semibold tabular-nums ${row.undone ? 'text-muted line-through' : ''}`}>{taka(row.total)}</span>{row.undone && <Badge tone="quiet">{t('buying/is_undone')}</Badge>}</span>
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
