import { Link, router } from '@inertiajs/react';
import { ImageSquareIcon, PaperPlaneRightIcon, XIcon } from '@phosphor-icons/react';
import { type FormEvent, useEffect, useRef, useState } from 'react';
import { small } from '@/design/photo';
import { Area, Button } from '@/kit/parts';
import { day, shortly, useShared, useText } from '@/kit/shared';
import { count, shrink, taka } from '@/kit/shop';

type Row = { id: number; kind: 'price' | 'offer' | 'show' | 'stock'; name: string; before: number | null; after: number | null };
type New = {
    id: number; kind: 'product' | 'category'; name: string; text: string | null; category: string | null; price: number | null; offer: number | null;
    pieces: number | null; product: number | null; photo: string | null;
};
type Turn = {
    adds: { state: 'open' | 'done' | 'left' | 'old'; rows: New[] } | null;
    id: number; said: string; by: string | null; at: string; photo: boolean; state: 'waiting' | 'working' | 'done' | 'failed' | 'stopped' | 'undone'; used: number;
    ad: { url: string; name: string; photo: string | null; day: number | null; days: number | null; text: string | null; state: string } | null;
    lines: string[]; page: string | null; tool: boolean; offers: { state: 'open' | 'done' | 'left' | 'old'; rows: Row[] } | null;
};
export type Talk = { left: number; most: number; free: number; price: number; until: string | null; turns: Turn[] };

/** So many lines are read at a glance. The rest opens with a tap. */
const ROWS = 6;

export function Chat({ talk, seen, waits, onSent }: { talk: Talk; seen: number; waits: boolean; onSent: () => void }) {
    const { shop, seat, locale } = useShared();
    const t = useText();
    const [said, setSaid] = useState('');
    const [file, setFile] = useState<File | null>(null);
    const [state, setState] = useState<'reading' | 'sending' | null>(null);
    const [problem, setProblem] = useState<string | null>(null);
    const pick = useRef<HTMLInputElement>(null);
    const list = useRef<HTMLOListElement>(null);
    const newest = talk.turns.at(-1);
    const price = talk.most === 0 ? t('design/chat/price_none') : [
        t('design/chat/price', { most: talk.most, left: count(talk.left) }),
        talk.free > 0 && talk.until && t('design/chat/price_free', { free: count(talk.free), until: day(talk.until, locale) }),
        talk.free === 0 && talk.price > 0 && t('design/chat/price_own', { taka: taka(talk.price) }),
    ].filter(Boolean).join(' ');

    // What was said last is at the bottom, and its answer has to be seen when it comes.
    useEffect(() => { list.current?.scrollTo({ top: list.current.scrollHeight }); }, [newest?.id, newest?.state]);

    const send = (text: string) => {
        if (text.trim() === '' || waits || state) return;
        router.post(`/s/${shop?.slug}/look/say`, { seen, said: text, ...(file ? { file } : {}) }, {
            preserveScroll: true, preserveState: true, forceFormData: true,
            onStart: () => { setState('sending'); setProblem(null); },
            onFinish: () => setState(null),
            onError: (errors) => setProblem(Object.values(errors)[0] ?? ''),
            onSuccess: () => { setSaid(''); setFile(null); onSent(); },
        });
    };
    const stop = (turn: number) => router.post(`/s/${shop?.slug}/look/stop/${turn}`, {}, {
        preserveScroll: true, preserveState: true, onStart: () => { setState('sending'); setProblem(null); }, onFinish: () => setState(null),
        onError: (errors) => setProblem(Object.values(errors)[0] ?? ''),
    });
    const take = async (chosen: File | undefined) => {
        if (!chosen) return;
        setState('reading');
        const ready = await shrink(chosen);
        setState(null);
        setProblem(ready ? null : t('photo_heavy'));
        if (ready) setFile(ready);
    };

    return (
        <div className="flex flex-col gap-4 lg:h-[calc(100dvh-14.5rem)] lg:min-h-[24rem]">
            {talk.turns.length === 0
                ? (
                    <div className="lg:flex-1">
                        <p className="text-muted">{t('design/chat/hello')}</p>
                        <ul className="mt-3 grid justify-items-start gap-2">
                            {[0, 1, 2].map((n) => <li key={n}><button type="button" onClick={() => setSaid(t(`design/chat/try/${n}`))} className={`${small} py-2 text-left`}>{t(`design/chat/try/${n}`)}</button></li>)}
                        </ul>
                    </div>
                )
                : (
                    <ol ref={list} tabIndex={0} aria-label={t('design/chat/list')} aria-live="polite" className="max-h-[40dvh] overflow-y-auto border-y border-line lg:max-h-none lg:flex-1">
                        {talk.turns.map((turn) => (
                            <li key={turn.id} className="border-b border-line py-3.5 last:border-0">
                                <p className="font-semibold wrap-anywhere whitespace-pre-line">{turn.said}</p>
                                <p className="mt-0.5 text-small text-muted">
                                    {[turn.by, shortly(turn.at, locale), turn.photo && t('design/chat/with_photo'), turn.used > 0 && t(turn.used === 1 ? 'design/chat/cost_one' : 'design/chat/cost', { count: turn.used }), turn.state === 'undone' && t('design/chat/undone')].filter(Boolean).join(', ')}
                                </p>
                                <div className={`mt-2 grid gap-1 wrap-anywhere ${turn.state === 'undone' ? 'text-muted' : ''}`}>
                                    {turn.state === 'waiting' || turn.state === 'working'
                                        ? (
                                            <>
                                                <p className="text-muted">{t('design/chat/working')}</p>
                                                <button type="button" disabled={state !== null} onClick={() => stop(turn.id)} className={`${small} justify-self-start`}>{t('design/chat/stop')}</button>
                                            </>
                                        )
                                        : turn.lines.map((line, n) => <p key={n} className={turn.state === 'failed' ? 'text-bad' : ''}>{line}</p>)}
                                    {turn.tool && turn.id === seen && <a href={`/s/${shop?.slug}/preview?draft=1`} target="_blank" rel="noopener" className="inline-flex min-h-11 items-center justify-self-start font-semibold underline underline-offset-4">{t('design/chat/try_tool')}</a>}
                                    {turn.page && <Link href={turn.page} className="inline-flex min-h-11 items-center justify-self-start font-semibold underline underline-offset-4">{t('design/chat/see_page')}</Link>}
                                </div>
                                {turn.adds && <Adds turn={turn.id} adds={turn.adds} />}
                                {turn.offers && <Offers turn={turn.id} offers={turn.offers} />}
                                {turn.ad && <AdDraft ad={turn.ad} />}
                            </li>
                        ))}
                    </ol>
                )}

            <form onSubmit={(event: FormEvent) => { event.preventDefault(); send(said); }} className="grid gap-2">
                <Area label={t('design/chat/label')} value={said} maxLength={500} rows={2} onChange={(event) => setSaid(event.target.value)} error={problem ?? undefined} className="max-h-44 min-h-20"
                    hint={price} />
                {talk.most === 0 && seat?.may.includes('billing') && <Link href={`/s/${shop?.slug}/balance`} className="inline-flex min-h-11 items-center justify-self-start text-small font-semibold underline underline-offset-4">{t('balance/add')}</Link>}
                <div className="flex flex-wrap items-center gap-2">
                    {file
                        ? <button type="button" onClick={() => setFile(null)} className={small}><XIcon size={18} aria-hidden />{t('design/chat/photo_off')}</button>
                        : <button type="button" disabled={state !== null} onClick={() => pick.current?.click()} className={small}><ImageSquareIcon size={18} aria-hidden />{t(state === 'reading' ? 'photo_reading' : 'design/chat/photo')}</button>}
                    <Button busy={state === 'sending'} disabled={waits || state !== null || said.trim() === ''} className="ml-auto min-h-11! py-1.5!"><PaperPlaneRightIcon size={18} aria-hidden />{t('design/chat/send')}</Button>
                </div>
                <input ref={pick} type="file" accept="image/jpeg,image/png,image/webp" className="sr-only" tabIndex={-1} aria-hidden onChange={(event) => { void take(event.target.files?.[0]); event.target.value = ''; }} />
            </form>
        </div>
    );
}

/** An ad that was asked for. The rest is done on its own page. */
function AdDraft({ ad }: { ad: NonNullable<Turn['ad']> }) {
    const t = useText();

    return (
        <section aria-label={t('made_ad/one')} className="mt-3 flex gap-3 rounded-box border border-line bg-surface p-3">
            {ad.photo && <img src={ad.photo} alt="" className="size-20 shrink-0 rounded-box object-cover" />}
            <div className="min-w-0 flex-1 wrap-anywhere">
                <p className="font-semibold">{ad.name}</p>
                <p className="text-small text-muted">{[ad.day !== null && t('made_ad/day_short', { day: taka(ad.day) }), ad.days !== null && t('made_ad/days_short', { many: String(ad.days) })].filter(Boolean).join(', ') || t('made_ad/money_open')}</p>
                {ad.text && <p className="mt-1 text-small whitespace-pre-line">{ad.text}</p>}
                <Link href={ad.url} className="inline-flex min-h-11 items-center text-small font-semibold underline underline-offset-4">{t(ad.state === 'draft' ? 'made_ad/open_draft' : 'made_ad/see')}</Link>
            </div>
        </section>
    );
}

/** Goods that are not there yet, with everything that would be saved. */
function Adds({ turn, adds }: { turn: number; adds: NonNullable<Turn['adds']> }) {
    const { shop } = useShared();
    const t = useText();
    const [busy, setBusy] = useState<'yes' | 'no' | null>(null);
    const [problem, setProblem] = useState<string | null>(null);
    const answer = (button: 'yes' | 'no') => router.post(`/s/${shop?.slug}/look/adds/${turn}/${button}`, {}, {
        preserveScroll: true, preserveState: true, onStart: () => { setBusy(button); setProblem(null); }, onFinish: () => setBusy(null),
        onError: (errors) => setProblem(Object.values(errors)[0] ?? ''),
    });

    return (
        <section aria-label={t('design/chat/adds')} className="mt-3 rounded-box border border-line bg-surface p-3">
            <ul>
                {adds.rows.map((row) => (
                    <li key={row.id} className="flex gap-3 border-b border-line pb-3 not-first:pt-3 last:border-0">
                        {row.photo && <img src={row.photo} alt="" className="size-20 shrink-0 rounded-box object-cover" />}
                        <div className="min-w-0 flex-1 wrap-anywhere">
                            <p className="text-small text-muted">{t(row.kind === 'product' ? 'design/chat/new_product' : 'design/chat/new_category')}{row.category && `, ${row.category}`}</p>
                            <p className="font-semibold">{row.name}</p>
                            {row.price !== null && (
                                <dl className="mt-1 grid gap-0.5 text-small tabular-nums">
                                    <div className="flex justify-between gap-3"><dt className="text-muted">{t('design/chat/kind/price')}</dt><dd className="font-semibold">৳ {taka(row.price)}</dd></div>
                                    {row.offer !== null && <div className="flex justify-between gap-3"><dt className="text-muted">{t('design/chat/add_offer')}</dt><dd className="font-semibold">৳ {taka(row.offer)}</dd></div>}
                                    <div className="flex justify-between gap-3"><dt className="text-muted">{t('design/chat/add_stock')}</dt><dd>{row.pieces === null ? t('design/chat/add_stock_none') : count(row.pieces)}</dd></div>
                                </dl>
                            )}
                            {row.text && <p className="mt-1 text-small whitespace-pre-line">{row.text}</p>}
                            {row.product !== null && <Link href={`/s/${shop?.slug}/products/${row.product}`} className="inline-flex min-h-11 items-center text-small font-semibold underline underline-offset-4">{t('design/chat/add_open')}</Link>}
                        </div>
                    </li>
                ))}
            </ul>
            {adds.state === 'open' && adds.rows.some((row) => row.kind === 'product') && <p className="mt-2 text-small text-muted">{t('design/chat/add_draft')}</p>}
            {adds.state === 'open'
                ? (
                    <div className="mt-2 flex flex-wrap gap-2">
                        <Button type="button" busy={busy === 'yes'} disabled={busy !== null} onClick={() => answer('yes')} className="min-h-11! py-1.5!">{t('design/chat/add_yes')}</Button>
                        <button type="button" disabled={busy !== null} onClick={() => answer('no')} className={small}>{t('design/chat/add_no')}</button>
                    </div>
                )
                : <p className={`mt-2 text-small font-semibold ${adds.state === 'done' ? 'text-good' : 'text-muted'}`}>{t(adds.state === 'old' ? 'design/chat/old' : `design/chat/add_${adds.state}`)}</p>}
            {problem && <p role="alert" className="mt-2 text-small text-bad">{problem}</p>}
        </section>
    );
}

/** Every number before and after. Nothing has changed until somebody says yes. */
function Offers({ turn, offers }: { turn: number; offers: NonNullable<Turn['offers']> }) {
    const { shop } = useShared();
    const t = useText();
    const [busy, setBusy] = useState<'yes' | 'no' | null>(null);
    const [problem, setProblem] = useState<string | null>(null);
    const [all, setAll] = useState(false);
    const rows = all ? offers.rows : offers.rows.slice(0, ROWS);
    const show = (kind: Row['kind'], value: number | null) => {
        if (value === null) return t('design/chat/no_offer');
        if (kind === 'show') return t(value === 1 ? 'design/chat/shown' : 'design/chat/hidden');

        return kind === 'stock' ? count(value) : taka(value);
    };
    const answer = (button: 'yes' | 'no') => router.post(`/s/${shop?.slug}/look/offers/${turn}/${button}`, {}, {
        preserveScroll: true, preserveState: true, onStart: () => { setBusy(button); setProblem(null); }, onFinish: () => setBusy(null),
        onError: (errors) => setProblem(Object.values(errors)[0] ?? ''),
    });

    return (
        <div className="mt-3 rounded-box border border-line bg-surface p-3">
            <table className="w-full text-small">
                <caption className="sr-only">{t('design/chat/offers')}</caption>
                <thead><tr className="text-muted"><td /><th scope="col" className="pb-1 pl-2 text-right font-normal">{t('design/chat/was')}</th><th scope="col" className="pb-1 pl-2 text-right font-normal">{t('design/chat/will')}</th></tr></thead>
                <tbody>
                    {rows.map((row) => (
                        <tr key={row.id} className="border-t border-line align-top">
                            <th scope="row" className="py-1.5 text-left font-normal wrap-anywhere">{row.name}<span className="block text-muted">{t(`design/chat/kind/${row.kind}`)}</span></th>
                            <td className="py-1.5 pl-2 text-right tabular-nums">{show(row.kind, row.before)}</td>
                            <td className="py-1.5 pl-2 text-right font-semibold tabular-nums">{show(row.kind, row.after)}</td>
                        </tr>
                    ))}
                </tbody>
            </table>
            {rows.length < offers.rows.length && <button type="button" onClick={() => setAll(true)} className="min-h-11 text-small font-semibold underline underline-offset-4">{t('design/chat/more', { count: offers.rows.length - rows.length })}</button>}
            {offers.state === 'open'
                ? (
                    <div className="mt-2 flex flex-wrap gap-2">
                        <Button type="button" busy={busy === 'yes'} disabled={busy !== null} onClick={() => answer('yes')} className="min-h-11! py-1.5!">{t('design/chat/yes')}</Button>
                        <button type="button" disabled={busy !== null} onClick={() => answer('no')} className={small}>{t('design/chat/no')}</button>
                    </div>
                )
                : <p className={`mt-2 text-small font-semibold ${offers.state === 'done' ? 'text-good' : 'text-muted'}`}>{t(`design/chat/${offers.state}`)}</p>}
            {problem && <p role="alert" className="mt-2 text-small text-bad">{problem}</p>}
        </div>
    );
}
