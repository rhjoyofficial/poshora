import { Link, useForm } from '@inertiajs/react';
import { useRef } from 'react';
import { Ask } from '@/kit/ask';
import { Button, Field } from '@/kit/parts';
import { useText } from '@/kit/shared';
import { count, latin, poisha, taka } from '@/kit/shop';
import type { Order } from './kinds';

/** What the buyer gave back at the door, until somebody has opened the parcel. */
export function CameBack({ order, base }: { order: Order; base: string }) {
    const t = useText();
    const part = order.part;
    if (!part || (part.pieces === 0 && !part.told)) return null;
    if (part.pieces === 0) return <p className="rounded-box bg-warn-soft px-3.5 py-3 font-semibold text-warn">{t('order/part/told')}</p>;

    return (<>
        <p className={`flex flex-wrap items-center justify-between gap-x-4 rounded-box px-3.5 py-2 ${part.waits ? 'bg-warn-soft' : 'bg-sunken'}`}>
            <span className={part.waits ? 'font-semibold text-warn' : ''}>{t(part.waits ? 'order/part/waits' : 'order/part/done', { count: count(part.pieces) })}</span>
            {part.opens && <Link href={`${base}/returns/${order.id}`} className="inline-flex min-h-11 items-center font-semibold underline underline-offset-4">{t(part.waits ? 'order/part/open' : 'order/part/see')}</Link>}
        </p>
        {part.over > 0 && <p className="rounded-box bg-warn-soft px-3.5 py-3 text-warn">{t('order/part/give_back', { amount: taka(part.over) })}</p>}
    </>);
}

/** Pieces and money in one question, because neither is true without the other. */
export function TakePart({ order, here, keep }: { order: Order; here: string; keep: string }) {
    const t = useText();
    const box = useRef<HTMLDialogElement>(null);
    const form = useForm<{ seen: number; back: Record<string, string>; took: string; keep: string }>({ seen: order.version, back: {}, took: '', keep });
    // Written by the person, it stays as it is.
    const typed = useRef(false);
    const errors = form.errors as Record<string, string | undefined>;
    const wrong = errors.back ?? Object.entries(errors).find(([name]) => name.startsWith('back.'))?.[1];

    const asked = order.part?.asked ?? 0;
    const paid = order.paid ?? 0;
    // The share of what stays in what was agreed, so a coupon counts for both. The same sum as on the server.
    const due = (back: Record<string, string>) => {
        const kept = order.lines.reduce((sum, line) => sum + (line.price ?? 0) * Math.max(0, line.quantity - Number(back[line.id] ?? 0)), 0);
        const all = order.subtotal ?? 0;

        return (all === 0 ? 0 : Math.round(((all - (order.discount ?? 0) - (order.lowered ?? 0)) * kept) / all / 100) * 100) + (order.delivery ?? 0);
    };
    const guess = (back: Record<string, string>) => taka(Math.min(asked, Math.max(0, due(back) - paid)));
    const over = Object.values(form.data.back).some((pieces) => Number(pieces) > 0) ? paid + (poisha(form.data.took) ?? 0) - due(form.data.back) : 0;
    const change = (id: number, value: string) => {
        const back = { ...form.data.back, [id]: latin(value).replace(/\D/g, '') };
        form.setData({ ...form.data, back, took: typed.current ? form.data.took : guess(back) });
    };

    return (
        <>
            <Button type="button" look="plain" onClick={() => { typed.current = false; form.setData({ seen: order.version, back: {}, took: taka(asked), keep }); form.clearErrors(); box.current?.showModal(); }} className="flex-1 lg:flex-none">{t('order/part/go')}</Button>
            <Ask box={box} title={t('order/part/title')} go={t('order/part/save')} busy={form.processing} onGo={() => form.post(`${here}/part`, { preserveScroll: true, onSuccess: () => box.current?.close() })}>
                {errors.seen && <p role="alert" className="text-bad">{errors.seen}</p>}
                {order.lines.map((line) => (
                    <div key={line.id} className="grid grid-cols-[1fr_6rem] items-start gap-3">
                        <p className="min-w-0 pt-1 wrap-anywhere"><b className="font-semibold">{[line.name, line.label].filter(Boolean).join(', ')}</b><span className="block text-small text-muted">{t('order/part/of', { count: count(line.quantity) })}</span></p>
                        <input
                            aria-label={[line.name, line.label].filter(Boolean).join(', ')} aria-invalid={!!wrong} aria-describedby={wrong ? 'part-wrong' : undefined}
                            inputMode="numeric" maxLength={4} autoComplete="off" placeholder="0" value={form.data.back[line.id] ?? ''} onChange={(event) => change(line.id, event.target.value)}
                            className="min-h-12 w-full rounded-box border border-line bg-surface px-3.5 text-right tabular-nums outline-none placeholder:text-muted focus:border-ink focus:ring-1 focus:ring-ink aria-invalid:border-bad"
                        />
                    </div>
                ))}
                {wrong && <p id="part-wrong" role="alert" className="text-small text-bad">{wrong}</p>}
                <Field
                    label={t('order/part/took')} hint={t('order/part/took_hint', { amount: taka(asked) })} {...(errors.took ? { error: errors.took } : {})} after="৳" inputMode="decimal" maxLength={20} autoComplete="off"
                    value={form.data.took} aria-invalid={!!errors.took || poisha(form.data.took) === null} onChange={(event) => { typed.current = true; form.setData('took', event.target.value); }}
                />
                {over > 0 && <p aria-live="polite" className="rounded-box bg-warn-soft px-3.5 py-2.5 text-warn">{t('order/part/too_much', { amount: taka(over) })}</p>}
            </Ask>
        </>
    );
}
