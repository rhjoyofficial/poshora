import { Head, Link, useForm, useHttp } from '@inertiajs/react';
import { ArrowLeftIcon, CameraIcon, PlusIcon, StarIcon, TrashIcon, XIcon } from '@phosphor-icons/react';
import { useEffect, useId, useRef, useState } from 'react';
import { FromLibrary } from '@/design/photo';
import { ToBin } from '@/kit/bin';
import { Button, Field, Switch } from '@/kit/parts';
import { useFirstError, useRefused, useShared, useText } from '@/kit/shared';
import { TagPick, useTags } from '@/kit/tags';
import { count, grams, kilos, poisha, shrink, taka } from '@/kit/shop';

type Variant = { id: number; option1: string; option2: string; sku: string | null; price: number; offer_price: number | null; cost?: number | null; grams: number | null; on_hand: number; counted: boolean };
type Product = {
    id: number; name: string; description: string | null; category: string | null; tags: string[]; status: 'draft' | 'live'; version: number; claims: string[]; option1_name: string | null; option2_name: string | null;
    sell_without_stock: boolean; photos: { id: number; url: string }[]; variants: Variant[];
};
type Row = { key: number; id: number | null; option1: string; option2: string; sku: string; price: string; offer_price: string; cost: string; cost_was: number | null; stock: string; grams: string; on_hand: number | null };
type Shot = { key: number; id: number | null; url: string; file: File | null };

const MOST_PHOTOS = 8;
let lastKey = 0;
const plain = (amount: number | null | undefined) => (amount == null ? '' : taka(amount));
const emptyRow = (like?: Row): Row => ({
    key: ++lastKey, id: null, option1: '', option2: '', sku: '', price: like?.price ?? '', offer_price: like?.offer_price ?? '', cost: like?.cost ?? '', cost_was: null, stock: '', grams: like?.grams ?? '', on_hand: null,
});

export default function ProductPage({ product, categories, tags: allTags, isOwner, writer }: { product: Product | null; categories: string[]; tags: string[]; isOwner: boolean; writer: number | null }) {
    const { shop, seat } = useShared();
    const t = useText();
    const list = `/s/${shop?.slug}/products`;
    const costs = seat?.may.includes('costs') ?? false;
    const categoryList = useId();
    const textId = useId();
    const pick = useRef<HTMLInputElement>(null);
    const tags = useTags(product?.tags ?? [], allTags);
    const [reading, setReading] = useState(false);
    const [heavy, setHeavy] = useState(false);
    const [shots, setShots] = useState<Shot[]>(() => (product?.photos ?? []).map((photo) => ({ key: ++lastKey, id: photo.id, url: photo.url, file: null })));
    const form = useForm({
        // As it was when this page was opened, also after a failed save.
        version: product?.version ?? null,
        name: product?.name ?? '', description: product?.description ?? '', category: product?.category ?? '',
        option1_name: product?.option1_name ?? '', option2_name: product?.option2_name ?? '', sell_without_stock: product?.sell_without_stock ?? false,
        rows: product
            ? product.variants.map((v): Row => ({ key: ++lastKey, id: v.id, option1: v.option1, option2: v.option2, sku: v.sku ?? '', price: plain(v.price), offer_price: plain(v.offer_price), cost: plain(v.cost), cost_was: v.cost ?? null, stock: '', grams: v.grams === null ? '' : kilos(v.grams), on_hand: v.counted ? v.on_hand : null }))
            : [emptyRow()],
    });
    const { data, setData, processing } = form;
    const errors = form.errors as Record<string, string | undefined>;
    useFirstError(form.errors);
    const many = data.option1_name !== '';
    const failed = Object.keys(errors).length > 0;
    const claims = [...new Set(Object.entries(errors).flatMap(([field, words]) => (field.startsWith('claims.') && words ? [words] : [])))];
    const open = claims.length > 0 ? claims : product?.claims ?? [];
    // The words that were ticked. Only some fit on the page at once, so the earlier ones are kept.
    const [proved, setProved] = useState<string[]>([]);
    const papers = open.length > 0 && open.every((words) => proved.includes(words));
    const photoError = heavy ? t('photo_heavy') : Object.entries(errors).find(([field]) => /^(files|photos)/.test(field))?.[1];

    // The browser keeps a chosen file in memory until its address is given back.
    const made = useRef<string[]>([]);
    useEffect(() => () => made.current.forEach((url) => URL.revokeObjectURL(url)), []);

    const change = (key: number, part: Partial<Row>) => setData('rows', data.rows.map((row) => (row.key === key ? { ...row, ...part } : row)));
    const take = async (files: FileList | File[] | null) => {
        const chosen = [...(files ?? [])].slice(0, MOST_PHOTOS - shots.length);
        if (chosen.length === 0) return;
        setReading(true);
        setHeavy(false);
        const small: Shot[] = [];
        // One after the other: a cheap phone runs out of memory with eight at once.
        for (const file of chosen) {
            const ready = await shrink(file);
            if (!ready) {
                setHeavy(true);
                continue;
            }
            const url = URL.createObjectURL(ready);
            made.current.push(url);
            small.push({ key: ++lastKey, id: null, url, file: ready });
        }
        setShots((now) => [...now, ...small].slice(0, MOST_PHOTOS));
        setReading(false);
    };
    const save = (status: 'draft' | 'live') => {
        setHeavy(false);
        const fresh = shots.filter((shot) => shot.file);
        form.transform(({ rows, ...about }) => ({
            ...about, papers: proved, tags: tags.full, status, sell_without_stock: about.sell_without_stock ? 1 : 0,
            variants: rows.map(({ key: _key, on_hand: _on_hand, ...row }) => ({ ...row, grams: row.grams.trim() === '' ? null : grams(row.grams) })),
            photos: shots.map((shot) => (shot.id ? String(shot.id) : `new${fresh.indexOf(shot)}`)),
            files: fresh.map((shot) => shot.file),
        }));
        form.post(product ? `${list}/${product.id}` : list, {
            forceFormData: true, preserveScroll: true,
        });
    };

    // The errors are kept by row number, and the numbers have just changed.
    const drop = (row: Row) => {
        form.clearErrors();
        setData('rows', data.rows.filter((one) => one !== row));
    };

    const gain = (row: Row) => {
        const price = poisha(row.offer_price || row.price);
        const cost = poisha(row.cost);
        if (price === null || cost === null) return undefined;

        return price >= cost ? t('profit_of_one', { amount: taka(price - cost) }) : t('loss', { amount: taka(cost - price) });
    };
    const money = (row: Row, i: number, field: 'price' | 'offer_price' | 'cost', hint?: string) => (
        <Field
            label={t({ price: 'p_price', offer_price: 'p_offer', cost: 'p_cost' }[field])} hint={hint} error={errors[`variants.${i}.${field}`]} inputMode="decimal" maxLength={20} autoComplete="off"
            className="tabular-nums" value={row[field]} onChange={(event) => change(row.key, { [field]: event.target.value })}
        />
    );
    const stock = (row: Row, i: number) => row.id === null
        ? <Field label={t('p_stock')} hint={many ? undefined : t('p_stock_hint')} error={errors[`variants.${i}.stock`]} inputMode="numeric" maxLength={12} autoComplete="off" className="tabular-nums" value={row.stock} onChange={(event) => change(row.key, { stock: event.target.value })} />
        : (
            <div>
                <span className="mb-1.5 block text-small font-semibold">{t('stock')}</span>
                <Link href={`/s/${shop?.slug}/stock/${row.id}`} className="inline-flex min-h-12 min-w-12 items-center underline underline-offset-4">
                    {row.on_hand === null ? t('state/uncounted') : count(row.on_hand)}
                </Link>
            </div>
        );
    const fields = (row: Row, i: number) => (
        <>
            {money(row, i, 'price', t('taka'))}
            {costs ? money(row, i, 'cost', gain(row) ?? t('taka')) : stock(row, i)}
            {money(row, i, 'offer_price', many ? undefined : t('p_offer_hint'))}
            {costs && stock(row, i)}
            <Field label={t('p_sku')} error={errors[`variants.${i}.sku`]} maxLength={40} autoComplete="off" autoCapitalize="characters" spellCheck={false} value={row.sku} onChange={(event) => change(row.key, { sku: event.target.value })} />
            <Field label={t('p_weight')} hint={many ? undefined : t('p_weight_hint')} after={t('parcel/kg')} error={errors[`variants.${i}.grams`]} inputMode="decimal" maxLength={6} autoComplete="off" className="tabular-nums" value={row.grams} onChange={(event) => change(row.key, { grams: event.target.value })} />
        </>
    );

    const title = product?.name ?? t('product_new');
    const live = product?.status === 'live';
    const cover = shots[0];

    return (
        <form noValidate onSubmit={(event) => event.preventDefault()} className="mx-auto flex min-h-dvh max-w-5xl flex-col">
            <Head title={title} />
            <header className="flex min-h-16 items-center gap-1 px-2 pt-2 lg:px-6">
                <Link href={list} aria-label={t('back')} className="grid size-12 shrink-0 place-items-center rounded-box hover:bg-sunken"><ArrowLeftIcon size={24} aria-hidden /></Link>
                <h1 className="min-w-0 truncate text-h3 font-semibold lg:text-h2">{title}</h1>
            </header>

            <main className="grid flex-1 gap-6 px-4 pt-1 pb-8 lg:grid-cols-[5fr_7fr] lg:gap-10 lg:px-8">
                <section aria-label={t('photo')} className="lg:sticky lg:top-6 lg:self-start">
                    <div className="grid grid-cols-[1fr_82px] gap-2.5">
                        {cover
                            ? <Photo shot={cover} className="aspect-[4/3]" onDrop={() => setShots(shots.slice(1))} />
                            : (
                                <button type="button" onClick={() => pick.current?.click()} className="grid aspect-[4/3] place-content-center justify-items-center gap-2 rounded-box border border-dashed border-muted bg-surface hover:bg-sunken">
                                    <CameraIcon size={32} aria-hidden />{t('photo')}
                                </button>
                            )}
                        <button
                            type="button" disabled={shots.length >= MOST_PHOTOS || reading} onClick={() => pick.current?.click()}
                            className="grid place-content-center justify-items-center gap-1.5 rounded-box border border-line bg-surface text-small hover:bg-sunken disabled:opacity-55"
                        >
                            <PlusIcon size={24} aria-hidden />{t('photo_more')}
                        </button>
                    </div>
                    {shots.length > 1 && (
                        <ul className="mt-2.5 grid grid-cols-4 gap-2.5">
                            {shots.slice(1).map((shot) => (
                                <li key={shot.key}>
                                    <Photo
                                        shot={shot} className="aspect-square" onDrop={() => setShots(shots.filter((one) => one !== shot))}
                                        onFirst={() => setShots([shot, ...shots.filter((one) => one !== shot)])}
                                    />
                                </li>
                            ))}
                        </ul>
                    )}
                    <input ref={pick} type="file" multiple accept="image/jpeg,image/png,image/webp" className="sr-only" tabIndex={-1} aria-hidden onChange={(event) => { void take(event.target.files); event.target.value = ''; }} />
                    <p role="status" className="mt-2 text-small text-muted">{reading ? t('photo_reading') : shots.length >= MOST_PHOTOS ? t('photo_full') : t('photo_note')}</p>
                    {seat?.may.includes('design') && shots.length < MOST_PHOTOS && !reading && <FromLibrary onFile={(file) => void take([file])} />}
                    {photoError && <p role="alert" className="mt-1 text-small text-bad">{photoError}</p>}
                </section>

                <div className="grid min-w-0 content-start gap-5">
                    <Field label={t('staff_name')} hint={t('p_name_hint')} error={errors.name} maxLength={120} value={data.name} onChange={(event) => setData('name', event.target.value)} />

                    {!many && data.rows[0] && <div className="grid grid-cols-2 gap-x-3 gap-y-5">{fields(data.rows[0], 0)}</div>}

                    <div className="flex min-h-12 items-center justify-between gap-3 border-y border-line py-2">
                        <span className="font-semibold">{t('has_kinds')}</span>
                        <Switch
                            on={many} label={t('has_kinds')} disabled={many && data.rows.length > 1}
                            onChange={(on) => setData({ ...data, option1_name: on ? t('kind_first') : '', option2_name: '', rows: data.rows.map((row) => (on ? row : { ...row, option1: '', option2: '' })) })}
                        />
                    </div>

                    {many && (
                        <section className="grid gap-4">
                            <div className="grid grid-cols-2 items-start gap-3">
                                <Field label={t('kind_word')} error={errors.option1_name} maxLength={30} value={data.option1_name} onChange={(event) => setData('option1_name', event.target.value || ' ')} onBlur={() => setData('option1_name', data.option1_name.trim() || t('kind_first'))} />
                                {data.option2_name
                                    ? <Field label={t('kind_word')} error={errors.option2_name} maxLength={30} value={data.option2_name} onChange={(event) => setData('option2_name', event.target.value || ' ')} onBlur={() => setData('option2_name', data.option2_name.trim())} />
                                    : <Button type="button" look="plain" className="mt-7.5" onClick={() => setData('option2_name', t('kind_second'))}>{t('kind_two')}</Button>}
                            </div>
                            <ul className="border-t-2 border-ink">
                                {data.rows.map((row, i) => (
                                    <li key={row.key} className="border-b border-line pt-4 pb-5">
                                        <div className="mb-4 flex items-start gap-3">
                                            <div className="flex-1"><Field label={data.option1_name.trim()} error={errors[`variants.${i}.option1`]} maxLength={40} value={row.option1} onChange={(event) => change(row.key, { option1: event.target.value })} /></div>
                                            {data.option2_name && <div className="flex-1"><Field label={data.option2_name.trim()} error={errors[`variants.${i}.option2`]} maxLength={40} value={row.option2} onChange={(event) => change(row.key, { option2: event.target.value })} /></div>}
                                            {data.rows.length > 1 && (
                                                <button type="button" aria-label={t('kind_drop', { name: row.option1 })} onClick={() => drop(row)} className="mt-7.5 grid size-12 shrink-0 place-items-center rounded-box text-bad hover:bg-bad-soft"><TrashIcon size={22} aria-hidden /></button>
                                            )}
                                        </div>
                                        <div className="grid grid-cols-2 gap-x-3 gap-y-4 sm:grid-cols-3">{fields(row, i)}</div>
                                    </li>
                                ))}
                            </ul>
                            <Button type="button" look="plain" className="justify-self-start" disabled={data.rows.length >= 100} onClick={() => setData('rows', [...data.rows, emptyRow(data.rows.at(-1))])}>
                                <PlusIcon size={20} aria-hidden />{t('kind_add')}
                            </Button>
                        </section>
                    )}
                    {errors.variants && <p role="alert" className="text-small text-bad">{errors.variants}</p>}

                    <div>
                        <Field label={t('p_category')} hint={t('p_category_hint')} error={errors.category} list={categoryList} maxLength={60} autoComplete="off" value={data.category} onChange={(event) => setData('category', event.target.value)} />
                        <datalist id={categoryList}>{categories.map((name) => <option key={name} value={name} />)}</datalist>
                    </div>
                    <fieldset className="grid gap-3">
                        <legend className="mb-1.5 text-small font-semibold">{t('p_tags')}</legend>
                        <TagPick all={allTags} tags={tags} hint={t('p_tags_hint')} problem={Object.entries(errors).find(([field]) => field.startsWith('tags'))?.[1]} />
                    </fieldset>
                    <div>
                        <label htmlFor={textId} className="mb-1.5 block text-small font-semibold">{t('p_text')}</label>
                        <textarea id={textId} rows={5} maxLength={5000} aria-invalid={!!errors.description} value={data.description} onChange={(event) => setData('description', event.target.value)} className="field-sizing-content min-h-32 w-full rounded-box wrap-anywhere border border-line bg-surface px-3.5 py-2.5 outline-none focus:border-ink focus:ring-1 focus:ring-ink" />
                        {errors.description && <p role="alert" className="mt-1 text-small text-bad">{errors.description}</p>}
                    </div>
                    {writer !== null && (
                        <WriteForMe
                            url={`${list}/text`} left={writer} shot={cover ?? null} filled={data.description.trim() !== ''} onUse={(text) => setData('description', text)}
                            about={{ name: data.name, category: data.category, price: data.rows[0]?.offer_price || data.rows[0]?.price || '', own: data.description, kinds: many ? data.rows.map((row) => [row.option1, row.option2].filter(Boolean).join(' ')).filter(Boolean).join(', ').slice(0, 300) : '' }}
                        />
                    )}
                    {open.length > 0 && (
                        <section role={claims.length > 0 ? 'alert' : undefined} className="border-l-3 border-brand pl-3.5">
                            <p className="font-semibold wrap-anywhere">{t('claims/found', { words: open.join(', ') })}</p>
                            <p className="mt-0.5 text-small text-muted">{t('claims/why')}</p>
                            <label className="mt-1 flex min-h-12 cursor-pointer items-start gap-3 py-2">
                                <input type="checkbox" checked={papers} aria-invalid={claims.length > 0 && !papers} onChange={(event) => setProved([...proved.filter((words) => !open.includes(words)), ...(event.target.checked ? open : [])])} className="mt-0.5 size-6 shrink-0 accent-good" />
                                <span>{t('claims/have')}</span>
                            </label>
                        </section>
                    )}
                    {isOwner && (
                        <div className="flex items-center justify-between gap-4 border-t border-line pt-3">
                            <span><b className="block font-semibold">{t('free_sell')}</b><span className="text-small text-muted">{t('free_sell_hint')}</span></span>
                            <Switch on={data.sell_without_stock} label={t('free_sell')} onChange={(on) => setData('sell_without_stock', on)} />
                        </div>
                    )}
                    {product?.status === 'live' && product.photos.length > 0 && seat?.may.includes('design') && <Link href={`/s/${shop?.slug}/pictures/ad?product=${product.id}`} className="inline-flex min-h-11 items-center justify-self-start font-semibold underline underline-offset-4">{t('poster/go')}</Link>}
                    {product && <ToBin kind="products" id={product.id} seen={product.version} />}
                </div>
            </main>

            <footer className="sticky bottom-0 z-10 border-t border-line bg-surface px-4 py-3 pb-[max(0.75rem,env(safe-area-inset-bottom))] lg:px-8">
                {errors.version
                    ? <p role="alert" className="mb-2 text-small text-bad">{errors.version} <a href={`${list}/${product?.id}`} className="font-semibold underline underline-offset-4">{t('open_new')}</a></p>
                    : failed && <p role="alert" className="mb-2 text-small text-bad">{t('fix_first')}</p>}
                <div className="flex gap-3 lg:justify-end">
                    <Button type="button" look="plain" className="flex-1 lg:flex-none" busy={processing || reading} onClick={() => save('draft')}>{live ? t('to_draft') : t('keep_draft')}</Button>
                    {/* Not a submit button: Enter in a field must not put a draft in the shop. */}
                    <Button type="button" className="flex-[2] lg:flex-none" busy={processing || reading} onClick={() => save('live')}>{live ? t('save') : t('to_shop')}</Button>
                </div>
            </footer>
        </form>
    );
}

type About = { name: string; category: string; price: string; own: string; kinds: string };

/** Asks for a text and shows it beside the box. Nothing is put in before the seller says so. */
function WriteForMe({ url, left: start, shot, filled, about, onUse }: { url: string; left: number; shot: Shot | null; filled: boolean; about: About; onUse: (text: string) => void }) {
    const t = useText();
    const [left, setLeft] = useState(start);
    const [text, setText] = useState('');
    const http = useHttp<Record<string, never>, { text: string; left: number }>({});
    const refused = useRefused();
    const problem = Object.values(http.errors as Record<string, string | undefined>)[0];
    const go = () => {
        http.clearErrors();
        const picture: { file?: File; photo?: number } = shot?.file ? { file: shot.file } : shot?.id ? { photo: shot.id } : {};
        http.transform(() => ({ ...about, ...picture }));
        http.post(url, {
            onSuccess: (found) => { setText(found.text); setLeft(found.left); },
            onHttpException: (answer) => http.setError({ writer: refused(answer) } as never),
            onNetworkError: () => http.setError({ writer: t('no_line') } as never),
        }).catch(() => undefined);
    };

    return (
        <section aria-label={t('writing/go')} className="-mt-2">
            {text
                ? (
                    <div className="border-l-3 border-ink pl-3.5">
                        <p className="whitespace-pre-line wrap-anywhere">{text}</p>
                        <p className="mt-1.5 text-small text-muted">{t('writing/check')}</p>
                        <div className="mt-3 flex flex-wrap gap-2.5">
                            <Button type="button" look="plain" onClick={() => { onUse(text); setText(''); }}>{t(filled ? 'writing/use_instead' : 'writing/use')}</Button>
                            {left > 0 && <Button type="button" look="plain" busy={http.processing} onClick={go}>{t('writing/again')}</Button>}
                            <button type="button" onClick={() => setText('')} className="min-h-11 px-2 font-semibold underline underline-offset-4">{t('writing/close')}</button>
                        </div>
                    </div>
                )
                : (
                    <div className="flex flex-wrap items-center gap-x-3.5 gap-y-1.5">
                        <Button type="button" look="plain" busy={http.processing} disabled={left === 0} onClick={go}>{t('writing/go')}</Button>
                        <p className="min-w-52 flex-1 text-small text-muted">{t(shot ? 'writing/from_photo' : 'writing/from_name')} {t('writing/left', { count: count(left) })}</p>
                    </div>
                )}
            <p role="status" className="text-small text-muted">{http.processing && t('writing/works')}</p>
            {problem && <p role="alert" className="mt-1 text-small text-bad">{problem}</p>}
        </section>
    );
}

function Photo({ shot, className, onDrop, onFirst }: { shot: Shot; className: string; onDrop: () => void; onFirst?: () => void }) {
    const t = useText();
    const button = 'grid size-11 place-items-center rounded-box bg-bar text-on-bar hover:brightness-125';

    return (
        <div className="relative">
            <img src={shot.url} alt="" className={`w-full rounded-box bg-sunken object-cover ${className}`} />
            <div className="absolute top-1.5 right-1.5 left-1.5 flex justify-end gap-1.5">
                {onFirst && <button type="button" aria-label={t('photo_first')} title={t('photo_first')} onClick={onFirst} className={button}><StarIcon size={18} aria-hidden /></button>}
                <button type="button" aria-label={t('photo_drop')} title={t('photo_drop')} onClick={onDrop} className={button}><XIcon size={18} aria-hidden /></button>
            </div>
        </div>
    );
}
