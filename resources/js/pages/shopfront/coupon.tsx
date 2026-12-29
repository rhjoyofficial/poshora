import { useForm } from '@inertiajs/react';
import { Button, Field, SwitchLine } from '@/kit/parts';
import { useFirstError, useShared, useText } from '@/kit/shared';
import { Editor } from '@/kit/shell';
import { count } from '@/kit/shop';

type Coupon = { id: number; code: string; kind: 'taka' | 'percent'; value: string; least_total: string; use_limit: string; used: number; first_day: string; last_day: string; active: boolean; seen: string };

export default function CouponPage({ coupon }: { coupon: Coupon | null }) {
    const { shop } = useShared();
    const t = useText();
    const list = `/s/${shop?.slug}/offers`;
    const here = coupon ? `${list}/coupon/${coupon.id}` : `${list}/coupon`;
    const form = useForm({
        code: coupon?.code ?? '', kind: coupon?.kind ?? 'taka', value: coupon?.value ?? '', least_total: coupon?.least_total ?? '', use_limit: coupon?.use_limit ?? '',
        first_day: coupon?.first_day ?? '', last_day: coupon?.last_day ?? '', active: coupon?.active ?? true, seen: coupon?.seen ?? '',
    });
    useFirstError(form.errors);
    const { data, setData } = form;
    const errors = form.errors as Record<string, string | undefined>;
    const failed = Object.keys(errors).length > 0;

    return (
        <Editor
            title={coupon?.code ?? t('coupon_new')} back={list} problem={errors.seen ?? (failed ? t('fix_first') : undefined)} {...(errors.seen ? { reload: here } : {})}
            onSave={() => form.post(here, { preserveScroll: true })} actions={<Button busy={form.processing} className="flex-1 lg:flex-none">{t('save')}</Button>}
        >
            <Field label={t('coupon_code')} hint={t('coupon_code_hint')} error={errors.code} maxLength={30} autoComplete="off" autoCapitalize="characters" spellCheck={false} className="uppercase" value={data.code} onChange={(event) => setData('code', event.target.value)} />
            <div className="grid items-start gap-5 sm:grid-cols-2 sm:gap-3">
                <fieldset>
                    <legend className="mb-1.5 text-small font-semibold">{t('coupon_kind')}</legend>
                    <div className="grid grid-cols-2 gap-2">
                        {(['taka', 'percent'] as const).map((kind) => (
                            <label key={kind} className="flex min-h-12 cursor-pointer items-center justify-center rounded-box border border-line bg-surface px-3 font-semibold has-checked:border-ink has-checked:bg-ink has-checked:text-bg has-focus-visible:outline-2 has-focus-visible:outline-offset-2 has-focus-visible:outline-ink">
                                <input type="radio" name="kind" value={kind} checked={data.kind === kind} onChange={() => setData('kind', kind)} className="sr-only" />{t(`coupon_${kind}`)}
                            </label>
                        ))}
                    </div>
                </fieldset>
                <Field label={t('coupon_value')} error={errors.value} after={t(data.kind === 'percent' ? 'percent_mark' : 'taka')} inputMode="decimal" maxLength={20} autoComplete="off" className="tabular-nums" value={data.value} onChange={(event) => setData('value', event.target.value)} />
            </div>
            <div className="grid items-start gap-5 sm:grid-cols-2 sm:gap-3">
                <Field label={t('coupon_least')} hint={t('coupon_least_hint')} error={errors.least_total} after={t('taka')} inputMode="decimal" maxLength={20} autoComplete="off" className="tabular-nums" value={data.least_total} onChange={(event) => setData('least_total', event.target.value)} />
                <Field label={t('coupon_limit')} hint={coupon && coupon.used > 0 ? t('coupon_used', { count: count(coupon.used) }) : t('coupon_limit_hint')} error={errors.use_limit} inputMode="numeric" maxLength={12} autoComplete="off" className="tabular-nums" value={data.use_limit} onChange={(event) => setData('use_limit', event.target.value)} />
            </div>
            <div className="grid items-start gap-5 sm:grid-cols-2 sm:gap-3">
                <Field type="date" label={t('coupon_first')} error={errors.first_day} value={data.first_day} onChange={(event) => setData('first_day', event.target.value)} />
                <Field type="date" label={t('coupon_last')} hint={t('coupon_last_hint')} error={errors.last_day} value={data.last_day} onChange={(event) => setData('last_day', event.target.value)} />
            </div>
            <SwitchLine title={t('coupon_on')} on={data.active} onChange={(on) => setData('active', on)} />
        </Editor>
    );
}
