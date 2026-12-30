import { Link, useForm } from '@inertiajs/react';
import { CameraIcon } from '@phosphor-icons/react';
import { useState } from 'react';
import { Thumb } from '@/kit/lists';
import { Button, Choice, Field, buttonClass } from '@/kit/parts';
import { useShared, useText, when } from '@/kit/shared';
import { Shell, Stale } from '@/kit/shell';
import { count, full, latin, taka } from '@/kit/shop';
import { Photos } from './asked';

const answers = ['good', 'damaged', 'missing', 'wrong'] as const;
type Answer = (typeof answers)[number];
type Found = Record<Answer, number>;
type Line = { id: number; name: string; label: string; pieces: number; photo: string | null; found?: Found; worth?: number | null };
type Order = {
    id: number; number: number; name: string; at: string | null; courier: string | null; code: string | null; opens: boolean; photos: number[]; lines: Line[];
    done: { by: string | null; at: string; note: string | null } | null; money?: { charge: number | null };
};
/** Text while somebody types, so an emptied field is not a zero that jumps back. */
type Typed = Record<Answer, string>;

const nothing: Typed = { good: '', damaged: '', missing: '', wrong: '' };
const number = (text: string) => Number(text || 0);
const sum = (found: Typed) => answers.reduce((all, answer) => all + number(found[answer]), 0);

export default function OneReturn({ order }: { order: Order }) {
    const { shop, locale } = useShared();
    const t = useText();
    const home = `/s/${shop?.slug}`;
    const form = useForm<{ found: Record<string, Typed>; note: string; photos: File[] }>(() => ({ found: Object.fromEntries(order.lines.map((line) => [line.id, nothing])), note: '', photos: [] }));
    const errors = form.errors as Record<string, string | undefined>;
    const problem = errors.found ?? Object.entries(errors).find(([name]) => name.startsWith('found.'))?.[1];
    const ready = order.lines.every((line) => sum(form.data.found[line.id] ?? nothing) === line.pieces);
    const about = [order.courier && `${order.courier} ${order.code ?? ''}`.trim(), order.at && t('returns/came', { day: when(order.at, locale) })].filter(Boolean).join(', ');

    return (
        <Shell title={t('returns/one', { number: order.number })} action={<Link href={`${home}/returns`} className={buttonClass('plain')}>{t('returns/title')}</Link>}>
            <form noValidate className="grid max-w-2xl gap-6" onSubmit={(event) => {
                event.preventDefault();
                form.transform((data) => ({ ...data, found: Object.fromEntries(Object.entries(data.found).map(([id, found]) => [id, Object.fromEntries(answers.map((answer) => [answer, number(found[answer])]))])) }));
                form.post(`${home}/returns/${order.id}`, { preserveScroll: true });
            }}>
                <div>
                    <p className="font-semibold wrap-anywhere">{order.name}</p>
                    <p className="text-small text-muted wrap-anywhere">{about}</p>
                    {order.opens && <Link href={`${home}/orders/${order.id}`} className="inline-flex min-h-11 items-center font-semibold underline underline-offset-4">{t('returns/open_order')}</Link>}
                    {order.done && <p className="mt-2 rounded-box bg-sunken px-3.5 py-3 wrap-anywhere">{t('returns/by', { name: order.done.by ?? '', at: when(order.done.at, locale) })}{order.done.note && <span className="block text-muted">{order.done.note}</span>}</p>}
                    {order.photos.length > 0 && <div className="mt-2.5"><Photos ids={order.photos} base={home} label={t('returns/ask/photo')} /></div>}
                </div>

                {order.lines.map((line) => (
                    <section key={line.id} className="border-t border-line pt-5">
                        <div className="mb-3.5 flex items-center gap-3">
                            <Thumb src={line.photo} className="h-16 w-13" />
                            <div className="min-w-0"><h2 className="text-h3 font-semibold wrap-anywhere">{full(line)}</h2><p className="text-small text-muted">{t('returns/pieces', { count: count(line.pieces) })}</p></div>
                        </div>
                        {line.found
                            ? <ul>{answers.filter((answer) => (line.found?.[answer] ?? 0) > 0).map((answer) => <li key={answer} className="flex justify-between gap-4 border-b border-line py-2.5"><span>{t(`returns/${answer}`)}</span><b className="font-semibold tabular-nums">{count(line.found?.[answer] ?? 0)}</b></li>)}</ul>
                            : <Look line={line} found={form.data.found[line.id] ?? nothing} onFound={(found) => form.setData('found', { ...form.data.found, [line.id]: found })} />}
                    </section>
                ))}

                {order.money && <Loss order={order} found={(line) => line.found ?? (form.data.found[line.id] ?? nothing)} />}

                {!order.done && (
                    <>
                        <Field label={t('returns/note')} hint={t('returns/note_hint')} {...(errors.note ? { error: errors.note } : {})} maxLength={200} autoComplete="off" value={form.data.note} onChange={(event) => form.setData('note', event.target.value)} />
                        <Pictures files={form.data.photos} problem={Object.entries(errors).find(([name]) => name.startsWith('photos'))?.[1]} onFiles={(photos) => form.setData('photos', photos)} />
                        {problem && <Stale text={problem} />}
                        <Button busy={form.processing} disabled={!ready} className="w-full sm:w-auto sm:justify-self-start">{t('returns/save')}</Button>
                    </>
                )}
            </form>
        </Shell>
    );
}

/** A photo of the stain helps when the courier has to pay. */
function Pictures({ files, problem, onFiles }: { files: File[]; problem: string | undefined; onFiles: (files: File[]) => void }) {
    const t = useText();

    return (
        <div>
            <label className="flex min-h-14 cursor-pointer items-center justify-center gap-2.5 rounded-box border border-ink bg-surface px-4 py-3 text-center font-semibold hover:bg-sunken has-focus-visible:outline-2 has-focus-visible:outline-offset-2">
                <CameraIcon size={20} aria-hidden />
                <span>{files.length === 0 ? t('returns/take') : t('returns/taken', { count: count(files.length) })}</span>
                <input type="file" accept="image/jpeg,image/png,image/webp" multiple className="sr-only" aria-invalid={problem !== undefined} aria-describedby="photos-about" onChange={(event) => onFiles([...(event.target.files ?? [])])} />
            </label>
            <p id="photos-about" className={`mt-1.5 text-small ${problem ? 'text-bad' : 'text-muted'}`}>{problem ?? t('returns/take_hint')}</p>
        </div>
    );
}

/** One tap when all pieces are alike, which is nearly always. Else a number for each answer. */
function Look({ line, found, onFound }: { line: Line; found: Typed; onFound: (found: Typed) => void }) {
    const t = useText();
    const [split, setSplit] = useState(false);
    const rest = line.pieces - sum(found);

    if (split) {
        return (
            <fieldset className="grid gap-3.5">
                <legend className="mb-3 font-semibold">{t('returns/how_many', { count: count(line.pieces) })}</legend>
                <div className="grid grid-cols-2 gap-3.5">
                    {answers.map((answer) => (
                        <Field key={answer} label={t(`returns/${answer}`)} inputMode="numeric" maxLength={7} autoComplete="off" value={found[answer]} onChange={(event) => onFound({ ...found, [answer]: latin(event.target.value).replace(/\D/g, '') })} />
                    ))}
                </div>
                {rest !== 0 && <p role="status" className="text-small text-muted">{rest > 0 ? t('returns/left', { count: count(rest) }) : t('returns/over', { count: count(-rest) })}</p>}
            </fieldset>
        );
    }

    return (
        <div className="grid gap-2.5">
            {answers.map((answer) => (
                <Choice key={answer} name={`found-${line.id}`} on={number(found[answer]) === line.pieces} onChoose={() => onFound({ ...nothing, [answer]: String(line.pieces) })}>
                    <span className="py-2">
                        <b className="block font-semibold">{t(`returns/${answer}`)}</b>
                        <span className="block text-small font-normal text-muted">{t(`returns/${answer}_hint`)}</span>
                    </span>
                </Choice>
            ))}
            {line.pieces > 1 && <button type="button" onClick={() => { onFound(nothing); setSplit(true); }} className="inline-flex min-h-11 items-center justify-self-start font-semibold underline underline-offset-4">{t('returns/split')}</button>}
        </div>
    );
}

/** What this parcel cost the shop. Not sent to the page of somebody who may not see costs. */
function Loss({ order, found }: { order: Order; found: (line: Line) => Record<Answer, number | string> }) {
    const t = useText();
    const charge = order.money?.charge ?? null;
    let goods = 0;
    let known = charge !== null;
    for (const line of order.lines) {
        const bad = Number(found(line).damaged) + Number(found(line).missing) + Number(found(line).wrong);
        if (bad === 0) continue;
        if (line.worth === null || line.worth === undefined) known = false;
        else goods += Math.round((line.worth * Math.min(bad, line.pieces)) / line.pieces);
    }

    return (
        <dl className="tabular-nums">
            {goods > 0 && <div className="flex justify-between gap-4 border-t border-line py-2.5"><dt>{t('returns/goods_lost')}</dt><dd>- {taka(goods)}</dd></div>}
            {charge !== null && <div className="flex justify-between gap-4 border-t border-line py-2.5"><dt>{t('returns/charge')}</dt><dd>- {taka(charge)}</dd></div>}
            {goods + (charge ?? 0) > 0 && <div className="flex justify-between gap-4 border-t border-ink pt-2.5 text-h3 font-semibold"><dt>{t('returns/loss')}</dt><dd>- ৳ {taka(goods + (charge ?? 0))}</dd></div>}
            {!known && <p className="mt-1.5 text-small text-muted">{t('returns/unknown')}</p>}
        </dl>
    );
}
