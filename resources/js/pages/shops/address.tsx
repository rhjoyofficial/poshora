import { Head, useForm } from '@inertiajs/react';
import { useState } from 'react';
import { Button, Field, Logo, Step } from '@/kit/parts';
import { useText } from '@/kit/shared';

export default function Address({ name, domain, addresses }: { name: string; domain: string; addresses: string[] }) {
    const t = useText();
    const [own, setOwn] = useState(false);
    const form = useForm({ slug: addresses[0] ?? '' });

    const row = 'flex min-h-14 cursor-pointer items-center gap-3 border-b border-line py-2 has-focus-visible:outline-2 has-focus-visible:outline-ink';

    return (
        <form noValidate onSubmit={(event) => { event.preventDefault(); form.post('/start/address'); }}>
            <Head title={t('address_title')} />
            <Step actions={<Button busy={form.processing}>{t('address_go')}</Button>}>
                <Logo />
                <h1 className="mt-6 text-h1 font-bold">{t('address_title')}</h1>
                <p className="mb-3 text-muted">{t('address_lead', { name })}</p>
                <fieldset>
                    <legend className="sr-only">{t('address_title')}</legend>
                    {addresses.map((slug) => (
                        <label key={slug} className={row}>
                            <input type="radio" name="slug" className="size-5 accent-good" checked={!own && form.data.slug === slug} onChange={() => { setOwn(false); form.setData('slug', slug); }} />
                            <span className="min-w-0 break-all"><b className="font-semibold">{slug}</b><span className="text-muted">.{domain}</span></span>
                        </label>
                    ))}
                    <label className={row}>
                        <input type="radio" name="slug" className="size-5 accent-good" checked={own} onChange={() => { setOwn(true); form.setData('slug', ''); }} />
                        {t('address_own')}
                    </label>
                </fieldset>
                {own && (
                    <div className="mt-4">
                        <Field
                            label={t('address_own_label')} after={`.${domain}`} error={form.errors.slug} autoFocus maxLength={40}
                            autoCapitalize="none" autoCorrect="off" spellCheck={false}
                            value={form.data.slug} onChange={(event) => form.setData('slug', event.target.value.toLowerCase())}
                        />
                    </div>
                )}
                {!own && form.errors.slug && <p role="alert" className="mt-2 text-small text-bad">{form.errors.slug}</p>}
            </Step>
        </form>
    );
}
