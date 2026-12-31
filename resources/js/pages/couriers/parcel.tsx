import { router, useForm, useHttp, usePoll } from '@inertiajs/react';
import { ArrowSquareOutIcon } from '@phosphor-icons/react';
import { type RefObject, useEffect, useRef, useState } from 'react';
import { Ask } from '@/kit/ask';
import { Badge } from '@/kit/lists';
import { Button, Choice, Copy, Field } from '@/kit/parts';
import { useShared, useText, when } from '@/kit/shared';
import { grams, kilos, latin, taka } from '@/kit/shop';

export type Phase = 'waiting' | 'moving' | 'handed' | 'delivered' | 'part' | 'back' | 'held' | 'lost' | 'unknown';
export type Account = { id: number; name: string; place: string | null; ready: boolean; area: boolean };
export type Spot = { id: string; name: string };
/** Only the first line is there for somebody who packs. */
export type Parcel = {
    id: number; courier: string; code: string | null; state: 'booking' | 'unsure' | 'booked' | 'refused' | 'cancelled'; phase: Phase;
    ref?: string; follow?: string | null; collect?: number; charge?: number | null; weight?: number; by_hand?: boolean; said_at?: string | null;
    why?: string | null; cancel?: 'here' | 'phone' | null; settle?: boolean; end?: boolean; recode?: boolean; look?: boolean;
};
export type Box = { parcel: Parcel | null; accounts: Account[]; may_book?: boolean; may_type?: boolean; over?: boolean; before?: string | null; weight?: number | null; no_weight?: string[]; heavy?: number | null };

export const quiet = 'inline-flex min-h-11 min-w-11 items-center gap-2 text-small font-semibold underline underline-offset-4';

export function ParcelState({ parcel }: { parcel: Parcel }) {
    const t = useText();
    if (parcel.state !== 'booked') {
        return <Badge tone={{ booking: 'quiet', unsure: 'warn', refused: 'bad', cancelled: 'quiet' }[parcel.state] as 'quiet' | 'warn' | 'bad'}>{t(`parcel/state/${parcel.state}`)}</Badge>;
    }
    const tones = { waiting: 'quiet', moving: 'quiet', handed: 'quiet', delivered: 'good', part: 'warn', back: 'bad', held: 'warn', lost: 'bad', unknown: 'warn' } as const;

    return <Badge tone={tones[parcel.phase]}>{t(`parcel/phase/${parcel.phase}`)}</Badge>;
}

/** The parcel of one order, with what can be done about it now. */
export function ParcelLines({ parcel, base, over = false }: { parcel: Parcel; base: string; over?: boolean }) {
    const { locale } = useShared();
    const t = useText();
    const off = useRef<HTMLDialogElement>(null);
    const typed = useRef<HTMLDialogElement>(null);
    const gone = useRef<HTMLDialogElement>(null);
    const form = useForm({ phoned: false, there: false, code: '' });
    const errors = form.errors as Record<string, string | undefined>;
    const at = `${base}/parcels/${parcel.id}`;
    const byPhone = parcel.cancel === 'phone';
    const name = { courier: parcel.courier };

    const cancel = () => {
        form.transform((data) => ({ ...data, phoned: byPhone }));
        form.post(`${at}/cancel`, { preserveScroll: true, onFinish: () => off.current?.close() });
    };
    const settle = (there: boolean) => {
        form.transform((data) => ({ ...data, there }));
        form.post(`${at}/settle`, { preserveScroll: true, onSuccess: () => typed.current?.close(), onFinish: () => gone.current?.close() });
    };
    const facts = [
        typeof parcel.charge === 'number' && parcel.charge > 0 ? t('parcel/charge', { amount: taka(parcel.charge) }) : null,
        parcel.said_at ? t('parcel/heard', { when: when(parcel.said_at, locale) }) : null,
    ].filter(Boolean).join(', ');

    return (
        <div>
            <div className="flex flex-wrap items-center gap-x-3 gap-y-1">
                <b className="font-semibold wrap-anywhere">{parcel.courier}</b>
                <ParcelState parcel={parcel} />
            </div>
            {parcel.code && <p className="flex flex-wrap items-center gap-x-2"><span className="break-all tabular-nums">{parcel.code}</span><Copy text={parcel.code} label={t('parcel/code')} /></p>}
            {parcel.state === 'booking' && <p role="status" className="text-small text-muted">{t('parcel/wait')}</p>}
            {parcel.why && <p className={`mt-1 text-small ${parcel.state === 'refused' ? 'text-bad' : 'text-warn'}`}>{parcel.why}</p>}
            {parcel.settle && <p className="mt-1 text-small wrap-anywhere">{t('parcel/settle', { ...name, ref: parcel.ref ?? '' })}</p>}
            {facts && <p className="mt-1 text-small text-muted">{facts}</p>}
            {(errors.parcel ?? errors.seen) && <p role="alert" className="mt-1 text-small text-bad">{errors.parcel ?? errors.seen}</p>}
            <p className="flex flex-wrap gap-x-5">
                {parcel.follow && <a href={parcel.follow} target="_blank" rel="noreferrer" className={quiet}><ArrowSquareOutIcon size={18} aria-hidden />{t('parcel/follow')}</a>}
                {(parcel.settle || parcel.recode) && <button type="button" onClick={() => { form.clearErrors(); typed.current?.showModal(); }} className={quiet}>{t(parcel.settle ? 'parcel/there' : 'parcel/recode')}</button>}
                {(parcel.settle || parcel.end) && <button type="button" onClick={() => { form.clearErrors(); gone.current?.showModal(); }} className={quiet}>{t(parcel.settle ? 'parcel/not_there' : 'parcel/end')}</button>}
                {parcel.look && <button type="button" onClick={() => router.post(`${at}/looked`, {}, { preserveScroll: true })} className={quiet}>{t('parcel/looked')}</button>}
                {parcel.cancel && !over && <button type="button" onClick={() => { form.clearErrors(); off.current?.showModal(); }} className={quiet}>{t(parcel.by_hand ? 'parcel/off_hand' : 'parcel/off')}</button>}
            </p>
            <Ask box={off} title={t('parcel/off_sure', name)} go={t(byPhone ? 'parcel/off_phoned' : 'parcel/off_go')} danger busy={form.processing} onGo={cancel}>
                <p className={byPhone ? '' : 'text-muted'}>{t(byPhone ? 'parcel/off_phone' : 'parcel/off_hint', name)}</p>
            </Ask>
            <Ask box={typed} title={t(parcel.settle ? 'parcel/there' : 'parcel/recode')} go={t('parcel/code_keep')} busy={form.processing} onGo={() => settle(true)}>
                <Field label={t('parcel/code')} error={errors.code ?? errors.seen ?? errors.parcel} maxLength={60} autoComplete="off" autoCapitalize="characters" value={form.data.code} onChange={(event) => form.setData('code', event.target.value)} />
            </Ask>
            <Ask box={gone} title={t(parcel.settle ? 'parcel/not_there_sure' : 'parcel/end_sure')} go={t(parcel.settle ? 'parcel/not_there_go' : 'parcel/end_go')} danger={!parcel.settle} busy={form.processing} onGo={() => settle(false)}>
                <p>{t(parcel.settle ? 'parcel/not_there_hint' : 'parcel/end_hint', name)}</p>
            </Ask>
        </div>
    );
}

/** The courier part of an order: book it, follow it, or type a code that was got elsewhere. */
export function CourierBox({ box, order, base }: { box: Box; order: { id: number; version: number; collect: number }; base: string }) {
    const { seat } = useShared();
    const t = useText();
    const { parcel, accounts } = box;
    const busy = parcel?.state === 'booking';
    const { start, stop } = usePoll(2500, { only: ['courier', 'order', 'counts'] }, { autoStart: false });
    useEffect(() => { if (busy) start(); else stop(); return stop; }, [busy, start, stop]);

    if (!parcel && !box.may_book && !box.may_type) return null;

    return (
        <section>
            <h3 className="border-b border-ink py-2 font-semibold">{t('parcel/title')}</h3>
            {parcel && <div className="pt-2.5"><ParcelLines parcel={parcel} base={base} over={box.over ?? false} /></div>}
            {box.before && <p className="mt-2.5 rounded-box bg-warn-soft px-3.5 py-2.5 text-small wrap-anywhere">{box.before}</p>}
            {box.may_book && accounts.length > 0 && <BookOne key={order.version} accounts={accounts} order={order} base={base} weight={parcel?.weight ?? box.weight ?? 500} missing={box.no_weight ?? []} heavy={box.heavy ?? null} settings={seat?.may.includes('settings') ?? false} />}
            {box.may_book && accounts.length === 0 && (
                <p className="flex flex-wrap items-center gap-x-2 pt-1 text-small text-muted">{t('parcel/no_account')} {seat?.may.includes('settings') ? <a href={`${base}/couriers/accounts`} className="inline-flex min-h-11 items-center font-semibold text-ink underline underline-offset-4">{t('parcel/accounts')}</a> : t('parcel/ask_owner')}</p>
            )}
            {box.may_type && <ByHand order={order} base={base} />}
        </section>
    );
}

function BookOne({ accounts, order, base, weight, missing, heavy, settings }: { accounts: Account[]; order: { id: number; version: number; collect: number }; base: string; weight: number; missing: string[]; heavy: number | null; settings: boolean }) {
    const t = useText();
    const areas = useRef<HTMLDialogElement>(null);
    const [kilo, setKilo] = useState(kilos(weight));
    const form = useForm<{ account: number; note: string; area: Spot | null }>({ account: accounts[0]?.id ?? 0, note: '', area: null });
    const errors = form.errors as Record<string, string | undefined>;
    const account = accounts.find((one) => one.id === form.data.account) ?? accounts[0];
    if (!account) return null;

    const book = () => {
        form.transform((data) => ({ ...data, area: account.area ? data.area : null, weight: grams(kilo), seen: order.version }));
        form.post(`${base}/orders/${order.id}/parcel`, { preserveScroll: true });
    };

    return (
        <form noValidate onSubmit={(event) => { event.preventDefault(); book(); }} className="grid max-w-xl gap-3.5 pt-3.5">
            {accounts.length > 1 && (
                <fieldset className="flex flex-wrap gap-2">
                    <legend className="sr-only">{t('parcel/with')}</legend>
                    {accounts.map((one) => <Choice key={one.id} name="account" on={one.id === account.id} onChoose={() => form.setData('account', one.id)}>{one.name}</Choice>)}
                </fieldset>
            )}
            {!account.ready && <NoPlace account={account} base={base} settings={settings} />}
            <div className="grid grid-cols-[8.5rem_1fr] items-start gap-3">
                <Field label={t('parcel/weight')} after={t('parcel/kg')} inputMode="decimal" maxLength={6} autoComplete="off" error={errors.weight} value={kilo} onChange={(event) => setKilo(event.target.value)} />
                <Field label={t('parcel/note')} placeholder={t('parcel/note_hint')} maxLength={200} autoComplete="off" error={errors.note} value={form.data.note} onChange={(event) => form.setData('note', event.target.value)} />
            </div>
            {missing.length > 0 && <p className="text-small text-muted wrap-anywhere">{t('parcel/no_weight', { names: missing.join(', ') })}</p>}
            {heavy !== null && <p className="text-small text-warn">{t('parcel/too_heavy', { sum: kilos(heavy) })}</p>}
            {account.area && (
                <p className="flex flex-wrap items-center gap-x-4">
                    <span>{t('parcel/area')}: {form.data.area?.name}</span>
                    <button type="button" onClick={() => areas.current?.showModal()} className={quiet}>{t('parcel/area_choose')}</button>
                </p>
            )}
            {(errors.parcel || errors.seen || errors.area) && <p role="alert" className="text-small text-bad">{errors.parcel ?? errors.seen ?? errors.area}</p>}
            <div className="flex flex-wrap items-center gap-x-4 gap-y-2">
                <Button look="plain" busy={form.processing} disabled={!account.ready} className="max-sm:w-full">{t('parcel/go', { courier: account.name })}</Button>
                <span className="text-muted">{t('parcel/collect')} <b className="font-semibold whitespace-nowrap text-ink tabular-nums">৳ {taka(order.collect)}</b></span>
            </div>
            {account.area && <AreaPick box={areas} account={account.id} base={base} onPick={(area) => form.setData('area', area)} />}
        </form>
    );
}

export function NoPlace({ account, base, settings }: { account: Account; base: string; settings: boolean }) {
    const t = useText();

    return <p className="rounded-box bg-warn-soft px-3.5 py-2.5 text-small">{t('parcel/no_place', { courier: account.name })} {settings && <a href={`${base}/couriers/accounts`} className="font-semibold underline underline-offset-4">{t('courier/place_choose')}</a>}</p>;
}

function ByHand({ order, base }: { order: { id: number; version: number }; base: string }) {
    const t = useText();
    const box = useRef<HTMLDialogElement>(null);
    const form = useForm({ courier: '', code: '' });
    const errors = form.errors as Record<string, string | undefined>;
    const keep = () => {
        form.transform((data) => ({ ...data, seen: order.version }));
        form.post(`${base}/orders/${order.id}/parcel/by-hand`, { preserveScroll: true, onSuccess: () => box.current?.close() });
    };

    return (
        <>
            <button type="button" onClick={() => { form.clearErrors(); box.current?.showModal(); }} className={quiet}>{t('parcel/by_hand')}</button>
            <Ask box={box} title={t('parcel/by_hand_title')} go={t('parcel/code_keep')} busy={form.processing} onGo={keep}>
                <Field label={t('parcel/by_hand_name')} hint={t('parcel/by_hand_hint')} maxLength={40} autoComplete="off" error={errors.courier} value={form.data.courier} onChange={(event) => form.setData('courier', event.target.value)} />
                <Field label={t('parcel/code')} maxLength={60} autoComplete="off" autoCapitalize="characters" error={errors.code ?? errors.seen ?? errors.parcel} value={form.data.code} onChange={(event) => form.setData('code', event.target.value)} />
            </Ask>
        </>
    );
}

/** The courier's own list of areas, asked while typing. */
export function AreaPick({ box, account, base, onPick }: { box: RefObject<HTMLDialogElement | null>; account: number; base: string; onPick: (area: Spot) => void }) {
    const t = useText();
    const [text, setText] = useState('');
    const [found, setFound] = useState<Spot[] | null>(null);
    const [problem, setProblem] = useState<string | undefined>();
    const http = useHttp<Record<string, never>, { areas: Spot[] }>({});
    const asked = useRef('');
    const wanted = latin(text).trim();

    useEffect(() => {
        if (asked.current === wanted) return;
        const timer = setTimeout(() => {
            asked.current = wanted;
            setProblem(undefined);
            if (wanted.length < 2) { setFound(null); return; }
            http.get(`${base}/couriers/areas?${new URLSearchParams({ account: String(account), q: wanted })}`, {
                onSuccess: (answer) => { if (asked.current === wanted) setFound(answer.areas); },
                onHttpException: () => { if (asked.current === wanted) { setFound(null); setProblem(t('parcel/away')); } },
                onNetworkError: () => { if (asked.current === wanted) setProblem(t('no_line')); },
            }).catch(() => undefined);
        }, 400);

        return () => clearTimeout(timer);
    }, [wanted, account, base, http, t]);

    return (
        <dialog ref={box} aria-label={t('parcel/area_title')} className="m-auto w-[min(27rem,calc(100vw-2rem))] rounded-box bg-surface p-5 text-ink backdrop:bg-black/50">
            <h2 className="mb-3 text-h3 font-semibold">{t('parcel/area_title')}</h2>
            <Field label={t('parcel/area_label')} hint={t('parcel/area_hint')} error={problem} maxLength={60} autoComplete="off" value={text}
                onKeyDown={(event) => { if (event.key === 'Enter') event.preventDefault(); }} onChange={(event) => setText(event.target.value)} />
            <ul className="mt-3 max-h-64 overflow-y-auto border-t border-line" aria-live="polite">
                {found?.map((area) => <li key={area.id} className="border-b border-line"><button type="button" onClick={() => { onPick(area); box.current?.close(); }} className="min-h-11 w-full py-2 text-left hover:bg-sunken">{area.name}</button></li>)}
                {found?.length === 0 && <li className="py-3 text-muted">{t('parcel/area_none')}</li>}
            </ul>
            <Button type="button" look="plain" onClick={() => box.current?.close()} className="mt-4 w-full">{t('order/not_now')}</Button>
        </dialog>
    );
}
