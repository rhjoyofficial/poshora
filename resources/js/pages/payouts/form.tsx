import { Link, useForm } from '@inertiajs/react';
import { Button, Field, Pick, buttonClass } from '@/kit/parts';
import { useShared, useText } from '@/kit/shared';
import { Shell } from '@/kit/shell';
import { SheetInput } from './sheet';

type Props = { couriers: { id: string; name: string }[]; courier: string | null; today: string };

export default function NewPayout({ couriers, courier, today }: Props) {
    const { shop } = useShared();
    const t = useText();
    const base = `/s/${shop?.slug}/payouts`;
    const form = useForm<{ courier: string; reference: string; day: string; received: string; file: File | null }>({ courier: couriers.find((one) => one.id === courier)?.id ?? couriers[0]?.id ?? '', reference: '', day: today, received: '', file: null });
    const wrong = (field: keyof typeof form.data) => (form.errors[field] ? { error: form.errors[field] } : {});

    return (
        <Shell title={t('payouts/new')} action={<Link href={base} className={buttonClass('plain')}>{t('payouts/title')}</Link>}>
            <form noValidate className="grid max-w-xl gap-5" onSubmit={(event) => { event.preventDefault(); form.post(base); }}>
                <p className="text-muted">{t('payouts/lead')}</p>
                <Pick label={t('payouts/courier')} {...wrong('courier')} value={form.data.courier} onChange={(event) => form.setData('courier', event.target.value)}>
                    {couriers.map((one) => <option key={one.id} value={one.id}>{one.name}</option>)}
                </Pick>
                <SheetInput error={form.errors.file} onFile={(file) => form.setData('file', file)} />
                <Field label={t('payouts/reference')} hint={t('payouts/reference_hint')} {...wrong('reference')} maxLength={60} autoComplete="off" value={form.data.reference} onChange={(event) => form.setData('reference', event.target.value)} />
                <div className="grid gap-5 sm:grid-cols-2">
                    <Field label={t('payouts/received')} {...wrong('received')} inputMode="decimal" maxLength={20} autoComplete="off" className="tabular-nums" value={form.data.received} onChange={(event) => form.setData('received', event.target.value)} />
                    <Field label={t('payouts/day')} {...wrong('day')} type="date" max={today} value={form.data.day} onChange={(event) => form.setData('day', event.target.value)} />
                </div>
                <Button busy={form.processing} className="w-full sm:w-auto sm:justify-self-start">{t('payouts/look')}</Button>
                <p className="border-t border-line pt-4 text-small text-muted">{t('payouts/promise')}</p>
            </form>
        </Shell>
    );
}
