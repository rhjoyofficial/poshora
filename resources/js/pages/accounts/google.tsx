import { Head, router } from '@inertiajs/react';
import { useState } from 'react';
import { Button, Logo, Step } from '@/kit/parts';
import { useText } from '@/kit/shared';

export default function Google({ email }: { email: string | null }) {
    const t = useText();
    const [busy, setBusy] = useState(false);
    const answer = (yes: boolean) => router.post('/auth/google/join', { yes }, { onStart: () => setBusy(true), onFinish: () => setBusy(false) });

    return (
        <Step actions={<>
            <Button type="button" busy={busy} onClick={() => answer(true)}>{t('google_yes')}</Button>
            <Button type="button" look="plain" busy={busy} onClick={() => answer(false)}>{t('google_no')}</Button>
        </>}>
            <Head title={t('google_title')} />
            <Logo />
            <h1 className="mt-6 text-h1 font-bold">{t('google_title')}</h1>
            <p className="mt-2 break-words text-muted">{t('google_lead', { email: email ?? 'Google' })}</p>
        </Step>
    );
}
