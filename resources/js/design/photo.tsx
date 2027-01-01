import { ImageSquareIcon } from '@phosphor-icons/react';
import { useEffect, useRef, useState } from 'react';
import { useShared, useText } from '@/kit/shared';
import { shrink } from '@/kit/shop';

export const small = 'inline-flex min-h-11 items-center gap-1.5 rounded-box border border-line bg-surface px-3.5 text-small font-semibold hover:bg-sunken disabled:opacity-60';

/** One of the library. */
export type Kept = { id: number; url: string };

/** A photo that is there already, or a new one from this phone. */
export function PhotoPick({ now, file, onFile, onDrop, onPicture }: { now: string | null; file: File | null; onFile: (file: File) => void; onDrop?: () => void; onPicture?: (picture: Kept) => void }) {
    const t = useText();
    const pick = useRef<HTMLInputElement>(null);
    const [fresh, setFresh] = useState<string | null>(null);
    const [state, setState] = useState<'reading' | 'heavy' | null>(null);

    // The browser keeps the chosen file in memory until its address is given back.
    useEffect(() => {
        if (!file) { setFresh(null); return; }
        const address = URL.createObjectURL(file);
        setFresh(address);

        return () => URL.revokeObjectURL(address);
    }, [file]);

    const take = async (chosen: File | undefined) => {
        if (!chosen) return;
        setState('reading');
        const ready = await shrink(chosen);
        setState(ready ? null : 'heavy');
        if (ready) onFile(ready);
    };
    const shown = fresh ?? now;

    return (
        <div>
            <div className="flex flex-wrap items-center gap-3">
                {shown
                    ? <img src={shown} alt="" className="h-24 w-32 shrink-0 rounded-box bg-sunken object-cover" />
                    : <span className="grid h-24 w-32 shrink-0 place-items-center rounded-box bg-sunken text-muted"><ImageSquareIcon size={28} aria-hidden /></span>}
                <div className="grid justify-items-start gap-1">
                    <button type="button" disabled={state === 'reading'} onClick={() => pick.current?.click()} className={small}>{t(state === 'reading' ? 'photo_reading' : 'look_picture_choose')}</button>
                    {onPicture && <FromLibrary onPicture={onPicture} />}
                    {shown && onDrop && <button type="button" onClick={onDrop} className="min-h-11 px-1 text-small text-bad underline-offset-4 hover:underline">{t('photo_drop')}</button>}
                </div>
            </div>
            <input ref={pick} type="file" accept="image/jpeg,image/png,image/webp" className="sr-only" tabIndex={-1} aria-hidden onChange={(event) => { void take(event.target.files?.[0]); event.target.value = ''; }} />
            {state === 'heavy' && <p role="alert" className="mt-1.5 text-small text-bad">{t('photo_heavy')}</p>}
        </div>
    );
}

/** What was put in before, to use once more. */
function FromLibrary({ onPicture }: { onPicture: (picture: Kept) => void }) {
    const { shop } = useShared();
    const t = useText();
    const [all, setAll] = useState<Kept[] | null>(null);
    const open = async () => {
        if (all) { setAll(null); return; }
        const answer = await fetch(`/s/${shop?.slug}/pictures/pick`, { headers: { Accept: 'application/json' } }).catch(() => null);
        setAll(answer?.ok ? await answer.json() as Kept[] : []);
    };

    return (
        <>
            <button type="button" aria-expanded={all !== null} onClick={() => void open()} className="min-h-11 px-1 text-small font-semibold underline underline-offset-4">{t('library/from')}</button>
            {all && (all.length === 0
                ? <p className="text-small text-muted">{t('library/empty')}</p>
                : (
                    <ul className="grid max-h-64 grid-cols-3 gap-2 overflow-y-auto">
                        {all.map((one, i) => (
                            <li key={one.id}>
                                <button type="button" aria-label={t('library/picture', { number: String(i + 1) })} onClick={() => { setAll(null); onPicture(one); }} className="block size-20 overflow-hidden rounded-box border border-line bg-sunken hover:border-ink">
                                    <img src={one.url} alt="" loading="lazy" className="size-full object-cover" />
                                </button>
                            </li>
                        ))}
                    </ul>
                ))}
        </>
    );
}
