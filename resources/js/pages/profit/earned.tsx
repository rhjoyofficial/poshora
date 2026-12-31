import { useForm } from '@inertiajs/react';
import { useRef } from 'react';
import { Ask } from '@/kit/ask';
import { Field } from '@/kit/parts';
import { useText } from '@/kit/shared';
import { taka } from '@/kit/shop';

export type Earned = { sales: number; goods: number | null; charge: number | null; source: string | null; pay: number; left: number | null; sure: boolean; kept: boolean };

/** What one order leaves after its goods and its courier. Only people who may see cost prices get it. */
export function EarnedBox({ earned, order, base }: { earned: Earned; order: number; base: string }) {
    const t = useText();
    const box = useRef<HTMLDialogElement>(null);
    const form = useForm({ charge: '' });
    const line = (label: string, amount: number | null, unknown: string) => <div className="flex justify-between gap-3 py-1.5"><dt>{label}</dt><dd className={`text-right tabular-nums ${amount === null ? 'text-warn' : 'whitespace-nowrap'}`}>{amount === null ? unknown : `- ${taka(amount)}`}</dd></div>;

    return (
        <section>
            <h3 className="border-b border-ink pb-2 font-semibold">{t(earned.sure ? 'profit/order' : 'profit/order_wait')}</h3>
            <dl className="lg:max-w-md">
                <div className="flex justify-between gap-3 py-1.5"><dt>{t(earned.kept ? 'profit/kept' : 'order/total')}</dt><dd className="tabular-nums">{taka(earned.sales)}</dd></div>
                {line(t('profit/order_goods'), earned.goods, t('profit/order_no_goods'))}
                {line(earned.source ? `${t('profit/order_charge')}, ${t(`profit/source/${earned.source}`)}` : t('profit/order_charge'), earned.charge, t('profit/order_no_charge'))}
                {earned.pay > 0 && line(t('profit/pay'), earned.pay, '')}
                {earned.left !== null && <div className={`flex items-baseline justify-between gap-3 border-t-4 border-double border-ink pt-2 text-h3 font-semibold ${earned.left < 0 ? 'text-bad' : ''}`}><dt>{t(earned.left < 0 ? 'profit/lost' : 'profit/left')}</dt><dd className="whitespace-nowrap tabular-nums">৳ {taka(Math.abs(earned.left))}</dd></div>}
            </dl>
            {earned.source !== 'payout' && <button type="button" onClick={() => { form.reset(); form.clearErrors(); box.current?.showModal(); }} className="inline-flex min-h-11 items-center text-small font-semibold underline underline-offset-4">{t('profit/charge_change')}</button>}
            <Ask box={box} title={t('profit/charge_took')} go={t('save')} busy={form.processing} onGo={() => { form.transform((now) => ({ ...now, orders: [order] })); form.post(`${base}/accounts/charges`, { preserveScroll: true, onSuccess: () => box.current?.close() }); }}>
                <Field label={t('buying/amount')} {...(form.errors.charge ? { error: form.errors.charge } : {})} after={t('taka')} inputMode="decimal" maxLength={20} autoComplete="off" className="tabular-nums" value={form.data.charge} onChange={(event) => form.setData('charge', event.target.value)} />
            </Ask>
        </section>
    );
}
