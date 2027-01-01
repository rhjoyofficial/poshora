import { Link } from '@inertiajs/react';
import { ArrowDownIcon, ArrowUpIcon, PencilSimpleIcon, TrashIcon } from '@phosphor-icons/react';
import { type FormEvent, useState } from 'react';
import { Area, Button, Field, Pick } from '@/kit/parts';
import { useShared, useText } from '@/kit/shared';
import { Listing, typed } from './listing';
import { type Kept, PhotoPick, small } from './photo';
import type { Goods, Kind, Named, Section, Step } from './step';

const icon = 'grid size-11 shrink-0 place-items-center rounded-box hover:bg-sunken disabled:opacity-35';
/** What can be put in by hand. A tool is asked for in the chat. */
const KINDS: Kind[] = ['goods', 'text', 'picture', 'notice', 'list', 'form', 'posts'];
/** What a form can ask for, next to name and number. */
const ASK = ['date', 'time', 'people', 'message'];
const LONG = { title: 80, text: 600, picture: 200, notice: 120, form: 300 };
/** As many products as one section may show. */
const MOST = 12;

type Props = { sections: Section[]; categories: Named[]; goods: Named[]; step: Step };

export function Sections({ sections, categories, goods, step }: Props) {
    const t = useText();
    const [open, setOpen] = useState<string | null>(null);
    const name = (section: Section) => (section.kind === 'main' ? '' : section.title || section.text || '').split('\n')[0] || t(`design/kind/${section.kind}`);

    return (
        <>
            <ol className="border-t border-line">
                {sections.map((section, at) => {
                    const place = `section-${section.id}`;
                    const move = (before: string) => step.take(place, { do: 'section_move', section: section.id, before }, { spot: section.id });

                    return (
                        <li key={section.id} className="border-b border-line">
                            <div className="flex min-h-14 items-center">
                                <span className="min-w-0 flex-1 py-2">
                                    <b className="block truncate font-semibold">{name(section)}</b>
                                    {section.kind !== 'main' && name(section) !== t(`design/kind/${section.kind}`) && <span className="block text-small text-muted">{t(`design/kind/${section.kind}`)}</span>}
                                </span>
                                <button type="button" disabled={at === 0 || step.busy !== null} aria-label={`${t('design/up')}: ${name(section)}`} title={t('design/up')} onClick={() => move(sections[at - 1]?.id ?? '')} className={icon}><ArrowUpIcon size={18} aria-hidden /></button>
                                <button type="button" disabled={at === sections.length - 1 || step.busy !== null} aria-label={`${t('design/down')}: ${name(section)}`} title={t('design/down')} onClick={() => move(sections[at + 2]?.id ?? 'end')} className={icon}><ArrowDownIcon size={18} aria-hidden /></button>
                                <button type="button" aria-expanded={open === section.id} aria-label={`${t('design/change')}: ${name(section)}`} title={t('design/change')} onClick={() => setOpen(open === section.id ? null : section.id)} className={icon}><PencilSimpleIcon size={18} aria-hidden /></button>
                                {section.kind !== 'main' && <button type="button" disabled={step.busy !== null} aria-label={`${t('design/take_out')}: ${name(section)}`} title={t('design/take_out')} onClick={() => step.take(place, { do: 'section_drop', section: section.id })} className={`${icon} text-bad`}><TrashIcon size={18} aria-hidden /></button>}
                            </div>
                            {step.problem?.at === place && <p role="alert" className="pb-3 text-small text-bad">{step.problem.text}</p>}
                            {open === section.id && <SectionForm section={section} {...{ categories, goods, step }} place={`form-${section.id}`} onDone={() => setOpen(null)} />}
                        </li>
                    );
                })}
            </ol>
            {open?.startsWith('new-') && (
                <div className="border-b border-line pt-3">
                    <SectionForm key={open} section={{ id: '', kind: open.slice(4) as Kind }} {...{ categories, goods, step }} place={open} onDone={() => setOpen(null)} />
                </div>
            )}
            {!open?.startsWith('new-') && sections.length < 12 && (
                <fieldset className="mt-4">
                    <legend className="mb-2 text-small font-semibold">{t('design/add')}</legend>
                    <div className="flex flex-wrap gap-2">
                        {KINDS.filter((kind) => !['form', 'posts'].includes(kind) || !sections.some((one) => one.kind === kind)).map((kind) => <button key={kind} type="button" onClick={() => setOpen(`new-${kind}`)} className={small}>{t(`design/kind/${kind}`)}</button>)}
                    </div>
                </fieldset>
            )}
        </>
    );
}

type FormProps = { section: Section; categories: Named[]; goods: Named[]; step: Step; place: string; onDone: () => void };

function SectionForm({ section, categories, goods, step, place, onDone }: FormProps) {
    const t = useText();
    const { shop } = useShared();
    const { kind } = section;
    const isNew = section.id === '';
    const [title, setTitle] = useState(section.title ?? '');
    const [text, setText] = useState(section.text ?? '');
    const [file, setFile] = useState<File | null>(null);
    const [kept, setKept] = useState<Kept | null>(null);
    const [shown, setShown] = useState<Goods>(section.goods ?? { which: 'newest', category: null, products: [], many: 6 });
    const [groups, setGroups] = useState(() => typed(section.groups));
    const [ask, setAsk] = useState(section.ask ?? ['date', 'time']);
    const hasTitle = ['goods', 'text', 'tool', 'list', 'form', 'posts'].includes(kind);
    const hasText = ['text', 'picture', 'notice', 'form'].includes(kind);
    const hasGoods = kind === 'main' || kind === 'goods';
    const room = LONG[kind as keyof typeof LONG] ?? LONG.text;

    const save = (event: FormEvent) => {
        event.preventDefault();
        step.take(place, {
            ...(isNew ? { do: 'section_add', kind } : { do: 'section_change', section: section.id }),
            ...(hasTitle ? { title } : {}),
            ...(hasGoods ? shown : {}), ...(hasText ? { text } : {}), ...(kind === 'list' ? { groups } : {}), ...(kind === 'form' ? { ask } : {}),
        }, { file, picture: kept?.id ?? null, spot: section.id || 'end', done: onDone });
    };

    return (
        <form noValidate onSubmit={save} className="grid gap-4 pb-4">
            {hasTitle && <Field label={t('design/title')} value={title} maxLength={LONG.title} onChange={(event) => setTitle(event.target.value)} />}
            {hasGoods && <GoodsPick {...{ shown, setShown, categories, goods }} name={place} />}
            {kind === 'picture' && <PhotoPick now={kept?.url ?? section.photo ?? null} file={file} onFile={(one) => { setFile(one); setKept(null); }} onPicture={(one) => { setKept(one); setFile(null); }} />}
            {kind === 'tool' && <p className="text-small text-muted">{t('design/tool_hint')}</p>}
            {kind === 'posts' && <p className="text-small text-muted">{t('design/posts_hint')} <Link href={`/s/${shop?.slug}/news`} className="inline-flex min-h-11 items-center font-semibold text-ink underline underline-offset-4">{t('design/posts_open')}</Link></p>}
            {kind === 'list' && <Listing groups={groups} onChange={setGroups} />}
            {hasText && <Area label={t(kind === 'picture' ? 'design/under_photo' : kind === 'notice' ? 'design/notice' : 'design/text')} rows={kind === 'text' ? 4 : 2} {...(kind === 'form' ? { hint: t('design/form/hint') } : {})} maxLength={room} value={text} onChange={(event) => setText(event.target.value)} />}
            {kind === 'form' && (
                <fieldset>
                    <legend className="mb-1 text-small font-semibold">{t('design/form/ask')}</legend>
                    {ASK.map((one) => <label key={one} className="flex min-h-11 cursor-pointer items-center gap-3"><input type="checkbox" checked={ask.includes(one)} onChange={() => setAsk(ask.includes(one) ? ask.filter((other) => other !== one) : [...ask, one])} className="size-4.5 shrink-0 accent-ink" />{t(`design/form/${one}`)}</label>)}
                </fieldset>
            )}
            {step.problem?.at === place && <p role="alert" className="text-small text-bad">{step.problem.text}</p>}
            <div className="flex gap-2.5">
                <Button busy={step.busy === place} disabled={step.busy !== null}>{t(isNew ? 'design/put_in' : 'design/take')}</Button>
                <Button type="button" look="plain" className="border-line!" onClick={onDone}>{t('cancel')}</Button>
            </div>
        </form>
    );
}

function GoodsPick({ shown, setShown, categories, goods, name }: { shown: Goods; setShown: (goods: Goods) => void; categories: Named[]; goods: Named[]; name: string }) {
    const t = useText();
    const [words, setWords] = useState('');
    const which = (choice: string) => {
        if (choice === 'newest') setShown({ ...shown, which: 'newest', category: null, products: [] });
        else if (choice === 'chosen') setShown({ ...shown, which: 'chosen', category: null });
        else setShown({ ...shown, which: 'category', category: Number(choice), products: [] });
    };
    const has = (id: number) => shown.products.includes(id);
    const found = goods.filter((one) => one.name.toLowerCase().includes(words.trim().toLowerCase()));
    // What was chosen stands on top, in the order buyers will see it.
    const list = [...shown.products.map((id) => goods.find((one) => one.id === id)).filter((one) => one !== undefined), ...found.filter((one) => !has(one.id))].slice(0, 60);

    return (
        <>
            <Pick label={t('design/which')} value={shown.which === 'category' ? String(shown.category) : shown.which} onChange={(event) => which(event.target.value)}>
                <option value="newest">{t('design/newest')}</option>
                <option value="chosen">{t('design/chosen')}</option>
                {categories.length > 0 && <optgroup label={t('design/of_kind')}>{categories.map((one) => <option key={one.id} value={one.id}>{one.name}</option>)}</optgroup>}
            </Pick>
            {shown.which === 'chosen'
                ? (
                    <fieldset className="min-w-0">
                        <legend className="mb-1.5 text-small font-semibold">{t('design/pick', { count: shown.products.length, most: MOST })}</legend>
                        <input type="search" value={words} onChange={(event) => setWords(event.target.value)} aria-label={t('design/find')} placeholder={t('design/find')} className="min-h-11 w-full rounded-box border border-line bg-surface px-3.5 outline-none focus:border-ink focus:ring-1 focus:ring-ink" />
                        <ul className="mt-2 max-h-64 overflow-y-auto border-y border-line">
                            {list.map((one) => (
                                <li key={one.id}>
                                    <label className="flex min-h-11 cursor-pointer items-center gap-3 px-1 hover:bg-sunken">
                                        <input type="checkbox" name={`${name}-goods`} checked={has(one.id)} disabled={!has(one.id) && shown.products.length >= MOST} onChange={() => setShown({ ...shown, products: has(one.id) ? shown.products.filter((id) => id !== one.id) : [...shown.products, one.id] })} className="size-4.5 shrink-0 accent-ink" />
                                        <span className="min-w-0 truncate">{one.name}</span>
                                    </label>
                                </li>
                            ))}
                            {list.length === 0 && <li className="py-3 text-small text-muted">{t('design/none_found')}</li>}
                        </ul>
                    </fieldset>
                )
                : (
                    <Pick label={t('design/many')} value={shown.many} onChange={(event) => setShown({ ...shown, many: Number(event.target.value) })}>
                        {Array.from({ length: MOST - 1 }, (_, n) => n + 2).map((n) => <option key={n} value={n}>{n}</option>)}
                    </Pick>
                )}
        </>
    );
}
