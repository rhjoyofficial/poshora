import { Link, useForm } from '@inertiajs/react';
import { useRef } from 'react';
import { Ask } from '@/kit/ask';
import { Badge, Thumb } from '@/kit/lists';
import { Button, Field, buttonClass } from '@/kit/parts';
import { day, useShared, useText, when } from '@/kit/shared';
import { Shell, Stale } from '@/kit/shell';
import { count, full, latin, taka } from '@/kit/shop';
import { Sum } from './form';

type Line = { id: number; name: string; label: string; pieces: number; amount: number; share: number; gone: number; photo: string | null };
type Purchase = {
    id: number; day: string; goods: number; transport: number; paid: number; how: string | null; bill: string | null; note: string | null; total: number; by: string | null; at: string;
    undone_at: string | null; undone_why: string | null; undone_by: string | null; supplier: { id: number; name: string; due: number } | null; gone: number; gone_amount: number; lines: Line[];
};

export default function OnePurchase({ purchase, today }: { purchase: Purchase; today: string }) {
    const { shop, locale } = useShared();
    const t = useText();
    const base = `/s/${shop?.slug}/purchases`;
    const undone = purchase.undone_at !== null;
    const left = purchase.lines.some((line) => line.gone < line.pieces);

    return (
        <Shell title={t('buying/one', { day: day(purchase.day, locale) })} action={<Link href={base} className={buttonClass('plain')}>{t('buying/title')}</Link>}>
            <div className="grid max-w-4xl gap-6">
                <div className="flex flex-wrap items-baseline gap-x-3 gap-y-1">
                    {purchase.supplier
                        ? <Link href={`${base}/suppliers/${purchase.supplier.id}`} className="inline-flex min-h-11 items-center text-h3 font-semibold underline underline-offset-4 wrap-anywhere">{purchase.supplier.name}</Link>
                        : <p className="text-h3 font-semibold">{t('buying/market')}</p>}
                    {undone && <Badge tone="bad">{t('buying/is_undone')}</Badge>}
                    <p className="w-full text-small text-muted wrap-anywhere">{[purchase.bill && `${t('buying/bill')} ${purchase.bill}`, purchase.by && t('buying/by', { name: purchase.by }), when(purchase.at, locale)].filter(Boolean).join(', ')}</p>
                </div>
                {undone && <p className="rounded-box bg-bad-soft px-3.5 py-3 wrap-anywhere">{t('buying/undone_by', { name: purchase.undone_by ?? '', why: purchase.undone_why ?? '' })}</p>}
                {purchase.note && <p className="wrap-anywhere">{purchase.note}</p>}

                <div>
                    <p aria-hidden className="hidden pb-1.5 text-right text-small text-muted sm:grid sm:grid-cols-[1fr_5rem_7rem_6rem_7rem] sm:gap-3"><span className="text-left">{t('buying/goods')}</span><span>{t('buying/pieces')}</span><span>{t('buying/col_price')}</span><span>{t('buying/col_transport')}</span><span>{t('buying/col_cost')}</span></p>
                    <ul className="border-t border-ink">
                        {purchase.lines.map((line) => (
                            <li key={line.id} className="grid grid-cols-[1fr_auto] items-center gap-3 border-b border-line py-2.5 text-right tabular-nums sm:grid-cols-[1fr_5rem_7rem_6rem_7rem]">
                                <span className="flex min-w-0 items-center gap-3 text-left">
                                    <Thumb src={line.photo} className="h-14 w-11" />
                                    <span className="min-w-0"><b className="block font-semibold wrap-anywhere">{full(line)}</b>{line.gone > 0 && <span className="text-small text-bad">{t('buying/gone', { count: count(line.gone) })}</span>}</span>
                                </span>
                                <span className="hidden sm:block">{count(line.pieces)}</span>
                                <span className="hidden sm:block">{taka(line.amount)}</span>
                                <span className="hidden sm:block">{taka(line.share)}</span>
                                <span><span className="block text-small text-muted sm:hidden">{count(line.pieces)} × {taka(line.amount / line.pieces)}</span><span className="block text-small text-muted sm:hidden">{t('buying/col_cost')}</span><b className="font-semibold">{taka((line.amount + line.share) / line.pieces)}</b></span>
                            </li>
                        ))}
                    </ul>
                </div>

                <dl className="sm:ml-auto sm:w-80">
                    <Sum label={t('buying/goods')} amount={purchase.goods} />
                    {purchase.transport > 0 && <Sum label={t('buying/transport')} amount={purchase.transport} />}
                    <div className="flex items-baseline justify-between gap-3 border-t border-ink pt-2.5 text-h3 font-semibold"><dt>{t('buying/total')}</dt><dd className="tabular-nums">৳ {taka(purchase.total)}</dd></div>
                    {purchase.paid > 0 && <div className="pt-1.5"><Sum label={`${t('buying/paid_then')}${purchase.how ? `, ${t(`order/ways/${purchase.how}`)}` : ''}`} amount={purchase.paid} /></div>}
                    {purchase.gone > 0 && <Sum label={t('buying/gone_money')} amount={purchase.gone_amount} />}
                </dl>

                {!undone && (
                    <div className="flex flex-wrap gap-2.5">
                        {left && <SendBack purchase={purchase} today={today} here={`${base}/${purchase.id}`} />}
                        {purchase.gone === 0 && <Undo here={`${base}/${purchase.id}`} />}
                    </div>
                )}
            </div>
        </Shell>
    );
}

function SendBack({ purchase, today, here }: { purchase: Purchase; today: string; here: string }) {
    const t = useText();
    const box = useRef<HTMLDialogElement>(null);
    const form = useForm<{ pieces: Record<string, string>; day: string; seen: number }>({ pieces: {}, day: today, seen: purchase.gone });
    const errors = form.errors as Record<string, string | undefined>;
    const open = () => { form.setData({ pieces: {}, day: today, seen: purchase.gone }); form.clearErrors(); box.current?.showModal(); };

    return (
        <>
            <Button type="button" look="plain" onClick={open}>{t('buying/send_back')}</Button>
            <Ask box={box} title={t('buying/send_back')} go={t('buying/back_go')} busy={form.processing} onGo={() => form.post(`${here}/back`, { preserveScroll: true, onSuccess: () => box.current?.close() })}>
                <p className="text-muted">{t(purchase.supplier ? 'buying/send_back_hint' : 'buying/send_back_market')}</p>
                {purchase.lines.filter((line) => line.gone < line.pieces).map((line) => (
                    <Field
                        key={line.id} label={full(line)} {...(errors[`pieces.${line.id}`] ? { error: errors[`pieces.${line.id}`] } : {})} after={t('buying/of', { count: count(line.pieces - line.gone) })} inputMode="numeric" maxLength={7} autoComplete="off" className="tabular-nums"
                        value={form.data.pieces[line.id] ?? ''} onChange={(event) => form.setData('pieces', { ...form.data.pieces, [line.id]: latin(event.target.value).replace(/\D/g, '') })}
                    />
                ))}
                <Field label={t('buying/back_day')} {...(errors.day ? { error: errors.day } : {})} type="date" min={purchase.day} max={today} value={form.data.day} onChange={(event) => form.setData('day', event.target.value)} />
                {errors.pieces && <Stale text={errors.pieces} />}
            </Ask>
        </>
    );
}

function Undo({ here }: { here: string }) {
    const t = useText();
    const box = useRef<HTMLDialogElement>(null);
    const form = useForm({ why: '' });

    return (
        <>
            <Button type="button" look="danger" onClick={() => { form.reset(); form.clearErrors(); box.current?.showModal(); }}>{t('buying/undo')}</Button>
            <Ask box={box} title={t('buying/undo_title')} go={t('buying/undo_go')} danger busy={form.processing} onGo={() => form.post(`${here}/undo`, { preserveScroll: true, onSuccess: () => box.current?.close() })}>
                <p className="text-muted">{t('buying/undo_hint')}</p>
                <Field label={t('buying/why')} {...(form.errors.why ? { error: form.errors.why } : {})} maxLength={200} autoComplete="off" value={form.data.why} onChange={(event) => form.setData('why', event.target.value)} />
            </Ask>
        </>
    );
}
