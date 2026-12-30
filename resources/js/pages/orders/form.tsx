import { useForm, useHttp } from '@inertiajs/react';
import { MinusIcon, PlusIcon, TrashIcon } from '@phosphor-icons/react';
import { useEffect, useRef, useState } from 'react';
import { Thumb } from '@/kit/lists';
import { Area, Button, Field } from '@/kit/parts';
import { useFirstError, useRefused, useShared, useText } from '@/kit/shared';
import { Shell, Stale } from '@/kit/shell';
import { count, latin, poisha, taka } from '@/kit/shop';
import { type Good, type Said, full } from './kinds';
import { Before, Choice } from './one';

type Picked = Good & { pieces: number; agreed?: boolean };
type Values = { key: string; name: string; phone: string; address: string; area: string; note: string; delivery: string; lowered: string };
type Coupon = { code: string; kind: string; value: number; least: number };
type Props = {
    values: Values; lines: Picked[]; fromMessage: boolean; order: { id: number; number: number; version: number; paid: number } | null;
    coupon: Coupon | null; charges: { dhaka: number | null; outside: number | null; free_from: number | null }; mayHistory: boolean;
};
type Found = { name: string | null; phone: string | null; other: string; address: string | null; area: string | null; lines: Picked[]; maybe: Good[] };
type Known = { name: string | null; address: string | null; area: string | null; history: Said };

const MOST_LINES = 20;
const MOST_PIECES = 1000;

/** The same sum the server makes. If they differ, the server refuses and says so. */
function addUp(lines: Picked[], coupon: Coupon | null, charges: Props['charges'], data: Values) {
    const goods = lines.reduce((sum, line) => sum + line.price * line.pieces, 0);
    const cut = !coupon || goods < coupon.least ? 0 : coupon.kind === 'percent' ? Math.floor((goods * coupon.value) / 10_000) * 100 : Math.min(coupon.value, goods);
    const lowered = data.lowered.trim() === '' ? 0 : poisha(data.lowered) ?? 0;
    const rest = goods - cut - lowered;
    const charge = data.area === 'dhaka' ? charges.dhaka : data.area === 'outside' ? charges.outside : null;
    const usual = charge !== null && charges.free_from !== null && rest >= charges.free_from ? 0 : charge;
    const delivery = data.delivery.trim() === '' ? usual : poisha(data.delivery);

    return { goods, cut, lowered, usual, delivery, total: rest + (delivery ?? 0) };
}

export default function OrderForm({ values, lines: first, fromMessage, order, coupon, charges, mayHistory }: Props) {
    const { shop } = useShared();
    const t = useText();
    const base = `/s/${shop?.slug}/orders`;
    // Made when the page opens, also after the back button: what is written now is another order.
    const [start] = useState(() => ({ ...values, key: values.key || crypto.randomUUID() }));
    const form = useForm<Values>(start);
    useFirstError(form.errors);
    const { data } = form;
    const errors = form.errors as Record<string, string | undefined>;
    const [lines, setLines] = useState(first);
    const [maybe, setMaybe] = useState<Good[]>([]);
    const [read, setRead] = useState<Found | null>(null);
    const otherPhone = useRef('');
    const prices = useHttp<Record<string, never>, Good[]>({});
    const sum = addUp(lines, coupon, charges, data);

    const put = (good: Good, pieces = 1) => {
        setMaybe((now) => now.filter((one) => one.id !== good.id));
        setLines((now) => now.some((line) => line.id === good.id)
            ? now.map((line) => (line.id === good.id ? { ...line, pieces: Math.min(MOST_PIECES, line.pieces + pieces) } : line))
            : now.length < MOST_LINES ? [...now, { ...good, pieces }] : now);
    };
    const setPieces = (id: number, pieces: number) => setLines((now) => now.map((line) => (line.id === id ? { ...line, pieces } : line)));

    const take = (found: Found) => {
        // The line about the other number of the message before this one goes, what a person typed stays.
        const before = otherPhone.current;
        const other = found.other ? t('order/other_phone', { phone: found.other }) : '';
        otherPhone.current = other;
        setRead(found);
        setLines(found.lines);
        setMaybe(found.maybe);
        form.clearErrors();
        form.setData((now) => ({ ...now, name: found.name ?? '', phone: found.phone ?? '', address: found.address ?? '', area: found.area ?? '', note: [other, (before ? now.note.replace(before, '') : now.note).trim()].filter(Boolean).join(' ') }));
    };

    const save = () => {
        form.transform((now) => ({ ...now, source: fromMessage ? 'message' : 'hand', seen: order?.version, total: sum.total, lines: lines.map(({ id, pieces }) => ({ id, pieces })) }) as unknown as Values);
        form.post(order ? `${base}/${order.id}/change` : base, {
            preserveScroll: true,
            onError: (wrong) => {
                if ('key' in wrong) form.setData('key', crypto.randomUUID());
                // A price changed meanwhile: show the new one, so the person can agree to it.
                const fresh = lines.filter((line) => !line.agreed).map((line) => line.id);
                if ('total' in wrong && fresh.length > 0) {
                    prices.get(`${base}/goods?${fresh.map((id) => `ids[]=${id}`).join('&')}`, {
                        onSuccess: (goods) => setLines((now) => now.map((line) => ({ ...line, ...goods.find((good) => good.id === line.id && !line.agreed) }))),
                    });
                }
            },
        });
    };
    const mark = (name: keyof Found) => (read ? t(read[name] ? 'order/was_read' : 'order/not_read') : undefined);
    const money = (name: 'delivery' | 'lowered', label: string, hint: string) => (
        <Field label={label} hint={hint} error={errors[name]} after={t('taka')} inputMode="decimal" maxLength={20} autoComplete="off" className="tabular-nums" value={data[name]} onChange={(event) => form.setData(name, event.target.value)} />
    );
    const wrong = errors.key ?? errors.order ?? errors.total ?? errors.lines ?? Object.entries(errors).find(([name]) => name.startsWith('lines.'))?.[1];
    const title = order ? t('order/number', { number: order.number }) : t(fromMessage ? 'order/from_message_title' : 'order/new');

    return (
        <Shell title={title}>
            <form noValidate onSubmit={(event) => { event.preventDefault(); save(); }}>
                {fromMessage && <Message base={base} onFound={take} />}
                <div className="grid gap-9 lg:grid-cols-2 lg:gap-12">
                    <section className="grid content-start gap-4">
                        <Field label={t('order/phone')} hint={mark('phone')} error={errors.phone} type="tel" inputMode="tel" maxLength={30} autoComplete="off" className="tabular-nums" value={data.phone} onChange={(event) => form.setData('phone', event.target.value)} />
                        {mayHistory && <KnownBuyer base={base} phone={data.phone} empty={!data.name && !data.address} onUse={(known) => form.setData((now) => ({ ...now, name: known.name ?? '', address: known.address ?? '', area: known.area ?? '' }))} />}
                        <Field label={t('order/name')} hint={mark('name')} error={errors.name} maxLength={80} autoComplete="off" value={data.name} onChange={(event) => form.setData('name', event.target.value)} />
                        <Area label={t('address')} hint={mark('address')} error={errors.address} maxLength={300} rows={2} value={data.address} onChange={(event) => form.setData('address', event.target.value)} />
                        <fieldset>
                            <legend className="mb-1.5 text-small font-semibold">{t('order/area')}</legend>
                            <div className="grid grid-cols-2 gap-2.5">
                                {/* A charge typed for one area does not fit the other. */}
                                {(['dhaka', 'outside'] as const).map((area) => <Choice key={area} name="area" wrong={!!errors.area} on={data.area === area} onChoose={() => form.setData((now) => ({ ...now, area, delivery: '' }))}>{t(`delivery_${area}`)}</Choice>)}
                            </div>
                            {errors.area && <p role="alert" className="mt-1.5 text-small text-bad">{errors.area}</p>}
                        </fieldset>
                        <Area label={t('order/note')} error={errors.note} maxLength={300} rows={2} value={data.note} onChange={(event) => form.setData('note', event.target.value)} />
                    </section>

                    <section className="grid content-start gap-4">
                        <h2 className="text-h3 font-semibold">{t('order/goods')}</h2>
                        {maybe.length > 0 && (
                            <div className="rounded-box bg-warn-soft p-3.5">
                                <p className="mb-1 font-semibold">{t('order/maybe')}</p>
                                <GoodList goods={maybe} onPick={(good) => put(good)} />
                            </div>
                        )}
                        {lines.length > 0 && (
                            <ul className="border-t border-line">
                                {lines.map((line) => <PickedLine key={line.id} line={line} onPieces={(pieces) => setPieces(line.id, pieces)} onDrop={() => setLines((now) => now.filter((one) => one.id !== line.id))} />)}
                            </ul>
                        )}
                        {lines.length < MOST_LINES && <Finder base={base} onPick={(good) => put(good)} />}
                        <div className="grid grid-cols-2 items-start gap-3">
                            {money('delivery', t('order/delivery'), sum.usual === null ? (data.area ? t('order/usual_none') : '') : t('order/usual', { amount: taka(sum.usual) }))}
                            {money('lowered', t('order/lower'), t('order/lower_hint'))}
                        </div>
                        <dl className="border-t border-ink pt-2">
                            <Sum label={t('order/goods')} amount={sum.goods} />
                            {sum.cut > 0 && <Sum label={t('order/coupon', { code: coupon?.code ?? '' })} amount={sum.cut} off />}
                            {sum.lowered > 0 && <Sum label={t('order/lowered')} amount={sum.lowered} off />}
                            {sum.delivery !== null && <Sum label={t('order/delivery')} amount={sum.delivery} />}
                            {(order?.paid ?? 0) > 0 && <Sum label={t('order/paid')} amount={order?.paid ?? 0} off />}
                            <div className="flex justify-between gap-3 border-t border-ink pt-2.5 text-h3 font-semibold"><dt>{t('order/collect')}</dt><dd className="whitespace-nowrap tabular-nums">৳ {taka(Math.max(0, sum.total - (order?.paid ?? 0)))}</dd></div>
                        </dl>
                        {!order && lines.some((line) => line.free !== null && line.free < line.pieces) && <p className="text-small text-muted">{t('order/short_ok')}</p>}
                    </section>
                </div>
                <div className="sticky bottom-[calc(4rem+env(safe-area-inset-bottom))] z-10 -mx-4 mt-6 border-t border-line bg-surface px-4 py-3 lg:static lg:mx-0 lg:flex lg:justify-end lg:border-0 lg:bg-transparent lg:px-0">
                    {errors.seen && <Stale text={errors.seen} {...(order ? { reload: `${base}/${order.id}/change` } : {})} />}
                    {wrong && <Stale text={wrong} />}
                    <Button busy={form.processing || prices.processing} disabled={lines.length === 0} className="w-full tabular-nums lg:w-auto">{t(order ? 'order/save_change' : 'order/save', { amount: taka(sum.total) })}</Button>
                </div>
            </form>
        </Shell>
    );
}

function Sum({ label, amount, off = false }: { label: string; amount: number; off?: boolean }) {
    return <div className="flex justify-between gap-3 py-1.5"><dt>{label}</dt><dd className="whitespace-nowrap tabular-nums">{off ? '- ' : ''}{taka(amount)}</dd></div>;
}

function Message({ base, onFound }: { base: string; onFound: (found: Found) => void }) {
    const t = useText();
    const http = useHttp<{ body: string }, Found>({ body: '' });
    const problem = (http.errors as Record<string, string | undefined>).body;
    const refused = useRefused();
    const go = () => http.data.body.trim() !== '' && http.post(`${base}/message`, {
        onSuccess: onFound,
        onHttpException: (answer) => http.setError('body', refused(answer)),
        onNetworkError: () => http.setError('body', t('no_line')),
    }).catch(() => undefined);

    return (
        <div className="mb-7 max-w-2xl">
            <Area label={t('order/paste')} hint={t('order/paste_hint')} error={problem} maxLength={2000} rows={4} value={http.data.body} onChange={(event) => http.setData('body', event.target.value)} />
            <Button type="button" look="plain" busy={http.processing} onClick={go} className="mt-3">{t('order/read')}</Button>
        </div>
    );
}

/** What this shop knows about the number, as soon as it is complete. */
function KnownBuyer({ base, phone, empty, onUse }: { base: string; phone: string; empty: boolean; onUse: (known: Known) => void }) {
    const t = useText();
    const [known, setKnown] = useState<Known | null>(null);
    const http = useHttp<{ phone: string }, Known | null>({ phone: '' });
    const asked = useRef('');
    const digits = latin(phone).replace(/\D/g, '').replace(/^88(?=01)/, '');
    const whole = /^01[3-9]\d{8}$/.test(digits) ? digits : '';

    useEffect(() => {
        if (asked.current === whole) return;
        asked.current = whole;
        setKnown(null);
        if (!whole) return;
        http.transform(() => ({ phone: whole }));
        http.post(`${base}/buyer`, { onSuccess: (found) => { if (asked.current === whole) setKnown(found); } }).catch(() => undefined);
    }, [whole, base, http]);

    if (!known) return null;

    return (
        <div>
            <Before said={known.history} />
            {empty && known.name && <button type="button" onClick={() => onUse(known)} className="inline-flex min-h-11 items-center text-small font-semibold underline underline-offset-4">{t('order/known')}</button>}
        </div>
    );
}

function Finder({ base, onPick }: { base: string; onPick: (good: Good) => void }) {
    const t = useText();
    const [text, setText] = useState('');
    const [found, setFound] = useState<Good[] | null>(null);
    const [lost, setLost] = useState('');
    const refused = useRefused();
    const http = useHttp<Record<string, never>, Good[]>({});
    const timer = useRef<ReturnType<typeof setTimeout>>(undefined);
    const wanted = useRef('');
    // For which words the list was made, and for which ones Enter was pressed too early.
    const shown = useRef('');
    const eager = useRef('');

    const look = (typed: string) => {
        setText(typed);
        clearTimeout(timer.current);
        const words = typed.trim();
        wanted.current = words;
        if (words === '') { setFound(null); setLost(''); return; }
        timer.current = setTimeout(() => {
            setLost('');
            http.get(`${base}/goods?q=${encodeURIComponent(words)}`, {
                onSuccess: (goods) => {
                    if (wanted.current !== words) return;
                    shown.current = words;
                    if (eager.current === words && goods[0]) pick(goods[0]); else setFound(goods);
                    eager.current = '';
                },
                onHttpException: (answer) => setLost(refused(answer)),
                onNetworkError: () => setLost(t('no_line')),
            }).catch(() => undefined);
        }, 250);
    };
    const pick = (good: Good) => { onPick(good); look(''); };

    return (
        <div>
            <Field
                label={t('order/add_good')} error={lost || undefined} hint={found?.length === 0 ? t('order/add_none') : t('order/add_hint')} type="search" maxLength={60} autoComplete="off" value={text}
                onChange={(event) => look(event.target.value)}
                // Enter takes the first one found, also when the list is still on its way, as after
                // a scanner. It never saves a half-written order.
                onKeyDown={(event) => {
                    if (event.key !== 'Enter') return;
                    event.preventDefault();
                    if (found?.[0] && shown.current === text.trim()) pick(found[0]); else eager.current = text.trim();
                }}
            />
            {found && found.length > 0 && <GoodList goods={found} onPick={pick} />}
        </div>
    );
}

function GoodList({ goods, onPick }: { goods: Good[]; onPick: (good: Good) => void }) {
    const t = useText();

    return (
        <ul>
            {goods.map((good) => (
                <li key={good.id} className="border-b border-line">
                    <button type="button" onClick={() => onPick(good)} className="flex min-h-14 w-full items-center gap-3 py-2 text-left hover:bg-sunken">
                        <Thumb src={good.photo} className="h-11 w-9" />
                        <span className="min-w-0 flex-1"><b className="block font-semibold wrap-anywhere">{full(good)}</b><span className="text-small text-muted">{good.free === null ? t('order/kept') : t('order/free', { count: count(good.free) })}</span></span>
                        <span className="font-semibold tabular-nums">{taka(good.price)}</span>
                        <PlusIcon size={20} className="mr-1 shrink-0" aria-hidden />
                    </button>
                </li>
            ))}
        </ul>
    );
}

function PickedLine({ line, onPieces, onDrop }: { line: Picked; onPieces: (pieces: number) => void; onDrop: () => void }) {
    const t = useText();
    const [typed, setTyped] = useState<string | null>(null);
    const short = line.free !== null && line.free < line.pieces;
    const step = 'grid size-11 place-items-center disabled:opacity-40';

    return (
        <li className="grid grid-cols-[auto_1fr_auto] items-center gap-x-3 gap-y-1.5 border-b border-line py-3">
            <Thumb src={line.photo} className="h-14 w-11" />
            <span className="min-w-0">
                <b className="block font-semibold wrap-anywhere">{full(line)}</b>
                <span className="text-small text-muted tabular-nums">{taka(line.price)}{line.agreed && `, ${t('order/agreed_price')}`}</span>
                {line.free !== null && <span className={`block text-small ${short ? 'font-semibold text-bad' : 'text-good'}`}>{t(short ? 'order/short' : 'order/free', { count: count(line.free) })}</span>}
            </span>
            <b className="text-right font-semibold tabular-nums">{taka(line.price * line.pieces)}</b>
            <span className="col-span-2 col-start-2 flex items-center justify-between">
                <span className="inline-flex items-center rounded-box border border-line bg-surface">
                    <button type="button" aria-label={t('order/fewer')} disabled={line.pieces <= 1} onClick={() => onPieces(line.pieces - 1)} className={step}><MinusIcon size={18} aria-hidden /></button>
                    <input
                        aria-label={`${t('order/pieces')}: ${full(line)}`} inputMode="numeric" maxLength={4} value={typed ?? line.pieces} className="h-11 w-12 bg-transparent text-center font-semibold tabular-nums focus:outline-2 focus:-outline-offset-2 focus:outline-ink"
                        onChange={(event) => { const text = latin(event.target.value).replace(/\D/g, ''); setTyped(text); if (Number(text) > 0) onPieces(Math.min(MOST_PIECES, Number(text))); }}
                        onBlur={() => setTyped(null)}
                    />
                    <button type="button" aria-label={t('order/more')} disabled={line.pieces >= MOST_PIECES} onClick={() => onPieces(line.pieces + 1)} className={step}><PlusIcon size={18} aria-hidden /></button>
                </span>
                <button type="button" aria-label={t('order/drop', { name: full(line) })} onClick={onDrop} className="-mr-3 grid size-11 place-items-center text-muted hover:text-bad"><TrashIcon size={20} aria-hidden /></button>
            </span>
        </li>
    );
}
