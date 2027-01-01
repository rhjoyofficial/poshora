import { CaretDownIcon, PencilSimpleIcon, TrashIcon } from '@phosphor-icons/react';
import { type FormEvent, type ReactNode, useState } from 'react';
import { Area, Button, Field, SwitchLine } from '@/kit/parts';
import { useText } from '@/kit/shared';
import { PhotoPick, small } from './photo';
import { Sections } from './sections';
import type { Design, Named, OwnPage, Step } from './step';

const icon = 'grid size-11 shrink-0 place-items-center rounded-box hover:bg-sunken disabled:opacity-35';
/** Strong enough to read on a light page. Any other colour can be chosen beside them. */
const COLOURS = { indigo: '#25357f', leaf: '#1f6b3a', brick: '#a63a24', plum: '#7a2453', teal: '#0f6a70', rose: '#b3315f', amber: '#8f5600', ink: '#1c2226' };

type Props = { looks: string[]; design: Design; categories: Named[]; goods: Named[]; step: Step };

/** Everything the design can be, without writing a sentence. */
export function ByHand({ looks, design, categories, goods, step }: Props) {
    const t = useText();
    const wrong = (at: string) => step.problem?.at === at && <p role="alert" className="mt-2 text-small text-bad">{step.problem.text}</p>;

    return (
        <div className="border-t border-ink">
            <Part title={t('design/part/look')} now={t(`look_names/${design.look}`)} open>
                <div className="grid grid-cols-3 gap-3">
                    {looks.map((name) => (
                        <button key={name} type="button" aria-pressed={name === design.look} disabled={step.busy !== null} onClick={() => name !== design.look && step.take('look', { do: 'look', look: name })} className="group min-w-0 text-left disabled:cursor-wait">
                            <img src={`/samples/look-${name}.webp`} alt="" width={390} height={429} className="aspect-[390/429] w-full rounded-box border-2 border-line object-cover group-hover:border-muted group-aria-pressed:border-ink" />
                            <span className="mt-1.5 block text-small group-aria-pressed:font-semibold">{t(`look_names/${name}`)}</span>
                        </button>
                    ))}
                </div>
                {wrong('look')}
            </Part>
            <Part title={t('design/part/colour')} now={design.colour === null ? t('design/own_colour') : ''}>
                <Colours key={design.colour} design={design} step={step} />
                {wrong('colour')}
            </Part>
            <Part title={t('design/part/first')} now={design.headline}>
                <First key={`${design.headline}|${design.intro}|${design.photo}`} design={design} step={step} />
            </Part>
            <Part title={t('design/part/sections')} now={t('design/count', { count: design.sections.length })}>
                <Sections sections={design.sections} {...{ categories, goods, step }} />
            </Part>
            <Part title={t('design/part/pages')} now={design.pages.length > 0 ? t('design/count', { count: design.pages.length }) : ''}>
                <OwnPages pages={design.pages} step={step} />
            </Part>
        </div>
    );
}

/** One of them is open at a time, so the page stays short on a phone. */
export function Part({ title, now = '', open = false, children }: { title: string; now?: string; open?: boolean; children: ReactNode }) {
    return (
        <details name="design" open={open} className="group/part border-b border-line">
            <summary className="flex min-h-14 cursor-pointer list-none items-center gap-3 [&::-webkit-details-marker]:hidden">
                <h2 className="shrink-0 font-semibold">{title}</h2>
                <span className="min-w-0 flex-1 truncate text-right text-small text-muted group-open/part:invisible">{now}</span>
                <CaretDownIcon size={18} aria-hidden className="shrink-0 transition-transform group-open/part:rotate-180" />
            </summary>
            <div className="pt-1 pb-5">{children}</div>
        </details>
    );
}

function Colours({ design, step }: { design: Design; step: Step }) {
    const t = useText();
    const [own, setOwn] = useState(design.colour ?? '#25357f');
    const take = (colour: string | null) => step.take('colour', { do: 'colour', colour });

    return (
        <>
            <div className="flex flex-wrap gap-2">
                {Object.entries(COLOURS).map(([name, hex]) => (
                    <button key={name} type="button" aria-pressed={design.colour === hex} aria-label={t(`design/colours/${name}`)} title={t(`design/colours/${name}`)} disabled={step.busy !== null} onClick={() => take(hex)} style={{ background: hex }} className="size-11 rounded-box border-2 border-surface outline-1 outline-line aria-pressed:outline-2 aria-pressed:outline-ink" />
                ))}
            </div>
            <div className="mt-4 flex flex-wrap items-center gap-2.5">
                <label className="inline-flex min-h-11 cursor-pointer items-center gap-2.5 text-small font-semibold">
                    <input type="color" value={own} onChange={(event) => setOwn(event.target.value)} className="h-11 w-14 cursor-pointer rounded-box border border-line bg-surface p-1" />{t('design/other_colour')}
                </label>
                {own !== (design.colour ?? '#25357f') && <button type="button" disabled={step.busy !== null} onClick={() => take(own)} className={`${small} border-ink`}>{t('design/take')}</button>}
                {design.colour !== null && <button type="button" disabled={step.busy !== null} onClick={() => take(null)} className={`${small} ml-auto`}>{t('design/own_colour')}</button>}
            </div>
            {design.colour_used !== null && design.colour_used !== design.colour && (
                <p className="mt-3 flex items-center gap-2.5 text-small text-muted">
                    <span aria-hidden style={{ background: design.colour_used }} className="size-6 shrink-0 rounded-[4px]" />{t('design/darker')}
                </p>
            )}
        </>
    );
}

function First({ design, step }: { design: Design; step: Step }) {
    const t = useText();
    const [headline, setHeadline] = useState(design.headline);
    const [intro, setIntro] = useState(design.intro);
    const wrong = (at: string) => (step.problem?.at === at ? step.problem.text : undefined);

    return (
        <div className="grid gap-5">
            <form noValidate onSubmit={(event) => { event.preventDefault(); step.take('words', { do: 'words', headline, intro }, { spot: 'main' }); }} className="grid gap-4">
                <Field label={t('look_headline')} hint={t('look_headline_hint')} maxLength={80} value={headline} onChange={(event) => setHeadline(event.target.value)} />
                <Area label={t('look_intro')} hint={t('look_intro_hint')} error={wrong('words') ?? ''} rows={2} maxLength={200} value={intro} onChange={(event) => setIntro(event.target.value)} />
                <Button busy={step.busy === 'words'} disabled={step.busy !== null} className="justify-self-start">{t('design/take')}</Button>
            </form>
            <div>
                <span className="mb-1.5 block text-small font-semibold">{t('look_picture')}</span>
                <PhotoPick now={design.photo} file={null} onFile={(file) => step.take('photo', { do: 'photo' }, { file, spot: 'main' })} onPicture={({ id }) => step.take('photo', { do: 'photo' }, { picture: id, spot: 'main' })} onDrop={() => step.take('photo', { do: 'photo_off' }, { spot: 'main' })} />
                {wrong('photo') ? <p role="alert" className="mt-1.5 text-small text-bad">{wrong('photo')}</p> : <p className="mt-1.5 text-small text-muted">{t(step.busy === 'photo' ? 'photo_reading' : 'look_picture_hint')}</p>}
            </div>
        </div>
    );
}

function OwnPages({ pages, step }: { pages: OwnPage[]; step: Step }) {
    const t = useText();
    const [open, setOpen] = useState<string | null>(null);

    return (
        <>
            {pages.length === 0 && open === null && <p className="mb-3 text-small text-muted">{t('design/pages_hint')}</p>}
            {pages.length > 0 && (
                <ul className="border-t border-line">
                    {pages.map((page) => (
                        <li key={page.address} className="border-b border-line">
                            <div className="flex min-h-14 items-center">
                                <span className="min-w-0 flex-1 py-2"><b className="block truncate font-semibold">{page.title}</b><span className="block truncate text-small text-muted">/page/{page.address}</span></span>
                                <button type="button" aria-expanded={open === page.address} aria-label={`${t('design/change')}: ${page.title}`} title={t('design/change')} onClick={() => setOpen(open === page.address ? null : page.address)} className={icon}><PencilSimpleIcon size={18} aria-hidden /></button>
                                <button type="button" disabled={step.busy !== null} aria-label={`${t('design/take_out')}: ${page.title}`} title={t('design/take_out')} onClick={() => step.take(`page-${page.address}`, { do: 'page_drop', page: page.address })} className={`${icon} text-bad`}><TrashIcon size={18} aria-hidden /></button>
                            </div>
                            {step.problem?.at === `page-${page.address}` && open !== page.address && <p role="alert" className="pb-3 text-small text-bad">{step.problem.text}</p>}
                            {open === page.address && <PageForm page={page} step={step} onDone={() => setOpen(null)} />}
                        </li>
                    ))}
                </ul>
            )}
            {open === 'new'
                ? <div className="pt-3"><PageForm page={null} step={step} onDone={() => setOpen(null)} /></div>
                : pages.length < 10 && <button type="button" onClick={() => setOpen('new')} className={`${small} mt-3`}>{t('design/page_add')}</button>}
        </>
    );
}

function PageForm({ page, step, onDone }: { page: OwnPage | null; step: Step; onDone: () => void }) {
    const t = useText();
    const [title, setTitle] = useState(page?.title ?? '');
    const [text, setText] = useState(page?.text ?? '');
    const [foot, setFoot] = useState(page?.foot ?? true);
    const at = `page-${page?.address ?? 'new'}`;
    const save = (event: FormEvent) => {
        event.preventDefault();
        step.take(at, { ...(page ? { do: 'page_change', page: page.address } : { do: 'page_add' }), title, text, foot }, { page: page?.address ?? null, done: onDone });
    };

    return (
        <form noValidate onSubmit={save} className="grid gap-4 pb-4">
            <Field label={t('design/title')} hint={page ? '' : t('design/page_title_hint')} maxLength={80} value={title} onChange={(event) => setTitle(event.target.value)} />
            <Area label={t('design/text')} rows={8} maxLength={5000} value={text} onChange={(event) => setText(event.target.value)} />
            <SwitchLine title={t('design/foot')} hint={t('design/foot_hint')} on={foot} onChange={setFoot} />
            {step.problem?.at === at && <p role="alert" className="text-small text-bad">{step.problem.text}</p>}
            <div className="flex gap-2.5">
                <Button busy={step.busy === at} disabled={step.busy !== null}>{t(page ? 'design/take' : 'design/put_in')}</Button>
                <Button type="button" look="plain" className="border-line!" onClick={onDone}>{t('cancel')}</Button>
            </div>
        </form>
    );
}
