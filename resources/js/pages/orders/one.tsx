import { Link, router, useForm } from '@inertiajs/react';
import { ArrowLeftIcon, CaretDownIcon, ChatTextIcon, CopyIcon, PencilSimpleIcon, PhoneIcon, PrinterIcon, WarningIcon } from '@phosphor-icons/react';
import { useRef, useState } from 'react';
import { Ask } from '@/kit/ask';
import { ToBin } from '@/kit/bin';
import { Badge, Thumb } from '@/kit/lists';
import { Area, Button, Choice, Field, buttonClass } from '@/kit/parts';
import { day, useShared, useText, when } from '@/kit/shared';
import { Stale } from '@/kit/shell';
import { count, taka } from '@/kit/shop';
import { type Box, CourierBox } from '../couriers/parcel';
import { type Box as Calls, CallsBox } from '../calls/box';
import { type NewsBox, NewsLine } from '../messages/box';
import { OneClaim } from '../payments/claims';
import { Tries } from '../payments/tries';
import { type Earned, EarnedBox } from '../profit/earned';
import { type Asked, AskedBox } from '../returns/asked';
import { Around, Reach } from './around';
import { CameFrom } from './from';
import { CameBack, TakePart } from './part';
import { type Line, type Order, type Said, type State, tones } from './kinds';

const ways = ['bkash', 'nagad', 'rocket', 'upay', 'cellfin', 'bank', 'cash'];
const quiet = 'inline-flex min-h-11 items-center gap-2 text-small font-semibold underline underline-offset-4';

export function OneOrder({ order, courier, sms, calls, earned, asked, keep, base }: { order: Order; courier: Box | null; sms: NewsBox | null; calls: Calls | null; earned: Earned | null; asked: Asked[]; keep: string; base: string }) {
    const { shop } = useShared();
    const t = useText();
    const here = `${base}/${order.id}`;
    const all = order.total !== undefined;
    const tel = `+88${order.phone}`;

    return (
        <article className="flex min-h-dvh flex-col lg:min-h-[calc(100dvh-10rem)]">
            <header className="flex min-h-16 items-center gap-1 px-0 pt-2 lg:hidden">
                <Link href={`${base}?${keep}`} aria-label={t('back')} className="-ml-3 grid size-12 shrink-0 place-items-center rounded-box hover:bg-sunken"><ArrowLeftIcon size={24} aria-hidden /></Link>
                <h1 className="min-w-0 flex-1 text-h3 font-semibold">{t('order/number', { number: order.number })}</h1>
                <a href={`${base}/print?paper=label&ids=${order.id}`} aria-label={t('order/print')} className="-mr-3 grid size-12 place-items-center rounded-box hover:bg-sunken"><PrinterIcon size={24} aria-hidden /></a>
            </header>

            <div className="grid min-w-0 flex-1 content-start gap-4 pb-6 lg:gap-5 lg:py-5 lg:pl-8">
                <div className="flex items-start justify-between gap-3">
                    <div className="min-w-0">
                        <h2 className="text-h2 font-semibold wrap-anywhere">{order.name}</h2>
                        <p className="text-muted wrap-anywhere"><span className="hidden lg:inline">{t('order/number', { number: order.number })}, </span>{order.address}</p>
                    </div>
                    <span className="mt-1.5 shrink-0"><Badge tone={tones[order.state]}>{t(`order/tabs/${order.state}`)}</Badge></span>
                </div>
                {!all && order.mark && <p><Badge tone="warn">{t(`order/mark/${order.mark}`)}</Badge></p>}

                <div className="grid grid-cols-2 gap-2.5 lg:flex lg:items-center lg:gap-5">
                    <a href={`tel:${tel}`} className="inline-flex min-h-12 items-center justify-center gap-2 rounded-box bg-bar px-5 font-semibold text-on-bar tabular-nums lg:bg-transparent lg:px-0 lg:text-h3 lg:text-ink">
                        <PhoneIcon size={20} aria-hidden /><span className="lg:hidden">{t('order/call')}</span><span className="hidden lg:inline">{order.phone.replace(/^(\d{5})/, '$1-')}</span>
                    </a>
                    <a href={`sms:${tel}`} className={`${buttonClass('plain')} lg:hidden`}><ChatTextIcon size={20} aria-hidden />{t('order/message')}</a>
                    <a href={`${base}/print?paper=label&ids=${order.id}`} className={`${quiet} max-lg:hidden`}><PrinterIcon size={18} aria-hidden />{t('order/print')}</a>
                    {order.open && <Link href={`${here}/change`} className={`${quiet} max-lg:hidden`}><PencilSimpleIcon size={18} aria-hidden />{t('order/change')}</Link>}
                </div>

                <Reach order={order} />
                {all && <Around key={order.version} order={order} here={here} keep={keep} />}
                {order.history && <Before said={order.history} {...(order.customer_id ? { href: `/s/${shop?.slug}/customers/${order.customer_id}` } : {})} />}
                {(order.twins?.length ?? 0) > 0 && (
                    <p className="flex items-start gap-3 rounded-box bg-sunken px-3.5 py-3">
                        <WarningIcon size={20} className="mt-0.5 shrink-0" aria-hidden />
                        <span><b className="block font-semibold">{t('order/twin_title')}</b>{order.twins?.map((twin) => <Link key={twin.id} href={`${base}/${twin.id}?${keep}`} className="mr-4 inline-flex min-h-11 items-center underline underline-offset-4">{t('order/twin_open', { number: twin.number })}</Link>)}</span>
                    </p>
                )}

                {order.woo && order.open && (order.woo.ended || (order.woo.paid && !order.paid)) && (
                    <p className="flex items-start gap-3 rounded-box bg-warn-soft px-3.5 py-3">
                        <WarningIcon size={20} className="mt-0.5 shrink-0" aria-hidden />
                        <span>{t(order.woo.ended ? 'woo/order_ended' : 'woo/order_paid', { number: order.woo.shown })}</span>
                    </p>
                )}
                {(order.around?.length ?? 0) > 0 && <Others order={order} base={base} />}
                {calls && <CallsBox box={calls} buyer={{ phone: order.phone, name: order.name, order: order.id }} />}
                <AskedBox asked={asked} order={order.id} base={`/s/${shop?.slug}`} />
                <CameBack order={order} base={`/s/${shop?.slug}`} />
                <Goods lines={order.lines} />
                <div className="grid gap-5 lg:grid-cols-2 lg:gap-12">
                    <div className="grid content-start gap-4 lg:order-none">
                        {order.note && <div><h3 className="text-small text-muted">{t('order/note')}</h3><p className="wrap-anywhere">{order.note}</p></div>}
                        {all && <Payments order={order} here={here} keep={keep} />}
                    </div>
                    <div className="order-first lg:order-none"><Sums order={order} /></div>
                </div>
                {courier && <CourierBox box={courier} order={order} base={`/s/${shop?.slug}`} />}
                {earned && <EarnedBox earned={earned} order={order.id} base={`/s/${shop?.slug}`} />}
                {sms && <NewsLine box={sms} order={order.id} base={`/s/${shop?.slug}`} />}
                {all && <CameFrom order={order} here={here} keep={keep} base={base} />}
                {all && <Story order={order} />}
                {order.open && <Link href={`${here}/change`} className={`${quiet} justify-self-start lg:hidden`}><PencilSimpleIcon size={18} aria-hidden />{t('order/change')}</Link>}
                {order.may_bin && <ToBin key={order.version} kind="orders" id={order.id} seen={order.version} />}
            </div>
            <Steps order={order} here={here} keep={keep} />
        </article>
    );
}

/** How earlier parcels to this phone ended. Numbers only, never a name for the person. */
export function Before({ said, href }: { said: Said; href?: string }) {
    const { locale } = useShared();
    const t = useText();
    const parcels = said.took + said.returned;
    const more = href && <Link href={href} className="inline-flex min-h-11 items-center text-small font-semibold underline underline-offset-4">{t('order/see_customer')}</Link>;

    if (parcels === 0) return <p className="text-small text-muted">{t('order/took_first')}</p>;
    if (said.returned === 0) return <p className="flex flex-wrap items-center gap-x-4 text-good"><span className="font-semibold">{t('order/took_all', { all: parcels })}</span>{more}</p>;

    return (
        <div className={`flex flex-wrap items-center justify-between gap-x-4 rounded-box px-3.5 py-3 ${said.weak ? 'bg-warn-soft' : 'bg-sunken'}`}>
            <p>
                <b className={`block font-semibold ${said.weak ? 'text-warn' : ''}`}>{t('order/took', { all: parcels, took: said.took })}</b>
                <span className="text-small">{said.last && t('order/last_return', { count: said.returned, when: when(said.last, locale).split(',')[0] ?? '' })} {t('order/own_only')}</span>
            </p>
            {more}
        </div>
    );
}

/** Other orders from the same number or to the same address. An address is no person, so it is said as what it is. */
function Others({ order, base }: { order: Order; base: string }) {
    const { locale } = useShared();
    const t = useText();
    const all = order.around ?? [];
    const phone = all.filter((one) => one.why === 'phone').length;

    return (
        <details className="group border-y border-line">
            <summary className="flex min-h-12 cursor-pointer list-none items-center justify-between gap-3 font-semibold">
                {[phone > 0 && t(order.around_more ? 'order/around_many' : 'order/around_phone', { count: count(phone) }), all.length > phone && t('order/around_address', { count: count(all.length - phone) })].filter(Boolean).join(', ')}
                <CaretDownIcon size={18} className="shrink-0 transition-transform group-open:rotate-180" aria-hidden />
            </summary>
            <ul className="pb-2">
                {all.map((one) => (
                    <li key={one.id} className="flex flex-wrap items-center justify-between gap-x-4 border-t border-line py-1.5">
                        <span className="min-w-0"><Link href={`${base}/${one.id}`} className="inline-flex min-h-11 items-center font-semibold underline underline-offset-4">{t('order/number', { number: one.number })}</Link> <span className="text-small text-muted wrap-anywhere">{[one.why === 'address' && `${t('order/same_address')}, ${one.name}`, when(one.at, locale)].filter(Boolean).join(', ')}</span></span>
                        <span className="flex items-center gap-3"><Badge tone={tones[one.state]}>{t(`order/tabs/${one.state}`)}</Badge><b className="font-semibold tabular-nums">{taka(one.total)}</b></span>
                    </li>
                ))}
            </ul>
            {order.around_more && <Link href={`${base}?q=${order.around_more}`} className={`${quiet} mb-2`}>{t('order/around_all')}</Link>}
        </details>
    );
}

/** On a computer a table as on paper, on a phone one block for each product. */
function Goods({ lines }: { lines: Line[] }) {
    const t = useText();
    const stock = lines.some((line) => typeof line.free === 'number');
    const money = lines.some((line) => line.price !== undefined);
    const figure = 'hidden w-20 shrink-0 text-right tabular-nums lg:block';

    return (
        <div>
            <p aria-hidden className="hidden gap-3 pb-1.5 text-small text-muted lg:flex">
                <span className="flex-1">{t('order/goods')}</span>
                {stock && <span className={figure}>{t('stock')}</span>}
                <span className={figure}>{t('order/pieces')}</span>
                {money && <span className="w-28 text-right">{t('col_price')}</span>}
            </p>
            <ul className="border-t border-ink">
                {lines.map((line) => {
                    const free = typeof line.free === 'number' ? line.free : null;
                    const short = free !== null && free < line.quantity;

                    return (
                        <li key={line.id} className="flex items-center gap-3 border-b border-line py-2.5">
                            <Thumb src={line.photo} className="h-14 w-11" />
                            <span className="min-w-0 flex-1">
                                <b className="block font-semibold wrap-anywhere">{line.name}</b>
                                <span className="text-small text-muted">{line.label}<span className="lg:hidden">{line.label && ', '}{t('order/pieces_of', { count: count(line.quantity) })}</span></span>
                                {(line.back ?? 0) > 0 && <span className="block text-small text-warn">{t('order/part/back', { count: count(line.back ?? 0) })}</span>}
                                {free !== null && <span className={`block text-small ${short ? 'font-semibold text-bad' : 'text-good lg:hidden'}`}>{t(short ? 'order/short' : 'order/free', { count: count(free) })}</span>}
                            </span>
                            {stock && <span aria-hidden className={`${figure} ${short ? 'font-semibold text-bad' : ''}`}>{free !== null && count(free)}</span>}
                            <span aria-hidden className={figure}>{count(line.quantity)}</span>
                            {line.price !== undefined && <span className="shrink-0 text-right font-semibold tabular-nums lg:w-28">{taka(line.price * line.quantity)}</span>}
                        </li>
                    );
                })}
            </ul>
        </div>
    );
}

function Sums({ order }: { order: Order }) {
    const t = useText();
    const line = (label: string, amount: number, off = false) => <div className="flex justify-between gap-3 py-1.5"><dt>{label}</dt><dd className="whitespace-nowrap tabular-nums">{off ? '- ' : ''}{taka(amount)}</dd></div>;

    return (
        <dl>
            {order.subtotal !== undefined && line(t('order/goods'), order.subtotal)}
            {(order.discount ?? 0) > 0 && line(t('order/coupon', { code: order.coupon ?? '' }), order.discount ?? 0, true)}
            {(order.lowered ?? 0) > 0 && line(t('order/lowered'), order.lowered ?? 0, true)}
            {order.delivery !== undefined && line(t(`order/delivery_in/${order.area}`), order.delivery)}
            {(order.untaken ?? 0) > 0 && line(t('order/part/untaken'), order.untaken ?? 0, true)}
            {(order.paid ?? 0) > 0 && line(t('order/paid'), order.paid ?? 0, true)}
            <div className="flex items-baseline justify-between gap-3 border-t border-ink pt-2.5 text-h3 font-semibold"><dt>{t((order.part?.pieces ?? 0) > 0 ? 'order/part/took' : 'order/collect')}</dt><dd className="whitespace-nowrap tabular-nums">৳ {taka(order.collect)}</dd></div>
        </dl>
    );
}

function Payments({ order, here, keep }: { order: Order; here: string; keep: string }) {
    const { locale } = useShared();
    const t = useText();
    const box = useRef<HTMLDialogElement>(null);
    const fresh = (back: boolean) => ({ amount: !back && order.ask ? taka(order.ask) : '', how: 'bkash', reference: '', again: false, back, key: crypto.randomUUID(), keep });
    const form = useForm(fresh(false));
    const open = (back: boolean) => { form.setData(fresh(back)); form.clearErrors(); box.current?.showModal(); };
    const back = form.data.back;

    return (
        <div>
            {order.payments?.map((pay) => (
                <p key={pay.id} className="flex justify-between gap-3 border-b border-line py-2">
                    <span className="min-w-0"><span className="wrap-anywhere">{t(pay.amount > 0 ? 'order/gave' : 'order/gave_back', { how: t(`order/ways/${pay.how}`), amount: taka(Math.abs(pay.amount)) })}</span><span className="block text-tiny text-muted wrap-anywhere">{[pay.reference, pay.by, when(pay.at, locale)].filter(Boolean).join(', ')}</span></span>
                </p>
            ))}
            {(order.claims?.length ?? 0) > 0 && <ul id="claims" className="scroll-mt-6 border-t border-line">{order.claims?.map((claim) => <OneClaim key={claim.id} claim={claim} />)}</ul>}
            <Tries tries={order.tries ?? []} here={here} />
            <p className="flex flex-wrap gap-x-5">
                {order.may_pay && <button type="button" onClick={() => open(false)} className={quiet}>{t('order/pay_add')}</button>}
                {(order.paid ?? 0) > 0 && <button type="button" onClick={() => open(true)} className={quiet}>{t('order/pay_back')}</button>}
            </p>
            <Ask box={box} title={t(back ? 'order/pay_back' : 'order/pay_add')} go={t('save')} busy={form.processing} onGo={() => form.post(`${here}/pay`, { preserveScroll: true, onSuccess: () => box.current?.close() })}>
                <Field label={t('order/amount')} error={form.errors.amount} after={t('taka')} inputMode="decimal" maxLength={20} autoComplete="off" className="tabular-nums" value={form.data.amount} onChange={(event) => form.setData('amount', event.target.value)} />
                <fieldset>
                    <legend className="mb-1.5 text-small font-semibold">{t('order/how')}</legend>
                    <div className="flex flex-wrap gap-2">{ways.map((way) => <Choice key={way} name="how" on={form.data.how === way} onChoose={() => form.setData('how', way)}>{t(`order/ways/${way}`)}</Choice>)}</div>
                </fieldset>
                <Field label={t('order/reference')} hint={t('order/reference_hint')} error={form.errors.reference} maxLength={60} autoComplete="off" value={form.data.reference} onChange={(event) => form.setData((data) => ({ ...data, reference: event.target.value, again: false }))} />
                {(form.errors.again || form.data.again) && (
                    <div>
                        <p role="alert" className="text-small text-bad">{form.errors.again}</p>
                        <label className="flex min-h-12 cursor-pointer items-center gap-3 py-1">
                            <input type="checkbox" checked={form.data.again} onChange={(event) => form.setData('again', event.target.checked)} className="size-6 shrink-0 accent-good" />
                            <span>{t('order/again')}</span>
                        </label>
                    </div>
                )}
            </Ask>
        </div>
    );
}

function Story({ order }: { order: Order }) {
    const { locale } = useShared();
    const t = useText();
    const [copied, setCopied] = useState(false);

    return (
        <section>
            <div className="flex flex-wrap items-center justify-between gap-x-4 border-b border-ink">
                <h3 className="py-2 font-semibold">{t('order/happened')}</h3>
                {order.track && <button type="button" className={quiet} onClick={() => navigator.clipboard.writeText(order.track ?? '').then(() => { setCopied(true); setTimeout(() => setCopied(false), 2500); })}><CopyIcon size={18} aria-hidden />{t(copied ? 'copied' : 'order/track')}</button>}
            </div>
            <ol>
                {order.events?.map((event, i) => (
                    <li key={event.id} className="flex flex-wrap justify-between gap-x-4 border-b border-line py-2">
                        <span className="min-w-0 wrap-anywhere">{t(`order/event/${event.kind}`)}{event.note && `: ${event.kind === 'later' ? [day(event.note.slice(0, 10), locale), event.note.slice(11)].filter(Boolean).join(', ') : event.note}`}{i === (order.events?.length ?? 0) - 1 && order.source !== 'hand' && <span className="block text-small text-muted">{t(`order/source/${order.source}`)}{order.woo && <>{', '}<a href={order.woo.url} target="_blank" rel="noreferrer" className="inline-flex min-h-11 items-center underline underline-offset-4">{t('woo/number', { number: order.woo.shown })}</a></>}</span>}</span>
                        <span className="text-small text-muted">{[event.by, when(event.at, locale)].filter(Boolean).join(', ')}</span>
                    </li>
                ))}
            </ol>
        </section>
    );
}

const forward: Partial<Record<State, State>> = { new: 'confirmed', confirmed: 'packed', packed: 'sent', sent: 'delivered', cancelled: 'new' };

/** The buttons of this moment, always within reach. The usual next step is the yellow one. */
function Steps({ order, here, keep }: { order: Order; here: string; keep: string }) {
    const t = useText();
    const cancel = useRef<HTMLDialogElement>(null);
    const comeBack = useRef<HTMLDialogElement>(null);
    const form = useForm({ to: '', seen: order.version, without: false, note: '', keep });
    const errors = form.errors as Record<string, string | undefined>;
    const ask = order.state === 'new' ? order.ask ?? 0 : 0;
    const said = ask > 0 && order.claims?.some((claim) => claim.state === 'waiting');
    const next = forward[order.state];
    const main = next && order.steps.includes(next) ? next : null;

    const go = (to: State, more: { without?: boolean; note?: string } = {}) => {
        form.transform((data) => ({ ...data, to, seen: order.version, ...more }));
        form.post(`${here}/move`, { preserveScroll: true, onFinish: () => { cancel.current?.close(); comeBack.current?.close(); } });
    };
    const tell = (what: 'no_answer' | 'asked') => router.post(`${here}/happened`, { what, keep }, { preserveScroll: true });
    const small = (to: State, label: string, look: 'plain' | 'danger', onClick: () => void) => order.steps.includes(to) && <Button key={to + label} type="button" look={look} busy={form.processing} onClick={onClick} className="flex-1 lg:flex-none">{label}</Button>;

    if (order.steps.length === 0) return null;

    return (
        <footer className="sticky bottom-0 z-10 -mx-4 border-t border-line bg-surface px-4 py-3 pb-[max(0.75rem,env(safe-area-inset-bottom))] lg:mx-0 lg:bg-bg lg:pr-0 lg:pl-8">
            {(errors.seen || errors.order) && <Stale text={errors.seen ?? errors.order ?? ''} {...(errors.seen ? { reload: `${here}?${keep}` } : {})} />}
            {ask > 0 && (
                <div className="mb-1 flex flex-wrap items-center gap-x-5 lg:justify-end">
                    <p className="font-semibold">{said ? t('order/event/claimed') : t('order/ask_title', { amount: taka(ask) })}</p>
                    {order.steps.includes('confirmed') && <button type="button" disabled={form.processing} onClick={() => go('confirmed', { without: true })} className={quiet}>{t('order/without')}</button>}
                </div>
            )}
            <div className="flex flex-wrap gap-2.5 lg:justify-end">
                {said
                    ? <a href="#claims" className={`${buttonClass()} w-full lg:order-last lg:w-auto`}>{t('order/look_claim')}</a>
                    : ask > 0
                    ? <a href={`sms:+88${order.phone}?&body=${encodeURIComponent(order.ask_text ?? '')}`} onClick={() => tell('asked')} className={`${buttonClass()} w-full lg:order-last lg:w-auto`}>{t('order/ask_go')}</a>
                    : main && <Button type="button" busy={form.processing} onClick={() => go(main)} className="w-full lg:order-last lg:w-auto">{t(`order/go/${main}`)}</Button>}
                {order.state === 'new' && order.total !== undefined && <Button type="button" look="plain" onClick={() => tell('no_answer')} className="flex-1 lg:flex-none">{t('order/no_answer')}</Button>}
                {order.state === 'packed' && small('confirmed', t('order/unpack'), 'plain', () => go('confirmed'))}
                {(order.state === 'delivered' || order.state === 'returned') && small('sent', t('order/correct'), 'plain', () => go('sent'))}
                {order.part?.may && <TakePart order={order} here={here} keep={keep} />}
                {small('returned', t('order/go/returned'), 'plain', () => comeBack.current?.showModal())}
                {small('cancelled', t('order/go/cancelled'), 'danger', () => cancel.current?.showModal())}
            </div>

            <Ask box={cancel} title={t('order/cancel_sure', { number: order.number })} go={t('order/cancel_go')} danger busy={form.processing} onGo={() => go('cancelled', { note: form.data.note })}>
                {order.state !== 'new' && <p className="text-muted">{t('order/cancel_hint')}</p>}
                {(order.paid ?? 0) > 0 && <p className="text-warn">{t('order/cancel_paid', { amount: taka(order.paid ?? 0) })}</p>}
                <Area label={t('order/cancel_why')} maxLength={200} rows={2} error={errors.note} value={form.data.note} onChange={(event) => form.setData('note', event.target.value)} />
            </Ask>
            <Ask box={comeBack} title={t('order/return_sure', { number: order.number })} go={t('order/sure_go')} busy={form.processing} onGo={() => go('returned')}>
                <p className="text-muted">{t('order/return_hint')}</p>
            </Ask>
        </footer>
    );
}
