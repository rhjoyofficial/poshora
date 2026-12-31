import { Link, useForm } from '@inertiajs/react';
import { LockSimpleIcon } from '@phosphor-icons/react';
import { Button, buttonClass, Field } from '@/kit/parts';
import { useFirstError, useShared, useText } from '@/kit/shared';
import { Shell } from '@/kit/shell';

const hidden = ['password', 'app_secret'];

/** Typed once, right after the person proved who they are. Kept only if bKash says yes to them. */
export default function Keys({ asks }: { asks: string[] }) {
    const { shop } = useShared();
    const t = useText();
    const base = `/s/${shop?.slug}/pay`;
    const form = useForm<{ keys: Record<string, string> }>({ keys: Object.fromEntries(asks.map((ask) => [ask, ''])) });
    const errors = form.errors as Record<string, string | undefined>;
    useFirstError(form.errors);

    return (
        <Shell title={t('pay/keys_title')}>
            <form noValidate autoComplete="off" onSubmit={(event) => { event.preventDefault(); form.post(`${base}/keys`, { preserveScroll: true }); }} className="grid max-w-xl gap-4">
                <p className="text-muted">{t('pay/keys_lead')} {t('pay/busy')}</p>
                {asks.map((ask) => (
                    <Field key={ask} label={t(`pay/field/${ask}`)} type={hidden.includes(ask) ? 'password' : 'text'} autoComplete={hidden.includes(ask) ? 'new-password' : 'off'} autoCapitalize="none" spellCheck={false} maxLength={500}
                        error={errors[`keys.${ask}`]} value={form.data.keys[ask] ?? ''} onChange={(event) => form.setData('keys', { ...form.data.keys, [ask]: event.target.value })} />
                ))}
                <p className="flex items-start gap-2 text-small text-muted"><LockSimpleIcon size={18} className="mt-0.5 shrink-0" aria-hidden />{t('pay/locked')}</p>
                <div className="flex flex-wrap items-center gap-3">
                    <Button busy={form.processing}>{t('pay/check')}</Button>
                    <Link href={base} className={buttonClass('plain')}>{t('order/not_now')}</Link>
                    {form.processing && <span role="status" className="text-small text-muted">{t('pay/checking')}</span>}
                </div>
            </form>
        </Shell>
    );
}
