import { router, useForm } from '@inertiajs/react';
import { useRef, useState } from 'react';
import { Ask } from '@/kit/ask';
import { keysOn, setKeys } from '@/kit/keys';
import { Button, Field, SwitchLine } from '@/kit/parts';
import { useShared, useText } from '@/kit/shared';
import { Shell, Stale } from '@/kit/shell';
import { count } from '@/kit/shop';
import type { Mark } from './kinds';

type Values = { seen: string; marks: Mark[]; ask_phone2: boolean };
type Tag = { id: number; name: string; used: number; shown: boolean };

/** What a shop switches on for its daily work. Everything starts switched off. */
export default function Daily({ values, all, tags, product_tags: productTags, menus }: { values: Values; all: Mark[]; tags: Tag[]; product_tags: Tag[]; menus: string[] }) {
    const { shop } = useShared();
    const t = useText();
    const here = `/s/${shop?.slug}/settings/daily`;
    const form = useForm<Values>(values);
    const { data } = form;
    const save = () => form.post(here, { preserveScroll: true, onSuccess: (page) => form.setData((page.props as unknown as { values: Values }).values) });

    return (
        <Shell title={t('daily/title')}>
            <div className="grid gap-10 lg:grid-cols-2 lg:gap-12">
                <form noValidate onSubmit={(event) => { event.preventDefault(); save(); }} className="grid content-start gap-5">
                    <div><h2 className="text-h3 font-semibold">{t('daily/marks')}</h2><p className="text-small text-muted">{t('daily/marks_lead')}</p></div>
                    {all.map((mark) => <SwitchLine key={mark} title={t(`order/mark/${mark}`)} hint={t(`order/mark_hint/${mark}`)} on={data.marks.includes(mark)} onChange={(on) => form.setData('marks', on ? [...data.marks, mark] : data.marks.filter((one) => one !== mark))} />)}
                    <h2 className="mt-2 text-h3 font-semibold">{t('daily/phones')}</h2>
                    <SwitchLine title={t('daily/ask_phone2')} hint={t('daily/ask_phone2_hint')} on={data.ask_phone2} onChange={(on) => form.setData('ask_phone2', on)} />
                    <div>
                        {form.errors.seen && <Stale text={form.errors.seen} reload={here} />}
                        <Button busy={form.processing}>{t('save')}</Button>
                    </div>
                </form>
                <div className="grid content-start gap-10">
                <section>
                    <h2 className="text-h3 font-semibold">{t('daily/tags')}</h2>
                    <p className="text-small text-muted">{t('daily/tags_lead')}</p>
                    {tags.length === 0 ? <p className="mt-3 border-t border-line py-4">{t('daily/tags_none')}</p> : <ul className="mt-3 border-t border-line">{tags.map((tag) => <TagLine key={tag.id} tag={tag} base={`/s/${shop?.slug}/settings/tags`} />)}</ul>}
                </section>
                <section>
                    <h2 className="text-h3 font-semibold">{t('daily/product_tags')}</h2>
                    <p className="text-small text-muted">{t('daily/product_tags_lead')}</p>
                    {productTags.length === 0 ? <p className="mt-3 border-t border-line py-4">{t('daily/tags_none')}</p> : <ul className="mt-3 border-t border-line">{productTags.map((tag) => <TagLine key={tag.id} tag={tag} goods base={`/s/${shop?.slug}/settings/tags`} />)}</ul>}
                </section>
                <Menu menus={menus} />
                <Shortcuts />
                </div>
            </div>
        </Shell>
    );
}

const names: Record<string, string> = { products: 'products', stock: 'stock', reviews: 'reviews/title', customers: 'customer/title', couriers: 'parcel/title', returns: 'returns/title', payouts: 'payouts/title', purchases: 'buying/title', accounts: 'profit/title', offers: 'offers', look: 'look', staff: 'staff' };

function Menu({ menus }: { menus: string[] }) {
    const { shop } = useShared();
    const t = useText();
    const form = useForm({ off: shop?.menus_off ?? [] });
    const { off } = form.data;

    return (
        <form onSubmit={(event) => { event.preventDefault(); form.post(`/s/${shop?.slug}/settings/menu`, { preserveScroll: true }); }}>
            <h2 className="text-h3 font-semibold">{t('daily/menu')}</h2>
            <p className="text-small text-muted">{t('daily/menu_lead')}</p>
            <fieldset className="mt-3 grid grid-cols-2 gap-x-5 border-t border-line pt-1">
                <legend className="sr-only">{t('daily/menu')}</legend>
                {menus.map((one) => (
                    <label key={one} className="flex min-h-11 cursor-pointer items-center gap-3">
                        <input type="checkbox" checked={!off.includes(one)} onChange={(event) => form.setData('off', event.target.checked ? off.filter((name) => name !== one) : [...off, one])} className="size-5 shrink-0 accent-ink" />{t(names[one] ?? one)}
                    </label>
                ))}
            </fieldset>
            <Button look="plain" busy={form.processing} className="mt-3">{t('save')}</Button>
        </form>
    );
}

function Shortcuts() {
    const t = useText();
    const [on, setOn] = useState(keysOn);

    return <SwitchLine title={t('daily/keys')} hint={t('daily/keys_hint')} on={on} onChange={(now) => { setKeys(now); setOn(now); }} />;
}

function TagLine({ tag, base, goods = false }: { tag: Tag; base: string; goods?: boolean }) {
    const t = useText();
    const change = useRef<HTMLDialogElement>(null);
    const drop = useRef<HTMLDialogElement>(null);
    const form = useForm({ name: tag.name });
    const show = useForm({ shown: tag.shown });
    const claim = (show.errors as Record<string, string | undefined>).name;
    const link = 'min-h-11 px-1 text-small font-semibold underline underline-offset-4';

    return (
        <li className="flex flex-wrap items-center justify-between gap-x-4 border-b border-line py-2">
            <span className="min-w-0 wrap-anywhere"><b className="font-semibold">{tag.name}</b> <span className="text-small text-muted">{t(goods ? 'daily/tag_used_products' : 'daily/tag_used', { count: count(tag.used) })}</span></span>
            <span className="flex gap-4">
                <button type="button" aria-label={`${t('daily/tag_change')}: ${tag.name}`} onClick={() => { form.setData('name', tag.name); form.clearErrors(); change.current?.showModal(); }} className={link}>{t('daily/tag_change')}</button>
                <button type="button" aria-label={`${t('daily/tag_remove')}: ${tag.name}`} onClick={() => drop.current?.showModal()} className={link}>{t('daily/tag_remove')}</button>
            </span>
            {goods && (
                <label className="flex min-h-11 w-full cursor-pointer items-center gap-3 text-small">
                    <input type="checkbox" checked={tag.shown} disabled={show.processing} aria-invalid={!!claim} onChange={(event) => { const shown = event.target.checked; show.transform(() => ({ shown })); show.patch(`${base}/${tag.id}`, { preserveScroll: true }); }} className="size-5 shrink-0 accent-ink" />{t('daily/tag_shown')}
                </label>
            )}
            {claim && <p role="alert" className="w-full pb-2 text-small text-bad">{claim}</p>}
            <Ask box={change} title={t('daily/tag_change')} go={t('save')} busy={form.processing} onGo={() => form.patch(`${base}/${tag.id}`, { preserveScroll: true, onSuccess: () => change.current?.close() })}>
                <Field label={t('daily/tag_name')} error={form.errors.name} maxLength={30} autoComplete="off" value={form.data.name} onChange={(event) => form.setData('name', event.target.value)} />
            </Ask>
            <Ask box={drop} title={t('daily/tag_sure', { name: tag.name })} go={t('daily/tag_remove')} danger onGo={() => router.delete(`${base}/${tag.id}`, { preserveScroll: true })}>
                <p className="text-muted">{t(goods ? 'daily/tag_sure_products' : 'daily/tag_sure_hint', { count: count(tag.used) })}</p>
            </Ask>
        </li>
    );
}
