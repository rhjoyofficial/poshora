import { Link, router } from '@inertiajs/react';
import { PlusIcon } from '@phosphor-icons/react';
import { useRef, useState } from 'react';
import { Ask } from '@/kit/ask';
import { buttonClass } from '@/kit/parts';
import { useShared, useText } from '@/kit/shared';
import { Shell } from '@/kit/shell';
import { count, shrink } from '@/kit/shop';

type One = { id: number; url: string; large: string; width: number; height: number; places: string[] };
type Props = { pictures: { data: One[]; prev_page_url: string | null; next_page_url: string | null }; products: number };

export default function Library({ pictures, products }: Props) {
    const { shop, seat } = useShared();
    const t = useText();
    const base = `/s/${shop?.slug}/pictures`;
    const pick = useRef<HTMLInputElement>(null);
    const box = useRef<HTMLDialogElement>(null);
    const [going, setGoing] = useState<One | null>(null);
    const [busy, setBusy] = useState(false);
    const [problem, setProblem] = useState('');
    const visit = { preserveScroll: true, onStart: () => { setBusy(true); setProblem(''); }, onFinish: () => { setBusy(false); box.current?.close(); }, onError: (all: Record<string, string>) => setProblem(Object.values(all)[0] ?? '') };

    const add = async (chosen: File | undefined) => {
        if (!chosen) return;
        setBusy(true);
        const file = await shrink(chosen);
        setBusy(false);
        if (file) router.post(base, { file }, { ...visit, forceFormData: true });
        else setProblem(t('photo_heavy'));
    };
    const more = 'inline-flex min-h-11 items-center font-semibold underline underline-offset-4';

    return (
        <Shell title={t('library/title')} action={<>{seat?.ads && <Link href={base.replace(/pictures$/, 'made-ads')} className="inline-flex min-h-11 items-center text-small font-semibold underline underline-offset-4">{t('made_ad/title')}</Link>}<Link href={`${base}/ad`} className="inline-flex min-h-11 items-center text-small font-semibold underline underline-offset-4">{t('poster/go')}</Link><button type="button" disabled={busy} className={buttonClass()} onClick={() => pick.current?.click()}><PlusIcon size={20} aria-hidden />{t('library/add')}</button></>}>
            <input ref={pick} type="file" accept="image/jpeg,image/png,image/webp" className="sr-only" tabIndex={-1} aria-hidden onChange={(event) => { void add(event.target.files?.[0]); event.target.value = ''; }} />
            {problem && <p role="alert" className="mb-4 text-bad">{problem}</p>}
            {pictures.data.length === 0 && <p className="max-w-[60ch] py-6 text-muted">{t('library/empty')}</p>}
            <ul className="grid grid-cols-2 gap-x-3 gap-y-5 sm:grid-cols-3 lg:grid-cols-4 xl:grid-cols-5">
                {pictures.data.map((one, i) => (
                    <li key={one.id}>
                        <a href={one.large} target="_blank" rel="noreferrer" className="block aspect-4/3 overflow-hidden rounded-box bg-sunken">
                            <img src={one.url} alt={t('library/picture', { number: String(i + 1) })} width={one.width} height={one.height} loading="lazy" className="size-full object-contain" />
                        </a>
                        <div className="mt-1 flex min-h-11 items-center justify-between gap-2 text-small">
                            <span className={one.places.length > 0 ? '' : 'text-muted'}>{one.places.length > 0 ? one.places.map((place) => t(`library/place/${place}`)).join(', ') : t('library/nowhere')}</span>
                            {one.places.length === 0 && <button type="button" className="min-h-11 min-w-11 shrink-0 px-1 text-bad underline-offset-4 hover:underline" onClick={() => { setGoing(one); box.current?.showModal(); }}>{t('library/delete')}</button>}
                        </div>
                    </li>
                ))}
            </ul>
            <nav className="mt-6 flex gap-6">
                {pictures.prev_page_url && <a href={pictures.prev_page_url} className={more}>{t('library/newer')}</a>}
                {pictures.next_page_url && <a href={pictures.next_page_url} className={more}>{t('library/older')}</a>}
            </nav>
            {products > 0 && <p className="mt-6 max-w-[60ch] text-small text-muted">{t('library/products', { count: count(products) })}</p>}
            <Ask box={box} title={t('library/sure')} go={t('library/delete')} danger busy={busy} onGo={() => going && router.delete(`${base}/${going.id}`, visit)}>
                {going && <img src={going.url} alt="" className="max-h-48 w-auto rounded-box object-contain" />}
            </Ask>
        </Shell>
    );
}
