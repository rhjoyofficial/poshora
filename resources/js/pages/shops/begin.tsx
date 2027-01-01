import { Head, Link, useForm, useHttp } from '@inertiajs/react';
import { MicrophoneIcon, StopIcon } from '@phosphor-icons/react';
import { type ReactNode, useEffect, useRef, useState } from 'react';
import { Area, Button, buttonClass, Field, Logo, Step, SwitchLine } from '@/kit/parts';
import { useFirstError, useRefused, useShared, useText } from '@/kit/shared';
import { Stale } from '@/kit/shell';

type Now = { delivery_dhaka: string; delivery_outside: string; show_phone: boolean; seen: string };
type Props = { kinds: string[]; sites: string[]; looks: string[]; most: number; phone: string; now: Now };
type Draft = { look: string; headline: string; intro: string; categories: string[]; written: boolean; site: string | null; sells: boolean };

const site = /^\s*(?:https?:\/\/)?(?:[a-z0-9-]+\.)+[a-z]{2,}(?:[/?#]\S*)?\s*$/i;

export default function Begin(props: Props) {
    const [said, setSaid] = useState({ about: '', kind: '', site: '' });
    const [draft, setDraft] = useState<Draft | null>(null);

    return draft
        ? <Look {...props} draft={draft} onBack={() => setDraft(null)} />
        : <Say {...props} said={said} onSaid={setSaid} onDraft={(found) => { setDraft(found); window.scrollTo(0, 0); }} />;
}

type Said = { about: string; kind: string; site: string };

function Say({ kinds, sites, said, onSaid, onDraft }: Props & { said: Said; onSaid: (said: Said) => void; onDraft: (draft: Draft) => void }) {
    const { shop } = useShared();
    const t = useText();
    const base = `/s/${shop?.slug}`;
    const http = useHttp<Record<string, never>, Draft>({});
    const refused = useRefused();
    const problem = Object.values(http.errors as Record<string, string | undefined>)[0];
    const old = site.test(said.about);
    const voice = useVoice((words) => onSaid({ ...said, about: [said.about.trim(), words].filter(Boolean).join(' ').slice(0, 1000) }));

    const go = () => {
        voice.stop();
        http.clearErrors();
        http.transform(() => said);
        http.post(`${base}/begin/draft`, {
            onSuccess: onDraft,
            onHttpException: (answer) => http.setError({ about: refused(answer) } as never),
            onNetworkError: () => http.setError({ about: t('no_line') } as never),
        }).catch(() => undefined);
    };

    return (
        <form noValidate onSubmit={(event) => { event.preventDefault(); if (!old) go(); }}>
            <Head title={t('first/title')} />
            <Step
                actions={(
                    <>
                        {old
                            ? <Link href={`${base}/products/import?address=${encodeURIComponent(said.about.trim())}`} className={buttonClass()}>{t('first/old_site_go')}</Link>
                            : <Button busy={http.processing}>{t('next')}</Button>}
                        <Link href={base} className="inline-flex min-h-11 items-center justify-center font-semibold underline underline-offset-4">{t('first/later')}</Link>
                    </>
                )}
            >
                <Logo />
                <h1 className="mt-6 text-h1 font-bold">{t('first/title')}</h1>
                <p className="mt-1 mb-5 text-muted">{t('first/lead')}</p>
                <Area
                    label={t('first/about')} hint={t('first/about_hint')} {...(problem ? { error: problem } : {})} rows={4} maxLength={1000} autoFocus
                    value={said.about} onChange={(event) => onSaid({ ...said, about: event.target.value })}
                />
                {voice.can && (
                    <div className="mt-3 flex flex-wrap items-center gap-x-3.5 gap-y-1.5">
                        <Button type="button" look="plain" aria-pressed={voice.on} onClick={voice.on ? voice.stop : voice.start}>
                            {voice.on ? <StopIcon size={20} aria-hidden /> : <MicrophoneIcon size={20} aria-hidden />}{t(voice.on ? 'first/stop' : 'first/speak')}
                        </Button>
                        <p role="status" className="min-w-40 flex-1 text-small text-muted">{t(voice.on ? 'first/hears' : 'first/speak_note')}</p>
                    </div>
                )}
                {voice.fault && <p role="alert" className="mt-1.5 text-small text-bad">{t(voice.fault === 'shut' ? 'first/mic_shut' : 'first/mic_lost')}</p>}
                {old && <p role="status" className="mt-4 border-l-3 border-ink pl-3.5">{t('first/old_site')}</p>}
                <fieldset className="mt-6">
                    <legend className="mb-2 text-small font-semibold">{t('first/or_tap')}</legend>
                    <div className="flex flex-wrap gap-2">
                        {kinds.map((kind) => <Tap key={kind} on={said.kind === kind} onTap={() => onSaid({ ...said, site: '', kind: said.kind === kind ? '' : kind })}>{t(`first/kinds/${kind}`)}</Tap>)}
                    </div>
                </fieldset>
                <fieldset className="mt-6">
                    <legend className="mb-2 text-small font-semibold">{t('first/no_shop')}</legend>
                    <div className="flex flex-wrap gap-2">
                        {sites.map((one) => <Tap key={one} on={said.site === one} onTap={() => onSaid({ ...said, kind: '', site: said.site === one ? '' : one })}>{t(`details/sites/${one}`)}</Tap>)}
                    </div>
                </fieldset>
                <p role="status" className="mt-3 text-small text-muted">{http.processing && t('first/works')}</p>
            </Step>
        </form>
    );
}

function Tap({ on, onTap, children }: { on: boolean; onTap: () => void; children: ReactNode }) {
    return <button type="button" aria-pressed={on} onClick={onTap} className={`min-h-11 rounded-box border px-3.5 py-2 text-small font-semibold ${on ? 'border-ink bg-ink text-surface' : 'border-line bg-surface hover:bg-sunken'}`}>{children}</button>;
}

function Look({ looks, most, phone, now, draft, onBack }: Props & { draft: Draft; onBack: () => void }) {
    const { shop } = useShared();
    const t = useText();
    const base = `/s/${shop?.slug}`;
    const form = useForm({
        look: draft.look, headline: draft.headline, intro: draft.intro,
        categories: Array.from({ length: most }, (_, i) => draft.categories[i] ?? ''), ...now, ...(draft.site ? { site: draft.site } : {}), sells: draft.sells,
    });
    const errors = form.errors as Record<string, string | undefined>;
    useFirstError(form.errors);
    const title = 'border-b border-ink pb-2 text-h3 font-semibold';

    return (
        <form noValidate onSubmit={(event) => { event.preventDefault(); form.post(`${base}/begin`); }}>
            <Head title={t('first/look_title')} />
            <Step
                actions={(
                    <>
                        {errors.seen && <Stale text={errors.seen} reload={`${base}/begin`} />}
                        <Button busy={form.processing}>{t('first/use')}</Button>
                        <button type="button" onClick={onBack} className="min-h-11 font-semibold underline underline-offset-4">{t('first/again')}</button>
                    </>
                )}
            >
                <Logo />
                <h1 className="mt-6 text-h1 font-bold">{t('first/look_title')}</h1>
                <p className="mt-1 text-muted">{t('first/look_lead')}</p>
                {!draft.written && <p className="mt-3 border-l-3 border-brand pl-3.5">{t(draft.site ? 'first/from_site' : 'first/from_list')}</p>}

                <h2 id="looks" className={`${title} mt-7`}>{t('first/which_look')}</h2>
                <div role="radiogroup" aria-labelledby="looks" className="mt-4 grid grid-cols-3 gap-2.5">
                    {looks.map((look) => (
                        <div key={look}>
                            <label className="block cursor-pointer rounded-box has-focus-visible:outline-2 has-focus-visible:outline-offset-2 has-focus-visible:outline-ink">
                                <img src={`/samples/look-${look}.webp`} alt="" width={390} height={429} className={`aspect-[390/429] w-full rounded-box border-2 object-cover ${form.data.look === look ? 'border-ink' : 'border-line'}`} />
                                <span className="mt-1.5 flex min-h-11 items-center gap-2 text-small font-semibold">
                                    <input type="radio" name="look" checked={form.data.look === look} onChange={() => form.setData('look', look)} className="size-5 shrink-0 accent-good" />
                                    {t(`look_names/${look}`)}
                                </span>
                            </label>
                            <a href={`${base}/preview?look=${look}`} target="_blank" rel="noreferrer" aria-label={`${t('look_see')}: ${t(`look_names/${look}`)}`} className="inline-flex min-h-11 min-w-11 items-center text-small underline underline-offset-4">{t('look_see')}</a>
                        </div>
                    ))}
                </div>

                <h2 className={`${title} mt-7`}>{t('first/words')}</h2>
                <div className="mt-4 grid gap-5">
                    <Field label={t('look_headline')} hint={t('look_headline_hint')} {...(errors.headline ? { error: errors.headline } : {})} maxLength={80} value={form.data.headline} onChange={(event) => form.setData('headline', event.target.value)} />
                    <Area label={t('look_intro')} {...(errors.intro ? { error: errors.intro } : {})} rows={2} maxLength={200} value={form.data.intro} onChange={(event) => form.setData('intro', event.target.value)} />
                </div>

                {draft.site && <div className="mt-7"><SwitchLine title={t('details/sells')} hint={t('first/sells_hint')} on={form.data.sells} onChange={(on) => form.setData('sells', on)} /></div>}
                {form.data.sells && <>
                <h2 className={`${title} mt-7`}>{t('first/categories')}</h2>
                <p className="mt-2 text-small text-muted">{t('first/categories_hint')}</p>
                <div className="mt-3 grid grid-cols-2 gap-2.5">
                    {form.data.categories.map((name, i) => (
                        <input
                            // The lines keep their place, so the number is the line.
                            key={i} aria-label={t('first/category', { number: i + 1 })} aria-invalid={!!errors[`categories.${i}`]} maxLength={60} value={name}
                            onChange={(event) => form.setData('categories', form.data.categories.map((old, at) => (at === i ? event.target.value : old)))}
                            className={`min-h-12 w-full min-w-0 rounded-box border bg-surface px-3.5 outline-none focus:border-ink focus:ring-1 focus:ring-ink ${errors[`categories.${i}`] ? 'border-bad' : 'border-line'}`}
                        />
                    ))}
                </div>

                <h2 className={`${title} mt-7`}>{t('first/delivery')}</h2>
                <p className="mt-2 text-small text-muted">{t('first/delivery_hint')}</p>
                <div className="mt-3 grid grid-cols-2 gap-2.5">
                    {(['delivery_dhaka', 'delivery_outside'] as const).map((name) => (
                        <Field key={name} label={t(name)} {...(errors[name] ? { error: errors[name] } : {})} after={t('taka')} inputMode="decimal" maxLength={20} value={form.data[name]} onChange={(event) => form.setData(name, event.target.value)} />
                    ))}
                </div>

                </>}

                <div className="mt-7"><SwitchLine title={t('first/phone')} hint={phone} on={form.data.show_phone} onChange={(on) => form.setData('show_phone', on)} /></div>
            </Step>
        </form>
    );
}

type Heard = { results: ArrayLike<ArrayLike<{ transcript: string }> & { isFinal: boolean }>; resultIndex: number };
type Listener = {
    lang: string; continuous: boolean; interimResults: boolean; start: () => void; stop: () => void; abort: () => void;
    onresult: ((event: Heard) => void) | null; onerror: ((event: { error: string }) => void) | null; onend: (() => void) | null;
};

/** The voice typing of the browser itself. Where it has none, the button is not shown. */
function useVoice(onWords: (words: string) => void) {
    const { locale } = useShared();
    const [on, setOn] = useState(false);
    const [fault, setFault] = useState<'shut' | 'lost' | null>(null);
    const ear = useRef<Listener | null>(null);
    const clock = useRef<ReturnType<typeof setTimeout>>(undefined);
    // What is heard late has to go to the newest text, not to the one from the start.
    const words = useRef(onWords);
    useEffect(() => { words.current = onWords; });
    const own = window as unknown as Record<string, (new () => Listener) | undefined>;
    const Made = own.SpeechRecognition ?? own.webkitSpeechRecognition;

    const stop = () => ear.current?.stop();
    const start = () => {
        if (!Made) return;
        const one = new Made();
        one.lang = locale === 'bn' ? 'bn-BD' : 'en-US';
        one.continuous = true;
        one.interimResults = false;
        one.onresult = (event) => {
            const heard = Array.from(event.results).slice(event.resultIndex).filter((part) => part.isFinal).map((part) => part[0]?.transcript.trim() ?? '');
            if (heard.some(Boolean)) words.current(heard.join(' '));
        };
        one.onerror = ({ error }) => { if (error !== 'aborted') setFault(error === 'not-allowed' || error === 'service-not-allowed' ? 'shut' : 'lost'); };
        one.onend = () => { clearTimeout(clock.current); setOn(false); };
        ear.current = one;
        setFault(null);
        setOn(true);
        one.start();
        clock.current = setTimeout(stop, 60_000);
    };
    useEffect(() => () => { clearTimeout(clock.current); ear.current?.abort(); }, []);

    return { can: Made !== undefined, on, fault, start, stop };
}
