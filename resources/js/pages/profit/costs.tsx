import { Link, useForm } from '@inertiajs/react';
import { useRef } from 'react';
import { Ask } from '@/kit/ask';
import { Badge, Nothing, Pages } from '@/kit/lists';
import { Button, Choice, Field, Pick } from '@/kit/parts';
import { day, useShared, useText } from '@/kit/shared';
import { taka } from '@/kit/shop';
import { Accounts, type Frame } from './frame';

type Row = { id: number; day: string; kind: string; amount: number; note: string | null; product: string | null; by: string | null; undone: { why: string | null; by: string | null } | null };
type Props = Frame & { today: string; sum: number; campaigns: number; products: { id: number; name: string }[]; rows: Row[]; before: string | null; after: string | null };

const kinds = ['ads', 'packing', 'staff', 'rent', 'other'];

export default function Costs({ today, sum, campaigns, products, rows, before, after, ...frame }: Props) {
    const { locale, shop } = useShared();
    const t = useText();
    const empty = rows.length === 0 && !before && campaigns === 0;
    const add = <NewCost today={today} month={frame.month} products={products} />;

    return (
        <Accounts {...frame} tab="costs" action={empty ? undefined : add}>
            {empty && <Nothing title={t('profit/cost_none')} hint={t('profit/cost_none_hint')} action={add} />}
            {!empty && (
                <div className="max-w-3xl">
                    <p className="mb-3 flex items-baseline justify-between gap-4"><span>{t('profit/cost_sum')}</span><b className="text-h3 font-semibold tabular-nums">৳ {taka(sum)}</b></p>
                    {campaigns > 0 && <p className="flex flex-wrap items-center justify-between gap-x-4 border-t border-line"><Link href={`/s/${shop?.slug}/accounts/ads?month=${frame.month}`} className="inline-flex min-h-11 items-center underline underline-offset-4">{t('ads_by/in_costs')}</Link><span className="font-semibold tabular-nums">{taka(campaigns)}</span></p>}
                    <ul className="border-t border-ink">
                        {rows.map((row) => (
                            <li key={row.id} className="grid grid-cols-[1fr_auto] items-start gap-x-4 border-b border-line py-2.5">
                                <span className="min-w-0">
                                    <b className="font-semibold wrap-anywhere">{t(`profit/kind/${row.kind}`)}{row.product && `, ${row.product}`}</b>
                                    <span className="block text-small text-muted wrap-anywhere">{[day(row.day, locale), row.note, row.by].filter(Boolean).join(', ')}</span>
                                    {row.undone && <span className="mt-1 block text-small wrap-anywhere"><Badge tone="quiet">{t('buying/is_undone')}</Badge> {[row.undone.why, row.undone.by].filter(Boolean).join(', ')}</span>}
                                </span>
                                <span className="grid justify-items-end"><span className={`font-semibold tabular-nums ${row.undone ? 'text-muted line-through' : ''}`}>{taka(row.amount)}</span>{!row.undone && <UndoCost id={row.id} />}</span>
                            </li>
                        ))}
                    </ul>
                    <Pages before={before} after={after} />
                </div>
            )}
            <Link href={`/s/${shop?.slug}/accounts/missing?month=${frame.month}`} className="mt-4 inline-flex min-h-11 items-center font-semibold underline underline-offset-4">{t('profit/filled_go')}</Link>
        </Accounts>
    );
}

function NewCost({ today, month, products }: { today: string; month: string; products: Props['products'] }) {
    const { shop } = useShared();
    const t = useText();
    const box = useRef<HTMLDialogElement>(null);
    // In an older month the form starts there, so the new line is seen at once.
    const fresh = () => ({ kind: 'ads', amount: '', day: today.startsWith(month) ? today : `${month}-01`, product: '', note: '', key: crypto.randomUUID() });
    const form = useForm(fresh());
    const wrong = (name: 'amount' | 'day' | 'product' | 'note') => (form.errors[name] ? { error: form.errors[name] } : {});

    return (
        <>
            <Button type="button" onClick={() => { form.setData(fresh()); form.clearErrors(); box.current?.showModal(); }}>{t('profit/cost_new')}</Button>
            <Ask box={box} title={t('profit/cost_new')} go={t('save')} busy={form.processing} onGo={() => form.post(`/s/${shop?.slug}/accounts/costs`, { preserveScroll: true, onSuccess: () => box.current?.close() })}>
                <fieldset>
                    <legend className="mb-1.5 text-small font-semibold">{t('profit/cost_kind')}</legend>
                    <div className="flex flex-wrap gap-2">{kinds.map((kind) => <Choice key={kind} name="kind" on={form.data.kind === kind} onChoose={() => form.setData('kind', kind)}>{t(`profit/kind/${kind}`)}</Choice>)}</div>
                </fieldset>
                <Field label={t('buying/amount')} {...wrong('amount')} after={t('taka')} inputMode="decimal" maxLength={20} autoComplete="off" className="tabular-nums" value={form.data.amount} onChange={(event) => form.setData('amount', event.target.value)} />
                {form.data.kind === 'ads' && products.length > 0 && (
                    <Pick label={t('profit/cost_product')} hint={t('profit/cost_product_hint')} {...wrong('product')} value={form.data.product} onChange={(event) => form.setData('product', event.target.value)}>
                        <option value="">{t('profit/cost_all')}</option>
                        {products.map((one) => <option key={one.id} value={one.id}>{one.name}</option>)}
                    </Pick>
                )}
                <Field label={t('buying/pay_day')} {...wrong('day')} type="date" max={today} value={form.data.day} onChange={(event) => form.setData('day', event.target.value)} />
                <Field label={t('buying/note')} {...wrong('note')} maxLength={200} autoComplete="off" value={form.data.note} onChange={(event) => form.setData('note', event.target.value)} />
            </Ask>
        </>
    );
}

function UndoCost({ id }: { id: number }) {
    const { shop } = useShared();
    const t = useText();
    const box = useRef<HTMLDialogElement>(null);
    const form = useForm({ why: '' });

    return (
        <>
            <button type="button" onClick={() => { form.reset(); form.clearErrors(); box.current?.showModal(); }} className="inline-flex min-h-11 min-w-11 items-center justify-center text-small text-muted underline underline-offset-4 hover:text-bad">{t('profit/cost_undo')}</button>
            <Ask box={box} title={t('profit/cost_undo_title')} go={t('buying/undo_go')} danger busy={form.processing} onGo={() => form.post(`/s/${shop?.slug}/accounts/costs/${id}/undo`, { preserveScroll: true, onSuccess: () => box.current?.close() })}>
                <p className="text-muted">{t('profit/cost_undo_hint')}</p>
                <Field label={t('buying/why')} {...(form.errors.why ? { error: form.errors.why } : {})} maxLength={200} autoComplete="off" value={form.data.why} onChange={(event) => form.setData('why', event.target.value)} />
            </Ask>
        </>
    );
}
