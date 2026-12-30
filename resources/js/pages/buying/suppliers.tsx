import { Link, useForm } from '@inertiajs/react';
import { CaretRightIcon } from '@phosphor-icons/react';
import { type RefObject, useRef } from 'react';
import { Ask } from '@/kit/ask';
import { Nothing, Pages, Search } from '@/kit/lists';
import { Button, Field } from '@/kit/parts';
import { useShared, useText } from '@/kit/shared';
import { Shell, Stale } from '@/kit/shell';
import { taka } from '@/kit/shop';

type Row = { id: number; name: string; phone: string; due: number };
type Known = { name: string; phone: string; note: string; seen?: string };

export default function Suppliers({ search, due, rows, before, after }: { search: string; due: number; rows: Row[]; before: string | null; after: string | null }) {
    const { shop } = useShared();
    const t = useText();
    const base = `/s/${shop?.slug}/purchases/suppliers`;
    const box = useRef<HTMLDialogElement>(null);
    const add = <Button type="button" onClick={() => box.current?.showModal()}>{t('buying/supplier_add')}</Button>;
    const empty = rows.length === 0 && !search && !before;

    return (
        <Shell title={t('buying/suppliers')} action={empty ? undefined : <><Search value={search} label={t('search')} hint={t('buying/supplier_name')} />{add}</>}>
            {empty && <Nothing title={t('buying/supplier_none')} hint={t('buying/supplier_none_hint')} action={add} />}
            {!empty && due > 0 && <p className="mb-4 flex max-w-4xl items-baseline justify-between gap-4"><span>{t('buying/you_owe')}</span><b className="text-h3 font-semibold tabular-nums">৳ {taka(due)}</b></p>}
            {!empty && rows.length === 0 && <Nothing title={t('order/none_found')} />}
            {rows.length > 0 && (
                <ul className="max-w-4xl border-t border-ink">
                    {rows.map((row) => (
                        <li key={row.id} className="border-b border-line">
                            <Link href={`${base}/${row.id}`} className="grid min-h-17 grid-cols-[1fr_auto_auto] items-center gap-x-3 py-2.5 hover:bg-sunken">
                                <span className="min-w-0"><b className="block font-semibold wrap-anywhere">{row.name}</b>{row.phone && <span className="text-small text-muted tabular-nums">{row.phone}</span>}</span>
                                <Due due={row.due} />
                                <CaretRightIcon size={20} className="text-muted" aria-hidden />
                            </Link>
                        </li>
                    ))}
                </ul>
            )}
            <div className="max-w-4xl"><Pages before={before} after={after} /></div>
            <SupplierForm box={box} to={base} known={{ name: '', phone: '', note: '' }} />
        </Shell>
    );
}

/** What stands open between the shop and a supplier, in words when it is nothing. */
export function Due({ due }: { due: number }) {
    const t = useText();

    return due === 0
        ? <span className="text-small text-muted">{t('buying/due_none')}</span>
        : <span className="text-right"><span className="block text-small text-muted">{t(due > 0 ? 'buying/due_is' : 'buying/due_over')}</span><b className="font-semibold tabular-nums">{taka(Math.abs(due))}</b></span>;
}

export function SupplierForm({ box, to, known }: { box: RefObject<HTMLDialogElement | null>; to: string; known: Known }) {
    const t = useText();
    const form = useForm<Known>(known);
    const errors = form.errors as Record<string, string | undefined>;
    const field = (name: 'name' | 'phone' | 'note', label: string, most: number, type = 'text') => (
        <Field label={label} {...(errors[name] ? { error: errors[name] } : {})} type={type} maxLength={most} autoComplete="off" value={form.data[name]} onChange={(event) => form.setData(name, event.target.value)} />
    );
    // The stamp comes from the page, so a second change after the first one is not refused.
    const save = () => { form.transform((now) => ({ ...now, ...(known.seen ? { seen: known.seen } : {}) })); form.post(to, { preserveScroll: true, onSuccess: () => box.current?.close() }); };

    return (
        <Ask box={box} title={t(known.name ? 'buying/supplier_change' : 'buying/supplier_add')} go={t('save')} busy={form.processing} onGo={save}>
            {field('name', t('buying/supplier_name'), 80)}
            {field('phone', t('buying/phone'), 20, 'tel')}
            {field('note', t('buying/note'), 200)}
            {errors.seen && <Stale text={errors.seen} reload={to} />}
        </Ask>
    );
}
