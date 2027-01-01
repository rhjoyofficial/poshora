import { router, useForm } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import { FromLibrary, small } from '@/design/photo';
import { type Mark, marks } from '@/design/marks';
import { Button, Field, Pick, SwitchLine } from '@/kit/parts';
import { useFirstError, useShared, useText } from '@/kit/shared';
import { Shell, Stale } from '@/kit/shell';
import { type Drawn, DrawnSigns } from './drawn';

type Values = { seen: string; name: string; motto: string; map: string; links: Record<string, string> };
type Site = { seen: string; site: string; sells: boolean };
type Props = { drawn: Drawn | null; site: Site; sites: { name: string; sells: boolean }[]; values: Values; logo: { url: string; alone: boolean } | null; colour: string | null; look: string };

/** The colour of each look, for a shop that has not chosen its own. */
const OWN: Record<string, string> = { loom: '#25357f', orchard: '#1f6b3a', reading: '#1c2226' };

export default function Details({ drawn, values, logo, colour, look, site, sites }: Props) {
    const { shop } = useShared();
    const t = useText();
    const base = `/s/${shop?.slug}/settings`;
    const form = useForm<Values>(values);
    useFirstError(form.errors);
    const errors = form.errors as Record<string, string | undefined>;
    const save = () => form.post(`${base}/shop`, {
        preserveScroll: true,
        onSuccess: (page) => form.setData((page.props as unknown as Props).values),
    });

    return (
        <Shell title={t('details/title')}>
            <div className="grid gap-10 lg:grid-cols-2 lg:gap-12">
                <div className="grid content-start gap-10">
                    <Sign {...{ logo, base, drawn }} name={values.name} colour={colour ?? OWN[look] ?? '#25357f'} />
                    <Kind {...{ site, sites, base }} />
                </div>
                <form noValidate onSubmit={(event) => { event.preventDefault(); save(); }} className="grid content-start gap-5">
                    <Field label={t('details/name')} error={errors.name} maxLength={80} autoComplete="off" value={form.data.name} onChange={(event) => form.setData('name', event.target.value)} />
                    <Field label={t('details/motto')} hint={t('details/motto_hint')} error={errors.motto} maxLength={80} autoComplete="off" value={form.data.motto} onChange={(event) => form.setData('motto', event.target.value)} />
                    <div className="mt-4">
                        <h2 className="text-h3 font-semibold">{t('details/elsewhere')}</h2>
                        <p className="text-small text-muted">{t('details/elsewhere_lead')}</p>
                    </div>
                    {Object.keys(form.data.links).map((place) => (
                        <Field
                            key={place} label={t(`details/place/${place}`)} hint={t(`details/place_hint/${place}`)} error={errors[`links.${place}`]} maxLength={2000} autoComplete="off"
                            inputMode={place === 'whatsapp' ? 'tel' : 'url'} value={form.data.links[place] ?? ''} onChange={(event) => form.setData('links', { ...form.data.links, [place]: event.target.value })}
                        />
                    ))}
                    <Field label={t('details/map')} hint={t('details/map_hint')} error={errors.map} maxLength={2000} inputMode="url" autoComplete="off" value={form.data.map} onChange={(event) => form.setData('map', event.target.value)} />
                    <div>
                        {errors.seen && <Stale text={errors.seen} reload={`${base}/shop`} />}
                        <Button busy={form.processing}>{t('save')}</Button>
                    </div>
                </form>
            </div>
        </Shell>
    );
}

/** A kind brings its own habit about selling. The switch below it still decides. */
function Kind({ site, sites, base }: { site: Site; sites: Props['sites']; base: string }) {
    const { seat } = useShared();
    const t = useText();
    const form = useForm<Site>(site);
    // Like opening and closing the shop, this is for the owner.
    const decides = seat?.may.includes('close_shop') ?? false;
    const errors = form.errors as Record<string, string | undefined>;

    return (
        <form
            noValidate className="grid gap-4"
            onSubmit={(event) => { event.preventDefault(); form.post(`${base}/shop/site`, { preserveScroll: true, onSuccess: (page) => form.setData((page.props as unknown as Props).site) }); }}
        >
            <h2 className="text-h3 font-semibold">{t('details/site')}</h2>
            <Pick label={t('details/site_kind')} hint={t('details/site_hint')} error={errors.site} value={form.data.site} onChange={(event) => form.setData({ ...form.data, site: event.target.value, sells: decides ? sites.find((one) => one.name === event.target.value)?.sells ?? true : form.data.sells })}>
                {sites.map(({ name }) => <option key={name} value={name}>{t(`details/sites/${name}`)}</option>)}
            </Pick>
            {form.data.site === 'single' && <p className="rounded-box bg-sunken px-3.5 py-3 text-small">{t('details/single_hint')}</p>}
            {decides && <SwitchLine title={t('details/sells')} hint={t('details/sells_hint')} on={form.data.sells} onChange={(sells) => form.setData('sells', sells)} />}
            <div>
                {errors.sells && <p role="alert" className="mb-2 text-small text-bad">{errors.sells}</p>}
                {errors.seen && <Stale text={errors.seen} reload={`${base}/shop`} />}
                <Button busy={form.processing}>{t('save')}</Button>
            </div>
        </form>
    );
}

function Sign({ logo, base, name, colour, drawn }: { logo: Props['logo']; drawn: Drawn | null; base: string; name: string; colour: string }) {
    const t = useText();
    const pick = useRef<HTMLInputElement>(null);
    const [busy, setBusy] = useState(false);
    const [problem, setProblem] = useState('');
    const [made, setMade] = useState<Mark[] | null>(null);

    // The browser keeps a drawn picture until its address is given back.
    useEffect(() => () => made?.forEach((one) => URL.revokeObjectURL(one.url)), [made]);

    const visit = { preserveScroll: true, onStart: () => { setBusy(true); setProblem(''); }, onFinish: () => setBusy(false), onError: (all: Record<string, string>) => setProblem(Object.values(all)[0] ?? '') };
    const send = (file: File, alone: boolean) => router.post(`${base}/shop/logo`, { file, alone }, { ...visit, forceFormData: true, onSuccess: () => setMade(null) });

    return (
        <section>
            <h2 className="text-h3 font-semibold">{t('details/logo')}</h2>
            <p className="text-small text-muted">{t('details/logo_lead')}</p>
            <div className="mt-4 grid min-h-32 place-items-center rounded-box border border-line bg-[#fdfefd] p-5">
                {logo
                    ? <img src={logo.url} alt={t('details/logo')} className="max-h-24 w-auto max-w-full object-contain" />
                    : <p className="text-center text-small text-[#555b75]">{t('details/no_logo')}</p>}
            </div>
            <div className="mt-3 flex flex-wrap gap-2.5">
                <button type="button" disabled={busy} className={small} onClick={() => pick.current?.click()}>{t('details/upload')}</button>
                <button type="button" disabled={busy} className={small} onClick={() => void marks(name, colour).then(setMade)}>{t('details/make')}</button>
                <FromLibrary onFile={(file) => send(file, false)} />
                {logo && <button type="button" disabled={busy} className="min-h-11 px-1 text-small text-bad underline-offset-4 hover:underline" onClick={() => router.delete(`${base}/shop/logo`, visit)}>{t('details/drop')}</button>}
            </div>
            <input ref={pick} type="file" accept="image/png,image/jpeg,image/webp" className="sr-only" tabIndex={-1} aria-hidden onChange={(event) => { const file = event.target.files?.[0]; if (file) send(file, false); event.target.value = ''; }} />
            {problem && <p role="alert" className="mt-2 text-small text-bad">{problem}</p>}
            {made && (
                <div className="mt-5">
                    <h3 className="font-semibold">{t('details/choose')}</h3>
                    <p className="text-small text-muted">{t('details/choose_hint')}</p>
                    <ul className="mt-3 grid grid-cols-2 gap-3 sm:grid-cols-3">
                        {made.map((one, i) => (
                            <li key={one.url}>
                                <button type="button" disabled={busy} aria-label={t('details/mark', { number: String(i + 1) })} onClick={() => send(one.file, one.alone)} className="grid h-28 w-full place-items-center rounded-box border border-line bg-[#fdfefd] p-4 hover:border-ink disabled:opacity-60">
                                    <img src={one.url} alt="" className="max-h-20 max-w-full object-contain" />
                                </button>
                            </li>
                        ))}
                    </ul>
                </div>
            )}
            {drawn && <DrawnSigns {...{ drawn, base, colour }} />}
            {logo && <div className="mt-5"><SwitchLine title={t('details/alone')} hint={t('details/alone_hint')} on={logo.alone} onChange={(alone) => router.post(`${base}/shop/logo/alone`, { alone }, visit)} /></div>}
        </section>
    );
}
