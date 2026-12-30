import { Link, router, useForm } from '@inertiajs/react';
import { LockSimpleIcon } from '@phosphor-icons/react';
import { useEffect, useRef, useState } from 'react';
import { Ask } from '@/kit/ask';
import { Badge } from '@/kit/lists';
import { Button, Copy, Field } from '@/kit/parts';
import { useFirstError, useShared, useText, when } from '@/kit/shared';
import { Shell } from '@/kit/shell';
import { Choice } from '../orders/one';
import { type Spot, quiet } from './parcel';

type Kept = { id: number; end: string; ready: boolean; usual: boolean; needs_place: boolean; place: string | null; last: string | null; heard: string | null; door: string; secret: string | null };
type One = { key: string; name: string; asks: string[]; account: Kept | null };
type Props = { couriers: One[]; places: { courier: string; rows: Spot[] } | null };

const hidden = ['secret_key', 'client_secret', 'password', 'token'];

/** The shop's own accounts at the couriers. */
export default function Accounts({ couriers, places }: Props) {
    const { shop } = useShared();
    const t = useText();
    const base = `/s/${shop?.slug}/couriers`;
    const [open, setOpen] = useState<string | null>(null);

    return (
        <Shell title={t('courier/title')} action={<Link href={base} className={quiet}>{t('courier/to_parcels')}</Link>}>
            <div className="max-w-2xl">
                <p className="text-muted">{t('courier/lead')}</p>
                <ul className="mt-4 border-t border-ink">
                    {couriers.map((one) => (
                        <li key={one.key} className="border-b border-line py-4">
                            <Courier one={one} at={`${base}/accounts/${one.key}`} open={open === one.key} onOpen={(yes) => setOpen(yes ? one.key : null)} places={places?.courier === one.key ? places.rows : null} />
                        </li>
                    ))}
                </ul>
                <p className="mt-4 text-small text-muted">{t('courier/later')}</p>
            </div>
        </Shell>
    );
}

function Courier({ one, at, open, onOpen, places }: { one: One; at: string; open: boolean; onOpen: (yes: boolean) => void; places: Spot[] | null }) {
    const { locale } = useShared();
    const t = useText();
    const remove = useRef<HTMLDialogElement>(null);
    const form = useForm({});
    const errors = form.errors as Record<string, string | undefined>;
    const mine = one.account;
    const connected = mine !== null && mine.end !== '';
    const placed = !mine?.needs_place || mine.place !== null;
    const name = { courier: one.name };

    return (
        <>
            <div className="flex flex-wrap items-center justify-between gap-x-4 gap-y-2">
                <div className="min-w-0">
                    <h2 className="flex flex-wrap items-center gap-x-3 text-h3 font-semibold">{one.name} {connected
                        ? <Badge tone={!mine.ready ? 'bad' : placed ? 'good' : 'warn'}>{t(!mine.ready ? 'courier/stopped' : placed ? 'courier/on' : 'courier/half')}</Badge>
                        : <Badge tone="quiet">{t('courier/off')}</Badge>}</h2>
                    {connected && <p className="text-small text-muted">{[t('courier/key_end', { end: mine.end }), mine.usual ? t('courier/usual') : null, mine.last ? t('courier/last', { when: when(mine.last, locale) }) : null].filter(Boolean).join(', ')}</p>}
                </div>
                {!open && !connected && <Button type="button" look="plain" onClick={() => onOpen(true)}>{t('courier/add')}</Button>}
            </div>

            {connected && (
                <>
                    {mine.needs_place && <Place one={one} at={at} places={places} place={mine.place} ready={mine.ready} />}
                    <p className="flex flex-wrap gap-x-5">
                        {!open && <button type="button" onClick={() => onOpen(true)} className={quiet}>{t('courier/change')}</button>}
                        {!mine.usual && mine.ready && <button type="button" disabled={form.processing} onClick={() => form.post(`${at}/usual`, { preserveScroll: true })} className={quiet}>{t('courier/make_usual')}</button>}
                        <button type="button" onClick={() => remove.current?.showModal()} className={quiet}>{t('courier/remove')}</button>
                    </p>
                    {errors.forget && <p role="alert" className="text-small text-bad">{errors.forget}</p>}
                    <Ask box={remove} title={t('courier/remove_sure', name)} go={t('courier/remove')} danger busy={form.processing} onGo={() => form.delete(at, { preserveScroll: true, onFinish: () => remove.current?.close() })}>
                        <p className="text-muted">{t('courier/remove_hint')}</p>
                    </Ask>
                </>
            )}
            {open && <Keys one={one} at={at} onDone={() => onOpen(false)} />}
            {connected && mine.ready && !open && (
                <details className="mt-1">
                    <summary className="flex min-h-11 cursor-pointer items-center text-small font-semibold underline underline-offset-4">{t('courier/news')}</summary>
                    <p className="text-small text-muted">{t('courier/news_hint', name)}</p>
                    <dl className="mt-2 text-small">
                        <Line label={t('courier/door')} text={mine.door} />
                        {mine.secret && <Line label={t(`courier/secret/${one.key}`)} text={mine.secret} />}
                    </dl>
                    <p className="mt-2 text-small text-muted">{mine.heard ? t('courier/heard', { when: when(mine.heard, locale) }) : t('courier/heard_none')}</p>
                </details>
            )}
        </>
    );
}

function Line({ label, text }: { label: string; text: string }) {
    return <div className="flex items-center justify-between gap-3 border-t border-line py-1"><div className="min-w-0"><dt className="text-muted">{label}</dt><dd className="break-all">{text}</dd></div><Copy text={text} label={label} /></div>;
}

/** Typed once. Kept only if the courier says yes to them. */
function Keys({ one, at, onDone }: { one: One; at: string; onDone: () => void }) {
    const t = useText();
    const form = useForm<{ keys: Record<string, string> }>({ keys: Object.fromEntries(one.asks.map((ask) => [ask, ''])) });
    const errors = form.errors as Record<string, string | undefined>;
    useFirstError(form.errors);

    return (
        <form noValidate autoComplete="off" onSubmit={(event) => { event.preventDefault(); form.post(at, { preserveScroll: true, onSuccess: onDone }); }} className="mt-4 grid gap-4">
            <p className="text-small text-muted">{t(`courier/where/${one.key}`)}</p>
            {one.asks.map((ask) => (
                <Field key={ask} label={t(`courier/fields/${ask}`)} type={hidden.includes(ask) ? 'password' : 'text'} autoComplete={hidden.includes(ask) ? 'new-password' : 'off'} autoCapitalize="none" spellCheck={false} maxLength={2000}
                    error={errors[`keys.${ask}`]} value={form.data.keys[ask] ?? ''} onChange={(event) => form.setData('keys', { ...form.data.keys, [ask]: event.target.value })} />
            ))}
            <p className="flex items-start gap-2 text-small text-muted"><LockSimpleIcon size={18} className="mt-0.5 shrink-0" aria-hidden />{t('courier/locked')}</p>
            <div className="flex flex-wrap items-center gap-3">
                <Button busy={form.processing}>{t('courier/check')}</Button>
                <Button type="button" look="plain" onClick={onDone}>{t('order/not_now')}</Button>
                {form.processing && <span role="status" className="text-small text-muted">{t('courier/checking', { courier: one.name })}</span>}
            </div>
        </form>
    );
}

/** Where the rider comes for the parcels. The list is the courier's own. */
function Place({ one, at, places, place, ready }: { one: One; at: string; places: Spot[] | null; place: string | null; ready: boolean }) {
    const t = useText();
    const box = useRef<HTMLDialogElement>(null);
    const [asking, setAsking] = useState(false);
    const form = useForm({ place: '' });
    useEffect(() => { if (places && !box.current?.open) box.current?.showModal(); }, [places]);
    const ask = () => router.post(`${at}/places`, {}, { preserveScroll: true, onStart: () => setAsking(true), onFinish: () => setAsking(false), onError: (wrong) => form.setError('place', wrong.place ?? '') });

    return (
        <div>
            <p className="flex flex-wrap items-center gap-x-4">
                <span className={place ? '' : 'text-warn'}>{place ? t('courier/place', { place }) : t('courier/place_none')}</span>
                {ready && <button type="button" disabled={asking} onClick={ask} className={quiet}>{t(place ? 'courier/place_change' : 'courier/place_choose')}</button>}
            </p>
            {form.errors.place && <p role="alert" className="text-small text-bad">{form.errors.place}</p>}
            <Ask box={box} title={t('courier/place_title', { courier: one.name })} go={t('save')} busy={form.processing} onGo={() => form.post(`${at}/place`, { preserveScroll: true, onFinish: () => box.current?.close() })}>
                <fieldset className="grid max-h-72 gap-2 overflow-y-auto">
                    <legend className="sr-only">{t('courier/place_title', { courier: one.name })}</legend>
                    {places?.map((spot) => <Choice key={spot.id} name={`place-${one.key}`} on={form.data.place === spot.id} onChoose={() => form.setData('place', spot.id)}>{spot.name}</Choice>)}
                </fieldset>
            </Ask>
        </div>
    );
}
