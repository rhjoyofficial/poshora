import { Link, useForm, useHttp } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import { Area, Button, SwitchLine } from '@/kit/parts';
import { useFirstError, useShared, useText } from '@/kit/shared';
import { Shell, Stale } from '@/kit/shell';
import { count, taka } from '@/kit/shop';

const kinds = ['confirmed', 'sent', 'delivered', 'ask'] as const;
type Kind = (typeof kinds)[number];
type Try = { text: string; signs: number; parts: number; why: string | null };
type Tries = Record<Kind, Try>;
type Words = Record<Kind, string>;
type Auto = Record<Kind, boolean>;
type Props = { words: Words; auto: Auto; price: number; seen: string; tries: Tries; places: Record<Kind, string[]>; usual: Words; silent: number; left: number };

/** The seller's own words. Under each stands what a real buyer would get, and what it costs. */
export default function Texts({ words, auto, price, seen, tries, places, usual, silent, left }: Props) {
    const { shop, seat } = useShared();
    const t = useText();
    const base = `/s/${shop?.slug}/sms`;
    const form = useForm({ words, auto, seen });
    const errors = form.errors as Record<string, string | undefined>;
    useFirstError(form.errors);
    const [shown, setShown] = useState(tries);
    const http = useHttp<{ words: Words }, { tries: Tries }>({ words });
    const asked = useRef(JSON.stringify(words));
    const typed = JSON.stringify(form.data.words);

    useEffect(() => {
        if (asked.current === typed) return;
        const timer = setTimeout(() => {
            asked.current = typed;
            http.transform(() => ({ words: JSON.parse(typed) as Words }));
            http.post(`${base}/texts/try`, { onSuccess: (answer) => { if (asked.current === typed) setShown(answer.tries); } })
                // Saving says it when the connection is gone. The next letter asks again.
                .catch(() => undefined);
        }, 400);

        return () => clearTimeout(timer);
    }, [typed, base, http]);

    const write = (kind: Kind, text: string) => form.setData('words', { ...form.data.words, [kind]: text });
    const put = (kind: Kind, place: string) => {
        const area = document.getElementById(`words-${kind}`) as HTMLTextAreaElement | null;
        const text = form.data.words[kind];
        const from = area?.selectionStart ?? text.length;
        const to = area?.selectionEnd ?? from;
        write(kind, `${text.slice(0, from)}{${place}}${text.slice(to)}`);
        requestAnimationFrame(() => { area?.focus(); area?.setSelectionRange(from + place.length + 2, from + place.length + 2); });
    };
    const save = () => form.post(`${base}/texts`, {
        preserveScroll: true,
        onSuccess: (page) => { const fresh = page.props as unknown as Props; form.setData({ words: fresh.words, auto: fresh.auto, seen: fresh.seen }); setShown(fresh.tries); asked.current = JSON.stringify(fresh.words); },
    });

    return (
        <Shell title={t('sms/texts_title')} action={seat?.may.includes('orders') && <Link href={base} className="inline-flex min-h-11 items-center text-small font-semibold underline underline-offset-4">{t('sms/page')}</Link>}>
            <p className="max-w-2xl text-muted">{t('sms/texts_lead')}</p>
            <form noValidate onSubmit={(event) => { event.preventDefault(); save(); }} className="mt-4 max-w-4xl">
                {kinds.map((kind) => {
                    const now = shown[kind];

                    return (
                        <section key={kind} className="border-t border-line py-5 lg:grid lg:grid-cols-[13rem_1fr] lg:gap-6">
                            <div className="mb-2">
                                <h2 className="font-semibold">{t(`sms/news/${kind}`)}</h2>
                                {form.data.words[kind] !== usual[kind] && <button type="button" onClick={() => write(kind, usual[kind])} className="min-h-11 text-small font-semibold underline underline-offset-4">{t('sms/our_text')}</button>}
                            </div>
                            <div className="min-w-0">
                                <Area id={`words-${kind}`} label={t('sms/words')} error={errors[`words.${kind}`]} maxLength={300} rows={2} value={form.data.words[kind]} onChange={(event) => write(kind, event.target.value)} />
                                <div className="mt-1 flex flex-wrap gap-x-4" role="group" aria-label={t('sms/put_in')}>
                                    {places[kind].map((place) => <button key={place} type="button" onClick={() => put(kind, place)} className="min-h-11 min-w-11 text-left text-small text-muted underline underline-offset-4 hover:text-ink">+ {t(`sms/places/${place}`)}</button>)}
                                </div>
                                <div className="mt-1 rounded-box bg-sunken px-3.5 py-3">
                                    <p className="text-small text-muted">{t('sms/buyer_gets')}</p>
                                    <p className="wrap-anywhere">{now.text}</p>
                                    <p className="mt-1 text-small text-muted tabular-nums" aria-live="polite">{t('sms/size', { signs: count(now.signs), parts: count(now.parts) })}</p>
                                </div>
                                <div className="mt-3"><SwitchLine title={t('sms/auto')} hint={t(`sms/auto_when/${kind}`)} on={form.data.auto[kind]} onChange={(on) => form.setData('auto', { ...form.data.auto, [kind]: on })} />{form.data.auto[kind] && price > 0 && <p className="mt-1.5 text-small text-muted">{t('sms/auto_cost', { taka: taka(now.parts * price) })}</p>}</div>
                                {now.why && !errors[`words.${kind}`] && <p className="mt-1.5 text-small text-warn">{now.why}</p>}
                            </div>
                        </section>
                    );
                })}
                <div className="border-t border-line pt-5">
                    {errors.seen && <Stale text={errors.seen} reload={`${base}/texts`} />}
                    <Button busy={form.processing}>{t('save')}</Button>
                </div>
            </form>
            <section className="mt-8 max-w-2xl border-t border-line pt-4">
                <h2 className="font-semibold">{t('sms/silent', { count: count(silent) })}</h2>
                <p className="text-small text-muted">{t('sms/silent_hint')}</p>
                <p className="mt-3 text-small text-muted">{t('sms/left', { left: count(left) })}</p>
            </section>
        </Shell>
    );
}
