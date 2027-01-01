import { Link, useForm } from '@inertiajs/react';
import { Button, buttonClass, Choice, Field, SwitchLine } from '@/kit/parts';
import { useFirstError, useShared, useText } from '@/kit/shared';
import { Shell } from '@/kit/shell';

type Values = { kind: string; number: string; holder: string; bank: string; branch: string; routing: string; charge: string; is_on: boolean };

/** One number of the seller. The money of the buyers goes there, so the person has just proved who they are. */
export default function Number({ how, kinds, values }: { how: string; kinds: string[]; values: Values }) {
    const { shop } = useShared();
    const t = useText();
    const base = `/s/${shop?.slug}/pay`;
    const form = useForm<Values>(values);
    useFirstError(form.errors);
    const bank = how === 'bank';
    const field = (name: Exclude<keyof Values, 'is_on' | 'kind'>, label: string, most: number, hint?: string) => (
        <Field label={t(`pay/number/${label}`)} hint={hint && t(`pay/number/${hint}`)} error={form.errors[name]} maxLength={most} autoComplete="off" value={form.data[name]} onChange={(event) => form.setData(name, event.target.value)}
            {...(name === 'charge' ? { inputMode: 'decimal' as const, after: t('percent_mark') } : name === 'number' || name === 'routing' ? { inputMode: 'numeric' as const, className: 'tabular-nums' } : {})} />
    );

    return (
        <Shell title={t('pay/number/edit', { how: t(`order/ways/${how}`) })}>
            <form noValidate onSubmit={(event) => { event.preventDefault(); form.post(`${base}/numbers/${how}`, { preserveScroll: true }); }} className="grid max-w-xl gap-5">
                {!bank && (
                    <fieldset>
                        <legend className="mb-1.5 text-small font-semibold">{t('pay/number/kind')}</legend>
                        <div className="flex flex-wrap gap-2">{kinds.map((kind) => <Choice key={kind} name="kind" on={form.data.kind === kind} onChoose={() => form.setData('kind', kind)}>{t(`pay/number/kinds/${kind}`)}</Choice>)}</div>
                        <p className="mt-1.5 text-small text-muted">{t('pay/number/kind_hint')}</p>
                    </fieldset>
                )}
                {bank && field('bank', 'bank', 80)}
                {field('number', bank ? 'account' : 'number', 30)}
                {field('holder', 'holder', 80, 'holder_hint')}
                {bank && <div className="grid items-start gap-5 sm:grid-cols-2">{field('branch', 'branch', 80)}{field('routing', 'routing', 20)}</div>}
                {field('charge', 'charge', 6, 'charge_hint')}
                <SwitchLine title={t('pay/number/on')} hint={t('pay/number/sms')} on={form.data.is_on} onChange={(on) => form.setData('is_on', on)} />
                <div className="flex flex-wrap gap-3">
                    <Button busy={form.processing}>{t('save')}</Button>
                    <Link href={base} className={buttonClass('plain')}>{t('order/not_now')}</Link>
                </div>
            </form>
        </Shell>
    );
}
