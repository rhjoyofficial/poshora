import { Link, router, useForm } from '@inertiajs/react';
import { useRef, useState } from 'react';
import { Ask } from '@/kit/ask';
import { Nothing, Pages, Thumb } from '@/kit/lists';
import { Button, Choice, Field, buttonClass } from '@/kit/parts';
import { useShared, useText, when } from '@/kit/shared';
import { Shell } from '@/kit/shell';
import { count, taka } from '@/kit/shop';

type Row = { id: number; name: string; label: string; photo: string | null; found: number; book: number; first: boolean; held: number };
type Props = {
    sheet: { id: number; category: string | null; state: 'open' | 'closed' | 'left'; by: string | null; at: string }; seen: string; missing: number; sizes: number; more: number; fewer: number;
    worth?: { amount: number; unknown: number }; rows: Row[]; before: string | null; after: string | null;
};
const reasons = ['lost', 'damaged', 'corrected'];

export default function Review({ sheet, seen, missing, sizes, more, fewer, worth, rows, before, after }: Props) {
    const { shop, locale } = useShared();
    const t = useText();
    const base = `/s/${shop?.slug}/stock/sheets/${sheet.id}`;
    const open = sheet.state === 'open';
    const [row, setRow] = useState<Row | null>(null);
    const boxes = { one: useRef<HTMLDialogElement>(null), rest: useRef<HTMLDialogElement>(null), close: useRef<HTMLDialogElement>(null), leave: useRef<HTMLDialogElement>(null) };
    const one = useForm<{ pieces: string | null }>({ pieces: '' });
    const end = useForm({ why: '' });
    const plain = useForm({});
    const problem = (end.errors as Record<string, string | undefined>).sheet ?? (plain.errors as Record<string, string | undefined>).sheet;
    const save = (pieces: string | null) => { one.transform(() => ({ pieces })); one.post(`${base}/sizes/${row?.id}`, { preserveScroll: true, onSuccess: () => boxes.one.current?.close() }); };
    const gap = (by: number) => (by === 0 ? '0' : by > 0 ? `+ ${count(by)}` : `- ${count(-by)}`);

    return (
        <Shell title={t(open ? 'count/look_title' : 'count/was')} action={open ? <Link href={base} className={buttonClass('plain')}>{t('count/go_on')}</Link> : undefined}>
            <p className="-mt-1 text-muted">{[sheet.category ?? t('count/everything'), sheet.by, when(sheet.at, locale)].filter(Boolean).join(', ')}{sheet.state === 'left' && `. ${t('count/thrown')}`}</p>
            {problem && <p role="alert" className="mt-4 max-w-2xl rounded-box bg-bad-soft px-3.5 py-2.5 text-bad">{problem}</p>}

            {sizes > 0 && (
                <dl className="mt-4 flex max-w-2xl flex-wrap gap-x-10 gap-y-2 border-y border-line py-3 tabular-nums">
                    <div><dt className="text-small text-muted">{t('count/counted')}</dt><dd className="text-h3 font-semibold">{count(sizes)}</dd></div>
                    <div><dt className="text-small text-muted">{t('count/more')}</dt><dd className="text-h3 font-semibold">{count(more)}</dd></div>
                    <div><dt className="text-small text-muted">{t('count/fewer')}</dt><dd className={`text-h3 font-semibold ${fewer > 0 ? 'text-bad' : ''}`}>{count(fewer)}</dd></div>
                    {worth && <div><dt className="text-small text-muted">{t('count/worth')}</dt><dd className="text-h3 font-semibold">{worth.amount < 0 ? '- ' : ''}৳ {taka(Math.abs(worth.amount))}</dd>{worth.unknown > 0 && <dd className="text-small text-muted">{t('count/worth_not', { count: count(worth.unknown) })}</dd>}</div>}
                </dl>
            )}
            {missing > 0 && (
                <div className="mt-4 flex max-w-2xl flex-wrap items-center justify-between gap-x-5 rounded-box bg-sunken px-3.5 py-2">
                    <p>{t('count/not_yet', { count: count(missing) })}</p>
                    <button type="button" onClick={() => boxes.rest.current?.showModal()} className="min-h-11 font-semibold underline underline-offset-4">{t('count/rest')}</button>
                </div>
            )}

            {rows.length === 0 && <div className="mt-6 max-w-2xl"><Nothing title={t('count/empty')} {...(open ? { action: <Link href={base} className={buttonClass()}>{t('count/go_on')}</Link> } : {})} /></div>}
            {rows.length > 0 && (
                <table className="mt-4 w-full max-w-2xl border-collapse tabular-nums">
                    <thead><tr className="border-b border-ink text-right text-small text-muted"><th scope="col" className="py-2 text-left font-normal">{t('col_product')}</th><th scope="col" className="py-2 pl-3 font-normal">{t('count/book')}</th><th scope="col" className="py-2 pl-3 font-normal">{t('count/found')}</th><th scope="col" className="py-2 pl-3 font-normal">{t('count/gap')}</th></tr></thead>
                    <tbody>
                        {rows.map((size) => {
                            const by = size.found - size.book;
                            const name = <><b className="block font-semibold wrap-anywhere">{size.name}</b><span className="text-small text-muted wrap-anywhere">{size.label}</span>{open && size.held > 0 && <span className="block text-small text-warn">{t('count/held', { count: count(size.held) })}</span>}</>;

                            return (
                                <tr key={size.id} className={`relative border-b border-line text-right ${open ? 'hover:bg-sunken' : ''}`}>
                                    <td className="py-2.5 text-left"><span className="flex items-center gap-3"><Thumb src={size.photo} className="h-14 w-11" />
                                        {open ? <button type="button" onClick={() => { setRow(size); one.setData('pieces', String(size.found)); one.clearErrors(); boxes.one.current?.showModal(); }} className="min-w-0 text-left after:absolute after:inset-0">{name}</button> : <span className="min-w-0">{name}</span>}
                                    </span></td>
                                    <td className="pl-3">{size.first && open ? t('state/uncounted') : count(size.book)}</td>
                                    <td className="pl-3 font-semibold">{count(size.found)}</td>
                                    <td className={`pl-3 font-semibold whitespace-nowrap ${by < 0 ? 'text-bad' : by > 0 ? 'text-warn' : 'text-good'}`}>{gap(by)}</td>
                                </tr>
                            );
                        })}
                    </tbody>
                </table>
            )}
            <div className="max-w-2xl"><Pages before={before} after={after} /></div>

            {open && (
                <div className="mt-6 flex max-w-2xl flex-wrap gap-3">
                    {sizes > 0 && <Button type="button" onClick={() => { end.clearErrors(); boxes.close.current?.showModal(); }}>{t('count/close')}</Button>}
                    <Button type="button" look="danger" onClick={() => boxes.leave.current?.showModal()}>{t('count/leave')}</Button>
                </div>
            )}

            <Ask box={boxes.one} title={row ? [row.name, row.label].filter(Boolean).join(', ') : ''} go={t('count_save')} busy={one.processing} onGo={() => save(one.data.pieces)}>
                <Field label={t('count_field')} hint={t('count/instead')} {...(one.errors.pieces ? { error: one.errors.pieces } : {})} inputMode="numeric" maxLength={9} autoComplete="off" value={one.data.pieces ?? ''} onChange={(event) => one.setData('pieces', event.target.value)} />
                <button type="button" onClick={() => save(null)} className="min-h-11 justify-self-start text-small font-semibold underline underline-offset-4">{t('count/take_off')}</button>
            </Ask>
            <Ask box={boxes.rest} title={t('count/rest_sure', { count: count(missing) })} go={t('count/rest')} danger busy={plain.processing} onGo={() => plain.post(`${base}/rest`, { preserveScroll: true, onFinish: () => boxes.rest.current?.close() })}><p className="text-muted">{t('count/rest_hint')}</p></Ask>
            <Ask
                box={boxes.close} title={t('count/close_sure')} go={t('count/close')} busy={end.processing}
                onGo={() => { end.transform((data) => ({ why: fewer > 0 ? data.why : 'corrected', seen })); end.post(`${base}/close`, { preserveScroll: true, onSuccess: () => { try { localStorage.removeItem(`poshora.count.${sheet.id}`); } catch { /* It was not kept. */ } }, onError: (errors) => { if (!errors.why) { boxes.close.current?.close(); router.reload(); } } }); }}
            >
                <p className="text-muted">{t('count/close_hint')}</p>
                {fewer > 0 && <fieldset><legend className="mb-2 font-semibold">{t('count/why', { count: count(fewer) })}</legend><div className="flex flex-wrap gap-2">{reasons.map((why) => <Choice key={why} name="why" on={end.data.why === why} wrong={!!end.errors.why} onChoose={() => end.setData('why', why)}>{t(`why/${why}`)}</Choice>)}</div></fieldset>}
                {end.errors.why && <p role="alert" className="text-small text-bad">{end.errors.why}</p>}
            </Ask>
            <Ask box={boxes.leave} title={t('count/leave_sure')} go={t('count/leave')} danger busy={plain.processing} onGo={() => plain.delete(base, { onFinish: () => boxes.leave.current?.close() })}><p className="text-muted">{t('count/leave_hint')}</p></Ask>
        </Shell>
    );
}
