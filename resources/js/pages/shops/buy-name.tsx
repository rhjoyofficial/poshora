import { router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import { Button, Choice, Field } from '@/kit/parts';
import { useShared, useText } from '@/kit/shared';
import { Shell } from '@/kit/shell';
import { taka } from '@/kit/shop';

type Found = { name: string; first: number; later: number; free: boolean };
type Props = { typed: string; asked: boolean; wrong: boolean; away: boolean; found: Found[]; me: { name: string; phone: string } };

/** Look for a name, say who it belongs to, and pay. */
export default function BuyName({ typed, asked, wrong, away, found, me }: Props) {
    const { shop } = useShared();
    const t = useText();
    const base = `/s/${shop?.slug}/address/buy`;
    const [word, setWord] = useState(typed);
    const [looking, setLooking] = useState(false);
    const [key, setKey] = useState(() => crypto.randomUUID());
    const form = useForm({ wanted: '', kind: 'person', name: me.name, company: '', mail: '', phone: me.phone, address: '', city: '', postcode: '' });
    // After another look the old choice is gone.
    const chosen = found.find((one) => one.free && one.name === form.data.wanted);
    const text = (name: 'name' | 'company' | 'mail' | 'phone' | 'address' | 'city' | 'postcode') => ({
        value: form.data[name], error: form.errors[name], onChange: (event: { target: { value: string } }) => form.setData(name, event.target.value),
    });

    const look = () => router.get(base, { name: word }, { preserveState: true, preserveScroll: true, onStart: () => setLooking(true), onFinish: () => setLooking(false) });
    const pay = () => {
        form.transform((data) => ({ ...data, key, seen: chosen?.first ?? 0 }));
        // Another key only after an answer: the same press sent twice stays one bill.
        form.post(base, { preserveScroll: true, onError: () => setKey(crypto.randomUUID()) });
    };

    return (
        <Shell title={t('names/title')}>
            <div className="max-w-2xl">
                <p className="max-w-prose text-muted">{t('names/lead')}</p>
                <form noValidate className="mt-5 grid items-start gap-3 sm:grid-cols-[1fr_auto]" onSubmit={(event) => { event.preventDefault(); look(); }}>
                    <Field label={t('names/field')} hint={t('names/field_hint')} error={wrong ? t('names/wrong') : undefined} value={word} maxLength={60} autoCapitalize="none" autoCorrect="off" spellCheck={false} onChange={(event) => setWord(event.target.value)} />
                    <Button look={found.some((one) => one.free) ? 'plain' : 'main'} busy={looking} className="sm:mt-7">{t('names/look')}</Button>
                </form>
                {away && <p role="alert" className="mt-4 rounded-box bg-warn-soft p-4">{t('names/away')}</p>}

                {found.length > 0 && (
                    <form noValidate onSubmit={(event) => { event.preventDefault(); pay(); }}>
                        <fieldset className="mt-8">
                            <legend className="text-h3 font-semibold">{t('names/choose')}</legend>
                            {!found.some((one) => one.free) && <p role="status" className="mt-1 text-muted">{t('names/none')}</p>}
                            <div className="mt-3 grid gap-2">
                                {found.map((one) => one.free
                                    ? (
                                        <label key={one.name} className={`flex min-h-16 cursor-pointer items-center gap-3 rounded-box border px-4 py-2.5 ${chosen === one ? 'border-ink bg-brand-soft' : 'border-line bg-surface hover:bg-sunken'}`}>
                                            <input type="radio" name="wanted" className="size-5 shrink-0 accent-ink" checked={chosen === one} onChange={() => form.setData('wanted', one.name)} />
                                            <span className="min-w-0"><b className="block font-semibold break-all">{one.name}</b><span className="text-small text-muted">{t('names/price', { first: taka(one.first), later: taka(one.later) })}</span></span>
                                        </label>
                                    )
                                    : <p key={one.name} className="flex min-h-11 items-center justify-between gap-3 px-4 text-muted"><span className="min-w-0 break-all">{one.name}</span><span className="shrink-0 text-small">{t('names/taken')}</span></p>)}
                            </div>
                            {form.errors.wanted && <p role="alert" className="mt-2 text-small text-bad">{form.errors.wanted}</p>}
                        </fieldset>

                        {chosen && (
                            <>
                                <fieldset className="mt-9">
                                    <legend className="text-h3 font-semibold">{t('names/holder')}</legend>
                                    <p className="mt-1 max-w-prose text-muted">{t('names/holder_lead')}</p>
                                    <div className="mt-4 flex flex-wrap gap-2">{(['person', 'company'] as const).map((kind) => <Choice key={kind} name="kind" on={form.data.kind === kind} onChoose={() => form.setData('kind', kind)}>{t(`names/${kind}`)}</Choice>)}</div>
                                    <div className="mt-5 grid items-start gap-x-3 gap-y-5 sm:grid-cols-2">
                                        {form.data.kind === 'company' && <div className="sm:col-span-2"><Field label={t('names/company_name')} {...text('company')} maxLength={100} autoComplete="organization" /></div>}
                                        <Field label={t('names/person_name')} {...text('name')} maxLength={80} autoComplete="name" />
                                        <Field label={t('names/phone')} {...text('phone')} maxLength={20} inputMode="tel" autoComplete="tel" />
                                        <div className="sm:col-span-2"><Field label={t('names/mail')} hint={t('names/mail_hint')} {...text('mail')} type="email" maxLength={120} autoComplete="email" /></div>
                                        <div className="sm:col-span-2"><Field label={t('names/address')} {...text('address')} maxLength={120} autoComplete="street-address" /></div>
                                        <Field label={t('names/city')} {...text('city')} maxLength={60} autoComplete="address-level2" />
                                        <Field label={t('names/postcode')} {...text('postcode')} maxLength={4} inputMode="numeric" autoComplete="postal-code" />
                                    </div>
                                </fieldset>
                                <div className="mt-9 border-t-2 border-ink pt-4">
                                    <p className="flex flex-wrap items-baseline justify-between gap-x-6 text-h3 font-semibold"><span className="min-w-0 break-all">{chosen.name}</span><span className="tabular-nums">৳ {taka(chosen.first)}</span></p>
                                    <Button busy={form.processing} className="mt-4">{t('names/pay')}</Button>
                                    <p className="mt-3 max-w-prose text-small text-muted">{t('names/pay_note')}</p>
                                </div>
                            </>
                        )}
                    </form>
                )}
                {asked && <p className="mt-9 max-w-prose text-small text-muted">{t('names/bd')} <a href="https://bdia.btcl.com.bd" target="_blank" rel="noreferrer" className="inline-flex min-h-6 items-center text-ink underline underline-offset-4">{t('names/bd_link')}</a></p>}
            </div>
        </Shell>
    );
}
