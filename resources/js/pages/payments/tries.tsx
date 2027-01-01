import { router, useForm } from '@inertiajs/react';
import { useRef, useState } from 'react';
import { Ask } from '@/kit/ask';
import { Badge } from '@/kit/lists';
import { Field } from '@/kit/parts';
import { useShared, useText, when } from '@/kit/shared';
import { taka } from '@/kit/shop';

type Back = { id: number; amount: number; state: 'asking' | 'unsure' | 'done' | 'failed'; trx: string | null; by: string | null; at: string; asks: boolean };
export type Try = { id: number; amount: number; state: 'paying' | 'unsure' | 'no_place' | 'settled' | 'paid' | 'failed'; why: string | null; trx: string | null; at: string; asks: boolean; may_back: number; backs: Back[] };

const quiet = 'inline-flex min-h-11 items-center text-small font-semibold underline underline-offset-4';
const tones = { paying: 'warn', unsure: 'warn', no_place: 'bad', settled: 'quiet', paid: 'good', failed: 'quiet' } as const;
const known = ['left', 'refused', 'person', 'late'];

/** What was paid through bKash for this order, and what a person has to do about it. */
export function Tries({ tries, here }: { tries: Try[]; here: string }) {
    if (tries.length === 0) return null;

    return <ul className="border-b border-line">{tries.map((one) => <One key={one.id} one={one} at={`${here}/payments/${one.id}`} />)}</ul>;
}

function One({ one, at }: { one: Try; at: string }) {
    const { locale, seat } = useShared();
    const t = useText();
    const back = useRef<HTMLDialogElement>(null);
    const never = useRef<HTMLDialogElement>(null);
    const outside = useRef<HTMLDialogElement>(null);
    const [which, setWhich] = useState<Back | null>(null);
    const [busy, setBusy] = useState(false);
    const [wrong, setWrong] = useState<string | undefined>();
    const form = useForm({ amount: '', key: '' });
    const owner = seat?.may.includes('billing') ?? false;
    const gone = one.backs.filter((some) => some.state !== 'failed').reduce((sum, some) => sum + some.amount, 0);
    const settled = gone >= one.amount;
    const open = one.backs.some((some) => some.state === 'asking' || some.state === 'unsure');
    const why = one.state === 'paid' || one.state === 'settled' || (one.state === 'no_place' && settled) ? null
        : one.state === 'no_place' ? (gone === 0 ? (one.why === 'counted' ? 'counted' : 'no_place') : one.may_back >= 100 || !owner || open ? 'part' : 'rest')
            : one.state === 'failed' ? (known.includes(one.why ?? '') ? one.why : ['away', 'busy', 'keys'].includes(one.why ?? '') ? 'away' : 'changed')
                : one.asks ? 'asks' : one.why === 'differs' ? 'differs' : 'silent';
    const go = (to: string) => router.post(to, {}, { preserveScroll: true, onStart: () => { setBusy(true); setWrong(undefined); }, onError: (errors) => setWrong(errors.payment), onFinish: () => { setBusy(false); never.current?.close(); outside.current?.close(); } });
    const ask = (some: Back | null) => { setWhich(some); never.current?.showModal(); };

    return (
        <li className="border-t border-line py-2.5">
            <p className="flex flex-wrap items-center justify-between gap-x-3"><b className="font-semibold">{t('pay/one', { amount: taka(one.amount) })}</b><Badge tone={tones[one.state]}>{t(`pay/state/${one.state}`)}</Badge></p>
            <p className="text-tiny text-muted wrap-anywhere">{[one.trx, when(one.at, locale)].filter(Boolean).join(', ')}</p>
            {why && <p className="text-small">{t(`pay/why/${why}`)}</p>}
            {one.backs.map((some) => (
                <div key={some.id} className="text-small">
                    <p>{t(`pay/backs/${some.state}`)}: <span className="whitespace-nowrap tabular-nums">৳ {taka(some.amount)}</span> <span className="text-tiny text-muted wrap-anywhere">{[some.trx, some.by, when(some.at, locale)].filter(Boolean).join(', ')}</span></p>
                    {some.state === 'unsure' && !some.asks && <><p>{t('pay/why/back')}</p><button type="button" disabled={busy} onClick={() => go(`${at}/backs/${some.id}/again`)} className={`${quiet} mr-5`}>{t('pay/again')}</button>{owner && <button type="button" onClick={() => ask(some)} className={quiet}>{t('pay/never_back')}</button>}</>}
                </div>
            ))}
            {wrong && <p role="alert" className="text-small text-bad">{wrong}</p>}
            <p className="flex flex-wrap gap-x-5">
                {one.state === 'no_place' && one.why !== 'counted' && gone === 0 && <button type="button" disabled={busy} onClick={() => go(`${at}/place`)} className={quiet}>{t('pay/place')}</button>}
                {one.may_back >= 100 && <button type="button" onClick={() => { form.setData({ amount: taka(one.may_back), key: crypto.randomUUID() }); form.clearErrors(); back.current?.showModal(); }} className={quiet}>{t('pay/back')}</button>}
                {one.state === 'no_place' && owner && !settled && !open && <button type="button" onClick={() => outside.current?.showModal()} className={quiet}>{t('pay/outside')}</button>}
                {one.state === 'unsure' && !one.asks && <button type="button" disabled={busy} onClick={() => go(`${at}/again`)} className={quiet}>{t('pay/again')}</button>}
                {one.state === 'unsure' && !one.asks && owner && <button type="button" onClick={() => ask(null)} className={quiet}>{t('pay/never')}</button>}
            </p>
            <Ask box={back} title={t('pay/back_title')} go={t('pay/back_go')} danger busy={form.processing} onGo={() => form.post(`${at}/back`, { preserveScroll: true, onSuccess: () => back.current?.close() })}>
                <p className="text-muted">{t('pay/back_hint')}</p>
                <Field label={t('order/amount')} hint={t('pay/back_most', { amount: taka(one.may_back) })} error={form.errors.amount} after={t('taka')} inputMode="decimal" maxLength={20} autoComplete="off" className="tabular-nums" value={form.data.amount} onChange={(event) => form.setData('amount', event.target.value)} />
            </Ask>
            <Ask box={never} title={t(which ? 'pay/never_back_sure' : 'pay/never_sure', { amount: taka(which?.amount ?? one.amount) })} go={t(which ? 'pay/never_back' : 'pay/never')} danger busy={busy} onGo={() => go(which ? `${at}/backs/${which.id}/never` : `${at}/never`)}>
                <p className="text-muted">{t(which ? 'pay/never_back_hint' : 'pay/never_hint')}</p>
            </Ask>
            <Ask box={outside} title={t('pay/outside_sure', { amount: taka(one.amount - gone) })} go={t('pay/outside_go')} danger busy={busy} onGo={() => go(`${at}/settled`)}>
                <p className="text-muted">{t('pay/outside_hint')}</p>
            </Ask>
        </li>
    );
}
