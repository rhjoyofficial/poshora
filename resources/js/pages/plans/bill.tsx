import { Head, Link } from '@inertiajs/react';
import { Button, buttonClass, Logo } from '@/kit/parts';
import { day, useShared, useText, when } from '@/kit/shared';
import { taka } from '@/kit/shop';

type Bill = { what: 'plan' | 'balance' | 'name' | 'renew'; name: string | null; number: string; to_name: string; plan: string | null; months: number; price: number; amount: number; vat: number; carried: number; from: string | null; until: string | null; paid_at: string; trx: string | null };

/** One paid bill, on a page of its own so that it prints as a sheet. */
export default function BillPage({ bill, company }: { bill: Bill; company: { name: string; address: string } }) {
    const { shop, locale } = useShared();
    const t = useText();
    const named = bill.what === 'name' || bill.what === 'renew';
    const [back, label] = named ? ['address', 'names/back'] : bill.what === 'balance' ? ['balance', 'balance/back'] : ['plan', 'plan/back'];
    const line = 'flex flex-wrap items-baseline justify-between gap-x-6 border-b border-line py-3';

    return (
        <main className="mx-auto max-w-2xl px-4 py-8 print:max-w-none print:p-0">
            <Head title={t('plan/bill', { number: bill.number })} />
            <header className="flex flex-wrap items-start justify-between gap-4 border-b-2 border-ink pb-5">
                <div><Logo /><p className="mt-3 font-semibold">{company.name}</p><p className="whitespace-pre-line text-small">{company.address}</p></div>
                <div className="sm:text-right"><h1 className="text-h2 font-semibold">{t('plan/bill', { number: bill.number })}</h1><p className="mt-1 text-small text-muted">{t('plan/bill_to')}</p><p className="font-semibold wrap-anywhere">{bill.to_name}</p><p className="text-small wrap-anywhere">{shop?.address}</p></div>
            </header>
            <div className={line}><span><b className="block font-semibold break-words">{named ? t(bill.what === 'name' ? 'names/bill_for' : 'names/bill_renew', { name: bill.name ?? '' }) : bill.what === 'balance' ? t('balance/bill_for') : t('plan/bill_for', { plan: t(`plan/name/${bill.plan}`), months: t(`plan/months/${bill.months}`) })}</b><span className="text-small text-muted">{bill.from && bill.until ? t('plan/bill_days', { from: day(bill.from, locale), until: day(bill.until, locale) }) : !named && t('balance/stays')}{bill.carried > 0 && <span className="block">{t('plan/bill_carried')}</span>}</span></span><span className="tabular-nums">{named || bill.what === 'balance' ? `৳ ${taka(bill.price)}` : t('plan/each', { count: bill.months, price: taka(bill.price) })}</span></div>
            {bill.vat > 0 && <div className={line}><span>{t('plan/vat')}</span><span className="tabular-nums">৳ {taka(bill.vat)}</span></div>}
            <p className="flex flex-wrap items-baseline justify-between gap-x-6 py-3 text-h3 font-semibold"><span>{t('plan/total')}</span><span className="tabular-nums">৳ {taka(bill.amount + bill.vat)}</span></p>
            <p className="text-small text-muted wrap-anywhere">{t('plan/paid_on', { day: when(bill.paid_at, locale), trx: bill.trx ?? '' })}</p>
            <div className="mt-7 flex flex-wrap gap-3 print:hidden"><Button type="button" onClick={() => window.print()}>{t('plan/print')}</Button><Link href={`/s/${shop?.slug}/${back}`} className={buttonClass('plain')}>{t(label)}</Link></div>
        </main>
    );
}
