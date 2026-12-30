import { Link, router, useForm, usePoll } from '@inertiajs/react';
import { type FormEvent, type ReactNode, useEffect, useRef, useState } from 'react';
import { Badge, Nothing, Pages, Thumb } from '@/kit/lists';
import { Button, buttonClass, Field, SwitchLine } from '@/kit/parts';
import { useFirstError, useShared, useText } from '@/kit/shared';
import { Shell } from '@/kit/shell';
import { count, taka } from '@/kit/shop';

type Kind = { label: string; code: string | null; price: number | null; offer: number | null; said: 'in' | 'out' | 'unknown'; pieces: number | null; stock: number | null };
type Row = {
    id: number; name: string; category: string | null; ask: 'name' | 'price' | 'twice' | null; skip: boolean; twin_ok: boolean; state: 'waiting' | 'here' | 'failed'; fault: string | null;
    product: number | null; money: string | null; cut: boolean; photos: number; missed: number; photo: string | null; claims: string[]; kinds: Kind[];
};
type Import = { source: 'site' | 'sheet'; place: string; state: 'reading' | 'ready' | 'bringing' | 'done' | 'failed'; why: string | null; found: number; uncounted: number; missed: number; live: boolean };
type Props = { import: Import | null; counts: Record<'look' | 'fine' | 'skip' | 'here', number> | null; tab: string; rows: Row[]; before: string | null; after: string | null; typed?: string };

export default function ImportPage(props: Props) {
    const now = props.import;
    const works = now?.state === 'reading' || now?.state === 'bringing';
    const { start, stop } = usePoll(2500, {}, { autoStart: false });
    useEffect(() => {
        if (works) start();
        else stop();
    }, [works, start, stop]);

    return now === null || now.state === 'failed' ? <Start failed={now} typed={props.typed ?? ''} /> : <List {...props} now={now} works={works} />;
}

function Start({ failed, typed }: { failed: Import | null; typed: string }) {
    const { shop } = useShared();
    const t = useText();
    const base = `/s/${shop?.slug}/products`;
    const form = useForm<{ address: string; file: File | null; mine: boolean }>({ address: failed?.source === 'site' ? failed.place : typed, file: null, mine: false });
    const errors = form.errors as Record<string, string | undefined>;
    useFirstError(form.errors);
    const go = (event: FormEvent) => {
        event.preventDefault();
        form.post(`${base}/import`, { forceFormData: true });
    };

    return (
        <Shell title={t('import/title')}>
            <form onSubmit={go} noValidate className="grid max-w-xl gap-6">
                {failed && (
                    <p role="alert" className="border-l-3 border-bad pl-3.5 text-bad">
                        {t(`import/failed/${failed.why ?? 'nothing'}`, { place: failed.place })}
                    </p>
                )}
                <p className="text-muted">{t('import/lead')}</p>
                <Field
                    label={t('import/address')} hint={t('import/address_hint')} error={errors.address} value={form.data.address} disabled={form.data.file !== null}
                    onChange={(event) => form.setData('address', event.target.value)} type="text" inputMode="url" autoCapitalize="none" autoCorrect="off" spellCheck={false} maxLength={300} placeholder="rongdhonushari.com"
                />
                <div>
                    <label htmlFor="sheet" className="mb-1.5 block text-small font-semibold">{t('import/sheet')}</label>
                    <input
                        id="sheet" type="file" accept=".xlsx,.csv,text/csv" aria-invalid={!!errors.file} aria-describedby="sheet-note" onChange={(event) => form.setData('file', event.target.files?.[0] ?? null)}
                        className="block w-full min-w-0 rounded-box border border-line bg-surface p-2.5 text-small file:mr-3 file:min-h-9 file:rounded-box file:border file:border-solid file:border-ink file:bg-surface file:px-3 file:font-semibold file:text-ink"
                    />
                    <p id="sheet-note" role={errors.file ? 'alert' : undefined} className={`mt-1.5 text-small ${errors.file ? 'text-bad' : 'text-muted'}`}>{errors.file ?? t('import/sheet_hint')}</p>
                    <a href={`${base}/import/sheet`} download className="mt-1 inline-flex min-h-11 items-center font-semibold underline underline-offset-4">{t('import/sample')}</a>
                </div>
                <div>
                    <label className="flex min-h-12 cursor-pointer items-start gap-3 py-1">
                        <input type="checkbox" checked={form.data.mine} aria-invalid={!!errors.mine} onChange={(event) => form.setData('mine', event.target.checked)} className="mt-0.5 size-6 shrink-0 accent-good" />
                        <span>{t('import/mine')}</span>
                    </label>
                    {errors.mine && <p role="alert" className="text-small text-bad">{errors.mine}</p>}
                </div>
                {errors.start && <p role="alert" className="text-bad">{errors.start}</p>}
                <div><Button busy={form.processing} className="w-full lg:w-auto">{t('import/look')}</Button></div>
                <p className="border-t border-line pt-4 text-small text-muted">{t('import/promise')}</p>
            </form>
        </Shell>
    );
}

const tabs = ['look', 'fine', 'skip', 'here'] as const;

function List({ now, works, counts, tab, rows, before, after }: Props & { now: Import; works: boolean }) {
    const { shop } = useShared();
    const t = useText();
    const base = `/s/${shop?.slug}/products`;
    const [open, setOpen] = useState<Row | null>(null);
    const [leaving, setLeaving] = useState(false);
    const form = useForm({ live: now.live });
    const errors = form.errors as Record<string, string | undefined>;
    const fine = counts?.fine ?? 0;
    const ready = now.state === 'ready';
    const change = (row: Row, typed: Record<string, boolean>) => router.post(`${base}/import/rows/${row.id}`, typed, { preserveScroll: true, preserveState: true });

    const actions = !works && (
        <div className="flex flex-wrap gap-2.5">
            {ready && <Button type="button" look="plain" onClick={() => setLeaving(true)}>{t('import/leave')}</Button>}
            {ready && fine > 0 && <Button type="button" busy={form.processing} onClick={() => form.post(`${base}/import/bring`)}>{t('import/bring', { count: count(fine) })}</Button>}
            {now.state === 'done' && <Link href={`${base}?tab=${now.live ? 'live' : 'draft'}`} className={buttonClass()}>{t('import/see')}</Link>}
        </div>
    );

    return (
        <Shell title={t('import/title')} action={actions}>
            <div role="status" className="max-w-2xl">
                {now.state === 'reading' && <Busy text={t('import/reading', { place: now.place, count: count(now.found) })} />}
                {now.state === 'bringing' && <Busy text={t('import/bringing', { count: count(fine), done: count(counts?.here ?? 0) })} />}
                {ready && <p>{t('import/found', { place: now.place, count: count(now.found) })}</p>}
                {now.state === 'done' && <p><b className="font-semibold">{t('import/done', { count: count(counts?.here ?? 0) })}</b> {t(now.live ? 'import/done_live' : 'import/done_draft')}</p>}
                {ready && now.why && <p className="mt-1 text-warn">{t(`import/part/${now.why}`)}</p>}
                {now.missed > 0 && !works && <p className="mt-1 text-small text-muted">{t('import/missed', { count: count(now.missed) })}</p>}
            </div>
            {errors.bring && <p role="alert" className="mt-2 text-bad">{errors.bring}</p>}

            {ready && fine > 0 && (
                <div className="mt-4 max-w-2xl">
                    <SwitchLine title={t('import/live')} hint={t(form.data.live ? 'import/live_on' : 'import/live_off')} on={form.data.live} onChange={(on) => form.setData('live', on)} />
                </div>
            )}

            <nav aria-label={t('import/title')} className="-mx-4 mt-4 flex gap-6 overflow-x-auto border-b border-line px-4 [scrollbar-width:none] lg:mx-0 lg:px-0">
                {tabs.filter((name) => name === tab || name === 'look' || (counts?.[name] ?? 0) > 0).map((name) => (
                    <Link
                        key={name} href={`${base}/import?tab=${name}`} preserveScroll aria-current={name === tab ? 'page' : undefined}
                        className="flex min-h-12 min-w-11 items-center whitespace-nowrap border-b-3 border-transparent text-muted hover:text-ink aria-[current=page]:border-ink aria-[current=page]:font-semibold aria-[current=page]:text-ink"
                    >
                        {t(`import/tab/${name}`)} {count(counts?.[name] ?? 0)}
                    </Link>
                ))}
            </nav>

            {rows.length === 0 && <Nothing title={t(works ? 'import/none_yet' : 'import/none_here')} />}
            <ul>
                {rows.map((row) => (
                    <li key={row.id} className="grid grid-cols-[3.5rem_minmax(0,1fr)] gap-x-3.5 gap-y-2.5 border-b border-line py-3 lg:grid-cols-[2.75rem_minmax(0,1.4fr)_minmax(0,1fr)_8rem_11rem] lg:items-center">
                        <Photo src={row.photo} />
                        <div className="min-w-0">
                            <b className="block font-semibold wrap-anywhere">{row.name || t('import/no_name')}</b>
                            <span className="text-small text-muted wrap-anywhere">{[row.kinds.length > 1 ? t('kinds', { count: row.kinds.length }) : row.kinds[0]?.label, row.category].filter(Boolean).join(', ')}</span>
                            {row.cut && <span className="block text-small text-warn">{t('import/cut')}</span>}
                            {row.claims.length > 0 && <span className="block text-small text-warn wrap-anywhere">{t('claims/import', { words: row.claims.join(', ') })}</span>}
                        </div>
                        <div className="col-start-2 min-w-0 lg:col-start-auto"><State row={row} site={now.source === 'site'} /></div>
                        <div className="col-start-2 tabular-nums lg:col-start-auto lg:text-right"><Price row={row} /></div>
                        <div className="col-start-2 flex flex-wrap gap-2 lg:col-start-auto lg:justify-end">
                            {row.state === 'here' && row.product && <Link href={`${base}/${row.product}`} className={buttonClass('plain')}>{t('import/open')}</Link>}
                            {ready && row.state !== 'here' && !row.skip && (
                                <Button type="button" look="plain" aria-label={`${row.name}: ${t(row.ask ? `import/act/${row.ask}` : 'import/edit')}`} onClick={() => setOpen(row)}>{t(row.ask ? `import/act/${row.ask}` : 'import/edit')}</Button>
                            )}
                            {ready && row.state !== 'here' && row.skip && (
                                <Button type="button" look="plain" aria-label={`${row.name}: ${t('import/take')}`} onClick={() => change(row, { skip: false, ...(row.ask === 'twice' ? { twin_ok: true } : {}) })}>{t('import/take')}</Button>
                            )}
                        </div>
                    </li>
                ))}
            </ul>
            <Pages before={before} after={after} />
            {(now.uncounted > 0 || now.state === 'done') && (
                <section className="mt-6 max-w-2xl">
                    <h2 className="font-semibold">{t('import/count_title')}</h2>
                    <p className="text-small text-muted">{now.uncounted > 0 ? t('import/count_many', { count: count(now.uncounted) }) : t('import/count_why')}</p>
                    {now.state === 'done' && <Link href={`/s/${shop?.slug}/stock/count`} className={`mt-3 ${buttonClass('plain')}`}>{t('import/count_go')}</Link>}
                </section>
            )}

            {open && <Edit key={open.id} row={open} site={now.source === 'site'} base={base} onClose={() => setOpen(null)} />}
            {leaving && (
                <Sheet title={t('import/leave_title')} onClose={() => setLeaving(false)}>
                    <p className="mt-2">{t('import/leave_why')}</p>
                    <div className="mt-5 grid grid-cols-2 gap-2.5">
                        <Button type="button" look="plain" onClick={() => setLeaving(false)}>{t('order/not_now')}</Button>
                        <Button type="button" look="danger" onClick={() => router.delete(`${base}/import`, { onFinish: () => setLeaving(false) })}>{t('import/leave')}</Button>
                    </div>
                </Sheet>
            )}
        </Shell>
    );
}

function Busy({ text }: { text: string }) {
    const t = useText();

    return (
        <>
            <p className="font-semibold">{text}</p>
            <div aria-hidden className="mt-3 h-1 overflow-hidden rounded-full bg-sunken"><div className="h-full w-1/3 bg-brand motion-safe:animate-pass" /></div>
            <p className="mt-2 text-small text-muted">{t('import/can_close')}</p>
        </>
    );
}

/** The photo still stands on the other site. If that one does not give it, a quiet box is enough. */
function Photo({ src }: { src: string | null }) {
    const [broken, setBroken] = useState(false);

    return src && !broken
        ? <img src={src} alt="" loading="lazy" decoding="async" referrerPolicy="no-referrer" onError={() => setBroken(true)} className="row-span-4 h-17.5 w-14 shrink-0 rounded-box bg-sunken object-cover lg:row-span-1 lg:h-14 lg:w-11" />
        : <Thumb src={null} className="row-span-4 h-17.5 w-14 lg:row-span-1 lg:h-14 lg:w-11" />;
}

function State({ row, site }: { row: Row; site: boolean }) {
    const t = useText();
    if (row.state === 'here') return <Badge tone="good">{t('import/is_here')}</Badge>;
    if (row.state === 'failed') return <p className="text-small text-bad">{row.fault}</p>;
    if (row.ask) return <><Badge tone="warn">{t(`import/ask/${row.ask}`)}</Badge>{row.ask === 'price' && row.money && row.money !== 'BDT' && <span className="block text-small text-muted">{t('import/other_money')}</span>}</>;

    const open = row.kinds.filter((kind) => kind.stock === null);
    const sum = row.kinds.reduce((all, kind) => all + (kind.stock ?? 0), 0);

    return (
        <>
            {open.length > 0 ? <Badge tone="warn">{t('import/must_count')}</Badge> : sum === 0 ? <Badge tone="bad">{t('import/sold_out')}</Badge> : <Badge tone="good">{t('stock_is', { count: count(sum) })}</Badge>}
            {site && open.length > 0 && <span className="block text-small text-muted">{t(open.some((kind) => kind.said === 'in') ? 'import/said_in' : 'import/said_nothing')}</span>}
        </>
    );
}

function Price({ row }: { row: Row }) {
    const all = row.kinds.flatMap((kind) => (kind.offer ?? kind.price) === null ? [] : [kind.offer ?? kind.price ?? 0]);
    if (all.length === 0) return null;
    const [low, high] = [Math.min(...all), Math.max(...all)];
    const foreign = row.money !== null && row.money !== 'BDT' ? `${row.money === '?' ? '' : row.money} ` : '৳ ';

    return <>{foreign}{taka(low)}{high > low ? ` / ${taka(high)}` : ''}</>;
}

function Sheet({ title, onClose, wide = false, children }: { title: string; onClose: () => void; wide?: boolean; children: ReactNode }) {
    const box = useRef<HTMLDialogElement>(null);
    useEffect(() => { box.current?.showModal(); }, []);

    return (
        <dialog ref={box} aria-label={title} onClose={onClose} className={`m-auto max-h-[calc(100dvh-2rem)] overflow-y-auto rounded-box bg-surface p-5 text-ink backdrop:bg-black/50 ${wide ? 'w-[min(42rem,calc(100vw-2rem))]' : 'w-[min(27rem,calc(100vw-2rem))]'}`}>
            <h2 className="text-h3 font-semibold wrap-anywhere">{title}</h2>
            {children}
        </dialog>
    );
}

const typed = (poisha: number | null) => (poisha === null ? '' : String(poisha / 100));

function Edit({ row, site, base, onClose }: { row: Row; site: boolean; base: string; onClose: () => void }) {
    const t = useText();
    const foreign = row.money !== null && row.money !== 'BDT';
    const form = useForm({
        name: row.name, category: row.category ?? '',
        // An amount in another money must not stand there as if it were taka.
        kinds: row.kinds.map((kind) => ({ price: foreign ? '' : typed(kind.price), offer: foreign ? '' : typed(kind.offer), stock: kind.stock === null ? '' : String(kind.stock) })),
    });
    const errors = form.errors as Record<string, string | undefined>;
    useFirstError(form.errors);
    const set = (at: number, change: Partial<{ price: string; offer: string; stock: string }>) => form.setData('kinds', form.data.kinds.map((kind, i) => (i === at ? { ...kind, ...change } : kind)));
    const save = (event: FormEvent) => {
        event.preventDefault();
        form.transform((data) => ({ ...data, skip: false, ...(row.ask === 'twice' ? { twin_ok: true } : {}) }));
        form.post(`${base}/import/rows/${row.id}`, { preserveScroll: true, preserveState: true, onSuccess: onClose });
    };
    const skip = () => router.post(`${base}/import/rows/${row.id}`, { skip: true }, { preserveScroll: true, preserveState: true, onSuccess: onClose });

    return (
        <Sheet title={row.name || t('import/no_name')} onClose={onClose} wide>
            <form onSubmit={save} noValidate className="mt-3 grid gap-4">
                {row.ask === 'twice' && <p className="text-warn">{t('import/twice_why')}</p>}
                {foreign && <p className="text-warn">{t(row.money === '?' ? 'import/money_unsure' : 'import/money_why', { price: row.kinds.map((kind) => typed(kind.price)).filter(Boolean).slice(0, 4).join(', '), money: row.money ?? '' })}</p>}
                {errors.row && <p role="alert" className="text-bad">{errors.row}</p>}
                <Field label={t('import/name')} value={form.data.name} error={errors.name} maxLength={120} onChange={(event) => form.setData('name', event.target.value)} />
                <Field label={t('p_category')} value={form.data.category} error={errors.category} maxLength={60} onChange={(event) => form.setData('category', event.target.value)} />
                {form.data.kinds.map((kind, i) => (
                    <fieldset key={i} className="grid grid-cols-3 items-start gap-2.5 border-t border-line pt-3">
                        {row.kinds.length > 1 && <legend className="float-left col-span-3 mb-1 font-semibold wrap-anywhere">{row.kinds[i]?.label}</legend>}
                        <Field label={t('p_price')} value={kind.price} error={errors[`kinds.${i}.price`]} inputMode="decimal" maxLength={20} onChange={(event) => set(i, { price: event.target.value })} />
                        <Field label={t('p_offer')} value={kind.offer} error={errors[`kinds.${i}.offer`]} inputMode="decimal" maxLength={20} onChange={(event) => set(i, { offer: event.target.value })} />
                        <Field label={t('import/in_hand')} hint={site && row.kinds[i]?.pieces ? t('import/said_pieces', { count: count(row.kinds[i]?.pieces ?? 0) }) : undefined} value={kind.stock} error={errors[`kinds.${i}.stock`]} inputMode="numeric" maxLength={12} onChange={(event) => set(i, { stock: event.target.value })} />
                    </fieldset>
                ))}
                <p className="text-small text-muted">{t('import/stock_empty')}</p>
                <div className="grid gap-2.5 sm:grid-cols-3">
                    <Button type="button" look="plain" onClick={onClose}>{t('order/not_now')}</Button>
                    <Button type="button" look="plain" onClick={skip}>{t('import/skip')}</Button>
                    <Button busy={form.processing}>{t(row.ask === 'twice' ? 'import/take_twice' : 'save')}</Button>
                </div>
            </form>
        </Sheet>
    );
}
