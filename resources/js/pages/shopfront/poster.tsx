import { Link, router, useHttp } from '@inertiajs/react';
import { DownloadSimpleIcon, ShareNetworkIcon } from '@phosphor-icons/react';
import { useEffect, useRef, useState } from 'react';
import { canFilm, film, long, MOST_PHOTOS } from '@/design/film';
import { type Area, drawPoster, opened, type Plan, ready, SHAPES, type Shape, toFile } from '@/design/poster';
import { Finder, GoodList } from '@/kit/finder';
import { Nothing } from '@/kit/lists';
import { Button, Choice, Field } from '@/kit/parts';
import { useRefused, useShared, useText } from '@/kit/shared';
import { Shell } from '@/kit/shell';
import { count, taka } from '@/kit/shop';
import { AskDrawing, type Drawn } from './drawn';

type Product = { id: number; name: string; price: number; from: boolean; was: number | null; photos: { id: number; url: string; width: number; height: number }[]; seen: string };
type Good = { id: number; name: string; label: string; photo: string | null; price: number; from: boolean };
type SignOf = { name: string; colour: string; logo: { url: string; width: number; height: number } | null };
type Props = { product: Product | null; newest: Good[]; sign: SignOf; writer: number | null; scenes: Drawn | null };

const quiet = 'inline-flex min-h-11 min-w-11 items-center gap-2 text-small font-semibold underline underline-offset-4';

export default function PosterPage({ product, newest, sign, writer, scenes }: Props) {
    const { shop, seat } = useShared();
    const t = useText();
    const home = `/s/${shop?.slug}/pictures/ad`;

    return (
        <Shell title={t('poster/title')} action={<>{seat?.ads && <Link href={`/s/${shop?.slug}/made-ads`} className={quiet}>{t('made_ad/title')}</Link>}<Link href={`/s/${shop?.slug}/pictures`} className={quiet}>{t('library/title')}</Link></>}>
            {product ? <Drawing key={product.id} {...{ product, sign, writer, scenes, home }} /> : <Goods newest={newest} home={home} />}
        </Shell>
    );
}

function Goods({ newest, home }: { newest: Good[]; home: string }) {
    const t = useText();
    const list = { about: () => '', price: (good: Good) => t(good.from ? 'poster/from' : 'poster/price', { amount: taka(good.price) }), onPick: (good: Good) => router.get(home, { product: good.id }) };

    return newest.length === 0
        ? <Nothing title={t('poster/no_goods')} hint={t('poster/no_goods_hint')} />
        : (
            <div className="max-w-xl">
                <p className="max-w-[60ch]">{t('poster/lead')}</p>
                <div className="mt-5"><Finder<Good> from={`${home}/goods`} label={t('poster/which')} hint={t('poster/which_hint')} none={t('poster/which_none')} {...list} /></div>
                <h2 className="mt-6 text-h3 font-semibold">{t('poster/newest')}</h2>
                <GoodList goods={newest} {...list} />
            </div>
        );
}

function Drawing({ product, sign, writer, scenes, home }: { product: Product; sign: SignOf; writer: number | null; scenes: Drawn | null; home: string }) {
    const t = useText();
    const canvas = useRef<HTMLCanvasElement>(null);
    const [moves, setMoves] = useState(false);
    const [photo, setPhoto] = useState(product.photos[0]?.id ?? null);
    const [shape, setShape] = useState<Shape>('tall');
    const [fill, setFill] = useState(true);
    const [ground, setGround] = useState<'light' | 'colour'>('light');
    const [scene, setScene] = useState<number | null>(null);
    const [behind, setBehind] = useState<ImageBitmap | null>(null);
    const [line, setLine] = useState('');
    const [opens, setOpens] = useState<{ photo: ImageBitmap | null; logo: ImageBitmap | null } | null>(null);
    const [lost, setLost] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [busy, setBusy] = useState<'take' | 'share' | 'keep' | 'film' | null>(null);
    const [part, setPart] = useState(0);
    const [kept, setKept] = useState<number | null>(null);
    const { shop, seat } = useShared();
    const [made, setMade] = useState<{ file: File; url: string } | null>(null);
    const [able, setAble] = useState<boolean | null>(null);
    const stop = useRef<AbortController | null>(null);
    const refused = useRefused();
    const http = useHttp<{ product: number; seen: string; line: string }, { ok: boolean }>({ product: product.id, seen: product.seen, line: '' });

    useEffect(() => {
        let here = true;
        setOpens(null);
        setLost(false);
        void Promise.all([photo === null ? null : opened(`${home}/photo/${photo}`), sign.logo ? opened(sign.logo.url) : null]).then(([one, logo]) => {
            if (!here) return;
            setLost(photo !== null && one === null);
            setOpens({ photo: one, logo });
        });

        return () => { here = false; };
    }, [photo, home, sign.logo?.url]);

    useEffect(() => {
        let here = true;
        setBehind(null);
        if (scene !== null) {
            void opened(`${home.replace(/\/ad$/, '')}/${scene}/file`).then((picture) => {
                if (!here) return;
                setBehind(picture);
                if (!picture) { setScene(null); setErrors({ all: t('poster/photo_lost') }); }
            });
        }

        return () => { here = false; };
    }, [scene, home]);

    const words = line.replace(/\s+/g, ' ').trim();
    const price = t(product.from ? 'poster/from' : 'poster/price', { amount: taka(product.price) });
    const was = product.was === null ? null : t('poster/price', { amount: taka(product.was) });
    const drawOn = (on: HTMLCanvasElement, one: ImageBitmap | null): Area | null => {
        const plan: Plan = { shape, fill, ground, line: words };
        const logo = opens?.logo ?? null;

        return drawPoster(on, plan, { name: product.name, price, was }, { ...sign, logo, logoSize: logo ?? { width: 1, height: 1 } }, one, one ?? { width: 1, height: 1 }, behind && { picture: behind, size: behind });
    };
    useEffect(() => {
        let here = true;
        void ready(`${product.name}${price}${was ?? ''}${words}${sign.name}`).then(() => {
            if (here && canvas.current && opens) drawOn(canvas.current, opens.photo);
        });

        return () => { here = false; };
    }, [opens, behind, shape, fill, ground, words, product.name, price, was, sign]);

    // A film shows what was chosen when it was made.
    useEffect(() => () => { stop.current?.abort(); setMade(null); }, [moves, behind, shape, fill, ground, words, product.seen]);
    // The player may still be reading it when it goes.
    useEffect(() => () => { if (made) setTimeout(() => URL.revokeObjectURL(made.url), 10_000); }, [made]);
    useEffect(() => {
        if (!moves) return;
        let here = true;
        setAble(null);
        void canFilm(shape).then((can) => { if (here) setAble(can); });

        return () => { here = false; };
    }, [moves, shape]);

    /** Name, price and words are looked at once more by the shop before the picture leaves this page. */
    const wrong = (all: Record<string, string>) => {
        setErrors(all);
        if (all.seen || all.product) router.reload({ only: ['product'] });
    };
    const allowed = async (): Promise<boolean> => {
        let good = false;
        http.transform(() => ({ product: product.id, seen: product.seen, line: words }));
        await http.post(`${home}/check`, { onSuccess: () => { good = true; }, onError: (all) => wrong(all as Record<string, string>), onHttpException: (answer) => setErrors({ all: refused(answer) }), onNetworkError: () => setErrors({ all: t('no_line') }) }).catch(() => undefined);

        return good;
    };
    const give = async (how: 'take' | 'share', then: (file: File) => Promise<void> | void) => {
        setErrors({});
        setBusy(how);
        try {
            const file = (await allowed()) && canvas.current ? await toFile(canvas.current) : null;
            if (file) await then(file);
        } finally {
            setBusy(null);
        }
    };
    const make = async () => {
        setErrors({});
        setMade(null);
        setPart(0);
        setBusy('film');
        const stops = new AbortController();
        stop.current = stops;
        const photos: ImageBitmap[] = [];
        try {
            if (!(await allowed()) || stops.signal.aborted) return;
            for (const one of product.photos.slice(0, MOST_PHOTOS)) {
                const picture = await opened(`${home}/photo/${one.id}`);
                if (picture) photos.push(picture);
            }
            const base = document.createElement('canvas');
            const area = drawOn(base, null);
            if (!area || photos.length === 0) { setErrors({ all: t('poster/photo_lost') }); return; }
            const file = await film(base, area, photos, stops.signal, setPart);
            if (file) setMade({ file, url: URL.createObjectURL(file) });
        } catch {
            if (!stops.signal.aborted) setErrors({ all: t('poster/film_failed') });
        } finally {
            photos.forEach((one) => one.close());
            setBusy(null);
        }
    };
    const take = (file: File) => {
        const address = URL.createObjectURL(file);
        const link = Object.assign(document.createElement('a'), { href: address, download: `${shape}-${product.id}.${file.type === 'video/mp4' ? 'mp4' : 'jpg'}` });
        link.click();
        setTimeout(() => URL.revokeObjectURL(address), 10_000);
    };
    const keep = async () => {
        setErrors({});
        setBusy('keep');
        const file = canvas.current && (await toFile(canvas.current));
        if (!file) { setBusy(null); return; }
        router.post(home, { file, product: product.id, seen: product.seen, line: words }, { forceFormData: true, preserveScroll: true, preserveState: true, onError: wrong, onFinish: () => setBusy(null), onFlash: (flash) => setKept(typeof flash.kept === 'number' ? flash.kept : null) });
    };
    const canShare = typeof navigator.canShare === 'function' && navigator.canShare({ files: [new File([''], moves ? 'ad.mp4' : 'ad.jpg', { type: moves ? 'video/mp4' : 'image/jpeg' })] });
    const shared = Math.min(MOST_PHOTOS, product.photos.length);
    const blocked = !opens || lost || busy !== null || (scene !== null && !behind);
    const problem = errors.seen ?? errors.product ?? errors.file ?? errors.all;

    return (
        <div className="grid max-w-5xl gap-8 lg:grid-cols-[minmax(0,26rem)_1fr] lg:gap-x-14">
            <div className="lg:sticky lg:top-6 lg:self-start">
                <canvas
                    ref={canvas} role="img" aria-label={t('poster/shows', { name: product.name, price, line: words })} width={SHAPES[shape].width} height={SHAPES[shape].height}
                    className={`mx-auto h-auto rounded-box bg-sunken ${made ? 'hidden' : 'block'} ${shape === 'story' ? 'max-h-[70dvh] w-auto' : 'max-h-[70dvh] max-w-full'}`}
                />
                {made && <video src={made.url} controls playsInline muted aria-label={t('poster/shows', { name: product.name, price, line: words })} className="mx-auto block max-h-[70dvh] max-w-full rounded-box bg-sunken" />}
                {lost && <p role="alert" className="mt-2 text-small text-bad">{t('poster/photo_lost')}</p>}
            </div>
            <div className="grid content-start gap-6">
                <div>
                    <b className="block text-h3 font-semibold wrap-anywhere">{product.name}</b>
                    <p className="text-muted">{price}{was && <> <s>{was}</s></>}</p>
                    <Link href={home} className={quiet}>{t('poster/other')}</Link>
                </div>
                {product.photos.length === 0 && <p className="text-warn">{t('poster/no_photo')} <Link href={home.replace(/pictures\/ad$/, `products/${product.id}`)} className={quiet}>{t('poster/add_photo')}</Link></p>}
                {product.photos.length > 0 && <Options name="kind" title={t('poster/kind')} now={moves ? 'film' : 'picture'} all={['picture', 'film'] as const} text={(one) => t(`poster/kinds/${one}`)} onChoose={(one) => setMoves(one === 'film')} />}
                {product.photos.length > 1 && !moves && (
                    <fieldset>
                        <legend className="mb-1.5 text-small font-semibold">{t('poster/photo')}</legend>
                        <div className="flex flex-wrap gap-2">
                            {product.photos.map((one, i) => (
                                <label key={one.id} className="cursor-pointer overflow-hidden rounded-box border-2 border-transparent has-checked:border-ink has-focus-visible:outline-2 has-focus-visible:outline-offset-2">
                                    <input type="radio" name="photo" checked={one.id === photo} onChange={() => setPhoto(one.id)} className="sr-only" />
                                    <img src={one.url} alt={t('library/picture', { number: String(i + 1) })} className="size-16 object-cover" />
                                </label>
                            ))}
                        </div>
                    </fieldset>
                )}
                <Options name="shape" title={t('poster/shape')} now={shape} all={['tall', 'square', 'story'] as const} text={(one) => t(`poster/shapes/${one}`)} onChoose={setShape} />
                {scene === null && <Options name="fill" title={t('poster/fill')} now={fill ? 'full' : 'whole'} all={['full', 'whole'] as const} text={(one) => t(`poster/fills/${one}`)} onChoose={(one) => setFill(one === 'full')} />}
                <div>
                    <Options name="ground" title={t('poster/ground')} now={scene === null ? ground : null} all={['light', 'colour'] as const} text={(one) => t(`poster/grounds/${one}`)} onChoose={(one) => { setGround(one); setScene(null); }} />
                    {scenes && <Scenes {...{ scenes, scene, home }} onChoose={setScene} />}
                </div>
                <div>
                    <Field label={t('poster/line')} hint={t('poster/line_hint', { count: count(60) })} error={errors.line} maxLength={60} value={line} onChange={(event) => { setLine(event.target.value); setErrors({}); }} />
                    {writer !== null && <Lines product={product.id} from={`${home}/lines`} left={writer} onUse={(text) => { setLine(text); setErrors({}); }} />}
                </div>
                <div>
                    {problem && <p role="alert" className="mb-3 text-bad">{problem}</p>}
                    {moves ? (
                        <>
                            {made ? (
                                <div className="flex flex-wrap gap-2.5">
                                    <Button type="button" onClick={() => take(made.file)}><DownloadSimpleIcon size={20} aria-hidden />{t('poster/take')}</Button>
                                    {canShare && <Button type="button" look="plain" onClick={() => void navigator.share({ files: [made.file] }).catch(() => undefined)}><ShareNetworkIcon size={20} aria-hidden />{t('poster/share')}</Button>}
                                </div>
                            ) : <Button type="button" busy={busy === 'film'} disabled={blocked || !able} onClick={() => void make()}>{t('poster/film_make')}</Button>}
                            <p role="status" className="mt-3">{busy === 'film' ? t('poster/film_part', { part: String(Math.round(part * 100)) }) : ''}</p>
                            {able === false && <p className="mt-3 text-warn">{t('poster/film_not_here')}</p>}
                        </>
                    ) : <div className="flex flex-wrap gap-2.5">
                        <Button type="button" busy={busy === 'take'} disabled={blocked} onClick={() => void give('take', take)}><DownloadSimpleIcon size={20} aria-hidden />{t('poster/take')}</Button>
                        {canShare && <Button type="button" look="plain" busy={busy === 'share'} disabled={blocked} onClick={() => void give('share', (file) => navigator.share({ files: [file] }).catch(() => undefined))}><ShareNetworkIcon size={20} aria-hidden />{t('poster/share')}</Button>}
                        <Button type="button" look="plain" busy={busy === 'keep'} disabled={blocked} onClick={() => void keep()}>{t('poster/keep')}</Button>
                    </div>}
                    {seat?.ads && kept !== null && !moves && <button type="button" onClick={() => router.post(`/s/${shop?.slug}/made-ads`, { product: product.id, picture: kept }, { onError: (all) => wrong({ all: Object.values(all)[0] ?? '' }) })} className={`${quiet} mt-2`}>{t('made_ad/with_it')}</button>}
                    <p className="mt-3 max-w-[60ch] text-small text-muted">{moves && t('poster/film_about', { seconds: String(long(shared)), count: count(shared) })} {t('poster/later')}</p>
                </div>
            </div>
        </div>
    );
}

function Options<One extends string>({ name, title, now, all, text, onChoose }: { name: string; title: string; now: One | null; all: readonly One[]; text: (one: One) => string; onChoose: (one: One) => void }) {
    return (
        <fieldset>
            <legend className="mb-1.5 text-small font-semibold">{title}</legend>
            <div className="flex flex-wrap gap-2">{all.map((one) => <Choice key={one} name={name} on={one === now} onChoose={() => onChoose(one)}>{text(one)}</Choice>)}</div>
        </fieldset>
    );
}

/** Places that are drawn to stand behind the photo. */
function Scenes({ scenes, scene, home, onChoose }: { scenes: Drawn; scene: number | null; home: string; onChoose: (scene: number) => void }) {
    const t = useText();
    const [open, setOpen] = useState(scenes.state === 'waiting' || scenes.state === 'working');

    return (
        <div className="mt-2">
            {scenes.pictures.length > 0 && (
                <div role="group" aria-label={t('poster/scenes')} className="flex flex-wrap gap-2">
                    {scenes.pictures.map((one, i) => (
                        <label key={one.id} className="cursor-pointer overflow-hidden rounded-box border-2 border-transparent has-checked:border-ink has-focus-visible:outline-2 has-focus-visible:outline-offset-2">
                            <input type="radio" name="ground" checked={one.id === scene} onChange={() => onChoose(one.id)} className="sr-only" />
                            <img src={one.url} alt={t('poster/scene', { number: String(i + 1) })} className="h-24 w-16 object-cover" />
                        </label>
                    ))}
                </div>
            )}
            {open ? (
                <div className="mt-3 rounded-box border border-line bg-surface p-4">
                    <h3 className="font-semibold">{t('poster/scene_title')}</h3>
                    <p className="text-small text-muted">{t('poster/scene_lead')}</p>
                    <AskDrawing drawn={scenes} prop="scenes" to={`${home}/scene`} words={{ about: t('poster/scene_about'), hint: t('poster/scene_hint'), go: t('poster/scene_go'), wait: t('details/draw_wait') }} />
                </div>
            ) : <button type="button" onClick={() => setOpen(true)} className={quiet}>{t('poster/scene_title')}</button>}
        </div>
    );
}

/** Three lines to take one of. They cost nothing and are counted with the product texts of the day. */
function Lines({ product, from, left: first, onUse }: { product: number; from: string; left: number; onUse: (text: string) => void }) {
    const t = useText();
    const refused = useRefused();
    const [lines, setLines] = useState<string[]>([]);
    const [left, setLeft] = useState(first);
    const http = useHttp<{ product: number; writer?: string }, { lines: string[]; left: number }>({ product });
    const ask = () => void http.post(from, {
        onSuccess: (answer) => { setLines(answer.lines); setLeft(answer.left); },
        onHttpException: (answer) => http.setError({ writer: refused(answer) } as never),
        onNetworkError: () => http.setError({ writer: t('no_line') } as never),
    }).catch(() => undefined);

    return (
        <div aria-live="polite">
            {left > 0
                ? <button type="button" disabled={http.processing} onClick={ask} className={`${quiet} disabled:opacity-60`}>{t(http.processing ? 'poster/asking' : lines.length > 0 ? 'poster/ask_again' : 'poster/ask')}</button>
                : <p className="mt-1 text-small text-muted">{t('poster/asked_enough')}</p>}
            {http.errors.writer && <p role="alert" className="text-small text-bad">{http.errors.writer}</p>}
            {lines.length > 0 && <ul className="mt-1 flex flex-wrap gap-2">{lines.map((one) => <li key={one}><button type="button" onClick={() => onUse(one)} className="min-h-11 rounded-box border border-line bg-surface px-3.5 text-left hover:bg-sunken">{one}</button></li>)}</ul>}
        </div>
    );
}
