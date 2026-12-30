import { Link, useForm } from '@inertiajs/react';
import { Button, Field, SwitchLine } from '@/kit/parts';
import { useFirstError, useShared, useText, when } from '@/kit/shared';
import { Shell, Stale } from '@/kit/shell';

type Place = { name: 'meta' | 'tiktok' | 'google'; label: string; code: string; takes_key: boolean; key_end: string | null; state: 'new' | 'ok' | 'refused' | null; heard_at: string | null };
type CountOn = 'placed' | 'confirmed';
type Props = { places: Place[]; count_on: CountOn; match: boolean; seen: string; own_domain: string | null };

const start = ({ places, count_on, match, seen }: Props) => ({
    codes: Object.fromEntries(places.map((place) => [place.name, place.code])) as Record<string, string>,
    keys: {} as Record<string, string>, count_on, match, seen,
});

export default function Ads(props: Props) {
    const { places, own_domain } = props;
    const { shop, seat, locale } = useShared();
    const t = useText();
    const base = `/s/${shop?.slug}`;
    const form = useForm(start(props));
    useFirstError(form.errors);
    const { data } = form;
    const errors = form.errors as Record<string, string | undefined>;

    const save = () => form.post(`${base}/ads`, {
        preserveScroll: true,
        onSuccess: (page) => form.setData(start(page.props as unknown as Props)),
    });
    const news = (place: Place) => {
        if (!place.code) return null;
        if (place.name === 'google') return own_domain && { text: t('ads/own_on', { host: own_domain }), tone: 'text-good' };
        if (!place.key_end) return { text: t('ads/state/page'), tone: 'text-muted' };

        return { text: t(`ads/state/${place.state ?? 'new'}`, { when: place.heard_at ? when(place.heard_at, locale) : '' }), tone: place.state === 'refused' ? 'text-bad' : 'text-good' };
    };

    return (
        <Shell title={t('ads/title')}>
            <form noValidate onSubmit={(event) => { event.preventDefault(); save(); }}>
                <p className="max-w-[60ch] text-muted">{t('ads/lead')}</p>
                <div className="mt-5 grid gap-9 lg:grid-cols-2 lg:gap-12">
                    <div>
                        {places.map((place) => {
                            const said = news(place);

                            return (
                                <section key={place.name} className="grid gap-4 border-t border-line py-5">
                                    <div>
                                        <Field
                                            label={t(`ads/code/${place.name}`)} hint={t(`ads/code_hint/${place.name}`)} error={errors[`codes.${place.name}`]} maxLength={5000} autoComplete="off" spellCheck={false}
                                            className="tabular-nums" value={data.codes[place.name] ?? ''} onChange={(event) => form.setData('codes', { ...data.codes, [place.name]: event.target.value })}
                                        />
                                        {said && <p className={`mt-1 text-small font-semibold ${said.tone}`}>{said.text}</p>}
                                    </div>
                                    {place.takes_key && (data.codes[place.name] || errors[`keys.${place.name}`]) && (
                                        <Field
                                            label={t(`ads/key/${place.name}`)} hint={place.key_end ? t('ads/key_kept', { end: place.key_end }) : `${t('ads/key_why')} ${t(`ads/key_hint/${place.name}`)}`} error={errors[`keys.${place.name}`]}
                                            maxLength={600} autoComplete="off" spellCheck={false} value={data.keys[place.name] ?? ''} onChange={(event) => form.setData('keys', { ...data.keys, [place.name]: event.target.value })}
                                        />
                                    )}
                                    {place.name === 'google' && data.count_on === 'confirmed' && data.codes.google && <p className="text-small text-warn">{t('ads/google_placed')}</p>}
                                    {place.name === 'google' && !own_domain && (
                                        <p className="flex flex-wrap items-center gap-x-3 text-small text-muted">
                                            {t('ads/own_only')}
                                            {seat?.may.includes('domain') && <Link href={`${base}/address`} className="inline-flex min-h-11 items-center font-semibold text-ink underline underline-offset-4">{t('ads/own_add')}</Link>}
                                        </p>
                                    )}
                                </section>
                            );
                        })}
                    </div>

                    <div className="grid content-start gap-6 border-t border-line pt-5">
                        <fieldset>
                            <legend className="text-h3 font-semibold">{t('ads/count_title')}</legend>
                            <div className="mt-2 grid gap-2">
                                {(['placed', 'confirmed'] as const).map((on) => (
                                    <label key={on} className="grid min-h-12 cursor-pointer grid-cols-[auto_1fr] items-start gap-x-3 rounded-box border border-line bg-surface p-3.5 has-checked:border-ink has-checked:bg-brand-soft has-focus-visible:outline-2 has-focus-visible:outline-offset-2">
                                        <input type="radio" name="count_on" checked={data.count_on === on} onChange={() => form.setData('count_on', on)} className="mt-1 size-4 accent-ink" />
                                        <span><b className="block font-semibold">{t(`ads/count/${on}`)}</b><span className="text-small text-muted">{t(`ads/count_hint/${on}`)}</span></span>
                                    </label>
                                ))}
                            </div>
                        </fieldset>
                        <SwitchLine title={t('ads/match_title')} hint={t('ads/match_hint')} on={data.match} onChange={(on) => form.setData('match', on)} />
                    </div>
                </div>
                <div className="mt-6">
                    {errors.seen && <Stale text={errors.seen} reload={`${base}/ads`} />}
                    <Button busy={form.processing}>{t('save')}</Button>
                </div>
            </form>
        </Shell>
    );
}
