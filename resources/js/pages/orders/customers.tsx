import { Link } from '@inertiajs/react';
import { CaretRightIcon } from '@phosphor-icons/react';
import { Nothing, Pages, Search } from '@/kit/lists';
import { useShared, useText } from '@/kit/shared';
import { Shell } from '@/kit/shell';
import { count } from '@/kit/shop';

type Row = { id: number; name: string; phone: string; orders: number; took: number; parcels: number };

export default function Customers({ search, rows, before, after }: { search: string; rows: Row[]; before: string | null; after: string | null }) {
    const { shop } = useShared();
    const t = useText();

    if (rows.length === 0 && !search && !before) {
        return <Shell title={t('customer/title')}><Nothing title={t('customer/none')} hint={t('customer/none_hint')} /></Shell>;
    }

    return (
        <Shell title={t('customer/title')} action={<Search value={search} label={t('search')} hint={t('customer/search_hint')} />}>
            {rows.length === 0 && <Nothing title={t('order/none_found')} />}
            <ul className="max-w-4xl border-t border-ink">
                {rows.map((row) => (
                    <li key={row.id} className="border-b border-line">
                        <Link href={`/s/${shop?.slug}/customers/${row.id}`} className="grid min-h-17 grid-cols-[1fr_auto_auto] items-center gap-x-3 py-2.5 hover:bg-sunken lg:grid-cols-[2fr_1fr_1fr_auto]">
                            <span className="min-w-0"><b className="block font-semibold wrap-anywhere">{row.name}</b><span className="text-small text-muted tabular-nums">{row.phone}</span></span>
                            <span className="text-right lg:text-left"><span className="block text-small text-muted">{t('customer/orders')}</span><span className="tabular-nums">{count(row.orders)}</span></span>
                            <span className="hidden lg:block"><span className="block text-small text-muted">{t('customer/took')}</span>{row.parcels === 0 ? t('customer/no_parcels') : t('customer/took_of', { took: row.took, all: row.parcels })}</span>
                            <CaretRightIcon size={20} aria-hidden />
                        </Link>
                    </li>
                ))}
            </ul>
            <div className="max-w-4xl"><Pages before={before} after={after} /></div>
        </Shell>
    );
}
