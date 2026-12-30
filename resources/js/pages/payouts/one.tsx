import { Link, router, useForm } from '@inertiajs/react';
import { type ReactNode, useRef, useState } from 'react';
import { Ask } from '@/kit/ask';
import { Badge } from '@/kit/lists';
import { Button, Copy, Field, Pick, buttonClass } from '@/kit/parts';
import { day, useShared, useText, when } from '@/kit/shared';
import { Shell, Stale } from '@/kit/shell';
import { count, taka } from '@/kit/shop';
import { LetGo } from './let-go';
import { SheetInput } from './sheet';

type Parcel = { id: number; order: number | null; number: number; name: string; code: string | null; collect: number };
type Row = { place: number; code: string | null; about: string | null; collected: number; charge: number; paid: number; faults: string[]; short: number; due: number | null; parcel: Parcel | null };
type Missing = Parcel & { charge: number | null; owed: number; days: number };
type Seen = {
    seen?: string; said: number | null; unread: boolean; sums: { collected: number; charge: number; paid: number };
    wrong: Row[]; wrong_count: number; right: Row[]; right_count: number; missing: Missing[]; missing_count: number; claim: { amount: number; text: string } | null;
};
type Payout = {
    id: number; courier: string; reference: string; day: string; received: number; state: 'open' | 'closed' | 'turned'; file_name: string; by: string | null; at: string;
    turned_at: string | null; turned_why: string | null; turned_by: string | null; headings?: string[]; columns?: Record<string, string>;
} & ({ enough: false } | ({ enough: true } & Seen));

const words = ['code', 'about', 'collected', 'charge', 'fee', 'return', 'paid'] as const;

export default function OnePayout({ payout }: { payout: Payout }) {
    const { shop, locale } = useShared();
    const t = useText();
    const base = `/s/${shop?.slug}/payouts`;
    const here = `${base}/${payout.id}`;
    const [choosing, setChoosing] = useState(false);
    const form = useForm({ seen: '' });
    const errors = form.errors as Record<string, string | undefined>;
    const open = payout.state === 'open';

    return (
        <Shell title={t('payouts/one', { courier: payout.courier })} action={<Link href={base} className={buttonClass('plain')}>{t('payouts/title')}</Link>}>
            <div className="grid gap-6">
                <div>
                    <p className="flex flex-wrap items-center gap-x-3 gap-y-1 font-semibold wrap-anywhere">{day(payout.day, locale)}, {payout.reference}{payout.state !== 'closed' && <Badge tone={open ? 'warn' : 'quiet'}>{t(`payouts/is_${payout.state}`)}</Badge>}</p>
                    <p className="text-small text-muted wrap-anywhere">{[payout.file_name, payout.by, when(payout.at, locale)].filter(Boolean).join(', ')}</p>
                    {payout.state === 'turned' && <p className="mt-3 max-w-3xl rounded-box bg-sunken px-3.5 py-3 wrap-anywhere">{t('payouts/turned_by', { name: payout.turned_by ?? '', why: payout.turned_why ?? '' })}</p>}
                </div>

                {(!payout.enough || choosing) && <Columns payout={payout} here={here} {...(payout.enough ? { onDone: () => setChoosing(false) } : {})} />}

                {payout.enough && !choosing && (
                    <div className="grid gap-8 xl:grid-cols-[minmax(0,1fr)_20rem] xl:gap-10">
                        <aside className="grid content-start gap-5 xl:order-last">
                            <Sums payout={payout} />
                            {payout.claim && <Claim claim={payout.claim} courier={payout.courier} />}
                            {open && (
                                <form noValidate className="grid gap-2.5" onSubmit={(event) => { event.preventDefault(); form.transform(() => ({ seen: payout.seen ?? '' })); form.post(`${here}/close`, { preserveScroll: true }); }}>
                                    {payout.unread && <Stale text={t('payouts/unread')} />}
                                    {errors.payout && <Stale text={errors.payout} />}
                                    <Button busy={form.processing} disabled={payout.unread} className="w-full">{t('payouts/close')}</Button>
                                    <p className="text-small text-muted">{t('payouts/close_hint')}</p>
                                </form>
                            )}
                        </aside>
                        <div className="grid min-w-0 content-start gap-9">
                            <Rows payout={payout} />
                        </div>
                    </div>
                )}

                {open && (
                    <div className="flex flex-wrap gap-2.5 border-t border-line pt-5">
                        {payout.enough && !choosing && <Button type="button" look="plain" onClick={() => setChoosing(true)}>{t('payouts/columns')}</Button>}
                        <OtherFile here={here} />
                        <Remove here={here} />
                    </div>
                )}
                {payout.state === 'closed' && <div className="border-t border-line pt-5"><Turn here={here} /></div>}
            </div>
        </Shell>
    );
}

/** What the file says in all, and what really came. */
function Sums({ payout }: { payout: Extract<Payout, { enough: true }> }) {
    const t = useText();
    const off = payout.received - payout.sums.paid;
    const line = 'flex items-baseline justify-between gap-4 border-t border-line py-2.5';

    return (
        <dl className="tabular-nums">
            <div className={`${line} border-t-0 pt-0`}><dt>{t('payouts/sum_collected')}</dt><dd>{taka(payout.sums.collected)}</dd></div>
            <div className={line}><dt>{t('payouts/sum_charge')}</dt><dd>- {taka(payout.sums.charge)}</dd></div>
            <div className="flex items-baseline justify-between gap-4 border-t border-ink py-2.5 font-semibold"><dt>{t('payouts/sum_paid')}</dt><dd>{payout.sums.paid < 0 ? '- ' : ''}{taka(Math.abs(payout.sums.paid))}</dd></div>
            <div className={line}><dt>{t('payouts/sum_received')}</dt><dd>{taka(payout.received)}</dd></div>
            <div className={`flex items-baseline justify-between gap-4 border-t-4 border-double border-ink pt-3 text-h3 font-semibold ${off === 0 ? 'text-good' : 'text-bad'}`}><dt>{t(off === 0 ? 'payouts/even' : off < 0 ? 'payouts/came_less' : 'payouts/came_more')}</dt>{off !== 0 && <dd>৳ {taka(Math.abs(off))}</dd>}</div>
            {payout.said !== null && payout.said !== payout.sums.paid && <p className="mt-2 text-small text-bad">{t('payouts/said', { amount: taka(payout.said) })}</p>}
        </dl>
    );
}

function Claim({ claim, courier }: { claim: { amount: number; text: string }; courier: string }) {
    const t = useText();

    return (
        <section className="rounded-box bg-bad-soft px-3.5 py-3">
            <h2 className="flex items-baseline justify-between gap-4 font-semibold"><span>{t('payouts/claim', { courier })}</span><span className="tabular-nums">৳ {taka(claim.amount)}</span></h2>
            <details className="mt-1">
                <summary className="inline-flex min-h-11 cursor-pointer items-center font-semibold underline underline-offset-4">{t('payouts/claim_read')}</summary>
                <p className="mb-1 max-h-72 overflow-y-auto text-small whitespace-pre-line wrap-anywhere">{claim.text}</p>
            </details>
            <div className="-ml-2"><Copy text={claim.text} label={t('payouts/claim_text')} /></div>
        </section>
    );
}

function Rows({ payout }: { payout: Extract<Payout, { enough: true }> }) {
    const t = useText();
    const none = payout.wrong_count + payout.missing_count === 0;

    return (
        <>
            {none && <p className="border-l-3 border-good pl-3.5 text-h3 font-semibold">{t('payouts/all_right', { count: count(payout.right_count) })}</p>}
            {payout.missing_count > 0 && (
                <Part title={t('payouts/missing', { count: count(payout.missing_count) })} hint={t('payouts/missing_hint')} more={payout.missing_count - payout.missing.length}>
                    {payout.missing.map((one) => (
                        <Line key={one.id} parcel={one} code={one.code} numbers={[one.collect, one.charge]} paid={0} bad>
                            <Badge tone="bad">{t('payouts/fault/missing')}</Badge><span className="text-small text-muted">{t('payouts/waits', { amount: taka(one.owed), when: one.days === 0 ? t('payouts/today') : t('payouts/ago', { days: count(one.days) }) })}</span>
                        </Line>
                    ))}
                </Part>
            )}
            {payout.wrong_count > 0 && (
                <Part title={t('payouts/wrong', { count: count(payout.wrong_count) })} more={payout.wrong_count - payout.wrong.length}>
                    {payout.wrong.map((row) => (
                        <Line key={row.place} parcel={row.parcel} code={row.code ?? row.about} place={row.place} numbers={[row.collected, row.charge]} paid={row.paid} bad>
                            {row.faults.map((fault) => <Badge key={fault} tone="bad">{t(`payouts/fault/${fault}`)}</Badge>)}
                            <span className="w-full text-small text-muted">{row.faults.map((fault) => t(`payouts/why/${fault}`, { collect: taka(row.parcel?.collect ?? 0), charge: taka(row.due ?? 0) })).join(' ')}</span>
                            {payout.state === 'closed' && row.parcel && row.short > 0 && <LetGo parcel={row.parcel.id} number={row.parcel.number} owed={row.short} />}
                        </Line>
                    ))}
                </Part>
            )}
            {payout.right_count > 0 && (
                <details open={none}>
                    <summary className="inline-flex min-h-11 cursor-pointer items-center text-h3 font-semibold">{t('payouts/right', { count: count(payout.right_count) })}</summary>
                    <Part more={payout.right_count - payout.right.length}>
                        {payout.right.map((row) => <Line key={row.place} parcel={row.parcel} code={row.code ?? row.about} numbers={[row.collected, row.charge]} paid={row.paid} />)}
                    </Part>
                </details>
            )}
        </>
    );
}

function Part({ title, hint, more, children }: { title?: string; hint?: string; more: number; children: ReactNode }) {
    const t = useText();

    return (
        <section>
            {title && <h2 className="text-h3 font-semibold">{title}</h2>}
            {hint && <p className="text-small text-muted">{hint}</p>}
            <p aria-hidden className="mt-2 hidden grid-cols-[1fr_6rem_5rem_6rem] gap-3 pb-1.5 text-right text-small text-muted sm:grid"><span className="text-left">{t('payouts/parcel')}</span><span>{t('payouts/col_collected')}</span><span>{t('payouts/col_charge')}</span><span>{t('payouts/col_paid')}</span></p>
            <ul className="mt-2 border-t border-ink sm:mt-0">{children}</ul>
            {more > 0 && <p className="pt-3 text-muted">{t('payouts/more', { count: count(more) })}</p>}
        </section>
    );
}

function Line({ parcel, code, place, numbers: [collected, charge], paid, bad = false, children }: { parcel: Parcel | null; code: string | null; place?: number; numbers: [number, number | null]; paid: number; bad?: boolean; children?: ReactNode }) {
    const { shop } = useShared();
    const t = useText();

    return (
        <li className="border-b border-line py-2.5">
            <div className="grid grid-cols-[1fr_auto] items-start gap-x-3 text-right tabular-nums sm:grid-cols-[1fr_6rem_5rem_6rem]">
                <div className="min-w-0 text-left">
                    {parcel
                        ? <>{parcel.order ? <Link href={`/s/${shop?.slug}/orders/${parcel.order}`} className="relative font-semibold underline underline-offset-4 after:absolute after:-inset-x-1 after:-inset-y-2">{parcel.number}</Link> : <b className="font-semibold">{parcel.number}</b>} <span className="wrap-anywhere">{parcel.name}</span></>
                        : <b className="font-semibold">{t('payouts/line', { place: place ?? 0 })}</b>}
                    {code && <span className="block text-small text-muted wrap-anywhere">{code}</span>}
                    <span className="block text-small text-muted sm:hidden">{t('payouts/col_collected')} {taka(collected)}, {t('payouts/col_charge')} {charge === null ? '?' : taka(charge)}</span>
                </div>
                <span className="hidden sm:block">{taka(collected)}</span>
                <span className="hidden sm:block">{charge === null ? '?' : taka(charge)}</span>
                <span><span className="block text-small text-muted sm:hidden">{t('payouts/col_paid')}</span><b className={`font-semibold ${bad ? 'text-bad' : ''}`}>{paid < 0 ? '- ' : ''}{taka(Math.abs(paid))}</b></span>
            </div>
            {children && <div className="mt-1.5 flex flex-wrap items-center gap-x-2.5 gap-y-1">{children}</div>}
        </li>
    );
}

/** Asked once for a courier: which of their columns is what. */
function Columns({ payout, here, onDone }: { payout: Payout; here: string; onDone?: () => void }) {
    const t = useText();
    const form = useForm<{ columns: Record<string, string> }>({ columns: Object.fromEntries(words.map((word) => [word, payout.columns?.[word] ?? ''])) });
    const errors = form.errors as Record<string, string | undefined>;

    if ((payout.headings ?? []).length === 0) return <Stale text={t('payouts/no_headings')} />;

    return (
        <form noValidate className="grid max-w-xl gap-4" onSubmit={(event) => { event.preventDefault(); form.post(`${here}/columns`, { preserveScroll: true, onSuccess: () => onDone?.() }); }}>
            <div><h2 className="text-h3 font-semibold">{t('payouts/which', { courier: payout.courier })}</h2><p className="mt-1 text-muted">{t('payouts/which_hint')}</p></div>
            {words.map((word) => (
                <Pick key={word} label={t(`payouts/word/${word}`)} value={form.data.columns[word] ?? ''} onChange={(event) => form.setData('columns', { ...form.data.columns, [word]: event.target.value })}>
                    <option value="">{t('payouts/not_there')}</option>
                    {[...new Set(payout.headings)].map((heading) => <option key={heading} value={heading}>{heading}</option>)}
                </Pick>
            ))}
            {errors.columns && <Stale text={errors.columns} />}
            <div className="flex flex-wrap gap-2.5"><Button busy={form.processing}>{t('payouts/which_go')}</Button>{onDone && <Button type="button" look="plain" onClick={onDone}>{t('order/not_now')}</Button>}</div>
        </form>
    );
}

function OtherFile({ here }: { here: string }) {
    const t = useText();
    const box = useRef<HTMLDialogElement>(null);
    const form = useForm<{ file: File | null }>({ file: null });

    return (
        <>
            <Button type="button" look="plain" onClick={() => { form.clearErrors(); box.current?.showModal(); }}>{t('payouts/other_file')}</Button>
            <Ask box={box} title={t('payouts/other_file')} go={t('payouts/look')} busy={form.processing} onGo={() => form.post(`${here}/file`, { onSuccess: () => box.current?.close() })}>
                <SheetInput error={form.errors.file ?? (form.errors as Record<string, string | undefined>).reference} onFile={(file) => form.setData('file', file)} />
            </Ask>
        </>
    );
}

function Remove({ here }: { here: string }) {
    const t = useText();
    const box = useRef<HTMLDialogElement>(null);

    return (
        <>
            <Button type="button" look="danger" onClick={() => box.current?.showModal()}>{t('payouts/remove')}</Button>
            <Ask box={box} title={t('payouts/remove_title')} go={t('payouts/remove')} danger onGo={() => router.delete(here)}><p className="text-muted">{t('payouts/remove_hint')}</p></Ask>
        </>
    );
}

function Turn({ here }: { here: string }) {
    const t = useText();
    const box = useRef<HTMLDialogElement>(null);
    const form = useForm({ why: '' });

    return (
        <>
            <Button type="button" look="danger" onClick={() => { form.reset(); form.clearErrors(); box.current?.showModal(); }}>{t('payouts/turn')}</Button>
            <Ask box={box} title={t('payouts/turn_title')} go={t('payouts/turn_go')} danger busy={form.processing} onGo={() => form.post(`${here}/turn`, { preserveScroll: true, onSuccess: () => box.current?.close() })}>
                <p className="text-muted">{t('payouts/turn_hint')}</p>
                <Field label={t('buying/why')} {...(form.errors.why ? { error: form.errors.why } : {})} maxLength={200} autoComplete="off" value={form.data.why} onChange={(event) => form.setData('why', event.target.value)} />
            </Ask>
        </>
    );
}
