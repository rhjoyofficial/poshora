import { useForm } from '@inertiajs/react';
import { useId } from 'react';
import { ToBin } from '@/kit/bin';
import { Promises } from '@/kit/claims';
import { Area, Button, Field, SwitchLine } from '@/kit/parts';
import { useFirstError, useShared, useText } from '@/kit/shared';
import { Editor } from '@/kit/shell';

type Page = { id: number; product_id: number; slug: string; headline: string; body: string; live: boolean; seen: string };

export default function LandingPage({ page, products, start, claims }: { page: Page | null; claims: string[]; products: { id: number; name: string }[]; start: string }) {
    const { shop } = useShared();
    const t = useText();
    const id = useId();
    const list = `/s/${shop?.slug}/offers`;
    const here = page ? `${list}/page/${page.id}` : `${list}/page`;
    const form = useForm({ product_id: page ? String(page.product_id) : '', headline: page?.headline ?? '', body: page?.body ?? '', slug: page?.slug ?? '', live: page?.live ?? true, seen: page?.seen ?? '' });
    useFirstError(form.errors);
    const { data, setData } = form;
    const errors = form.errors as Record<string, string | undefined>;
    const failed = Object.keys(errors).length > 0;

    return (
        <Editor
            title={page?.headline ?? t('landing_new')} back={list} problem={errors.seen ?? (failed ? t('fix_first') : undefined)} {...(errors.seen ? { reload: here } : {})}
            onSave={() => form.post(here, { preserveScroll: true })}
            actions={(
                <Button busy={form.processing} className="flex-1 lg:flex-none">{t('save')}</Button>
            )}
        >
            <Promises words={claims} />
            <div>
                <label htmlFor={id} className="mb-1.5 block text-small font-semibold">{t('col_product')}</label>
                <select id={id} aria-invalid={!!errors.product_id} aria-describedby={`${id}-note`} value={data.product_id} onChange={(event) => setData('product_id', event.target.value)} className={`min-h-12 w-full rounded-box border bg-surface px-3 outline-none focus:border-ink focus:ring-1 focus:ring-ink ${errors.product_id ? 'border-bad' : 'border-line'}`}>
                    <option value="">{t('landing_choose')}</option>
                    {products.map((product) => <option key={product.id} value={product.id}>{product.name}</option>)}
                </select>
                <p id={`${id}-note`} className={`mt-1.5 text-small ${errors.product_id ? 'text-bad' : 'text-muted'}`}>{errors.product_id ?? (products.length === 0 && t('landing_no_products'))}</p>
            </div>
            <Field label={t('landing_headline')} hint={t('landing_headline_hint')} error={errors.headline} maxLength={80} value={data.headline} onChange={(event) => setData('headline', event.target.value)} />
            <Area label={t('p_text')} hint={t('landing_text_hint')} error={errors.body} rows={5} maxLength={2000} className="min-h-32" value={data.body} onChange={(event) => setData('body', event.target.value)} />
            <div>
                <Field label={t('landing_slug')} hint={t('landing_slug_hint')} error={errors.slug} maxLength={60} autoComplete="off" autoCapitalize="none" autoCorrect="off" spellCheck={false} placeholder="eid" value={data.slug} onChange={(event) => setData('slug', event.target.value.toLowerCase().replace(/\s+/g, '-'))} />
                <p className="mt-1 text-small text-muted wrap-anywhere">{start}<b className="font-semibold text-ink">{data.slug}</b></p>
            </div>
            <SwitchLine title={t('landing_on')} on={data.live} onChange={(on) => setData('live', on)} />
            {page && <ToBin kind="pages" id={page.id} />}
        </Editor>
    );
}
