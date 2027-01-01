import { router, useForm, usePoll } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import { Button, Field } from '@/kit/parts';
import { useText } from '@/kit/shared';

export type Drawn = { credits: number; left: number; about: string; state: 'waiting' | 'working' | 'done' | 'failed' | null; why: string | null; pictures: { id: number; url: string }[] };

/** Four signs that are drawn for credits, and the choice between them. */
export function DrawnSigns({ drawn, base, colour }: { drawn: Drawn; base: string; colour: string }) {
    const t = useText();
    const form = useForm({ about: drawn.about, colour });
    const [busy, setBusy] = useState(false);
    const [problem, setProblem] = useState('');
    const waiting = drawn.state === 'waiting' || drawn.state === 'working';
    const { start, stop } = usePoll(2000, { only: ['drawn'] }, { autoStart: false });
    const poll = useRef({ start, stop });
    poll.current = { start, stop };
    useEffect(() => {
        if (!waiting) return;
        const { current } = poll;
        current.start();

        return () => current.stop();
    }, [waiting]);

    const choose = (picture: number) => router.post(`${base}/shop/logo`, { picture, alone: false }, {
        preserveScroll: true, onStart: () => { setBusy(true); setProblem(''); }, onFinish: () => setBusy(false), onError: (all) => setProblem(Object.values(all)[0] ?? ''),
    });

    return (
        <div className="mt-5 rounded-box border border-line bg-surface p-4">
            <h3 className="font-semibold">{t('details/draw')}</h3>
            <p className="text-small text-muted">{t('details/draw_lead')}</p>
            <form noValidate className="mt-4 grid gap-3" onSubmit={(event) => { event.preventDefault(); form.post(`${base}/shop/logo/draw`, { preserveScroll: true }); }}>
                <Field label={t('details/draw_about')} hint={t('details/draw_about_hint')} error={form.errors.about} maxLength={200} autoComplete="off" value={form.data.about} onChange={(event) => form.setData('about', event.target.value)} />
                <div className="flex flex-wrap items-center gap-x-4 gap-y-2">
                    <Button look="plain" busy={form.processing || waiting}>{t('details/draw_go')}</Button>
                    <p className="text-small text-muted">{t('details/draw_cost', { count: String(drawn.credits), left: String(drawn.left) })}</p>
                </div>
            </form>
            <div role="status">
                {waiting && <p className="mt-4">{t('details/draw_wait')}</p>}
                {drawn.why !== null && <p className="mt-4 text-bad">{drawn.why}</p>}
            </div>
            {drawn.pictures.length > 0 && (
                <div className="mt-5">
                    <h4 className="font-semibold">{t('details/draw_choose')}</h4>
                    <p className="text-small text-muted">{t('details/choose_hint')} {t('details/draw_kept')}</p>
                    {problem && <p role="alert" className="mt-2 text-small text-bad">{problem}</p>}
                    <ul className="mt-3 grid grid-cols-2 gap-3 sm:grid-cols-4">
                        {drawn.pictures.map((one, i) => (
                            <li key={one.id}>
                                <button type="button" disabled={busy} aria-label={t('details/mark', { number: String(i + 1) })} onClick={() => choose(one.id)} className="grid h-28 w-full place-items-center rounded-box border border-line bg-[#fdfefd] p-4 hover:border-ink disabled:opacity-60">
                                    <img src={one.url} alt="" className="max-h-20 max-w-full object-contain" />
                                </button>
                            </li>
                        ))}
                    </ul>
                </div>
            )}
        </div>
    );
}
