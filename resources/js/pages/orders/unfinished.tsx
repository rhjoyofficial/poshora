import { Link, router } from '@inertiajs/react';
import { ArrowLeftIcon, PhoneIcon } from '@phosphor-icons/react';
import { Nothing, Pages } from '@/kit/lists';
import { buttonClass } from '@/kit/parts';
import { useShared, useText, when } from '@/kit/shared';
import { Shell } from '@/kit/shell';

type Row = { id: number; name: string | null; phone: string; address: string | null; at: string; goods: string[] };

export default function Unfinished({ rows, before, after }: { rows: Row[]; before: string | null; after: string | null }) {
    const { shop, locale } = useShared();
    const t = useText();
    const base = `/s/${shop?.slug}/orders`;

    return (
        <Shell title={t('order/unfinished_title')}>
            <Link href={base} className="-mt-2 inline-flex min-h-11 items-center gap-2 text-small font-semibold underline underline-offset-4"><ArrowLeftIcon size={18} aria-hidden />{t('orders')}</Link>
            <p className="mb-4 max-w-xl text-muted">{t('order/unfinished_lead')}</p>
            {rows.length === 0 && <Nothing title={t('order/unfinished_none')} />}
            <ul className="max-w-3xl">
                {rows.map((row) => (
                    <li key={row.id} className="grid gap-3 border-t border-line py-4 lg:grid-cols-[1fr_auto] lg:items-center">
                        <div className="min-w-0">
                            <p className="flex flex-wrap items-baseline justify-between gap-x-3"><b className="font-semibold wrap-anywhere">{row.name || t('order/no_name')}</b><span className="text-small text-muted">{when(row.at, locale)}</span></p>
                            <p className="wrap-anywhere">{row.goods.join(', ')}</p>
                            {row.address && <p className="text-small text-muted wrap-anywhere">{row.address}</p>}
                        </div>
                        <div className="flex flex-wrap items-center gap-2.5">
                            <a href={`tel:+88${row.phone}`} className="inline-flex min-h-12 items-center gap-2 rounded-box bg-bar px-5 font-semibold text-on-bar tabular-nums"><PhoneIcon size={20} aria-hidden />{row.phone}</a>
                            <Link href={`${base}/new?from=${row.id}`} className={buttonClass('plain')}>{t('order/make')}</Link>
                            <button type="button" onClick={() => router.delete(`${base}/unfinished/${row.id}`, { preserveScroll: true })} className="min-h-12 min-w-12 px-2 text-small text-muted underline underline-offset-4 hover:text-bad">{t('order/forget')}</button>
                        </div>
                    </li>
                ))}
            </ul>
            <div className="max-w-3xl"><Pages before={before} after={after} /></div>
        </Shell>
    );
}
