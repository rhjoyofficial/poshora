import { Head, Link } from '@inertiajs/react';
import { buttonClass, Logo, Step } from '@/kit/parts';
import { useText } from '@/kit/shared';

export default function Problem({ status }: { status: number | 'stranger' }) {
    const t = useText();

    return (
        <Step actions={<Link href="/shops" className={buttonClass('plain')}>{t('problem/back')}</Link>}>
            <Head title={t(`problem/${status}/0`)} />
            <Logo />
            <h1 className="mt-6 text-h1 font-bold">{t(`problem/${status}/0`)}</h1>
            <p className="mt-2 text-muted">{t(`problem/${status}/1`)}</p>
        </Step>
    );
}
