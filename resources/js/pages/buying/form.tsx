import { useForm } from '@inertiajs/react';
import { TrashIcon } from '@phosphor-icons/react';
import { useState } from 'react';
import { Finder } from '@/kit/finder';
import { Thumb } from '@/kit/lists';
import { Button, Choice, Field, Pick } from '@/kit/parts';
import { useFirstError, useShared, useText } from '@/kit/shared';
import { Editor } from '@/kit/shell';
import { count, full, latin, poisha, taka } from '@/kit/shop';

type Good = { id: number; name: string; label: string; photo: string | null; free: number | null; cost: number | null };
/** The seller knows either the price of one or of all. The other one is worked out. */
type Line = Good & { pieces: string; typed: string; by: 'one' | 'all' };
type Supplier = { id: number; name: string; due: number };
type Props = { today: string; lines: Good[]; suppliers: Supplier[]; supplier: number | null };

export const ways = ['cash', 'bkash', 'nagad', 'rocket', 'bank'];
const MOST_LINES = 50;
const NEW = 'new';

const fresh = (good: Good): Line => ({ ...good, pieces: '', typed: '', by: 'all' });
const pieces = (line: Line) => Number(line.pieces) || 0;
/** What all pieces of a line cost, or null while that is not clear. */
const all = (line: Line) => {
    const typed = poisha(line.typed);

    return typed === null ? null : line.by === 'all' ? typed : typed * pieces(line);
};
const plain = (amount: number) => (amount / 100).toFixed(amount % 100 === 0 ? 0 : 2);

export default function PurchaseForm({ today, lines: given, suppliers, supplier }: Props) {
    const { shop } = useShared();
    const t = useText();
    const base = `/s/${shop?.slug}/purchases`;
    const [lines, setLines] = useState<Line[]>(() => given.map(fresh));
    const form = useForm(() => ({ key: crypto.randomUUID(), day: today, supplier: supplier ? String(supplier) : '', new_supplier: '', transport: '', paid: '', how: 'cash', bill: '', note: '' }));
    const { data, setData } = form;
    const errors = form.errors as Record<string, string | undefined>;
    useFirstError(form.errors);

    const change = (id: number, to: Partial<Line>) => setLines((now) => now.map((line) => (line.id === id ? { ...line, ...to } : line)));
    const goods = lines.reduce((sum, line) => sum + (all(line) ?? 0), 0);
    const total = goods + (poisha(data.transport) ?? 0);
    const market = data.supplier === '';
    const paid = market ? total : poisha(data.paid) ?? 0;

    const save = () => {
        form.transform((now) => ({
            ...now, supplier: now.supplier === NEW ? null : now.supplier || null, is_new: now.supplier === NEW, new_supplier: now.supplier === NEW ? now.new_supplier : '',
            lines: lines.map((line) => { const amount = all(line); return { id: line.id, pieces: line.pieces, amount: amount === null ? line.typed : plain(amount) }; }),
        }));
        form.post(base);
    };

    return (
        <Editor title={t('buying/new')} back={base} problem={errors.lines ?? errors.key} onSave={save} actions={<><p className="mr-auto"><span className="block text-small text-muted">{t('buying/total')}</span><b className="text-h3 font-semibold tabular-nums">৳ {taka(total)}</b></p><Button busy={form.processing}>{t('buying/save')}</Button></>}>
            <section>
                {lines.length > 0 && (
                    <ul className="mb-4 border-t border-ink">
                        {lines.map((line, index) => (
                            <BoughtLine
                                key={line.id} line={line} pieces={errors[`lines.${index}.pieces`]} amount={errors[`lines.${index}.amount`]}
                                onChange={(to) => change(line.id, to)} onDrop={() => setLines((now) => now.filter((one) => one.id !== line.id))}
                            />
                        ))}
                    </ul>
                )}
                {lines.length < MOST_LINES && (
                    <Finder
                        from={`${base}/goods`} label={t('buying/add_good')} hint={t('buying/add_hint')} none={t('buying/add_none')}
                        about={(good: Good) => t('buying/in_stock', { count: count(good.free ?? 0) })} price={(good) => (good.cost === null ? '' : taka(good.cost))}
                        onPick={(good) => setLines((now) => (now.some((line) => line.id === good.id) ? now : [...now, fresh(good)]))}
                    />
                )}
            </section>

            <div className="grid gap-5 sm:grid-cols-2">
                <Pick label={t('buying/from')} error={errors.supplier} value={data.supplier} onChange={(event) => setData('supplier', event.target.value)}>
                    <option value="">{t('buying/market')}</option>
                    <option value={NEW}>{t('buying/new_supplier')}</option>
                    {suppliers.map((one) => <option key={one.id} value={one.id}>{one.name}</option>)}
                </Pick>
                {data.supplier === NEW && <Field label={t('buying/supplier_name')} error={errors.new_supplier} maxLength={80} autoComplete="off" value={data.new_supplier} onChange={(event) => setData('new_supplier', event.target.value)} />}
                <Field label={t('buying/day')} error={errors.day} type="date" max={today} value={data.day} onChange={(event) => setData('day', event.target.value)} />
                <Field label={t('buying/transport')} hint={t('buying/transport_hint')} error={errors.transport} after={t('taka')} inputMode="decimal" maxLength={20} autoComplete="off" className="tabular-nums" value={data.transport} onChange={(event) => setData('transport', event.target.value)} />
                {!market && <Field label={t('buying/paid_now')} hint={t('buying/paid_hint')} error={errors.paid} after={t('taka')} inputMode="decimal" maxLength={20} autoComplete="off" className="tabular-nums" value={data.paid} onChange={(event) => setData('paid', event.target.value)} />}
            </div>

            {paid > 0 && (
                <fieldset>
                    <legend className="mb-1.5 text-small font-semibold">{t('buying/how')}</legend>
                    <div className="flex flex-wrap gap-2">{ways.map((way) => <Choice key={way} name="how" on={data.how === way} wrong={!!errors.how} onChoose={() => setData('how', way)}>{t(`order/ways/${way}`)}</Choice>)}</div>
                    {errors.how && <p role="alert" className="mt-1.5 text-small text-bad">{errors.how}</p>}
                </fieldset>
            )}

            <div className="grid gap-5 sm:grid-cols-2">
                <Field label={t('buying/bill')} error={errors.bill} maxLength={40} autoComplete="off" value={data.bill} onChange={(event) => setData('bill', event.target.value)} />
                <Field label={t('buying/note')} error={errors.note} maxLength={200} autoComplete="off" value={data.note} onChange={(event) => setData('note', event.target.value)} />
            </div>

            <dl>
                <Sum label={t('buying/goods')} amount={goods} />
                {total > goods && <Sum label={t('buying/transport')} amount={total - goods} />}
                {!market && paid > 0 && <Sum label={t('buying/paid_now')} amount={paid} off />}
                <div className="flex items-baseline justify-between gap-3 border-t border-ink pt-2.5 text-h3 font-semibold"><dt>{t(market ? 'buying/total' : 'buying/stays_due')}</dt><dd className="tabular-nums">৳ {taka(market ? total : total - paid)}</dd></div>
            </dl>
        </Editor>
    );
}

export function Sum({ label, amount, off = false }: { label: string; amount: number; off?: boolean }) {
    return <div className="flex justify-between gap-3 py-1.5"><dt>{label}</dt><dd className="whitespace-nowrap tabular-nums">{off && '- '}{taka(amount)}</dd></div>;
}

function BoughtLine({ line, pieces: wrongPieces, amount: wrongAmount, onChange, onDrop }: { line: Line; pieces: string | undefined; amount: string | undefined; onChange: (to: Partial<Line>) => void; onDrop: () => void }) {
    const t = useText();
    const many = pieces(line);
    const sum = all(line);
    const one = sum === null || many === 0 ? null : sum / many;
    const shown = (by: Line['by']) => (line.by === by ? line.typed : by === 'all' ? (sum === null || many === 0 ? '' : plain(sum)) : one === null ? '' : plain(Math.round(one)));
    const price = (by: Line['by'], label: string) => (
        <Field label={label} {...(by === 'all' && wrongAmount ? { error: wrongAmount } : {})} inputMode="decimal" maxLength={20} autoComplete="off" className="tabular-nums" value={shown(by)} onChange={(event) => onChange({ by, typed: event.target.value })} />
    );

    return (
        <li className="border-b border-line py-3.5">
            <div className="flex items-center gap-3">
                <Thumb src={line.photo} className="h-14 w-11" />
                <span className="min-w-0 flex-1">
                    <b className="block font-semibold wrap-anywhere">{full(line)}</b>
                    <span className="text-small text-muted">{[t('buying/in_stock', { count: count(line.free ?? 0) }), line.cost !== null && t('buying/last_cost', { amount: taka(line.cost) })].filter(Boolean).join(', ')}</span>
                </span>
                <button type="button" aria-label={t('buying/drop', { name: full(line) })} onClick={onDrop} className="-mr-3 grid size-11 shrink-0 place-items-center text-muted hover:text-bad"><TrashIcon size={20} aria-hidden /></button>
            </div>
            <div className="mt-2.5 grid grid-cols-[4.5rem_1fr_1fr] items-start gap-2.5">
                <Field label={t('buying/pieces')} {...(wrongPieces ? { error: wrongPieces } : {})} inputMode="numeric" maxLength={7} autoComplete="off" className="tabular-nums" value={line.pieces} onChange={(event) => onChange({ pieces: latin(event.target.value).replace(/\D/g, '') })} />
                {price('one', t('buying/for_one'))}
                {price('all', t('buying/for_all'))}
            </div>
        </li>
    );
}
