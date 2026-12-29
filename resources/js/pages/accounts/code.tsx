import { Head, Link, router, useForm } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import { Button, buttonClass, Field, Logo, Step } from '@/kit/parts';
import { useText } from '@/kit/shared';

export default function Code({ phone, wait, long }: { phone: string; wait: number; long: boolean }) {
    const LENGTH = long ? 10 : 6;
    const t = useText();
    const form = useForm({ code: '' });
    const [left, setLeft] = useState(wait);
    const [resendError, setResendError] = useState<string>();

    useEffect(() => {
        setLeft(wait);
        const until = Date.now() + wait * 1000;
        const timer = setInterval(() => setLeft(Math.max(0, Math.ceil((until - Date.now()) / 1000))), 500);

        return () => clearInterval(timer);
    }, [wait]);

    const submit = () => form.post('/sign-in/code', { onError: () => form.setData('code', '') });
    const again = () => router.post('/sign-in', { phone }, { onError: (errors) => setResendError(errors.phone), onSuccess: () => setResendError(undefined) });
    const type = (text: string) => form.setData('code', text
        .replace(/[০-৯]/g, (digit) => String(digit.charCodeAt(0) - 0x09e6))
        .replace(/\D/g, '').slice(0, LENGTH));
    const active = Math.min(form.data.code.length, LENGTH - 1);

    return (
        <form noValidate onSubmit={(event) => { event.preventDefault(); submit(); }}>
            <Head title={t('code_title')} />
            <Step actions={<>
                <Button busy={form.processing} disabled={form.data.code.length < LENGTH}>{t('code_go')}</Button>
                <Link href="/sign-in" className={buttonClass('plain')}>{t('change_number')}</Link>
            </>}>
                <Logo />
                <h1 className="mt-6 text-h1 font-bold">{t('code_title')}</h1>
                <p className="mb-4 text-small text-muted">{t('code_sent', { phone })}</p>

                {long && (
                    <>
                        <p className="mb-4">{t('code_long_why')}</p>
                        <Field label={t('code_long_label')} aria-describedby="code-error" autoFocus inputMode="numeric" autoComplete="one-time-code" maxLength={20} value={form.data.code} onChange={(event) => type(event.target.value)} className="text-h3 font-semibold tracking-wider" />
                    </>
                )}

                {/* One real input lies over six drawn boxes, so paste and the phone's own code filling keep working. */}
                {!long && <div className="relative">
                    <input
                        aria-label={t('code_label')} aria-invalid={!!form.errors.code} aria-describedby="code-error"
                        autoFocus inputMode="numeric" autoComplete="one-time-code" maxLength={12}
                        value={form.data.code}
                        onChange={(event) => type(event.target.value)}
                        className="peer absolute inset-0 z-1 w-full opacity-0"
                    />
                    <div aria-hidden className="group grid grid-cols-6 gap-2">
                        {Array.from({ length: LENGTH }, (_, index) => (
                            <span key={index} className={`grid h-15 place-items-center rounded-box border bg-surface text-[1.625rem] font-semibold ${form.errors.code ? 'border-bad' : index === active ? 'border-ink ring-1 ring-ink' : 'border-line'}`}>
                                {form.data.code[index]}
                            </span>
                        ))}
                    </div>
                </div>}

                <p id="code-error" role="alert" className="mt-2 text-small text-bad">{form.errors.code ?? resendError}</p>
                <p className="mt-2 text-small text-muted">
                    {left > 0
                        ? t('code_wait', { time: `${Math.floor(left / 60)}:${String(left % 60).padStart(2, '0')}` })
                        : <button type="button" onClick={again} className="min-h-11 font-semibold text-ink underline underline-offset-4">{t('code_again')}</button>}
                </p>
            </Step>
        </form>
    );
}
