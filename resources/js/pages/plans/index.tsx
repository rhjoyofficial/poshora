import { Link, useForm } from '@inertiajs/react';
import { useState } from 'react';
import { Button, Choice } from '@/kit/parts';
import { day, useShared, useText } from '@/kit/shared';
import { Shell } from '@/kit/shell';
import { count, taka } from '@/kit/shop';

type Plan = { code: string; price: number; orders: number | null };
type Terms = { code: string; months: number; from_day: string; until_day: string; carried: number };
type Now = { plan: string; used: number; most: number | null; until: string | null; state: string; stops: string | null };
type BillRow = { id: number; number: string; plan: string; amount: number; from: string; until: string };

/** The plan of the shop: what it has, what it has used, and how to pay for more. */
export default function Plans({ now, together, plans, terms, ready, open, bills }: { now: Now; together: string[]; plans: Plan[]; terms: Terms[]; ready: boolean; open: { amount: number; asks: boolean } | null; bills: BillRow[] }) {
    const { shop, locale } = useShared();
    const t = useText();
    const base = `/s/${shop?.slug}/plan`;
    // The one they have, or the first that holds what they sell in a month.
    const fits = plans.find((plan) => plan.price > 0 && (plan.orders === null || plan.orders > now.used));
    const [code, setCode] = useState(now.plan !== 'start' && now.state !== 'over' && now.state !== 'stopped' ? now.plan : fits?.code ?? 'khata');
    const [months, setMonths] = useState(1);
    const [key, setKey] = useState(() => crypto.randomUUID());
    const form = useForm({});
    const chosen = plans.find((plan) => plan.code === code);
    const term = terms.find((one) => one.code === code && one.months === months);
    const sum = (chosen?.price ?? 0) * months;
    const running = now.plan !== 'start';
    const wrong = Object.values(form.errors as Record<string, string>)[0];

    const pay = () => {
        form.transform(() => ({ key, plan: code, months, seen: sum }));
        // Another key only after an answer: the same press sent twice stays one bill.
        form.post(base, { preserveScroll: true, onError: () => setKey(crypto.randomUUID()) });
    };

    return (
        <Shell title={t('plan/title')}>
            <div className="max-w-2xl">
                <section className="border-y border-line py-4">
                    <h2 className="text-h2 font-semibold">{t(`plan/name/${now.plan}`)}</h2>
                    <p>{now.most === null ? t('plan/used_free', { used: count(now.used) }) : t('plan/used', { used: count(now.used), most: count(now.most) })}</p>
                    {now.most !== null && <div aria-hidden className="mt-2 h-2 max-w-md overflow-hidden rounded-box bg-sunken"><div className={`h-full ${now.used > now.most ? 'bg-bad' : 'bg-ink'}`} style={{ width: `${Math.min(100, Math.round((now.used / now.most) * 100))}%` }} /></div>}
                    <p className="mt-2 max-w-prose text-small text-muted">{t('plan/what_counts')}</p>
                    {together.length > 0 && <p className="mt-2 max-w-prose">{t('plan/together', { shops: together.join(', ') })}</p>}
                    {now.until && <p className="mt-1 text-small text-muted">{t(running ? 'plan/until' : 'plan/ended', { day: day(now.until, locale) })}</p>}
                </section>
                {open && <p role="status" className="mt-5 rounded-box bg-warn-soft p-4">{t(open.asks ? 'plan/open' : 'plan/open_long', { amount: taka(open.amount) })}</p>}
                {!ready && <p className="mt-5 rounded-box bg-good-soft p-4">{t('plan/free_all')}</p>}

                <form onSubmit={(event) => { event.preventDefault(); pay(); }}>
                    <fieldset className="mt-7">
                        <legend className="text-h3 font-semibold">{t('plan/choose')}</legend>
                        <p className="text-small text-muted">{t('plan/all_in')}</p>
                        <div className="mt-3 border-t border-line">
                            {plans.map((plan) => (
                                <label key={plan.code} className={`flex min-h-16 items-center gap-3.5 border-b border-line py-3 ${plan.price > 0 && ready && !open ? 'cursor-pointer' : ''} has-checked:bg-brand-soft has-focus-visible:outline-2`}>
                                    {plan.price > 0 && ready && !open ? <input type="radio" name="plan" checked={code === plan.code} onChange={() => setCode(plan.code)} className="ml-3 size-5 shrink-0 accent-ink" /> : <span className="ml-3 size-5 shrink-0" />}
                                    <span className="min-w-0 flex-1"><b className="block font-semibold">{t(`plan/name/${plan.code}`)}</b><span className="text-small text-muted">{plan.orders === null ? t('plan/no_end') : t('plan/orders', { count: count(plan.orders) })}</span></span>
                                    <span className="pr-3 text-right font-semibold tabular-nums">{plan.price === 0 ? t('plan/free') : t('plan/a_month', { price: taka(plan.price) })}</span>
                                </label>
                            ))}
                        </div>
                    </fieldset>
                    {ready && !open && (
                        <>
                            <fieldset className="mt-6">
                                <legend className="mb-2 font-semibold">{t('plan/how_long')}</legend>
                                <div className="flex flex-wrap gap-2">{[1, 3, 6, 12].map((many) => <Choice key={many} name="months" on={months === many} onChoose={() => setMonths(many)}>{t(`plan/months/${many}`)}</Choice>)}</div>
                            </fieldset>
                            <div className="mt-6 border-t-2 border-ink pt-3" aria-live="polite">
                                <p className="flex flex-wrap items-baseline justify-between gap-x-4 text-h3 font-semibold"><span>{t('plan/sum')}</span><span className="tabular-nums">৳ {taka(sum)}</span></p>
                                {term && <p>{t('plan/runs', { from: day(term.from_day, locale), until: day(term.until_day, locale) })}</p>}
                                {term && term.carried > 0 && <p className="text-small text-muted">{t('plan/carried', { amount: taka(term.carried) })}</p>}
                            </div>
                            {wrong && <p role="alert" className="mt-3 text-bad">{wrong}</p>}
                            <div className="mt-4"><Button busy={form.processing}>{t('plan/go')}</Button></div>
                            <p className="mt-2 text-small text-muted">{t('plan/note')}</p>
                        </>
                    )}
                </form>

                {bills.length > 0 && (
                    <section className="mt-9">
                        <h2 className="text-h3 font-semibold">{t('plan/bills')}</h2>
                        <ul className="mt-2 border-t border-ink">
                            {bills.map((bill) => (
                                <li key={bill.id} className="border-b border-line">
                                    <Link href={`${base}/bills/${bill.id}`} className="flex min-h-16 flex-wrap items-center justify-between gap-x-4 py-2.5 hover:bg-sunken">
                                        <span><b className="block font-semibold">{bill.number}</b><span className="text-small text-muted">{t(`plan/name/${bill.plan}`)}, {t('plan/bill_days', { from: day(bill.from, locale), until: day(bill.until, locale) })}</span></span>
                                        <span className="font-semibold tabular-nums">৳ {taka(bill.amount)}</span>
                                    </Link>
                                </li>
                            ))}
                        </ul>
                    </section>
                )}
            </div>
        </Shell>
    );
}
