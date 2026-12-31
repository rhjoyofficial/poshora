import { Head, Link, router, useForm } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import { CodeBoxes, digits } from '@/kit/code';
import { Button, buttonClass, Field, Logo, Step } from '@/kit/parts';
import { useShared, useText, when } from '@/kit/shared';

type Props = {
    at: 'sign-in' | 'inside';
    sms: { phone: string; sent: boolean; long: boolean; wait: number } | null;
    lost: { until: string; over: boolean } | null;
};

/** The second proof: at the door, or again before something that matters. */
export default function Second({ at, sms, lost }: Props) {
    const t = useText();
    const { locale } = useShared();
    const form = useForm({ code: '' });
    const [paper, setPaper] = useState(false);
    const [sure, setSure] = useState(false);
    const [left, setLeft] = useState(sms?.wait ?? 0);
    const to = at === 'sign-in' ? '/sign-in/second' : '/prove';
    const length = sms?.long ? 10 : 6;
    const typed = !paper && !sms?.long;
    const title = t(sms ? 'second/sms_title' : 'second/title');

    useEffect(() => {
        setLeft(sms?.wait ?? 0);
        const until = Date.now() + (sms?.wait ?? 0) * 1000;
        const timer = setInterval(() => setLeft(Math.max(0, Math.ceil((until - Date.now()) / 1000))), 500);

        return () => clearInterval(timer);
    }, [sms?.wait]);

    const submit = () => form.post(to, { onError: () => form.setData('code', '') });
    const send = () => router.post('/prove/send', {}, { onError: (errors) => form.setError('code', errors.code ?? '') });
    const leave = at === 'sign-in'
        ? <Link href="/sign-in" className={buttonClass('plain')}>{t('change_number')}</Link>
        : <Link href="/shops" className={buttonClass('plain')}>{t('second/not_now')}</Link>;

    if (sms && !sms.sent) {
        return (
            <Step actions={<><Button type="button" onClick={send}>{t('second/sms_send')}</Button>{leave}</>}>
                <Head title={title} />
                <Logo />
                <h1 className="mt-6 text-h1 font-bold">{title}</h1>
                <p className="mt-1 text-muted">{t('second/sms_why', { phone: sms.phone })}</p>
                <p role="alert" className="mt-2 text-small text-bad">{form.errors.code}</p>
            </Step>
        );
    }

    return (
        <form noValidate onSubmit={(event) => { event.preventDefault(); submit(); }}>
            <Head title={title} />
            <Step actions={<>
                <Button busy={form.processing} disabled={paper ? form.data.code.trim() === '' : form.data.code.length < length}>{t(at === 'sign-in' ? 'code_go' : 'second/go')}</Button>
                {leave}
            </>}>
                <Logo />
                <h1 className="mt-6 text-h1 font-bold">{title}</h1>
                <p className="mb-4 text-small text-muted">{sms ? t('code_sent', { phone: sms.phone }) : t(paper ? 'second/paper_what' : 'second/what')}</p>

                {typed && <CodeBoxes value={form.data.code} onChange={(code) => form.setData('code', code)} wrong={!!form.errors.code} label={t('code_label')} notes="code-error" />}
                {paper && <Field key="paper" label={t('second/paper')} aria-describedby="code-error" autoFocus autoComplete="off" autoCapitalize="characters" spellCheck={false} maxLength={20} value={form.data.code} onChange={(event) => form.setData('code', event.target.value)} className="text-h3 font-semibold tracking-wider" />}
                {sms?.long && <Field label={t('code_long_label')} aria-describedby="code-error" autoFocus inputMode="numeric" autoComplete="one-time-code" maxLength={20} value={form.data.code} onChange={(event) => form.setData('code', digits(event.target.value).slice(0, 10))} className="text-h3 font-semibold tracking-wider" />}
                <p id="code-error" role="alert" className="mt-2 text-small text-bad">{form.errors.code}</p>

                {sms && <p className="mt-2 text-small text-muted">
                    {left > 0
                        ? t('code_wait', { time: `${Math.floor(left / 60)}:${String(left % 60).padStart(2, '0')}` })
                        : <button type="button" onClick={send} className="min-h-11 font-semibold text-ink underline underline-offset-4">{t('code_again')}</button>}
                </p>}

                {!sms && <button type="button" onClick={() => { setPaper(!paper); setSure(false); form.reset(); form.clearErrors(); }} className="min-h-11 text-small font-semibold underline underline-offset-4">{t(paper ? 'second/use_app' : 'second/use_paper')}</button>}

                {at === 'sign-in' && lost && (
                    <section className="mt-4 rounded-box bg-sunken p-4">
                        <h2 className="font-semibold">{t(lost.over ? 'second/over' : 'second/waits')}</h2>
                        <p className="mt-1 text-small">{t(lost.over ? 'second/over_what' : 'second/waits_what', { time: when(lost.until, locale) })}</p>
                        {lost.over && <Button type="button" look="plain" className="mt-3" onClick={() => router.post('/sign-in/second/without')}>{t('second/without')}</Button>}
                    </section>
                )}
                {at === 'sign-in' && paper && !lost && (sure
                    ? (
                        <section className="mt-3 rounded-box bg-sunken p-4">
                            <p>{t('second/lost_what')}</p>
                            <Button type="button" look="plain" className="mt-3" onClick={() => router.post('/sign-in/second/lost')}>{t('second/lost_yes')}</Button>
                        </section>
                    )
                    : <p><button type="button" onClick={() => setSure(true)} className="min-h-11 text-small underline underline-offset-4">{t('second/lost')}</button></p>)}
            </Step>
        </form>
    );
}
