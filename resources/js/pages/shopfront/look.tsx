import { Link, router, useForm } from '@inertiajs/react';
import { ImageSquareIcon } from '@phosphor-icons/react';
import { useEffect, useRef, useState } from 'react';
import { Badge } from '@/kit/lists';
import { Area, Button, buttonClass, Field } from '@/kit/parts';
import { useFirstError, useShared, useText } from '@/kit/shared';
import { Shell, Stale } from '@/kit/shell';
import { shrink } from '@/kit/shop';

type Texts = { headline: string; intro: string; picture: string | null; seen: string };
type Address = { host: string; url: string; state: 'live' | 'waiting' | 'failed'; own: boolean };
type Props = { looks: string[]; look: string; first_page: Texts; addresses: Address[] };

const small = 'inline-flex min-h-11 items-center rounded-box border border-line bg-surface px-3.5 text-small font-semibold hover:bg-sunken';
const tones = { live: 'good', waiting: 'warn', failed: 'bad' } as const;

export default function Look({ looks, look, first_page: texts, addresses }: Props) {
    const { shop, seat } = useShared();
    const t = useText();
    const base = `/s/${shop?.slug}`;
    const [taking, setTaking] = useState<string | null>(null);
    const owner = seat?.may.includes('domain') ?? false;

    const take = (name: string) => router.post(`${base}/look`, { look: name }, { preserveScroll: true, onStart: () => setTaking(name), onFinish: () => setTaking(null) });

    return (
        <Shell title={t('look')} action={<a href={`${base}/preview`} target="_blank" rel="noreferrer" className={buttonClass('plain')}>{t('preview')}</a>}>
            <ul className="-mx-4 flex snap-x scroll-px-4 gap-4 overflow-x-auto px-4 pb-1 [scrollbar-width:none] lg:mx-0 lg:grid lg:grid-cols-3 lg:gap-6 lg:px-0">
                {looks.map((name) => {
                    const now = name === look;

                    return (
                        <li key={name} className="w-[72vw] max-w-72 shrink-0 snap-start lg:w-auto lg:max-w-none">
                            <img src={`/samples/look-${name}.webp`} alt="" width={390} height={429} className={`aspect-[390/429] w-full rounded-box border-2 object-cover ${now ? 'border-ink' : 'border-line'}`} />
                            <div className="mt-2.5 flex min-h-11 flex-wrap items-center gap-2">
                                <h2 className="mr-auto text-h3 font-semibold">{t(`look_names/${name}`)}</h2>
                                {now
                                    ? <span className="text-small text-good">{t('look_now_on')}</span>
                                    : (
                                        <>
                                            <a href={`${base}/preview?look=${name}`} target="_blank" rel="noreferrer" aria-label={`${t('look_see')}: ${t(`look_names/${name}`)}`} className={small}>{t('look_see')}</a>
                                            <button type="button" disabled={taking !== null} aria-label={`${t('look_take')}: ${t(`look_names/${name}`)}`} onClick={() => take(name)} className={`${small} border-ink disabled:opacity-60`}>{t('look_take')}</button>
                                        </>
                                    )}
                            </div>
                        </li>
                    );
                })}
            </ul>
            <p className="mt-2 text-small text-muted">{t('look_keeps')}</p>

            <TextsForm texts={texts} base={base} />

            <section className="mt-9">
                <h2 className="text-h3 font-semibold">{t('look_addresses')}</h2>
                <ul className="mt-2 border-t border-ink">
                    {addresses.map((address) => (
                        <li key={address.host} className="flex min-h-15 flex-wrap items-center gap-x-4 gap-y-1 border-b border-line py-2.5">
                            <a href={address.url} target="_blank" rel="noreferrer" className="flex min-h-11 min-w-0 flex-[1_1_15rem] items-center font-semibold wrap-anywhere underline-offset-4 hover:underline">{address.host}</a>
                            <Badge tone={tones[address.state]}>{t(`address_state/${address.state}`)}</Badge>
                            {owner && <Link href={`${base}/address`} aria-label={`${t('address_see')}: ${address.host}`} className={small}>{t('address_see')}</Link>}
                        </li>
                    ))}
                </ul>
                {owner && !addresses.some((address) => address.own) && <Link href={`${base}/address`} className="inline-flex min-h-12 items-center font-semibold underline underline-offset-4">{t('address_add_own')}</Link>}
            </section>
        </Shell>
    );
}

function TextsForm({ texts, base }: { texts: Texts; base: string }) {
    const t = useText();
    const pick = useRef<HTMLInputElement>(null);
    const form = useForm<{ headline: string; intro: string; file: File | null; drop: boolean; seen: string }>({ headline: texts.headline, intro: texts.intro, file: null, drop: false, seen: texts.seen });
    useFirstError(form.errors);
    const [fresh, setFresh] = useState<string | null>(null);
    const [heavy, setHeavy] = useState(false);
    const [reading, setReading] = useState(false);
    const errors = form.errors as Record<string, string | undefined>;
    // The browser keeps the chosen file in memory until its address is given back.
    useEffect(() => () => { if (fresh) URL.revokeObjectURL(fresh); }, [fresh]);

    const shown = fresh ?? (form.data.drop ? null : texts.picture);
    const problem = heavy ? t('photo_heavy') : errors.file;
    const take = async (file: File | undefined) => {
        if (!file) return;
        setReading(true);
        const ready = await shrink(file);
        setReading(false);
        setHeavy(ready === null);
        if (!ready) return;
        setFresh(URL.createObjectURL(ready));
        form.setData((now) => ({ ...now, file: ready, drop: false }));
    };
    const save = () => {
        form.transform((data) => ({ ...data, drop: data.drop ? 1 : 0 }));
        form.post(`${base}/look/texts`, {
            forceFormData: true, preserveScroll: true,
            // From here on this page shows the newest texts, so it gets their sign.
            onSuccess: (page) => {
                const saved = (page.props as unknown as Props).first_page;
                form.setData({ headline: saved.headline, intro: saved.intro, file: null, drop: false, seen: saved.seen });
                setFresh(null);
            },
        });
    };

    return (
        <form noValidate onSubmit={(event) => { event.preventDefault(); save(); }} className="mt-9">
            <h2 className="text-h3 font-semibold">{t('look_texts')}</h2>
            <div className="mt-3 grid gap-5 border-t border-ink pt-5 lg:grid-cols-[1fr_1fr] lg:gap-8">
                <div className="grid min-w-0 content-start gap-5">
                    <Field label={t('look_headline')} hint={t('look_headline_hint')} error={errors.headline} maxLength={80} value={form.data.headline} onChange={(event) => form.setData('headline', event.target.value)} />
                    <Area label={t('look_intro')} hint={t('look_intro_hint')} error={errors.intro} rows={2} maxLength={200} value={form.data.intro} onChange={(event) => form.setData('intro', event.target.value)} />
                </div>
                <div className="min-w-0">
                    <span className="mb-1.5 block text-small font-semibold">{t('look_picture')}</span>
                    <div className="flex flex-wrap items-center gap-3">
                        {shown
                            ? <img src={shown} alt="" className="h-28 w-36 shrink-0 rounded-box bg-sunken object-cover" />
                            : <span className="grid h-28 w-36 shrink-0 place-items-center rounded-box bg-sunken text-muted"><ImageSquareIcon size={28} aria-hidden /></span>}
                        <div className="grid justify-items-start gap-1">
                            <button type="button" disabled={reading} onClick={() => pick.current?.click()} className={small}>{t(reading ? 'photo_reading' : 'look_picture_choose')}</button>
                            {shown && <button type="button" onClick={() => { setFresh(null); form.setData((now) => ({ ...now, file: null, drop: true })); }} className="min-h-11 px-1 text-small text-bad underline-offset-4 hover:underline">{t('photo_drop')}</button>}
                        </div>
                    </div>
                    <input ref={pick} type="file" accept="image/jpeg,image/png,image/webp" className="sr-only" tabIndex={-1} aria-hidden onChange={(event) => { void take(event.target.files?.[0]); event.target.value = ''; }} />
                    {problem ? <p role="alert" className="mt-1.5 text-small text-bad">{problem}</p> : <p className="mt-1.5 text-small text-muted">{t('look_picture_hint')}</p>}
                </div>
            </div>
            <div className="mt-5">
                {errors.seen && <Stale text={errors.seen} reload={`${base}/look`} />}
                <Button busy={form.processing || reading}>{t('save')}</Button>
            </div>
        </form>
    );
}
