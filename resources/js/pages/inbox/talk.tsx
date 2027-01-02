import { Link, router, useForm, usePoll } from '@inertiajs/react';
import { ArrowLeftIcon, PaperPlaneRightIcon } from '@phosphor-icons/react';
import { useEffect, useRef, useState } from 'react';
import { Ask } from '@/kit/ask';
import { Badge } from '@/kit/lists';
import { Area, Button } from '@/kit/parts';
import { useShared, useText, when } from '@/kit/shared';
import { count, taka } from '@/kit/shop';
import { type State, tones } from '../orders/kinds';

type Message = {
    id: number; from_us: boolean; by: string | null; here: boolean; kind: string; body: string | null; edited: boolean; photo: string | null; coming: boolean;
    state: string; fault: string | null; charged: boolean; at: string;
};
export type TalkOf = { messages: Message[]; older: number | null; newest: boolean };
export type About = {
    id: number; name: string; phone: string; place: 'messenger' | 'whatsapp'; line: string; open_until: string | null; line_ok: boolean; sent: number | null; free: number; over: number; stopped: boolean;
    orders: { id: number; number: number; state: State; total: number }[] | null;
};
const PARTS = ['chats', 'chat', 'talk', 'seat'];
const quiet = 'inline-flex min-h-11 items-center font-semibold underline underline-offset-4';

export function Talk({ chat, talk, base, tail, maySet }: { chat: About; talk: TalkOf; base: string; tail: string; maySet: boolean }) {
    const { shop, locale } = useShared();
    const t = useText();
    const at = `${base}/${chat.id}`;
    const place = t(`inbox/place/${chat.place}`);
    const { messages, older, newest } = talk;
    const end = useRef<HTMLDivElement>(null);
    const box = useRef<HTMLDialogElement>(null);
    const [busy, setBusy] = useState(false);
    const last = messages.at(-1)?.id;
    const { start, stop } = usePoll(6000, { only: PARTS }, { autoStart: false });
    // Asking counts as reading, so a page that nobody looks at does not ask.
    useEffect(() => {
        if (!newest) return;
        const look = () => { stop(); if (!document.hidden) { start(); router.reload({ only: PARTS }); } };
        if (!document.hidden) start();
        document.addEventListener('visibilitychange', look);

        return () => { document.removeEventListener('visibilitychange', look); stop(); };
    }, [newest, start, stop]);
    useEffect(() => { if (newest && last !== undefined) end.current?.scrollIntoView({ block: 'nearest' }); }, [newest, last]);

    return (
        <section aria-label={chat.name || t('inbox/buyer')} className="flex min-h-dvh min-w-0 flex-col lg:min-h-[calc(100dvh-7rem)]">
            <header className="sticky top-0 z-10 -mx-4 flex flex-wrap items-center gap-x-2 border-b border-line bg-bg px-2 py-2 lg:mx-0 lg:px-0">
                <Link href={`${base}${tail}`} aria-label={t('inbox/back')} className="grid size-12 shrink-0 place-items-center rounded-box hover:bg-sunken lg:hidden"><ArrowLeftIcon size={24} aria-hidden /></Link>
                <div className="min-w-0 grow">
                    <h1 className="sr-only lg:hidden">{t('inbox/title')}</h1>
                    <h2 className="truncate text-h3 font-semibold">{chat.name || t('inbox/buyer')}</h2>
                    <p className="truncate text-small text-muted">{[place, chat.line, chat.phone !== chat.name && chat.phone].filter(Boolean).join(', ')}</p>
                </div>
                {chat.orders && <Link href={`/s/${shop?.slug}/orders/message?chat=${chat.id}`} className="inline-flex min-h-12 items-center rounded-box border border-ink bg-surface px-4 font-semibold hover:bg-sunken">{t('inbox/order')}</Link>}
            </header>
            {chat.orders && chat.orders.length > 0 && (
                <ul aria-label={t('inbox/orders')} className="border-b border-line">
                    {chat.orders.map((order) => (
                        <li key={order.id}><Link href={`/s/${shop?.slug}/orders/${order.id}`} className="flex min-h-11 items-center gap-3 hover:underline"><span className="tabular-nums">{t('order/number', { number: order.number })}</span><Badge tone={tones[order.state]}>{t(`order/tabs/${order.state}`)}</Badge><span className="ml-auto tabular-nums">{taka(order.total)}</span></Link></li>
                    ))}
                </ul>
            )}

            <div className="grow py-4">
                {older !== null && <p className="mb-3"><Link href={`${at}?${new URLSearchParams({ ...Object.fromEntries(new URLSearchParams(tail)), before: String(older) })}`} className={quiet}>{t('inbox/older')}</Link></p>}
                <ol aria-label={t('inbox/talk')} aria-live="polite" className="grid gap-3">
                    {messages.map((one) => <Bubble key={one.id} one={one} place={place} locale={locale} />)}
                </ol>
                {!newest && <p className="mt-3"><Link href={`${at}${tail}`} className={quiet}>{t('inbox/newest')}</Link></p>}
                {maySet && newest && <p className="mt-4 text-small"><button type="button" onClick={() => box.current?.showModal()} className={`${quiet} text-muted`}>{t('inbox/clear')}</button></p>}
                <div ref={end} />
            </div>
            {newest && <Answer key={chat.id} at={`${at}${tail}`} base={base} chat={chat} maySet={maySet} />}
            <Ask box={box} title={t('inbox/clear_sure')} go={t('inbox/clear')} danger busy={busy} onGo={() => router.delete(at, { onStart: () => setBusy(true), onFinish: () => setBusy(false) })}><p className="text-muted">{t('inbox/clear_hint', { place })}</p></Ask>
        </section>
    );
}

function Bubble({ one, place, locale }: { one: Message; place: string; locale: 'bn' | 'en' }) {
    const t = useText();
    const photo = one.kind === 'photo';
    const about = photo ? (one.photo ? null : t(one.coming ? 'inbox/coming' : 'inbox/lost', { place })) : one.kind === 'text' ? null : t(`inbox/kind/${one.kind}`, { place });
    const wrong = one.state === 'failed' || one.state === 'unsure';

    return (
        <li className={`grid max-w-[85%] gap-1 lg:max-w-[70%] ${one.from_us ? 'justify-self-end' : 'justify-self-start'}`}>
            <div className={`grid gap-2 rounded-box border px-3.5 py-2.5 ${one.from_us ? 'border-transparent bg-brand-soft' : 'border-line bg-surface'}`}>
                {one.photo && <a href={one.photo} target="_blank" rel="noreferrer"><img src={one.photo} alt={t('inbox/see')} loading="lazy" className="max-h-72 min-h-16 rounded-box" /></a>}
                {about && <p className="text-muted">{about}</p>}
                {one.body && <p className="whitespace-pre-line wrap-anywhere">{one.body}</p>}
            </div>
            <p className={`text-small text-muted ${one.from_us ? 'text-right' : ''}`}>
                {[one.from_us && (one.here ? one.by : t('inbox/in_app', { place })), when(one.at, locale), one.edited && t('inbox/edited'), one.from_us && !wrong && t(`inbox/state/${one.state}`), one.charged && t('inbox/charged')].filter(Boolean).join(', ')}
            </p>
            {wrong && <p className={`text-small text-right ${one.state === 'failed' ? 'text-bad' : 'text-warn'}`}>{t(`inbox/state/${one.state}`, { place })}{one.state === 'failed' && one.fault && ` ${t(`inbox/fault/${one.fault}`)}`}</p>}
        </li>
    );
}

/** The box to write in. When nothing can go, the reason stands here instead, before anybody types. */
function Answer({ at, base, chat, maySet }: { at: string; base: string; chat: About; maySet: boolean }) {
    const { locale } = useShared();
    const t = useText();
    const form = useForm({ body: '', key: crypto.randomUUID() as string });
    const [over, setOver] = useState(false);
    // The window can close while the page stands open.
    useEffect(() => {
        setOver(false);
        if (!chat.open_until) return;
        const timer = setTimeout(() => setOver(true), Math.min(new Date(chat.open_until).getTime() - Date.now(), 2 ** 31 - 1));

        return () => clearTimeout(timer);
    }, [chat.open_until]);
    const no = !chat.line_ok ? 'line' : !chat.open_until || over ? 'closed' : chat.stopped ? 'paid' : null;
    const send = () => {
        const sent = form.data.body;
        // Somebody may write the next line while this one is on its way.
        form.post(at, { preserveScroll: true, onSuccess: () => form.setData((now) => ({ body: now.body.startsWith(sent) ? now.body.slice(sent.length).trimStart() : now.body, key: crypto.randomUUID() })),
            // What was refused is a new answer when it is sent again.
            onError: () => form.setData('key', crypto.randomUUID()) });
    };

    return (
        <div className="sticky bottom-0 -mx-4 border-t border-line bg-bg px-4 py-3 pb-[max(0.75rem,env(safe-area-inset-bottom))] lg:mx-0 lg:px-0">
            {no ? (
                <div>
                    <p>{t(`inbox/no/${no}`)}</p>
                    <p className="flex flex-wrap items-center gap-x-5">
                        {no === 'closed' && chat.phone && <><a href={`tel:${chat.phone}`} className={quiet}>{t('inbox/call')}</a><a href={`sms:${chat.phone}`} className={quiet}>{t('inbox/sms')}</a></>}
                        {no !== 'closed' && maySet && <Link href={`${base}/lines`} className={quiet}>{t('inbox/agree')}</Link>}
                    </p>
                    {form.data.body && <p className="mt-2 rounded-box bg-sunken px-3.5 py-2.5 whitespace-pre-line wrap-anywhere">{form.data.body}</p>}
                </div>
            ) : (
                <form onSubmit={(event) => { event.preventDefault(); send(); }}>
                    <Area label={t('inbox/answer')} rows={2} maxLength={2000} error={form.errors.body ?? form.errors.key} value={form.data.body} onChange={(event) => form.setData('body', event.target.value)} />
                    <div className="mt-2 flex items-center gap-3">
                        <p className="min-w-0 text-small text-muted">{chat.open_until && t('inbox/closes', { at: when(chat.open_until, locale) })}{chat.sent !== null && ` ${t(chat.over > 0 ? 'inbox/used_over' : 'inbox/used', { count: count(chat.sent), free: count(chat.free), over: count(chat.over) })}`}</p>
                        <Button busy={form.processing} disabled={form.data.body.trim() === ''} className="ml-auto shrink-0"><PaperPlaneRightIcon size={20} aria-hidden />{t(form.processing ? 'inbox/sending' : 'inbox/send')}</Button>
                    </div>
                </form>
            )}
        </div>
    );
}
