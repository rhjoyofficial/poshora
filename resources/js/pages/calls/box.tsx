import { Link, router, useForm, usePoll } from '@inertiajs/react';
import { PhoneCallIcon, PhoneIncomingIcon, PhoneOutgoingIcon, PhoneXIcon } from '@phosphor-icons/react';
import { type RefObject, useEffect, useRef } from 'react';
import { Ask } from '@/kit/ask';
import { Area, buttonClass } from '@/kit/parts';
import { useShared, useText, when } from '@/kit/shared';

export type Start = { line: string; mine: string; price: string | null; minutes: number; comes: number; record: boolean };
type State = 'starting' | 'ringing' | 'talking' | 'done' | 'missed' | 'failed' | 'unsure';
export type Call = { id: number; way: 'in' | 'out'; phone: string | null; can: boolean; state: State; seconds: number; who: string | null; note: string | null; at: string; waits: boolean; open: boolean; seen: string; sound: 'ready' | 'waits' | 'lost' | null };
export type Box = Start & { rows: Call[]; missed: number };
export type Buyer = { phone: string; name: string | null; order?: number };

const quiet = 'inline-flex min-h-11 items-center gap-2 text-small font-semibold underline underline-offset-4';
export const apart = (phone: string) => phone.replace(/^(\d{5})(\d{6})$/, '$1-$2');

/** While somebody is on the phone the page asks how it goes. */
export function useLive(open: boolean, only: string[]) {
    const { start, stop } = usePoll(4000, { only }, { autoStart: false });
    useEffect(() => { if (open) start(); else stop(); return stop; }, [open, start, stop]);
}

/** What it costs, and how it goes. Without money the way to add some. */
export function Terms({ start }: { start: Start }) {
    const { shop, seat } = useShared();
    const t = useText();

    return start.minutes < 1
        ? <p>{t('call/no_money')} {seat?.may.includes('billing') && <Link href={`/s/${shop?.slug}/balance`} className="inline-flex min-h-11 items-center font-semibold underline underline-offset-4">{t('call/add')}</Link>}</p>
        : <p className="text-muted">{t('call/how', { mine: apart(start.mine), line: start.line })} {start.price !== null && t(start.minutes < 15 ? 'call/cost' : 'call/longest', { price: start.price, minutes: start.minutes })}{start.record && ` ${t('call/recorded')}`}</p>;
}

/** Asks once before anything rings, because a call costs money. */
export function AskCall({ box, start, to }: { box: RefObject<HTMLDialogElement | null>; start: Start; to: Buyer | null }) {
    const { shop } = useShared();
    const t = useText();
    const form = useForm({});
    const problem = Object.values(form.errors as Record<string, string>)[0];

    return (
        <Ask box={box} title={t('call/sure', { name: to?.name ?? apart(to?.phone ?? '') })} go={t('call/go')} busy={form.processing} onGo={() => { form.transform(() => ({ phone: to?.phone, order: to?.order })); form.post(`/s/${shop?.slug}/calls`, { preserveScroll: true, onSuccess: () => box.current?.close() }); }}>
            <Terms start={start} />
            {problem && <p role="alert" className="text-small text-bad">{problem}</p>}
        </Ask>
    );
}

export function WriteNote({ box, call }: { box: RefObject<HTMLDialogElement | null>; call: Call | null }) {
    const { shop } = useShared();
    const t = useText();
    const form = useForm({ note: '' });
    const errors = form.errors as Record<string, string | undefined>;
    const shown = useRef<number | null>(null);
    useEffect(() => { if (call && shown.current !== call.id) { shown.current = call.id; form.setData('note', call.note ?? ''); form.clearErrors(); } }, [call, form]);

    return (
        <Ask box={box} title={t('call/note_title')} go={t('save')} busy={form.processing} onGo={() => { form.transform((data) => ({ ...data, seen: call?.seen })); form.post(`/s/${shop?.slug}/calls/${call?.id}`, { preserveScroll: true, onSuccess: () => { shown.current = null; box.current?.close(); } }); }}>
            <Area label={t('call/note')} hint={t('call/note_hint')} rows={2} maxLength={300} value={form.data.note} error={errors.note ?? errors.seen} onChange={(event) => form.setData('note', event.target.value)} />
        </Ask>
    );
}

/** How one call went, in a few words. */
export function How({ call }: { call: Call }) {
    const { locale } = useShared();
    const t = useText();
    const Icon = call.open ? PhoneCallIcon : call.state === 'missed' || call.state === 'failed' ? PhoneXIcon : call.way === 'in' ? PhoneIncomingIcon : PhoneOutgoingIcon;
    const length = call.state === 'done' && t('call/length', { minutes: Math.floor(call.seconds / 60), seconds: call.seconds % 60 });

    return (
        <p className="flex items-start gap-2.5">
            <Icon size={20} className={`mt-0.5 shrink-0 ${call.waits ? 'text-warn' : 'text-muted'}`} aria-hidden />
            <span className="min-w-0 wrap-anywhere"><span className={call.waits || call.open ? 'font-semibold' : ''}>{t(`call/${call.way}/${call.state}`)}</span><span className="text-small text-muted">, {[when(call.at, locale), length, call.who && t('call/by', { name: call.who })].filter(Boolean).join(', ')}</span></span>
        </p>
    );
}

/** What was said. Only the owner and managers get this, and only the owner can delete it. */
export function Sound({ call }: { call: Call }) {
    const { shop, seat } = useShared();
    const t = useText();
    const box = useRef<HTMLDialogElement>(null);
    const at = `/s/${shop?.slug}/calls/${call.id}/sound`;
    if (call.sound === null) return null;
    if (call.sound !== 'ready') return <p className="ml-7.5 text-small text-muted">{t(`call/sound_${call.sound}`)}</p>;

    return (
        <div className="mt-1.5 ml-7.5 flex flex-wrap items-center gap-x-4 gap-y-1">
            {/* eslint-disable-next-line jsx-a11y/media-has-caption */}
            <audio controls preload="none" src={at} aria-label={t('call/sound')} className="h-11 w-full max-w-80" />
            {seat?.role === 'owner' && <button type="button" onClick={() => box.current?.showModal()} className={quiet}>{t('call/sound_drop')}</button>}
            {seat?.role === 'owner' && <Ask box={box} title={t('call/sound_sure')} go={t('call/sound_drop')} danger onGo={() => router.delete(at, { preserveScroll: true, onSuccess: () => box.current?.close() })}><p>{t('call/sound_sure_hint')}</p></Ask>}
        </div>
    );
}

/** The calls with one buyer, beside an order or a customer. */
export function CallsBox({ box, buyer }: { box: Box; buyer: Buyer }) {
    const { shop } = useShared();
    const t = useText();
    const ask = useRef<HTMLDialogElement>(null);
    const done = useForm({ done: true });
    const waits = box.rows.find((call) => call.waits);
    useLive(box.rows.some((call) => call.open), ['calls', 'seat']);

    return (
        <section>
            <h3 className="border-b border-ink py-2 font-semibold">{t('call/title')}</h3>
            <div className="py-1.5" aria-live="polite">
                {waits && (
                    <div className="my-1.5 rounded-box bg-warn-soft px-3.5 py-3">
                        <p>{t(box.missed > 1 ? 'call/missed_many' : 'call/missed_one', { count: box.missed })}</p>
                        <p className="mt-2 flex flex-wrap items-center gap-x-5 gap-y-1">
                            <button type="button" onClick={() => ask.current?.showModal()} className={buttonClass('plain')}>{t('call/back')}</button>
                            <button type="button" disabled={done.processing} onClick={() => done.post(`/s/${shop?.slug}/calls/${waits.id}`, { preserveScroll: true })} className={quiet}>{t('call/done')}</button>
                        </p>
                    </div>
                )}
                {!waits && <button type="button" onClick={() => ask.current?.showModal()} className={quiet}><PhoneOutgoingIcon size={18} aria-hidden />{t('call/from', { line: box.line })}</button>}
                {box.rows.length > 0 && <ul className="grid gap-2 pb-1.5">{box.rows.map((call) => <li key={call.id}><How call={call} /><Sound call={call} />{call.note && <p className="ml-7.5 text-small wrap-anywhere">{call.note}</p>}</li>)}</ul>}
            </div>
            <AskCall box={ask} start={box} to={buyer} />
        </section>
    );
}
