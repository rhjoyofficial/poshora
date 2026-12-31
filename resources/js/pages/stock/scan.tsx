import { Link, useHttp } from '@inertiajs/react';
import { MinusIcon, PlusIcon } from '@phosphor-icons/react';
import { useCallback, useEffect, useRef, useState } from 'react';
import { Camera } from '@/kit/camera';
import { Thumb } from '@/kit/lists';
import { Button, Field, buttonClass } from '@/kit/parts';
import { useRefused, useShared, useText } from '@/kit/shared';
import { Shell } from '@/kit/shell';
import { count, latin } from '@/kit/shop';

type Size = { id: number; name: string; label: string; photo: string | null; code: string | null; held?: number };
type Mine = Size & { pieces: number };
/** What this phone has found. "typed" are the signs of numbers that were typed: the person looked at the shelf of now. Kept on the phone, so a lost line or a closed page loses nothing. */
type Kept = { hand: string; found: Mine[]; late: number[]; typed?: Record<number, string> };

const read = (key: string): Kept => {
    try {
        const kept = JSON.parse(localStorage.getItem(key) ?? '') as Kept;
        if (typeof kept.hand === 'string' && Array.isArray(kept.found) && Array.isArray(kept.late)) return kept;
    } catch {
        // Nothing kept yet, or a browser that keeps nothing.
    }

    return { hand: crypto.randomUUID(), found: [], late: [] };
};

export default function Scan({ sheet, done, sums, all }: { sheet: { id: number; category: string | null }; done: number; sums: Record<number, number>; all: number }) {
    const { shop } = useShared();
    const t = useText();
    const refused = useRefused();
    const base = `/s/${shop?.slug}/stock/sheets/${sheet.id}`;
    const key = `poshora.count.${sheet.id}`;
    const [kept, setKept] = useState<Kept>(() => read(key));
    const [typed, setTyped] = useState('');
    const [note, setNote] = useState<{ text: string; code?: string } | null>(null);
    const [lost, setLost] = useState('');
    // Somebody closed the sheet: nothing more goes up.
    const [ended, setEnded] = useState(false);
    const codes = useRef(new Map<string, Size | 'asked'>());
    const asks = useHttp<Record<string, never>, Size>({});
    const sends = useHttp<{ hand: string; found: { id: number; pieces: number; typed: string | null }[] }, { all: { id: number; pieces: number }[]; left: { id: number; pieces: number }[] }>({ hand: '', found: [] });

    useEffect(() => { try { localStorage.setItem(key, JSON.stringify(kept)); } catch { /* A private window keeps nothing; the server has it a second later. */ } }, [key, kept]);

    // What all phones have together, as the server last said it.
    const [together, setTogether] = useState<Record<number, number>>(sums);
    const set = useCallback((size: Size, to: (now: number) => number, typed = false) => setKept((now) => {
        const old = now.found.find((one) => one.id === size.id);
        const pieces = Math.min(1_000_000, Math.max(0, to(old?.pieces ?? 0)));

        return { ...now, found: [{ ...size, pieces }, ...now.found.filter((one) => one.id !== size.id)], late: [...now.late.filter((id) => id !== size.id), size.id], typed: typed ? { ...now.typed, [size.id]: crypto.randomUUID() } : now.typed ?? {} };
    }), []);

    // The numbers go up a moment after the last scan, and again and again until they have arrived.
    const { late, found } = kept;
    const [turn, setTurn] = useState(0);
    const newest = useRef(kept);
    useEffect(() => { newest.current = kept; }, [kept]);
    // The wait counts from the first number that has not gone up. Were it from the last, steady scanning would hold all of them back.
    const waiting = late.length > 0;
    useEffect(() => {
        if (!waiting || sends.processing || ended) return;
        const timer = setTimeout(() => {
            const { hand, found: all, late: open, typed: signs = {} } = newest.current;
            const going = all.filter((one) => open.includes(one.id)).slice(0, 200).map(({ id, pieces }) => ({ id, pieces, typed: signs[id] ?? null }));
            sends.transform(() => ({ hand, found: going }));
            sends.post(`${base}/counts`, {
                onSuccess: (answer) => {
                    setLost('');
                    setTogether((now) => ({ ...now, ...Object.fromEntries(answer.all.map((one) => [one.id, one.pieces])) }));
                    // What was scanned while this was on its way goes with the next one.
                    setKept((now) => {
                        const there = (id: number) => going.some((one) => one.id === id && now.found.find((mine) => mine.id === id)?.pieces === one.pieces);

                        const back = new Map(answer.left.filter((one) => there(one.id)).map((one) => [one.id, one.pieces]));

                        return { ...now, found: now.found.map((one) => ({ ...one, pieces: back.get(one.id) ?? one.pieces })), late: now.late.filter((id) => !there(id)), typed: Object.fromEntries(Object.entries(now.typed ?? {}).filter(([id]) => !there(Number(id)))) };
                    });
                    const other = all.find((one) => one.id === answer.left[0]?.id);
                    if (other) setNote({ text: t('count/others', { name: [other.name, other.label].filter(Boolean).join(', ') }) });
                },
                onHttpException: (answer) => { if (answer.status === 409) setEnded(true); setLost(answer.status === 409 ? t('count/ended') : refused(answer)); },
                onNetworkError: () => setLost(t('count/late')),
                onFinish: () => setTurn((now) => now + 1),
            }).catch(() => undefined);
        }, lost ? 5000 : 900);

        return () => clearTimeout(timer);
        // One message at a time: the next one starts when the last has ended.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [waiting, turn, ended]);

    const scan = (raw: string) => {
        const code = latin(raw.trim());
        if (code === '') return;
        const known = codes.current.get(code.toUpperCase());
        if (known === 'asked') return;
        if (known) { setNote(null); set(known, (now) => now + 1); return; }
        codes.current.set(code.toUpperCase(), 'asked');
        const forget = (text: string, unknown = false) => { codes.current.delete(code.toUpperCase()); setNote(unknown ? { text, code } : { text }); };
        asks.get(`${base}/code?c=${encodeURIComponent(code)}`, {
            onSuccess: (size) => { codes.current.set(code.toUpperCase(), size); setNote(null); set(size, (now) => now + 1); },
            onHttpException: (answer) => forget(answer.status === 404 ? t('count/unknown', { code }) : answer.status === 422 ? (JSON.parse(answer.data) as { message: string }).message : refused(answer), answer.status === 404),
            onNetworkError: () => forget(t('no_line')),
            onFinish: () => { if (codes.current.get(code.toUpperCase()) === 'asked') codes.current.delete(code.toUpperCase()); },
        }).catch(() => undefined);
    };

    const now = found[0];
    const round = 'grid size-12 shrink-0 place-items-center rounded-box border border-line bg-surface hover:bg-sunken active:translate-y-px disabled:opacity-50';

    return (
        <Shell title={sheet.category ?? t('count/title')} action={<Link href={`${base}/review`} className={buttonClass('plain')}>{t('count/look')}</Link>}>
            <div className="grid gap-6 lg:grid-cols-[minmax(0,26rem)_1fr] lg:gap-10">
                <div className="grid content-start gap-4">
                    <Camera onCode={scan} />
                    <form noValidate onSubmit={(event) => { event.preventDefault(); scan(typed); setTyped(''); }} className="grid grid-cols-[1fr_auto] items-start gap-2.5">
                        <Field label={t('count/code')} hint={t('count/code_hint')} maxLength={60} autoComplete="off" autoCapitalize="none" spellCheck={false} value={typed} onChange={(event) => setTyped(event.target.value)} />
                        <Button look="plain" className="mt-7.5">{t('count/add')}</Button>
                    </form>
                    <div aria-live="polite" className="grid gap-2">
                        {note && <p className="rounded-box bg-warn-soft px-3.5 py-2.5 text-warn"><b className="font-semibold">{note.text}</b>{note.code && <span className="block">{t('count/unknown_how')}</span>}</p>}
                        {lost && <p className="rounded-box bg-bad-soft px-3.5 py-2.5 text-bad">{lost}</p>}
                    </div>
                </div>

                <section>
                    <p className="text-muted">{t('count/so_far', { done: count(Math.max(done, found.length)), all: count(all) })}</p>
                    {now && (
                        <div aria-live="polite" className="mt-3 flex flex-wrap items-center gap-x-4 gap-y-3 border-y border-ink py-3">
                            <Thumb src={now.photo} className="h-16 w-13" />
                            <p className="min-w-0 flex-1 basis-32"><b className="block font-semibold wrap-anywhere">{now.name}</b><span className="text-small text-muted">{now.label}</span>
                                {together[now.id] !== undefined && together[now.id] !== now.pieces && !late.includes(now.id) && <span className="block text-small">{t('count/together', { count: count(together[now.id] ?? 0) })}</span>}
                                {(now.held ?? 0) > 0 && <span className="block text-small text-warn">{t('count/held', { count: count(now.held ?? 0) })}</span>}</p>
                            <div className="flex items-center gap-2">
                                <button type="button" aria-label={t('one_less')} disabled={now.pieces === 0} onClick={() => set(now, (n) => n - 1)} className={round}><MinusIcon size={20} aria-hidden /></button>
                                <input
                                    aria-label={t('count_field')} inputMode="numeric" autoComplete="off" maxLength={7} value={String(now.pieces)} onFocus={(event) => event.target.select()}
                                    onChange={(event) => { const text = latin(event.target.value).replace(/\D/g, ''); set(now, () => Number(text || 0), true); }}
                                    className="h-12 w-20 rounded-box bg-transparent text-center text-h2 font-bold tabular-nums outline-none focus-visible:ring-1 focus-visible:ring-ink"
                                />
                                <button type="button" aria-label={t('one_more')} onClick={() => set(now, (n) => n + 1)} className={round}><PlusIcon size={20} aria-hidden /></button>
                            </div>
                        </div>
                    )}
                    {!now && <p className="mt-3 border-t border-line pt-4">{t('count/first')}</p>}
                    <ul>
                        {found.slice(1, 60).map((one) => (
                            <li key={one.id} className="border-b border-line">
                                <button type="button" onClick={() => set(one, (n) => n)} className="flex min-h-12 w-full items-center justify-between gap-3 py-2 text-left hover:bg-sunken">
                                    <span className="min-w-0 wrap-anywhere">{[one.name, one.label].filter(Boolean).join(', ')}</span><b className="font-semibold tabular-nums">{count(one.pieces)}</b>
                                </button>
                            </li>
                        ))}
                    </ul>
                    {found.length > 0 && <p className="mt-3 text-small text-muted">{late.length > 0 ? t('count/going_up') : t('count/up')}</p>}
                </section>
            </div>
        </Shell>
    );
}
