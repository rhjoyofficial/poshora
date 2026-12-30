import { useForm } from '@inertiajs/react';
import { useRef } from 'react';
import { Ask } from '@/kit/ask';
import { Field } from '@/kit/parts';
import { useShared, useText } from '@/kit/shared';
import { Stale } from '@/kit/shell';
import { taka } from '@/kit/shop';

/** The rest will not come. It is asked with the amount in sight, because it becomes a cost. */
export function LetGo({ parcel, number, owed }: { parcel: number; number: number; owed: number }) {
    const { shop } = useShared();
    const t = useText();
    const box = useRef<HTMLDialogElement>(null);
    const form = useForm({ seen: owed, why: '' });
    const errors = form.errors as Record<string, string | undefined>;

    return (
        <>
            <button type="button" aria-label={t('payouts/let_go_of', { number })} onClick={() => { form.setData({ seen: owed, why: '' }); form.clearErrors(); box.current?.showModal(); }} className="inline-flex min-h-11 items-center text-small font-semibold underline underline-offset-4">{t('payouts/let_go')}</button>
            <Ask box={box} title={t('payouts/let_go_title', { amount: taka(owed) })} go={t('payouts/let_go')} danger busy={form.processing} onGo={() => form.post(`/s/${shop?.slug}/payouts/let-go/${parcel}`, { preserveScroll: true, onSuccess: () => box.current?.close() })}>
                <p className="text-muted">{t('payouts/let_go_hint', { number })}</p>
                <Field label={t('buying/why')} {...(errors.why ? { error: errors.why } : {})} maxLength={200} autoComplete="off" value={form.data.why} onChange={(event) => form.setData('why', event.target.value)} />
                {errors.seen && <Stale text={errors.seen} />}
            </Ask>
        </>
    );
}
