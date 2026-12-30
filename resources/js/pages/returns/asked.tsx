import { useForm } from '@inertiajs/react';
import { useRef } from 'react';
import { Ask } from '@/kit/ask';
import { Badge } from '@/kit/lists';
import { Area, Button } from '@/kit/parts';
import { useShared, useText, when } from '@/kit/shared';
import { count } from '@/kit/shop';

export type Asked = {
    id: number; kind: 'return' | 'exchange'; reason: string; words: string | null; state: 'open' | 'yes' | 'no'; answer: string | null; by: string | null;
    at: string; answered: string | null; goods: { name: string; pieces: number }[]; photos: number[];
};

const tones = { open: 'warn', yes: 'good', no: 'quiet' } as const;

/** What the buyer asked for, and the yes or no of the shop. */
export function AskedBox({ asked, order, base }: { asked: Asked[]; order: number; base: string }) {
    const t = useText();

    return asked.map((one) => <One key={one.id} one={one} order={order} base={base} title={t(`returns/ask/${one.kind}`)} />);
}

function One({ one, order, base, title }: { one: Asked; order: number; base: string; title: string }) {
    const { locale } = useShared();
    const t = useText();
    const box = useRef<HTMLDialogElement>(null);
    const form = useForm({ yes: true, answer: '' });
    const { yes } = form.data;
    const open = (say: boolean) => { form.setData({ yes: say, answer: '' }); form.clearErrors(); box.current?.showModal(); };

    return (
        <section className="grid gap-2.5 border-t border-ink pt-3">
            <div className="flex items-start justify-between gap-3"><h3 className="font-semibold">{title}</h3><Badge tone={tones[one.state]}>{t(`returns/ask/${one.state}`)}</Badge></div>
            <p className="wrap-anywhere">{one.goods.map((good) => `${good.name} x ${count(good.pieces)}`).join(', ')}<span className="block text-small text-muted">{t(`returns/ask/reasons/${one.reason}`)}, {when(one.at, locale)}</span></p>
            {one.words && <p className="whitespace-pre-line wrap-anywhere">{one.words}</p>}
            <Photos ids={one.photos} base={base} label={t('returns/ask/photo')} />
            {one.answered && <p className="rounded-box bg-sunken px-3.5 py-3 wrap-anywhere">{one.answer}<span className="block text-small text-muted">{[one.by, when(one.answered, locale)].filter(Boolean).join(', ')}</span></p>}
            {one.state === 'yes' && <p className="text-small text-muted">{t('returns/ask/next')}</p>}
            {one.state === 'open' && <div className="grid grid-cols-2 gap-2.5 lg:max-w-sm"><Button type="button" look="plain" onClick={() => open(false)}>{t('returns/ask/say_no')}</Button><Button type="button" onClick={() => open(true)}>{t('returns/ask/say_yes')}</Button></div>}
            <Ask box={box} title={t(yes ? 'returns/ask/say_yes' : 'returns/ask/say_no')} go={t('returns/ask/tell')} busy={form.processing} onGo={() => form.post(`${base}/orders/${order}/return/${one.id}`, { preserveScroll: true, onSuccess: () => box.current?.close() })}>
                <Area label={t('returns/ask/words')} hint={t(yes ? 'returns/ask/yes_hint' : 'returns/ask/no_hint')} {...(form.errors.answer ? { error: form.errors.answer } : {})} rows={3} maxLength={300} value={form.data.answer} onChange={(event) => form.setData('answer', event.target.value)} />
            </Ask>
        </section>
    );
}

export function Photos({ ids, base, label }: { ids: number[]; base: string; label: string }) {
    if (ids.length === 0) return null;

    return (
        <ul className="flex flex-wrap gap-2.5">
            {ids.map((id, at) => <li key={id}><a href={`${base}/returns/photo/${id}`} target="_blank" rel="noopener"><img src={`${base}/returns/photo/${id}`} alt={`${label} ${count(at + 1)}`} width={88} height={88} loading="lazy" className="size-22 rounded-box object-cover" /></a></li>)}
        </ul>
    );
}
