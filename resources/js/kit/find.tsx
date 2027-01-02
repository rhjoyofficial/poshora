import { router, useHttp } from '@inertiajs/react';
import { MagnifyingGlassIcon, TagIcon } from '@phosphor-icons/react';
import { type RefObject, useEffect, useId, useRef, useState } from 'react';
import { Badge } from './lists';
import { Field } from './parts';
import { saying, useRefused, useShared, useText, when } from './shared';
import { taka } from './shop';

type State = 'new' | 'confirmed' | 'packed' | 'sent' | 'delivered' | 'returned' | 'cancelled';
type Found = { orders: { id: number; number: number; name: string; phone: string; state: State; at: string; total: number }[]; tag: { id: number; name: string } | null };

/** Finds an order from every page. Enter opens the first one, so a scanner works here too. */
export function FindOrder({ box }: { box: RefObject<HTMLDialogElement | null> }) {
    const { shop, locale } = useShared();
    const t = useText();
    const id = useId();
    const base = `/s/${shop?.slug}`;
    const [text, setText] = useState('');
    const [found, setFound] = useState<Found | null>(null);
    const [lost, setLost] = useState('');
    const http = useHttp<Record<string, never>, Found>({});
    const refused = useRefused();
    const timer = useRef<ReturnType<typeof setTimeout>>(undefined);
    // For which words the answer is, and for which ones Enter came before it.
    const wanted = useRef('');
    const shown = useRef('');
    const eager = useRef('');

    useEffect(() => () => clearTimeout(timer.current), []);
    const open = (path: string) => { box.current?.close(); router.visit(`${base}/${path}`); };
    const look = (typed: string) => {
        setText(typed);
        clearTimeout(timer.current);
        const words = typed.trim();
        wanted.current = words;
        setLost('');
        if (words === '') { setFound(null); return; }
        timer.current = setTimeout(() => {
            http.get(`${base}/find`, {
                headers: saying(words),
                onSuccess: (answer) => {
                    if (wanted.current !== words) return;
                    shown.current = words;
                    if (eager.current === words && answer.orders[0]) open(`orders/${answer.orders[0].id}`); else setFound(answer);
                    eager.current = '';
                },
                onHttpException: (answer) => setLost(refused(answer)),
                onNetworkError: () => setLost(t('no_line')),
            }).catch(() => undefined);
        }, 250);
    };
    const row = 'flex min-h-14 w-full flex-wrap items-center justify-between gap-x-4 border-b border-line py-2 text-left hover:bg-sunken';

    return (
        <dialog ref={box} aria-labelledby={id} onClose={() => look('')} onClick={(event) => { if (event.target === box.current) box.current?.close(); }} className="mx-auto mt-[8dvh] mb-auto max-h-[80dvh] w-[min(36rem,calc(100vw-2rem))] overflow-y-auto rounded-box bg-surface p-5 text-ink backdrop:bg-black/50">
            <h2 id={id} className="mb-3 text-h3 font-semibold">{t('find/title')}</h2>
            <Field
                label={t('find/label')} hint={found && found.orders.length === 0 && !found.tag ? t('find/none') : t('find/hint')} error={lost || undefined} type="search" maxLength={60} autoComplete="off" autoFocus value={text}
                onChange={(event) => look(event.target.value)}
                onKeyDown={(event) => {
                    if (event.key !== 'Enter') return;
                    event.preventDefault();
                    if (found?.orders[0] && shown.current === text.trim()) open(`orders/${found.orders[0].id}`); else eager.current = text.trim();
                }}
            />
            <ul className="mt-2">
                {found?.tag && <li><button type="button" onClick={() => open(`orders?tag=${found.tag?.id}`)} className={row}><span className="flex items-center gap-2.5 font-semibold"><TagIcon size={20} aria-hidden />{t('find/tag', { name: found.tag.name })}</span></button></li>}
                {found?.orders.map((one) => (
                    <li key={one.id}>
                        <button type="button" onClick={() => open(`orders/${one.id}`)} className={row}>
                            <span className="min-w-0"><b className="block font-semibold wrap-anywhere">{one.name}</b><span className="text-small text-muted tabular-nums">{t('order/number', { number: one.number })}, {one.phone}, {when(one.at, locale)}</span></span>
                            <span className="flex items-center gap-3"><Badge tone="quiet">{t(`order/tabs/${one.state}`)}</Badge><b className="font-semibold tabular-nums">{taka(one.total)}</b></span>
                        </button>
                    </li>
                ))}
            </ul>
            <button type="button" onClick={() => box.current?.close()} className="mt-3 min-h-11 w-full text-muted">{t('close')}</button>
        </dialog>
    );
}

export function FindButton({ box }: { box: RefObject<HTMLDialogElement | null> }) {
    const t = useText();

    return <button type="button" aria-haspopup="dialog" aria-label={t('find/title')} onClick={() => box.current?.showModal()} className="grid size-11 shrink-0 place-items-center rounded-box hover:bg-sunken"><MagnifyingGlassIcon size={24} aria-hidden /></button>;
}
