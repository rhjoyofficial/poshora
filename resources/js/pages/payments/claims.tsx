import { useForm } from '@inertiajs/react';
import { type ReactNode, useRef } from 'react';
import { Ask } from '@/kit/ask';
import { Badge } from '@/kit/lists';
import { Button, Choice, Field } from '@/kit/parts';
import { useShared, useText, when } from '@/kit/shared';
import { taka } from '@/kit/shop';

const reasons = ['not_come', 'went_back', 'written'] as const;

export type Claim = {
    id: number; order: number; how: string; to: string; ours: boolean; trx: string; sender: string | null; asked: number; charge: number; came: number | null; phone: number | null;
    state: 'waiting' | 'yes' | 'no'; reason: (typeof reasons)[number] | null; by: string | null; itself: boolean; over: number; at: string;
};

/** What a buyer says was sent, and the two answers to it. */
export function OneClaim({ claim, head }: { claim: Claim; head?: ReactNode }) {
    const { shop, locale } = useShared();
    const t = useText();
    const at = `/s/${shop?.slug}/orders/${claim.order}/claims/${claim.id}`;
    const all = taka(claim.asked + claim.charge);
    const likely = claim.phone === null ? all : taka(claim.phone);
    const yes = useRef<HTMLDialogElement>(null);
    const no = useRef<HTMLDialogElement>(null);
    const came = useForm({ came: likely });
    const gone = useForm<{ reason: string }>({ reason: 'not_come' });
    const waits = claim.state === 'waiting';

    return (
        <li className="border-b border-line py-3.5">
            {head}
            <p className="flex flex-wrap items-center justify-between gap-x-3">
                <b className="font-semibold">{t('pay/claims/one', { how: t(`order/ways/${claim.how}`), amount: all })}</b>
                <Badge tone={waits ? 'warn' : 'quiet'}>{t(waits ? 'pay/claims/wait' : `pay/claims/state/${claim.reason ?? 'yes'}`)}</Badge>
            </p>
            {/* What has to be found in the app of the wallet, so it stands large and can be copied. */}
            <p className="font-semibold tabular-nums select-all wrap-anywhere">{t('pay/claims/trx', { trx: claim.trx })}</p>
            <p className="text-small text-muted wrap-anywhere">{[claim.sender && t('pay/claims/from', { number: claim.sender }), t('pay/claims/to', { number: claim.to })].filter(Boolean).join(' ')}</p>
            <p className="text-small text-muted wrap-anywhere">{[when(claim.at, locale), claim.by].filter(Boolean).join(', ')}</p>
            {claim.charge > 0 && <p className="text-small text-muted">{t('pay/claims/with_charge', { asked: taka(claim.asked), charge: taka(claim.charge) })}</p>}
            {claim.phone !== null && <p className="mt-1 text-small font-semibold">{t('pay/claims/phone', { amount: taka(claim.phone) })}</p>}
            {claim.over > 0 && <p className="mt-1 text-small font-semibold">{t('pay/claims/over', { amount: taka(claim.over) })}</p>}
            {!claim.ours && waits && <p className="mt-1 text-small text-bad">{t('pay/claims/not_ours')}</p>}
            {waits && (
                <p className="mt-2.5 flex flex-wrap gap-2.5">
                    <Button type="button" onClick={() => { came.setData('came', likely); came.clearErrors(); yes.current?.showModal(); }}>{t('pay/claims/yes')}</Button>
                    <Button type="button" look="plain" onClick={() => { gone.clearErrors(); no.current?.showModal(); }}>{t('pay/claims/no')}</Button>
                </p>
            )}
            <Ask box={yes} title={t('pay/claims/yes_title')} go={t('pay/claims/yes')} busy={came.processing} onGo={() => came.post(`${at}/yes`, { preserveScroll: true, onSuccess: () => yes.current?.close() })}>
                <p className="text-muted">{t('pay/claims/yes_hint')}</p>
                <Field label={t('order/amount')} error={came.errors.came} after={t('taka')} inputMode="decimal" maxLength={20} autoComplete="off" className="tabular-nums" value={came.data.came} onChange={(event) => came.setData('came', event.target.value)} />
            </Ask>
            <Ask box={no} title={t('pay/claims/no_title')} go={t('save')} busy={gone.processing} onGo={() => gone.post(`${at}/no`, { preserveScroll: true, onSuccess: () => no.current?.close() })}>
                <p className="text-muted">{t('pay/claims/no_hint')}</p>
                <fieldset className="grid gap-2">
                    <legend className="sr-only">{t('pay/claims/no_title')}</legend>
                    {reasons.map((one) => <Choice key={one} name={`reason-${claim.id}`} on={gone.data.reason === one} onChoose={() => gone.setData('reason', one)}>{t(`pay/claims/reasons/${one}`)}</Choice>)}
                </fieldset>
                {gone.errors.reason && <p role="alert" className="text-small text-bad">{gone.errors.reason}</p>}
            </Ask>
        </li>
    );
}
