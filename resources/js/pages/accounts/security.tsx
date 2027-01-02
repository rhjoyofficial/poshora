import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { encode } from 'uqr';
import { CodeBoxes } from '@/kit/code';
import { Button, buttonClass, Copy, Logo, Step } from '@/kit/parts';
import { useText } from '@/kit/shared';
import { Losing } from '@/kit/losing';
import { Note } from '@/kit/shell';

type Props = { on: boolean; left: number; way: { secret: string; link: string } | null; onward: string };

/** Drawn here, so the key goes to no other site. White on every screen: a camera needs that. */
function Square({ link, label }: { link: string; label: string }) {
    const { data, size } = encode(link, { border: 3 });
    const path = data.flatMap((row, y) => row.map((dark, x) => (dark ? `M${x} ${y}h1v1h-1z` : ''))).join('');

    return <svg role="img" aria-label={label} viewBox={`0 0 ${size} ${size}`} shapeRendering="crispEdges" className="w-52 max-w-full rounded-box border border-line bg-white"><path d={path} fill="#111" /></svg>;
}

export default function Security({ on, left, way: key, onward }: Props) {
    const said = usePage().flash.recovery_codes;
    const codes = Array.isArray(said) ? (said as string[]) : null;
    const t = useText();
    const form = useForm({ code: '' });
    const post = (what: string) => router.post(`/me/security/${what}`, {}, { preserveScroll: true });
    const away = <Link href={onward} className={buttonClass(on ? 'main' : 'plain')}>{t(on ? 'second/onward' : 'second/not_now')}</Link>;
    const title = t(codes ? 'second/codes_title' : key ? 'second/scan_title' : 'second/page');

    if (codes) {
        return (
            <Step actions={<Link href={onward} className={buttonClass()}>{t('second/codes_kept')}</Link>}>
                <Head title={title} />
                <Logo />
                <h1 className="mt-6 text-h1 font-bold">{title}</h1>
                <p className="mt-1 text-muted">{t('second/codes_what')}</p>
                <ul className="mt-4 grid grid-cols-2 gap-x-6 rounded-box border border-line bg-surface px-4 py-2 text-h3 font-semibold tracking-wide tabular-nums">
                    {codes.map((code) => <li key={code} className="py-1.5 whitespace-nowrap">{code}</li>)}
                </ul>
                <Copy text={codes.join('\n')} label={t('second/codes_title')} />
            </Step>
        );
    }

    if (key) {
        return (
            <form noValidate onSubmit={(event) => { event.preventDefault(); form.post('/me/security/on', { onError: () => form.setData('code', '') }); }}>
                <Head title={title} />
                <Step actions={<><Button busy={form.processing} disabled={form.data.code.length < 6}>{t('second/turn_on')}</Button>{away}</>}>
                    <Logo />
                    <h1 className="mt-6 text-h1 font-bold">{title}</h1>
                    <p className="mt-1 mb-4 text-muted">{t('second/scan_what')}</p>
                    <Square link={key.link} label={t('second/square')} />
                    <p className="mt-3 text-small text-muted">{t('second/same_phone')}</p>
                    <p className="flex flex-wrap items-center gap-x-2">
                        <a href={key.link} className="inline-flex min-h-11 items-center font-semibold underline underline-offset-4 lg:hidden">{t('second/open_app')}</a>
                        <code className="text-small wrap-anywhere">{key.secret.match(/.{1,4}/g)?.join(' ')}</code>
                        <Copy text={key.secret} label={t('second/key')} />
                    </p>
                    <h2 className="mt-5 mb-2 font-semibold">{t('second/then_code')}</h2>
                    <CodeBoxes value={form.data.code} onChange={(code) => form.setData('code', code)} wrong={!!form.errors.code} label={t('code_label')} notes="code-error" />
                    <p id="code-error" role="alert" className="mt-2 text-small text-bad">{form.errors.code}</p>
                </Step>
                <Note />
            </form>
        );
    }

    return (
        <Step actions={on ? away : <><Button type="button" onClick={() => post('begin')}>{t('second/begin')}</Button>{away}</>}>
            <Head title={title} />
            <Logo />
            <h1 className="mt-6 mb-3 text-h1 font-bold">{title}</h1>
            <Losing />
            <section className="border-t border-line py-4">
                <h2 className="text-h3 font-semibold">{t(on ? 'second/is_on' : 'second/is_off')}</h2>
                <p className="mt-1 text-muted">{t(on ? 'second/on_what' : 'second/off_what')}</p>
                {on && <>
                    <p className={`mt-3 ${left < 3 ? 'text-bad' : ''}`}>{t(left === 0 ? 'second/left_none' : 'second/left', { count: left })}</p>
                    <div className="mt-3 flex flex-wrap gap-2.5">
                        <Button type="button" look="plain" onClick={() => post('codes')}>{t('second/codes_new')}</Button>
                        <Button type="button" look="danger" onClick={() => post('off')}>{t('second/turn_off')}</Button>
                    </div>
                </>}
            </section>
            <section className="border-t border-line py-4">
                <h2 className="text-h3 font-semibold">{t('second/others')}</h2>
                <p className="mt-1 text-muted">{t('second/others_what')}</p>
                <Button type="button" look="plain" className="mt-3" onClick={() => post('others')}>{t('second/others_go')}</Button>
            </section>
            <Note />
        </Step>
    );
}
