import { Link, router, useForm, usePoll } from '@inertiajs/react';
import { ArrowSquareOutIcon } from '@phosphor-icons/react';
import { useEffect, useRef, useState } from 'react';
import { FromLibrary } from '@/design/photo';
import { Ask } from '@/kit/ask';
import { Thumb } from '@/kit/lists';
import { Area, Button, buttonClass, Field, Pick } from '@/kit/parts';
import { useFirstError, useShared, useText, when } from '@/kit/shared';
import { Shell } from '@/kit/shell';
import { latin, taka } from '@/kit/shop';
import type { Row } from './index';

type Ad = Row & { product_id: number; text: string | null; place: string; age_from: number; age_to: number; picture_id: number | null; live: boolean; shown: boolean; was_on: boolean; seen_off: boolean; differs: boolean; begun: boolean; there: string | null; ends: string | null };
type Props = { ad: Ad; account: { name: string; ready: boolean; page: string | null } | null; places: string[]; around: number; bounds: { least: number; most: number; days: number; text: number } };

const quiet = 'inline-flex min-h-11 min-w-11 items-center gap-2 text-small font-semibold underline underline-offset-4';

export default function AdPage(props: Props) {
    const { shop } = useShared();
    const t = useText();
    const home = `/s/${shop?.slug}/made-ads`;

    return (
        <Shell title={t('made_ad/one')} action={<Link href={home} className={quiet}>{t('made_ad/all')}</Link>}>
            {props.ad.state === 'draft' ? <Draft {...props} home={home} /> : <Sent ad={props.ad} places={props.around} home={home} />}
        </Shell>
    );
}

function Draft({ ad, account, places, around, bounds, home }: Props & { home: string }) {
    const { shop } = useShared();
    const t = useText();
    const drop = useRef<HTMLDialogElement>(null);
    const sure = useRef<HTMLDialogElement>(null);
    const [picture, setPicture] = useState(ad.picture_id === null ? null : ad.photo);
    const [busy, setBusy] = useState<'save' | 'press' | 'picture' | null>(null);
    const form = useForm({ picture: ad.picture_id, text: ad.text ?? '', day: ad.day === null ? '' : String(ad.day / 100), days: ad.days === null ? '' : String(ad.days), place: ad.place, age_from: String(ad.age_from), age_to: String(ad.age_to) });
    const gone = useForm({});
    const errors = form.errors as Record<string, string | undefined>;
    /** What was said about a field is over when it is typed anew. */
    const type = <Name extends keyof typeof form.data>(name: Name, value: (typeof form.data)[Name], about: string = name) => { form.setData((data) => ({ ...data, [name]: value })); form.clearErrors(about as Name); };
    useFirstError(form.errors);
    const day = Number(latin(form.data.day));
    const days = Number(latin(form.data.days));
    const sum = day > 0 && days > 0 && Number.isFinite(day * days) ? taka(day * days * 100) : null;
    const send = (how: 'save' | 'press' | 'picture') => {
        form.transform((data) => ({ ...data, day: latin(data.day), days: latin(data.days).trim() || null, age_from: latin(data.age_from), age_to: latin(data.age_to), press: how === 'press' }));
        form.post(`${home}/${ad.id}`, {
            preserveScroll: true, onStart: () => setBusy(how), onFinish: () => setBusy(null), onError: () => sure.current?.close(),
            onSuccess: () => { if (how === 'picture') router.visit(`/s/${shop?.slug}/pictures/ad?product=${ad.product_id}`); },
        });
    };
    const ready = account?.ready === true && ad.shown;

    return (
        <>
            <form noValidate className="grid max-w-5xl gap-8 lg:grid-cols-[minmax(0,20rem)_1fr] lg:gap-x-14" onSubmit={(event) => { event.preventDefault(); if (ready) sure.current?.showModal(); else send('save'); }}>
                <div>
                    <h2 className="mb-1.5 text-small font-semibold">{t('made_ad/picture')}</h2>
                    {picture ? <img src={picture} alt={t('made_ad/picture')} className="max-h-96 w-auto max-w-full rounded-box bg-sunken" /> : <p className="text-muted">{t('made_ad/picture_none')}</p>}
                    {errors.picture && <p role="alert" className="mt-1.5 text-small text-bad">{errors.picture}</p>}
                    <div className="mt-2 grid justify-items-start gap-1">
                        <button type="button" disabled={busy !== null || !ad.live} onClick={() => send('picture')} className={buttonClass('plain')}>{t('made_ad/picture_make')}</button>
                        <FromLibrary onPicture={(one) => { setPicture(one.url); type('picture', one.id); }} />
                    </div>
                </div>
                <div className="grid max-w-xl content-start gap-6">
                    <div>
                        <b className="block text-h3 font-semibold wrap-anywhere">{ad.name}</b>
                        {!ad.shown && <p className="text-bad">{t(ad.live ? 'made_ad/not_shown' : 'made_ad/not_live')}</p>}
                    </div>
                    <Area label={t('made_ad/text')} hint={t('made_ad/text_hint')} error={errors.text} rows={3} maxLength={bounds.text} className="min-h-28" value={form.data.text} onChange={(event) => type('text', event.target.value)} />
                    <div>
                        <div className="grid grid-cols-2 items-start gap-4">
                            <Field label={t('made_ad/day')} hint={t('made_ad/day_hint', { least: taka(bounds.least), most: taka(bounds.most) })} error={errors.day_amount} after="৳" inputMode="numeric" autoComplete="off" maxLength={8} value={form.data.day} onChange={(event) => type('day', event.target.value, 'day_amount')} />
                            <Field label={t('made_ad/days')} hint={t('made_ad/days_hint', { most: String(bounds.days) })} error={errors.days} inputMode="numeric" autoComplete="off" maxLength={2} value={form.data.days} onChange={(event) => type('days', event.target.value)} />
                        </div>
                        {sum && <p className="mt-3"><b className="font-semibold">{t('made_ad/sum', { sum })}</b> <span className="text-muted">{t('made_ad/sum_hint')}</span></p>}
                    </div>
                    <Pick label={t('made_ad/place')} error={errors.place} value={form.data.place} onChange={(event) => type('place', event.target.value)}>
                        {places.map((one) => <option key={one} value={one}>{one === 'all' ? t('made_ad/places/all') : t('made_ad/near', { place: t(`made_ad/places/${one}`), around: String(around) })}</option>)}
                    </Pick>
                    <fieldset>
                        <legend className="sr-only">{t('made_ad/age')}</legend>
                        <div className="grid grid-cols-2 items-start gap-4">
                            <Field label={t('made_ad/age_from')} error={errors.age} inputMode="numeric" autoComplete="off" maxLength={2} value={form.data.age_from} onChange={(event) => type('age_from', event.target.value, 'age')} />
                            <Field label={t('made_ad/age_to')} inputMode="numeric" autoComplete="off" maxLength={2} value={form.data.age_to} onChange={(event) => type('age_to', event.target.value, 'age')} />
                        </div>
                    </fieldset>
                    <div>
                        {errors.press && <p role="alert" className="mb-3 text-bad">{errors.press}</p>}
                        {account?.ready !== true && <p className="mb-3 text-warn">{t('made_ad/not_ready')} <Link href={home} className={quiet}>{t('made_ad/account')}</Link></p>}
                        <div className="flex flex-wrap gap-2.5">
                            <Button disabled={!ready || busy !== null}>{t('made_ad/press')}</Button>
                            <Button type="button" look="plain" busy={busy === 'save'} disabled={busy !== null} onClick={() => send('save')}>{t('made_ad/save')}</Button>
                        </div>
                        <button type="button" onClick={() => drop.current?.showModal()} className={`${quiet} mt-2`}>{t('made_ad/drop')}</button>
                    </div>
                </div>
            </form>
            <Ask box={sure} title={t('made_ad/press_sure')} go={t('made_ad/press')} busy={busy === 'press'} onGo={() => send('press')}>
                <p>{t('made_ad/press_hint', { account: account?.name ?? '', page: account?.page ?? '' })}</p>
                {sum && <p className="mt-2">{t('made_ad/press_sum', { day: taka(day * 100), many: String(days), sum })}</p>}
            </Ask>
            <Ask box={drop} title={t('made_ad/drop_sure')} go={t('made_ad/drop')} danger busy={gone.processing} onGo={() => gone.delete(`${home}/${ad.id}`)}><p className="text-muted">{t('made_ad/drop_hint')}</p></Ask>
        </>
    );
}

/** From the button on nothing can be changed here. What is there is changed there. */
function Sent({ ad, places: around, home }: { ad: Ad; places: number; home: string }) {
    const { locale } = useShared();
    const t = useText();
    const again = useForm({});
    const { start, stop } = usePoll(4000, {}, { autoStart: false });
    useEffect(() => { if (ad.state === 'asked') start(); else stop(); return stop; }, [ad.state, start, stop]);
    const problem = (again.errors as Record<string, string | undefined>).press;
    const facts = [
        [t('made_ad/day'), `৳ ${taka(ad.day ?? 0)}`], [t('made_ad/days'), String(ad.days)],
        [t('made_ad/place'), ad.place === 'all' ? t('made_ad/places/all') : t('made_ad/near', { place: t(`made_ad/places/${ad.place}`), around: String(around) })],
        [t('made_ad/age'), `${ad.age_from}-${ad.age_to}`], ...(ad.ends ? [[t('made_ad/ends'), when(ad.ends, locale)]] : []),
    ] as [string, string][];

    return (
        <div className="grid max-w-5xl gap-8 lg:grid-cols-[minmax(0,20rem)_1fr] lg:gap-x-14">
            {ad.photo ? <img src={ad.photo} alt={t('made_ad/picture')} className="max-h-96 w-auto max-w-full rounded-box bg-sunken" /> : <Thumb src={null} className="h-48 w-40" />}
            <div className="max-w-xl">
                <div aria-live="polite">
                    <h2 className={`text-h2 font-semibold ${ad.state === 'failed' ? 'text-bad' : ''}`}>{t(`made_ad/state/${ad.state}`)}</h2>
                    <p className="mt-1">{t(ad.state === 'failed' ? `made_ad/why/${ad.why}` : `made_ad/about/${ad.state}`)}</p>
                    {ad.was_on && <p className="mt-2 text-warn">{t(ad.seen_off ? 'made_ad/was_on' : 'made_ad/still_on')}</p>}
                    {ad.state === 'made' && ad.differs && <p className="mt-2 text-warn">{t('made_ad/differs')}</p>}
                    {ad.state === 'failed' && ad.begun && <p className="mt-2 text-muted">{t(ad.seen_off ? 'made_ad/begun_off' : 'made_ad/begun')}</p>}
                </div>
                {problem && <p role="alert" className="mt-3 text-bad">{problem}</p>}
                <p className="mt-4 flex flex-wrap items-center gap-x-5 gap-y-2">
                    {ad.there && ad.state !== 'asked' && <a href={ad.there} target="_blank" rel="noreferrer" className={buttonClass(ad.state === 'made' ? 'main' : 'plain')}>{t('made_ad/open_there')}<ArrowSquareOutIcon size={20} aria-hidden /></a>}
                    {ad.state === 'failed' && <Button type="button" busy={again.processing} onClick={() => again.post(`${home}/${ad.id}/again`)}>{t('made_ad/again')}</Button>}
                </p>
                <b className="mt-7 block text-h3 font-semibold wrap-anywhere">{ad.name}</b>
                <p className="mt-1 whitespace-pre-line wrap-anywhere">{ad.text}</p>
                <dl className="mt-4 grid grid-cols-[auto_1fr] gap-x-6 gap-y-1.5">{facts.map(([name, value]) => <div key={name} className="contents"><dt className="text-muted">{name}</dt><dd className="tabular-nums">{value}</dd></div>)}</dl>
            </div>
        </div>
    );
}
