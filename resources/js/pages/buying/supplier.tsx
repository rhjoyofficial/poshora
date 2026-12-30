import { Link, useForm } from '@inertiajs/react';
import { PencilSimpleIcon, PhoneIcon } from '@phosphor-icons/react';
import { useRef, useState } from 'react';
import { Ask } from '@/kit/ask';
import { Nothing, Pages } from '@/kit/lists';
import { Button, Choice, Field, buttonClass } from '@/kit/parts';
import { day, useShared, useText } from '@/kit/shared';
import { Shell } from '@/kit/shell';
import { taka } from '@/kit/shop';
import { ways } from './form';
import { SupplierForm } from './suppliers';

type Supplier = { id: number; name: string; phone: string; note: string | null; due: number; seen: string };
type Move = { id: number; kind: string; amount: number; day: string; how: string | null; note: string | null; purchase_id: number | null; after: number; by: string | null };
type Kind = 'payment' | 'opening' | 'corrected';

export default function OneSupplier({ supplier, moves, today, before, after }: { supplier: Supplier; moves: Move[]; today: string; before: string | null; after: string | null }) {
    const { shop, locale } = useShared();
    const t = useText();
    const base = `/s/${shop?.slug}/purchases`;
    const here = `${base}/suppliers/${supplier.id}`;
    const about = useRef<HTMLDialogElement>(null);
    const quiet = 'inline-flex min-h-11 items-center gap-2 text-small font-semibold underline underline-offset-4';

    return (
        <Shell title={supplier.name} action={<Link href={`${base}/new?supplier=${supplier.id}`} className={buttonClass()}>{t('buying/new')}</Link>}>
            <div className="grid gap-8 lg:grid-cols-[20rem_1fr] lg:gap-x-10">
                <section className="min-w-0">
                    <p className="text-muted">{t(supplier.due === 0 ? 'buying/due_none' : supplier.due > 0 ? 'buying/due_is' : 'buying/due_over')}</p>
                    {supplier.due !== 0 && <p className="text-h2 font-semibold tabular-nums">৳ {taka(Math.abs(supplier.due))}</p>}
                    <Money supplier={supplier} here={here} today={today} first={moves.length === 0} />
                    {supplier.phone && <a href={`tel:+88${supplier.phone}`} className="flex min-h-12 items-center gap-2 font-semibold tabular-nums"><PhoneIcon size={20} aria-hidden />{supplier.phone}</a>}
                    {supplier.note && <p className="text-muted wrap-anywhere">{supplier.note}</p>}
                    <button type="button" onClick={() => about.current?.showModal()} className={quiet}><PencilSimpleIcon size={18} aria-hidden />{t('buying/supplier_change')}</button>
                    <SupplierForm key={supplier.seen} box={about} to={here} known={{ name: supplier.name, phone: supplier.phone, note: supplier.note ?? '', seen: supplier.seen }} />
                </section>
                <section className="min-w-0">
                    {moves.length === 0 && <Nothing title={t('buying/moves_none')} />}
                    {moves.length > 0 && (
                        <table className="w-full border-collapse">
                            <thead><tr className="border-b border-ink text-right text-small text-muted"><th scope="col" className="py-2 text-left font-normal">{t('buying/pay_day')}</th><th scope="col" className="py-2 pl-3 font-normal">{t('buying/amount')}</th><th scope="col" className="py-2 pl-3 font-normal">{t('buying/after')}</th></tr></thead>
                            <tbody>
                                {moves.map((move) => (
                                    <tr key={move.id} className="border-b border-line text-right align-top tabular-nums">
                                        <td className="py-2.5 text-left">
                                            {move.purchase_id ? <Link href={`${base}/${move.purchase_id}`} className="relative font-semibold underline underline-offset-4 after:absolute after:-inset-x-2 after:-inset-y-2.5">{t(`buying/kinds/${move.kind}`)}</Link> : <b className="font-semibold">{t(`buying/kinds/${move.kind}`)}</b>}
                                            <span className="block text-small text-muted wrap-anywhere">{[day(move.day, locale), move.how && t(`order/ways/${move.how}`), move.note, move.by].filter(Boolean).join(', ')}</span>
                                        </td>
                                        <td className={`py-2.5 pl-3 whitespace-nowrap ${move.amount < 0 ? 'text-good' : ''}`}>{move.amount > 0 ? '+ ' : '- '}{taka(Math.abs(move.amount))}</td>
                                        <td className="py-2.5 pl-3 font-semibold whitespace-nowrap">{taka(move.after)}</td>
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

/** Paying is the daily thing. What was owed before and a wrong due are one tap further away. */
function Money({ supplier, here, today, first }: { supplier: Supplier; here: string; today: string; first: boolean }) {
    const t = useText();
    const box = useRef<HTMLDialogElement>(null);
    const [kind, setKind] = useState<Kind>('payment');
    const fresh = () => ({ amount: '', less: false, day: today, how: 'cash', note: '', key: crypto.randomUUID() });
    const form = useForm(fresh());
    const open = (to: Kind) => { setKind(to); form.setData(fresh()); form.clearErrors(); box.current?.showModal(); };
    const wrong = (name: 'amount' | 'day' | 'how' | 'note') => (form.errors[name] ? { error: form.errors[name] } : {});
    const quiet = 'inline-flex min-h-11 items-center text-small font-semibold underline underline-offset-4';
    const title = { payment: 'buying/pay', opening: 'buying/opening', corrected: 'buying/correct' }[kind];

    return (
        <div className="my-3">
            <Button type="button" className="w-full" onClick={() => open('payment')}>{t('buying/pay')}</Button>
            <button type="button" onClick={() => open(first ? 'opening' : 'corrected')} className={quiet}>{t(first ? 'buying/opening' : 'buying/correct')}</button>
            <Ask box={box} title={t(title)} go={t('save')} busy={form.processing} onGo={() => { form.transform((now) => ({ ...now, kind, how: kind === 'payment' ? now.how : null })); form.post(`${here}/money`, { preserveScroll: true, onSuccess: () => box.current?.close() }); }}>
                {kind === 'opening' && <p className="text-muted">{t('buying/opening_hint')}</p>}
                {kind === 'corrected' && <p className="text-muted">{t('buying/correct_hint')}</p>}
                {kind === 'payment' && supplier.due > 0 && <p className="text-muted">{t('buying/due_is')} ৳ {taka(supplier.due)}</p>}
                {kind === 'corrected' && <div className="flex flex-wrap gap-2"><Choice name="less" on={!form.data.less} onChoose={() => form.setData('less', false)}>{t('buying/more')}</Choice><Choice name="less" on={form.data.less} onChoose={() => form.setData('less', true)}>{t('buying/less')}</Choice></div>}
                <Field label={t('buying/amount')} {...wrong('amount')} after={t('taka')} inputMode="decimal" maxLength={20} autoComplete="off" className="tabular-nums" value={form.data.amount} onChange={(event) => form.setData('amount', event.target.value)} />
                {kind === 'payment' && (
                    <fieldset>
                        <legend className="mb-1.5 text-small font-semibold">{t('buying/how')}</legend>
                        <div className="flex flex-wrap gap-2">{ways.map((way) => <Choice key={way} name="how" on={form.data.how === way} onChoose={() => form.setData('how', way)}>{t(`order/ways/${way}`)}</Choice>)}</div>
                    </fieldset>
                )}
                <Field label={t('buying/pay_day')} {...wrong('day')} type="date" max={today} value={form.data.day} onChange={(event) => form.setData('day', event.target.value)} />
                <Field label={t(kind === 'corrected' ? 'buying/why' : 'buying/pay_note')} {...wrong('note')} maxLength={200} autoComplete="off" value={form.data.note} onChange={(event) => form.setData('note', event.target.value)} />
            </Ask>
        </div>
    );
}
