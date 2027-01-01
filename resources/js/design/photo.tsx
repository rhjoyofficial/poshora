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

/** What was put in before, to use once more. Takes the picture of the library itself, or a copy of it as a file. */
export function FromLibrary({ onPicture, onFile }: { onPicture?: (picture: Kept) => void; onFile?: (file: File) => void }) {
    const { shop } = useShared();
    const t = useText();
    const [all, setAll] = useState<{ pictures: Kept[]; more: boolean } | null>(null);
    const [busy, setBusy] = useState(false);
    const [failed, setFailed] = useState(false);
    const base = `/s/${shop?.slug}/pictures`;
    const ask = async <T,>(path: string, read: (answer: Response) => Promise<T>): Promise<T | null> => {
        setBusy(true);
        setFailed(false);
        try {
            const answer = await fetch(`${base}/${path}`, { headers: { Accept: 'application/json' } });
            if (answer.ok) return await read(answer);
        } catch { /* said below */ } finally {
            setBusy(false);
        }
        setFailed(true);

        return null;
    };
    const more = async (from: Kept[]) => {
        const last = from.at(-1);
        const next = await ask(`pick${last ? `?before=${last.id}` : ''}`, (answer) => answer.json() as Promise<{ pictures: Kept[]; more: boolean }>);
        if (next) setAll({ pictures: [...from, ...next.pictures], more: next.more });
    };
    const take = async (one: Kept) => {
        if (onFile) {
            const file = await ask(`${one.id}/file`, async (answer) => new File([await answer.blob()], 'picture.webp', { type: 'image/webp' }));
            if (!file) return;
            onFile(file);
        }
        onPicture?.(one);
        setAll(null);
    };

    return (
        <>
            <button type="button" disabled={busy} aria-expanded={all !== null} onClick={() => { if (all) setAll(null); else void more([]); }} className="min-h-11 px-1 text-small font-semibold underline underline-offset-4 disabled:opacity-60">{t('library/from')}</button>
            {failed && <p role="alert" className="text-small text-bad">{t('library/failed')}</p>}
            {all && (all.pictures.length === 0
                ? <p className="text-small text-muted">{t('library/empty')}</p>
                : (
                    <div className="max-h-64 w-full overflow-y-auto">
                        <ul className="flex flex-wrap gap-2">
                            {all.pictures.map((one, i) => (
                                <li key={one.id}>
                                    <button type="button" disabled={busy} aria-label={t('library/picture', { number: String(i + 1) })} onClick={() => void take(one)} className="block size-20 overflow-hidden rounded-box border border-line bg-sunken hover:border-ink disabled:opacity-60">
                                        <img src={one.url} alt="" loading="lazy" className="size-full object-cover" />
                                    </button>
                                </li>
                            ))}
                        </ul>
                        {all.more && <button type="button" disabled={busy} onClick={() => void more(all.pictures)} className="min-h-11 px-1 text-small font-semibold underline underline-offset-4 disabled:opacity-60">{t('library/older')}</button>}
                    </div>
                ))}
        </>
    );
}
