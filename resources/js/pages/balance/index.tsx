import { Link, useForm } from '@inertiajs/react';
import { useState } from 'react';
import { Nothing, Pages } from '@/kit/lists';
import { Button, Choice } from '@/kit/parts';
import { day, useShared, useText, when } from '@/kit/shared';
import { Shell } from '@/kit/shell';
import { count, taka } from '@/kit/shop';

type Move = { id: number; of_name: boolean | null; kind: 'start' | 'gift' | 'paid_in' | 'bonus' | 'held' | 'back'; what: 'sms' | 'wish' | 'call' | null; units: number | null; amount: number; left_after: number; at: string; order: number | null; number: number | null; bill: number | null; bill_number: string | null };
type Props = {
    left: number; sms: number | null; wishes: number | null; free: number; free_until: string | null; prices: { sms: number; wish: number; call: number | null }; choices: { amount: number; bonus: number }[];
    ready: boolean; open: { amount: number; asks: boolean } | null; moves: Move[]; before: string | null; after: string | null;
};

/** One pot of money for SMS and the chat, written down like a page of the khata. */
export default function Balance({ left, sms, wishes, free, free_until: freeUntil, prices, choices, ready, open, moves, before, after }: Props) {
    const { shop, locale } = useShared();
    const t = useText();
    const base = `/s/${shop?.slug}`;
    const [amount, setAmount] = useState(choices[1]?.amount ?? choices[0]?.amount ?? 0);
    const [key, setKey] = useState(() => crypto.randomUUID());
    const form = useForm({});
    const wrong = Object.values(form.errors as Record<string, string>)[0];
    const bonus = choices.find((one) => one.amount === amount)?.bonus ?? 0;
    const pay = () => {
        form.transform(() => ({ key, amount }));
        // Another key only after an answer: the same press sent twice stays one bill.
        form.post(`${base}/balance`, { preserveScroll: true, onError: () => setKey(crypto.randomUUID()) });
    };

    return (
        <Shell title={t('balance/title')}>
            <div className="max-w-2xl">
                <section className="border-y border-line py-4">
                    <h2 className="text-small text-muted">{t('balance/left')}</h2>
                    <p className="text-h1 font-bold tabular-nums">৳ {taka(left)}</p>
                    <p>{[sms !== null && t('balance/enough_sms', { count: count(sms) }), wishes !== null && t('balance/enough_wishes', { count: count(wishes) })].filter(Boolean).join(t('balance/or'))}</p>
                    <p className="mt-1 text-small text-muted">{t('balance/prices', { sms: taka(prices.sms), wish: taka(prices.wish) })}{prices.call !== null && ` ${t('balance/price_call', { price: taka(prices.call) })}`}</p>
                    {free > 0 && <p className="mt-1 text-small">{t(freeUntil ? 'balance/free_until' : 'balance/free', { count: count(free), until: freeUntil ? day(freeUntil, locale) : '' })}</p>}
                </section>
                {open && <p role="status" className="mt-5 rounded-box bg-warn-soft p-4">{t(open.asks ? 'plan/open' : 'plan/open_long', { amount: taka(open.amount) })}</p>}
                {!ready && <p className="mt-5 rounded-box bg-sunken p-4">{t('balance/not_yet')}</p>}
                {ready && !open && (
                    <form onSubmit={(event) => { event.preventDefault(); pay(); }}>
                        <fieldset className="mt-7">
                            <legend className="text-h3 font-semibold">{t('balance/add')}</legend>
                            <div className="mt-3 flex flex-wrap gap-2">{choices.map((one) => <Choice key={one.amount} name="amount" on={amount === one.amount} onChoose={() => setAmount(one.amount)}>৳ {taka(one.amount)}</Choice>)}</div>
                        </fieldset>
                        <p className="mt-3 text-small text-muted" aria-live="polite">{[prices.sms > 0 && t('balance/gives', { count: count(Math.floor((amount + bonus) / prices.sms)) }), bonus > 0 && t('balance/bonus_in', { amount: taka(bonus) }), t('balance/stays')].filter(Boolean).join(' ')}</p>
                        {wrong && <p role="alert" className="mt-3 text-bad">{wrong}</p>}
                        <div className="mt-4"><Button busy={form.processing}>{t('plan/go')}</Button></div>
                    </form>
                )}

                <section className="mt-9">
                    <h2 className="mb-2 text-h3 font-semibold">{t('balance/moves')}</h2>
                    {moves.length === 0 ? <Nothing title={t('balance/none')} hint={t('balance/none_hint')} /> : (
                        <table className="w-full border-t border-ink">
                            <thead className="sr-only"><tr><th scope="col">{t('balance/what')}</th><th scope="col">{t('order/amount')}</th><th scope="col">{t('balance/left')}</th></tr></thead>
                            <tbody>
                                {moves.map((move) => (
                                    <tr key={move.id} className="border-b border-line align-top">
                                        <th scope="row" className="py-2.5 pr-3 text-left font-normal">
                                            <span className="block font-semibold">{t(`balance/kind/${move.of_name ? 'name_back' : move.what === null ? move.kind : `${move.what}_${move.kind}`}`, { count: count(move.units ?? 0) })}</span>
                                            <span className="flex flex-wrap items-center gap-x-3"><span className="text-small text-muted">{when(move.at, locale)}</span>
                                            {move.order !== null && <Link href={`${base}/orders/${move.order}`} className="inline-flex min-h-11 items-center text-small underline underline-offset-4">{t('balance/order', { number: String(move.number) })}</Link>}
                                            {move.bill !== null && <Link href={`${base}/plan/bills/${move.bill}`} className="inline-flex min-h-11 items-center text-small underline underline-offset-4">{move.bill_number}</Link>}</span>
                                        </th>
                                        <td className={`py-2.5 text-right font-semibold whitespace-nowrap tabular-nums ${move.amount > 0 ? 'text-good' : ''}`}>{move.amount > 0 ? '+' : '-'} {taka(Math.abs(move.amount))}</td>
                                        <td className="w-24 py-2.5 pl-3 text-right whitespace-nowrap text-muted tabular-nums">{taka(move.left_after)}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    )}
                    <Pages before={before} after={after} />
                </section>
            </div>
        </Shell>
    );
}
