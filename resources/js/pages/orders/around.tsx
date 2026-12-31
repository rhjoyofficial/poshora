import { router, useForm } from '@inertiajs/react';
import { CalendarCheckIcon, ChatTextIcon, PhoneIcon, TagIcon, WhatsappLogoIcon } from '@phosphor-icons/react';
import { useRef } from 'react';
import { Ask } from '@/kit/ask';
import { Badge } from '@/kit/lists';
import { Area, Field } from '@/kit/parts';
import { day, useShared, useText } from '@/kit/shared';
import { TagPick, useTags } from '@/kit/tags';
import type { Mark, Order } from './kinds';

const quiet = 'inline-flex min-h-11 items-center gap-2 text-small font-semibold underline underline-offset-4';

/** The other ways to reach a buyer. Each number has its own, so nobody writes to the wrong one. */
export function Reach({ order }: { order: Order }) {
    const t = useText();
    const line = (phone: string, second: boolean) => (
        <p key={phone} className={`flex flex-wrap items-center gap-x-5 ${second ? '' : 'max-lg:hidden'}`}>
            {second && <span className="w-full text-small text-muted lg:w-auto">{t('order/phone2_short')}</span>}
            {second && <a href={`tel:+88${phone}`} className={`${quiet} tabular-nums`}><PhoneIcon size={18} aria-hidden />{phone}</a>}
            <a href={`sms:+88${phone}`} className={quiet}><ChatTextIcon size={18} aria-hidden />{t('order/message')}</a>
            <a href={`https://wa.me/88${phone}`} target="_blank" rel="noreferrer" className={quiet}><WhatsappLogoIcon size={18} aria-hidden />{t('order/whatsapp')}</a>
        </p>
    );

    return <div className="grid gap-1">{line(order.phone, false)}<a href={`https://wa.me/88${order.phone}`} target="_blank" rel="noreferrer" className={`${quiet} justify-self-start lg:hidden`}><WhatsappLogoIcon size={18} aria-hidden />{t('order/whatsapp')}</a>{order.phone2 && line(order.phone2, true)}</div>;
}

/** Mark, tags and the day to come back: what people write around an order to find it again. */
export function Around({ order, here, keep }: { order: Order; here: string; keep: string }) {
    const { locale } = useShared();
    const t = useText();
    const mark = useForm<{ mark: Mark | null; seen: number; keep: string }>({ mark: null, seen: order.version, keep });
    const tags = useRef<HTMLDialogElement>(null);
    const later = useRef<HTMLDialogElement>(null);
    const marks = order.marks ?? [];
    // One that was switched off can still be taken off.
    const shown = order.mark && !marks.includes(order.mark) ? [...marks, order.mark] : marks;
    const put = (one: Mark) => {
        mark.transform(() => ({ mark: order.mark === one ? null : one, seen: order.version, keep }));
        mark.post(`${here}/mark`, { preserveScroll: true });
    };
    const problem = (mark.errors as Record<string, string | undefined>).seen;

    return (
        <section className="grid gap-2">
            {shown.length > 0 && (
                <div role="group" aria-label={t('order/mark_title')}>
                    <p className="mb-1.5 text-small text-muted">{t('order/mark_title')}</p>
                    <div className="flex flex-wrap gap-2">
                        {shown.map((one) => (
                            <button key={one} type="button" aria-pressed={order.mark === one} disabled={mark.processing} onClick={() => put(one)} className="min-h-11 rounded-box border border-line bg-surface px-3.5 text-small font-semibold hover:border-ink aria-pressed:border-ink aria-pressed:bg-warn-soft aria-pressed:text-warn">{t(`order/mark/${one}`)}</button>
                        ))}
                    </div>
                    {problem && <p role="alert" className="mt-1.5 text-small text-bad">{problem}</p>}
                </div>
            )}
            {order.later && (
                <div className="flex flex-wrap items-center justify-between gap-x-4 rounded-box bg-sunken px-3.5 py-2">
                    <p className="min-w-0"><b className="font-semibold">{t('order/later_on', { day: day(order.later.day, locale) })}</b>{order.later.note && <span className="block text-small wrap-anywhere">{order.later.note}</span>}</p>
                    <span className="flex gap-5">
                        <button type="button" onClick={() => router.delete(`${here}/later`, { data: { keep }, preserveScroll: true })} className={quiet}>{t('order/later_done')}</button>
                        <button type="button" onClick={() => later.current?.showModal()} className={quiet}>{t('order/later_change')}</button>
                    </span>
                </div>
            )}
            <div className="flex flex-wrap items-center gap-x-5 gap-y-1">
                {(order.tags?.length ?? 0) > 0 && <span className="flex flex-wrap gap-1.5">{order.tags?.map((name) => <Badge key={name} tone="quiet">{name}</Badge>)}</span>}
                <button type="button" onClick={() => tags.current?.showModal()} className={quiet}><TagIcon size={18} aria-hidden />{t(order.tags?.length ? 'order/tags_change' : 'order/tags_add')}</button>
                {!order.later && <button type="button" onClick={() => later.current?.showModal()} className={quiet}><CalendarCheckIcon size={18} aria-hidden />{t('order/later_add')}</button>}
            </div>
            <Tags box={tags} order={order} here={here} keep={keep} />
            <Later box={later} order={order} here={here} keep={keep} />
        </section>
    );
}

type BoxProps = { box: React.RefObject<HTMLDialogElement | null>; order: Order; here: string; keep: string };

function Tags({ box, order, here, keep }: BoxProps) {
    const { tags: known } = useShared() as unknown as { tags: { id: number; name: string }[] };
    const t = useText();
    const all = known.map((tag) => tag.name);
    const tags = useTags(order.tags ?? [], all);
    const form = useForm<{ names: string[]; keep: string }>({ names: [], keep });

    return (
        <Ask
            box={box} title={t('order/tags')} go={t('save')} busy={form.processing}
            onGo={() => { form.transform(() => ({ names: tags.full, keep })); form.post(`${here}/tags`, { preserveScroll: true, onSuccess: () => { tags.setNames(tags.full); tags.setTyped(''); box.current?.close(); } }); }}
        >
            <TagPick all={all} tags={tags} hint={t('order/tag_new_hint')} problem={Object.values(form.errors)[0]} />
        </Ask>
    );
}

function Later({ box, order, here, keep }: BoxProps) {
    const t = useText();
    const form = useForm({ day: order.later?.day ?? '', note: order.later?.note ?? '', keep });

    return (
        <Ask box={box} title={t('order/later')} go={t('save')} busy={form.processing} onGo={() => form.post(`${here}/later`, { preserveScroll: true, onSuccess: () => box.current?.close() })}>
            <Field label={t('order/later_day')} error={form.errors.day} type="date" value={form.data.day} onChange={(event) => form.setData('day', event.target.value)} />
            <Area label={t('order/later_note')} error={form.errors.note} maxLength={200} rows={2} value={form.data.note} onChange={(event) => form.setData('note', event.target.value)} />
        </Ask>
    );
}
