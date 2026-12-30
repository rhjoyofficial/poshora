import { useForm, usePoll } from '@inertiajs/react';
import { ChatTextIcon } from '@phosphor-icons/react';
import { useEffect, useRef } from 'react';
import { Ask } from '@/kit/ask';
import { useShared, useText, when } from '@/kit/shared';
import { count } from '@/kit/shop';

export type NewsBox = {
    news: 'confirmed' | 'sent' | 'delivered' | 'ask'; text: string; parts: number; signs: number; why: string | null;
    last: { state: 'waiting' | 'sending' | 'sent' | 'failed' | 'stopped' | 'unsure'; at: string } | null;
};

const quiet = 'inline-flex min-h-11 items-center gap-2 text-small font-semibold underline underline-offset-4';

/** One line in the order: has the buyer heard the news, and if not, the way to tell them. */
export function NewsLine({ box, order, base }: { box: NewsBox; order: number; base: string }) {
    const { locale } = useShared();
    const t = useText();
    const ask = useRef<HTMLDialogElement>(null);
    const form = useForm({ news: box.news, orders: [order] });
    const problem = (form.errors as Record<string, string | undefined>).sms;
    const state = box.last?.state;
    const goes = state === 'waiting' || state === 'sending';
    const { start, stop } = usePoll(2500, { only: ['sms', 'order'] }, { autoStart: false });
    useEffect(() => { if (goes) start(); else stop(); return stop; }, [goes, start, stop]);

    return (
        <section>
            <h3 className="border-b border-ink py-2 font-semibold">{t('sms/title')}</h3>
            <div className="py-1.5" aria-live="polite">
                {goes && <p className="flex min-h-11 items-center text-muted">{t('sms/going')}</p>}
                {state === 'sent' && box.last && <p className="flex min-h-11 items-center text-good">{t(`sms/done/${box.news}`, { when: when(box.last.at, locale) })}</p>}
                {!goes && state !== 'sent' && (
                    <>
                        {(state === 'failed' || state === 'unsure') && <p className="pt-1.5 text-small text-bad">{t(`sms/${state}`)}</p>}
                        {box.why
                            ? <p className="flex min-h-11 items-center text-muted">{box.why}</p>
                            : <button type="button" onClick={() => { form.clearErrors(); ask.current?.showModal(); }} className={quiet}><ChatTextIcon size={18} aria-hidden />{t(`sms/tell/${box.news}`)}</button>}
                    </>
                )}
            </div>
            <Ask box={ask} title={t(`sms/tell/${box.news}`)} go={t('sms/go')} busy={form.processing} onGo={() => { form.transform(() => ({ news: box.news, orders: [order] })); form.post(`${base}/sms`, { preserveScroll: true, onSuccess: () => ask.current?.close() }); }}>
                <p className="rounded-box bg-sunken px-3.5 py-3 wrap-anywhere">{box.text}</p>
                <p className="text-small text-muted">{t('sms/size', { signs: count(box.signs), parts: count(box.parts) })}</p>
                {problem && <p role="alert" className="text-small text-bad">{problem}</p>}
            </Ask>
        </section>
    );
}
