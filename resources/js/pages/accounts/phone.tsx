import { Head, Link, useForm } from '@inertiajs/react';
import { Button, buttonClass, Field, Step } from '@/kit/parts';
import { LanguageSwitch, Note } from '@/kit/shell';
import { useText } from '@/kit/shared';

export default function Phone({ google, googleEmail, phone }: { google: boolean; googleEmail: string | null; phone: string }) {
    const t = useText();
    const form = useForm({ phone });
    const title = t(googleEmail ? 'phone_title_google' : 'phone_title');

    return (
        <form noValidate onSubmit={(event) => { event.preventDefault(); form.post('/sign-in'); }}>
            <Head title={title} />
            <Step
                photo={<img src="/images/parcels.webp" alt="" width={1264} height={848} className="h-[36vh] max-h-80 w-full object-cover lg:sticky lg:top-0 lg:h-dvh lg:max-h-none" />}
                actions={<>
                    <Button busy={form.processing}>{t('send_code')}</Button>
                    {google && !googleEmail && <a href="/auth/google" className={buttonClass('plain')}>{t('google')}</a>}
                </>}
            >
                <h1 className="mb-4 text-h1 font-bold">{title}</h1>
                {googleEmail && (
                    <p className="mb-3 flex flex-wrap items-center gap-x-3 text-small text-muted">
                        <span className="break-all">{t('google_open', { email: googleEmail })}</span>
                        <Link href="/auth/google/forget" method="post" as="button" className="min-h-11 font-semibold text-ink underline underline-offset-4">{t('google_not_me')}</Link>
                    </p>
                )}
                <Field
                    label={t('phone_label')} hint={t('phone_hint')} error={form.errors.phone}
                    name="phone" type="tel" inputMode="tel" autoComplete="tel-national" placeholder="01XXX-XXXXXX"
                    value={form.data.phone} onChange={(event) => form.setData('phone', event.target.value)}
                />
                <p className="mt-3 text-small text-muted">{t('phone_private')}</p>
                <div className="mt-4 -ml-2"><LanguageSwitch /></div>
            </Step>
            <Note />
        </form>
    );
}
