import { Link, router, useForm, usePoll } from '@inertiajs/react';
import { ArrowSquareOutIcon } from '@phosphor-icons/react';
import { type ReactNode, useEffect, useRef, useState } from 'react';
import { Ask } from '@/kit/ask';
import { Button, buttonClass, Field, SwitchLine } from '@/kit/parts';
import { useFirstError, useShared, useText, when } from '@/kit/shared';
import { Shell } from '@/kit/shell';
import { count, taka } from '@/kit/shop';

type Woo = { address: string; state: 'asked' | 'came' | 'checks' | 'on' | 'stopped'; fault: 'refused' | 'silent' | 'gone' | null; stock_on: boolean; listed: boolean; answered_at: string | null; fails: boolean; was_joined: boolean };
type Late = { id: number; shown: string; total: number | null; why: string; there: string; paid: boolean; at: string; missing: string[]; url: string };
export type Counts = { open: number; changes: number; empties: number; trouble: number; all: number };
type Props = { woo: Woo | null; is_owner: boolean; practice: boolean; counts?: Counts; waiting?: { count: number; rows: Late[] }; ended?: { id: number; number: number; shown: string }[] };

const quiet = 'inline-flex min-h-11 items-center gap-2 text-small font-semibold underline underline-offset-4';

export default function WooPage({ woo, is_owner: isOwner, practice, counts, waiting, ended }: Props) {
    const { shop } = useShared();
    const t = useText();
    const home = `/s/${shop?.slug}/woo`;
    const moving = woo?.state === 'checks' || (woo?.state === 'on' && (!woo.listed || !woo.answered_at));
    const { start, stop } = usePoll(4000, {}, { autoStart: false });
    useEffect(() => { if (moving) start(); else stop(); return stop; }, [moving, start, stop]);

    return (
        <Shell title={t('woo/title')}>
            {!woo && <Join home={home} isOwner={isOwner} />}
            {woo && !counts && <div className="max-w-xl"><State woo={woo} home={home} isOwner={isOwner} /></div>}
            {woo && counts && (
                <div className="grid max-w-5xl gap-9 lg:grid-cols-[1fr_21rem] lg:gap-x-12">
                    <div className="grid min-w-0 content-start gap-9">
                        {woo.state === 'stopped' && <State woo={woo} home={home} isOwner={isOwner} />}
                        {ended && ended.length > 0 && (
                            <section>
                                <h2 className="text-h3 font-semibold">{t('woo/ended_title')}</h2>
                                <p className="text-muted">{t('woo/ended_hint')}</p>
                                <ul className="mt-2 flex flex-wrap gap-x-5">{ended.map((one) => <li key={one.id}><Link href={`/s/${shop?.slug}/orders/${one.id}`} className={quiet}>{t('woo/ended_one', { number: one.number, shown: one.shown })}</Link></li>)}</ul>
                            </section>
                        )}
                        {waiting && <Waiting waiting={waiting} home={home} />}
                    </div>
                    <aside className="grid content-start gap-8">
                        {woo.state === 'on' && <State woo={woo} home={home} isOwner={isOwner} />}
                        <Stock woo={woo} counts={counts} home={home} />
                    </aside>
                </div>
            )}
            {practice && isOwner && <Practice home={home} woo={woo} />}
        </Shell>
    );
}

function Join({ home, isOwner, address = '', again = false }: { home: string; isOwner: boolean; address?: string; again?: boolean }) {
    const t = useText();
    const form = useForm({ address });
    useFirstError(form.errors);
    if (!isOwner) return <p className="max-w-[60ch] text-muted">{t('woo/only_owner')}</p>;

    return (
        <form noValidate className="grid max-w-xl gap-5" onSubmit={(event) => { event.preventDefault(); form.post(home, { preserveScroll: true }); }}>
            {!again && (
                <div className="max-w-[60ch]">
                    <p>{t('woo/lead')}</p>
                    <p className="mt-2 text-muted">{t('woo/lead_more')}</p>
                </div>
            )}
            <Field label={t('woo/address')} hint={t('woo/address_hint')} error={form.errors.address} inputMode="url" autoCapitalize="none" autoComplete="off" spellCheck={false} maxLength={300} value={form.data.address} onChange={(event) => form.setData('address', event.target.value)} />
            <div><Button busy={form.processing}>{t(again ? 'woo/join_again' : 'woo/join')}</Button></div>
        </form>
    );
}

/** How the joining goes, and what can be done about it. */
function State({ woo, home, isOwner }: { woo: Woo; home: string; isOwner: boolean }) {
    const { locale } = useShared();
    const t = useText();
    const leave = useRef<HTMLDialogElement>(null);
    const form = useForm({});
    const again = useForm({});
    const waits = woo.state === 'asked' || woo.state === 'came';
    const news = woo.state === 'stopped' ? t(`woo/fault/${woo.fault}`)
        : woo.state === 'on' ? (woo.answered_at ? t(woo.fails ? 'woo/silent_since' : 'woo/answered', { when: when(woo.answered_at, locale) }) : t('woo/first'))
            : t(`woo/hint/${woo.state}`);

    return (
        <section aria-live="polite">
            <h2 className={`text-h3 font-semibold ${woo.state === 'stopped' ? 'text-bad' : ''}`}>{t(`woo/state/${woo.state}`)}</h2>
            <p className="wrap-anywhere">{woo.address.replace('https://', '')}</p>
            <p className={`mt-1 ${woo.fails && woo.state === 'on' ? 'text-warn' : 'text-muted'}`}>{news}</p>
            {isOwner && (waits || woo.fault === 'refused') && <div className="mt-4"><Join home={home} isOwner again address={woo.address.replace('https://', '')} /></div>}
            <p className="mt-2 flex flex-wrap items-center gap-x-5">
                {woo.state === 'on' && <button type="button" disabled={again.processing} onClick={() => again.post(`${home}/again`, { preserveScroll: true })} className={quiet}>{t('woo/ask_now')}</button>}
                {isOwner && woo.state === 'stopped' && woo.fault !== 'refused' && <Button type="button" look="plain" busy={again.processing} onClick={() => again.post(`${home}/again`, { preserveScroll: true })}>{t('woo/try_again')}</Button>}
                {isOwner && woo.state !== 'checks' && <button type="button" onClick={() => leave.current?.showModal()} className={quiet}>{t(waits ? 'woo/give_up' : 'woo/leave')}</button>}
            </p>
            <Ask box={leave} title={t(waits ? 'woo/give_up_sure' : 'woo/leave_sure')} go={t(waits ? 'woo/give_up' : 'woo/leave')} danger busy={form.processing} onGo={() => form.delete(home, { preserveScroll: true, onSuccess: () => leave.current?.close() })}>
                <p className="text-muted">{t(!waits ? 'woo/leave_hint' : woo.was_joined ? 'woo/give_up_again' : 'woo/give_up_hint')}</p>
            </Ask>
        </section>
    );
}

function Waiting({ waiting, home }: { waiting: { count: number; rows: Late[] }; home: string }) {
    const { locale } = useShared();
    const t = useText();
    const box = useRef<HTMLDialogElement>(null);
    const [about, setAbout] = useState<Late | null>(null);
    const form = useForm({});

    return (
        <section>
            <h2 className="text-h3 font-semibold">{waiting.count === 0 ? t('woo/waits_none') : t('woo/waits_title', { count: count(waiting.count) })}</h2>
            <p className="text-muted">{t(waiting.count === 0 ? 'woo/waits_none_hint' : 'woo/waits_hint')}</p>
            <ul className="mt-3">
                {waiting.rows.map((one) => (
                    <li key={one.id} className="border-t border-line py-4">
                        <p className="flex flex-wrap items-baseline justify-between gap-x-4">
                            <b className="text-h3 font-semibold wrap-anywhere">{t('woo/number', { number: one.shown })}</b>
                            {one.total !== null && <span className="font-semibold tabular-nums">{t('woo/taka', { amount: taka(one.total) })}</span>}
                        </p>
                        <p className="wrap-anywhere">{t(`woo/why/${one.why}`, { there: one.there })}{one.missing.length > 0 && ` ${one.missing.join('; ')}`}</p>
                        <p className="text-small text-muted">{when(one.at, locale)}{one.paid && `, ${t('woo/paid_there')}`}</p>
                        <p className="flex flex-wrap items-center gap-x-5">
                            {one.why === 'goods' && one.missing.length > 0 && <Link href={`${home}/goods?tab=open`} className={quiet}>{t('woo/match_go')}</Link>}
                            <a href={one.url} target="_blank" rel="noreferrer" className={quiet}>{t('woo/open_there')}<ArrowSquareOutIcon size={18} aria-hidden /></a>
                            <button type="button" onClick={() => { setAbout(one); box.current?.showModal(); }} className={quiet}>{t('woo/handled')}</button>
                        </p>
                    </li>
                ))}
            </ul>
            {waiting.count > waiting.rows.length && <p className="border-t border-line pt-3 text-muted">{t('woo/waits_more', { count: count(waiting.count - waiting.rows.length) })}</p>}
            <Ask box={box} title={t('woo/handled_sure', { number: about?.shown ?? '' })} go={t('woo/handled')} busy={form.processing} onGo={() => form.post(`${home}/orders/${about?.id}`, { preserveScroll: true, onSuccess: () => box.current?.close() })}>
                <p className="text-muted">{t('woo/handled_hint')}</p>
            </Ask>
        </section>
    );
}

/** Before the first number goes there the seller sees how many of theirs will change. */
function Stock({ woo, counts, home }: { woo: Woo; counts: Counts; home: string }) {
    const t = useText();
    const box = useRef<HTMLDialogElement>(null);
    const form = useForm({});
    const turn = (on: boolean) => { form.transform(() => ({ on })); form.post(`${home}/stock`, { preserveScroll: true, onSuccess: () => box.current?.close() }); };
    const line = (tab: keyof Counts, text: ReactNode, tone = '') => counts[tab] > 0 && <li><Link href={`${home}/goods?tab=${tab}`} className={`${quiet} ${tone}`}>{text}</Link></li>;

    return (
        <section>
            <h2 className="text-h3 font-semibold">{t('woo/goods_title')}</h2>
            {!woo.listed && <p className="text-muted">{t('woo/reading')}</p>}
            {woo.listed && counts.all === 0 && <p className="text-muted">{t('woo/no_goods')}</p>}
            <ul>
                {line('open', t('woo/open_count', { count: count(counts.open) }))}
                {line('trouble', t('woo/trouble_count', { count: count(counts.trouble) }), 'text-bad')}
                {line('all', t('woo/all_count', { count: count(counts.all) }))}
            </ul>
            {woo.state === 'on' && woo.listed && counts.all > 0 && <div className="mt-3"><SwitchLine title={t('woo/stock')} hint={t(woo.stock_on ? 'woo/stock_is_on' : 'woo/stock_is_off')} on={woo.stock_on} onChange={(on) => { if (on) box.current?.showModal(); else turn(false); }} /></div>}
            <Ask box={box} title={t('woo/stock_sure')} go={t('woo/stock_go')} busy={form.processing} onGo={() => turn(true)}>
                <p>{t(counts.changes > 0 ? 'woo/stock_changes' : 'woo/stock_same', { count: count(counts.changes) })}{counts.empties > 0 && <b className="mt-1 block font-semibold text-bad">{t('woo/stock_empties', { count: count(counts.empties) })}</b>}</p>
                {counts.changes > 0 && <Link href={`${home}/goods?tab=changes`} className={quiet}>{t('woo/stock_look')}</Link>}
            </Ask>
        </section>
    );
}

/** Only where nothing is real: buttons for what would happen in the other shop. */
function Practice({ home, woo }: { home: string; woo: Woo | null }) {
    const t = useText();
    const go = (what: string) => router.post(`${home}/practice`, { what }, { preserveScroll: true });
    const ways = !woo ? ['join'] : woo.state === 'on' ? ['buy', 'strange', 'cancel'] : [];

    return ways.length > 0 && (
        <section className="mt-10 max-w-xl rounded-box border border-dashed border-line p-4">
            <h2 className="font-semibold">{t('woo/practice')}</h2>
            <p className="text-small text-muted">{t('woo/practice_hint')}</p>
            <div className="mt-3 flex flex-wrap gap-2.5">{ways.map((what) => <button key={what} type="button" onClick={() => go(what)} className={buttonClass('plain')}>{t(`woo/practice_do/${what}`)}</button>)}</div>
        </section>
    );
}
