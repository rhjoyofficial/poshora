import { useHttp } from '@inertiajs/react';
import { PlusIcon } from '@phosphor-icons/react';
import { useRef, useState } from 'react';
import { Thumb } from './lists';
import { Field } from './parts';
import { useRefused, useText } from './shared';
import { full } from './shop';

type Shown = { id: number; name: string; label: string; photo: string | null };
type ListProps<Good> = { about: (good: Good) => string; price: (good: Good) => string; onPick: (good: Good) => void };

/** Looks for a product while somebody types, or takes what a scanner sends. */
export function Finder<Good extends Shown>({ from, label, hint, none, about, price, onPick }: ListProps<Good> & { from: string; label: string; hint: string; none: string }) {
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
            http.get(`${from}?q=${encodeURIComponent(words)}`, {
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
                label={label} error={lost || undefined} hint={found?.length === 0 ? none : hint} type="search" maxLength={60} autoComplete="off" value={text}
                onChange={(event) => look(event.target.value)}
                // Enter takes the first one found, also when the list is still on its way, as after
                // a scanner. It never saves a half-written form.
                onKeyDown={(event) => {
                    if (event.key !== 'Enter') return;
                    event.preventDefault();
                    if (found?.[0] && shown.current === text.trim()) pick(found[0]); else eager.current = text.trim();
                }}
            />
            {found && found.length > 0 && <GoodList goods={found} about={about} price={price} onPick={pick} />}
        </div>
    );
}

export function GoodList<Good extends Shown>({ goods, about, price, onPick }: ListProps<Good> & { goods: Good[] }) {
    return (
        <ul>
            {goods.map((good) => (
                <li key={good.id} className="border-b border-line">
                    <button type="button" onClick={() => onPick(good)} className="flex min-h-14 w-full items-center gap-3 py-2 text-left hover:bg-sunken">
                        <Thumb src={good.photo} className="h-11 w-9" />
                        <span className="min-w-0 flex-1"><b className="block font-semibold wrap-anywhere">{full(good)}</b><span className="text-small text-muted">{about(good)}</span></span>
                        <span className="font-semibold tabular-nums">{price(good)}</span>
                        <PlusIcon size={20} className="mr-1 shrink-0" aria-hidden />
                    </button>
                </li>
            ))}
        </ul>
    );
}
