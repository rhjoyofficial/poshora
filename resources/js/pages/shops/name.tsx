import { Head, useForm } from '@inertiajs/react';
import { Button, Field, Logo, Step } from '@/kit/parts';
import { useText } from '@/kit/shared';

export default function Name({ name }: { name: string }) {
    const t = useText();
    const form = useForm({ name });

    return (
        <form noValidate onSubmit={(event) => { event.preventDefault(); form.post('/start'); }}>
            <Head title={t('name_title')} />
            <Step actions={<Button busy={form.processing}>{t('next')}</Button>}>
                <Logo />
                <h1 className="mt-6 mb-5 text-h1 font-bold">{t('name_title')}</h1>
                <Field
                    label={t('name_label')} hint={t('name_hint')} error={form.errors.name} name="name" autoFocus maxLength={80}
                    autoComplete="organization" value={form.data.name} onChange={(event) => form.setData('name', event.target.value)}
                />
            </Step>
        </form>
    );
}
