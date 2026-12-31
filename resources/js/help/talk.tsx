import { Link, router, useForm, usePoll } from '@inertiajs/react';
import { CameraIcon, PaperPlaneRightIcon } from '@phosphor-icons/react';
import { useEffect, useRef } from 'react';
import { Area, Button } from '@/kit/parts';
import { useShared, useText, when } from '@/kit/shared';

type Message = { id: number; from_us: boolean; name: string | null; body: string | null; photo: string | null; at: string; seen: boolean };
export type TalkProps = { messages: Message[]; older: number | null; newest: boolean; from: string; to: string };

/** The messages and the box to write in. Own words stand on the right, on either side of the talk. */
export function Talk({ at, label, asUs = false, messages, older, newest }: Omit<TalkProps, 'from' | 'to'> & { at: string; label: string; asUs?: boolean }) {
    const { locale } = useShared();
    const t = useText();
    const form = useForm<{ body: string; photo: File | null }>({ body: '', photo: null });
    const end = useRef<HTMLDivElement>(null);
    const last = messages.at(-1)?.id;
    const { start, stop } = usePoll(15000, { only: ['messages', 'waiting'] }, { autoStart: false });
    // Asking counts as reading. A page that nobody looks at does not ask, so an answer stays new.
    useEffect(() => {
        if (!newest) return;
        const look = () => { stop(); if (!document.hidden) { start(); router.reload({ only: ['messages', 'waiting'] }); } };
        if (!document.hidden) start();
        document.addEventListener('visibilitychange', look);

        return () => { document.removeEventListener('visibilitychange', look); stop(); };
    }, [newest, start, stop]);
    // A new message should not need a search for it. Older ones are read from their top.
    useEffect(() => { if (newest && last !== undefined) end.current?.scrollIntoView({ block: 'nearest' }); }, [newest, last]);

    return (
        <div className="max-w-2xl">
            {older !== null && <p className="mb-4"><Link href={`${at}?before=${older}`} className="inline-flex min-h-11 items-center font-semibold underline underline-offset-4">{t('help/older')}</Link></p>}
            <ol aria-label={t('help/talk')} aria-live="polite" className="grid gap-4">
                {messages.map((one) => {
                    const own = one.from_us === asUs;

                    return (
                        <li key={one.id} className={`grid max-w-[85%] gap-1 ${own ? 'justify-self-end' : 'justify-self-start'}`}>
                            <p className={`text-small text-muted ${own ? 'text-right' : ''}`}>{one.from_us ? [t('help/us'), asUs && one.name].filter(Boolean).join(', ') : one.name}</p>
                            <div className={`grid gap-2.5 rounded-box border px-3.5 py-2.5 ${own ? 'border-transparent bg-brand-soft' : 'border-line bg-surface'}`}>
                                {one.photo && <a href={one.photo} target="_blank" rel="noreferrer"><img src={one.photo} alt={t('help/see_photo')} loading="lazy" className="max-h-72 min-h-16 rounded-box" /></a>}
                                {one.body && <p className="whitespace-pre-line wrap-anywhere">{one.body}</p>}
                            </div>
                            <p className={`text-small text-muted ${own ? 'text-right' : ''}`}>{when(one.at, locale)}{own && one.seen && `, ${t('help/seen')}`}</p>
                        </li>
                    );
                })}
            </ol>
            <div ref={end} />
            {!newest && <p className="mt-4"><Link href={at} className="inline-flex min-h-11 items-center font-semibold underline underline-offset-4">{t('help/newest')}</Link></p>}
            {newest && (
                <form
                    onSubmit={(event) => {
                        event.preventDefault();
                        form.post(at, { preserveScroll: true, onSuccess: () => form.reset() });
                    }}
                    className="mt-6 grid gap-3 border-t border-line pt-5"
                >
                    <Area label={label} rows={3} maxLength={2000} {...(form.errors.body ? { error: form.errors.body } : {})} value={form.data.body} onChange={(event) => form.setData('body', event.target.value)} />
                    <div className="flex flex-wrap items-center gap-3">
                        <label className="inline-flex min-h-12 cursor-pointer items-center gap-2 rounded-box border border-ink bg-surface px-4 font-semibold hover:bg-sunken has-focus-visible:outline-2 has-focus-visible:outline-offset-2">
                            <CameraIcon size={20} aria-hidden />{t(form.data.photo ? 'help/change' : 'help/add')}
                            <input type="file" accept="image/jpeg,image/png,image/webp" className="sr-only" aria-invalid={!!form.errors.photo} aria-describedby={form.errors.photo ? 'photo-problem' : undefined} onChange={(event) => { form.setData('photo', event.target.files?.[0] ?? null); event.target.value = ''; }} />
                        </label>
                        <Button busy={form.processing} disabled={form.data.body.trim() === '' && !form.data.photo} className="ml-auto"><PaperPlaneRightIcon size={20} aria-hidden />{t(form.processing ? 'help/sending' : 'help/send')}</Button>
                    </div>
                    {form.data.photo && (
                        <p className="flex flex-wrap items-center gap-x-4 text-small">
                            <span className="min-w-0 wrap-anywhere">{form.data.photo.name}</span>
                            <button type="button" onClick={() => form.setData('photo', null)} className="min-h-11 font-semibold underline underline-offset-4">{t('help/without')}</button>
                        </p>
                    )}
                    {form.errors.photo && <p id="photo-problem" role="alert" className="text-small text-bad">{form.errors.photo}</p>}
                </form>
            )}
        </div>
    );
}
