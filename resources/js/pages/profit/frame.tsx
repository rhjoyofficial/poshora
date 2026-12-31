import { Link, router } from '@inertiajs/react';
import { DownloadSimpleIcon } from '@phosphor-icons/react';
import type { ReactNode } from 'react';
import { Nothing } from '@/kit/lists';
import { monthName, useShared, useText } from '@/kit/shared';
import { Shell } from '@/kit/shell';

export type Frame = { month: string; months: string[] };
type Tab = 'month' | 'products' | 'ads' | 'costs';

const paths: Record<Tab, string> = { month: '', products: '/products', ads: '/ads', costs: '/costs' };

/** The pages of the accounts and the month they are about. */
export function Accounts({ month, months, tab, action, children }: Frame & { tab: Tab | null; action?: ReactNode; children: ReactNode }) {
    const { shop, seat, locale } = useShared();
    const t = useText();
    const base = `/s/${shop?.slug}/accounts`;

    return (
        <Shell title={t('profit/title')} action={action}>
            <div className="mb-5 flex flex-wrap items-end justify-between gap-x-6 gap-y-2 border-b border-line">
                <nav className="-mb-px flex gap-5 overflow-x-auto">
                    {(Object.keys(paths) as Tab[]).map((name) => (
                        <Link key={name} href={`${base}${paths[name]}?month=${month}`} aria-current={tab === name ? 'page' : undefined} className="inline-flex min-h-12 min-w-11 items-center justify-center border-b-2 border-transparent whitespace-nowrap text-muted hover:text-ink aria-[current=page]:border-ink aria-[current=page]:font-semibold aria-[current=page]:text-ink">{t(`profit/tabs/${name}`)}</Link>
                    ))}
                </nav>
                <div className="flex flex-wrap items-center gap-x-5 pb-1.5">
                    <label className="flex items-center gap-2">
                        <span className="sr-only">{t('profit/which')}</span>
                        <select value={month} onChange={(event) => router.get(window.location.pathname, { month: event.target.value }, { preserveScroll: true })} className="min-h-11 rounded-box border border-line bg-surface px-3 font-semibold outline-none focus:border-ink focus:ring-1 focus:ring-ink">
                            {months.map((one) => <option key={one} value={one}>{monthName(one, locale)}</option>)}
                        </select>
                    </label>
                    {seat?.may.includes('reports') && <a href={`${base}/file?month=${month}`} className="inline-flex min-h-11 items-center gap-2 text-small font-semibold underline underline-offset-4"><DownloadSimpleIcon size={18} aria-hidden />{t('profit/file')}</a>}
                </div>
            </div>
            {children}
        </Shell>
    );
}

/** Orders that wait for a cost were delivered, so then "nothing was delivered" would be wrong. */
export function Empty({ missing }: { missing: { cost: number; charge: number } }) {
    const t = useText();
    const waits = missing.cost + missing.charge > 0;

    return <Nothing title={t(waits ? 'profit/waits' : 'profit/nothing')} hint={t(waits ? 'profit/waits_hint' : 'profit/nothing_hint')} />;
}

/** Orders that cannot count yet, and the way to put that right. */
export function MissingNote({ missing, month }: { missing: { cost: number; charge: number; damaged: number }; month: string }) {
    const { shop } = useShared();
    const t = useText();
    const orders = missing.cost + missing.charge;

    return (orders > 0 || missing.damaged > 0) && (
        <section className="rounded-box bg-warn-soft px-4 py-3.5">
            {orders > 0 && <><h2 className="font-semibold">{t('profit/missing', { count: orders })}</h2><p className="mt-0.5 text-small">{t('profit/missing_hint')}</p></>}
            {missing.damaged > 0 && <p className="mt-1 text-small">{t('profit/missing_damaged')}</p>}
            <Link href={`/s/${shop?.slug}/accounts/missing?month=${month}`} className="inline-flex min-h-11 items-center font-semibold underline underline-offset-4">{t('profit/missing_go')}</Link>
        </section>
    );
}
