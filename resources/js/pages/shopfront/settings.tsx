import { Link, router, useForm } from '@inertiajs/react';
import { useRef } from 'react';
import { Button, buttonClass, Choice, Field, Switch, SwitchLine } from '@/kit/parts';
import { useFirstError, useShared, useText } from '@/kit/shared';
import { Shell, Stale } from '@/kit/shell';

const contacts = ['phone', 'email', 'address', 'hours', 'licence'] as const;
type Contact = (typeof contacts)[number];
type Values = Record<Contact, string> & Record<`show_${Contact}`, boolean> & { delivery_dhaka: string; delivery_outside: string; free_from: string; keep_unfinished: boolean; advance_on: boolean; advance_under: string; advance_after: string; bill_foot: string; return_days: string; ahead: string; ahead_amount: string; seen: string };

const aheads = ['nothing', 'delivery', 'sum', 'percent', 'all'];
const longest = { phone: 30, email: 160, address: 160, hours: 60, licence: 60 };
const hinted = ['phone', 'hours'];

export default function Settings({ values, can_pay, calls, woo }: { values: Values; can_pay: boolean; calls: boolean; woo: boolean }) {
    const { shop, seat } = useShared();
    const t = useText();
    const base = `/s/${shop?.slug}`;
    const form = useForm<Values>(values);
    useFirstError(form.errors);
    const { data, processing } = form;
    const errors = form.errors as Record<string, string | undefined>;

    const save = () => form.post(`${base}/settings`, {
        preserveScroll: true,
        // From here on this page shows the newest values, so it gets their sign.
        onSuccess: (page) => form.setData((page.props as unknown as { values: Values }).values),
    });
    const money = (name: 'delivery_dhaka' | 'delivery_outside' | 'free_from', hint?: string) => (
        <Field label={t(name)} hint={hint} error={errors[name]} after={t('taka')} inputMode="decimal" maxLength={20} autoComplete="off" className="tabular-nums" value={data[name]} onChange={(event) => form.setData(name, event.target.value)} />
    );

    return (
        <Shell title={t('settings')} action={<nav className="flex flex-wrap gap-x-5">{([['settings/shop', 'details/title'], ['settings/daily', 'daily/title'], ['ads', 'ads/title'], ...(calls && seat?.may.includes('orders') ? [['calls', 'call/title'] as const] : []), ['sms/texts', 'sms/texts_title'], ...(woo ? [['woo', 'woo/title'] as const] : []), ...(seat?.may.includes('billing') ? [['pay', 'pay/title'] as const, ['plan', 'plan/title'] as const, ['balance', 'balance/title'] as const] : []), ...(seat?.may.includes('close_shop') ? [['data', 'leaving/title'] as const] : [])] as const).map(([to, name]) => <Link key={to} href={`${base}/${to}`} className="inline-flex min-h-11 min-w-11 items-center text-small font-semibold underline underline-offset-4">{t(name)}</Link>)}</nav>}>
            <form noValidate onSubmit={(event) => { event.preventDefault(); save(); }}>
                <div className="grid gap-9 lg:grid-cols-2 lg:gap-12">
                    <section>
                        <h2 className="text-h3 font-semibold">{t('contacts_title')}</h2>
                        <p className="text-small text-muted">{t('contacts_lead')}</p>
                        <ul className="mt-3">
                            {contacts.map((name) => {
                                const shown = data[`show_${name}`];
                                const title = t(`contact/${name}`);

                                return (
                                    <li key={name} className="grid grid-cols-[1fr_auto] items-start gap-x-4 border-t border-line py-4">
                                        <Field
                                            label={title} hint={hinted.includes(name) ? t(`contact_hint/${name}`) : undefined} error={errors[name]} maxLength={longest[name]} autoComplete="off"
                                            inputMode={name === 'phone' ? 'tel' : name === 'email' ? 'email' : 'text'} value={data[name]} onChange={(event) => form.setData(name, event.target.value)}
                                        />
                                        <span className="mt-7.5 grid min-h-12 w-18 content-center justify-items-end gap-0.5">
                                            <Switch on={shown} label={t('contact_show', { name: title })} onChange={(on) => form.setData(`show_${name}`, on)} />
                                            <span className={`text-tiny ${shown ? 'text-good' : 'text-muted'}`}>{t(shown ? 'contact_seen' : 'contact_hidden')}</span>
                                        </span>
                                    </li>
                                );
                            })}
                        </ul>
                    </section>

                    <section className="grid content-start gap-5">
                        <h2 className="text-h3 font-semibold">{t('delivery_title')}</h2>
                        <div className="grid grid-cols-2 items-start gap-3">{money('delivery_dhaka')}{money('delivery_outside')}</div>
                        {money('free_from', t('free_from_hint'))}
                        <SwitchLine title={t('unfinished_title')} hint={t('unfinished_hint')} on={data.keep_unfinished} onChange={(on) => form.setData('keep_unfinished', on)} />
                        <h2 className="mt-4 text-h3 font-semibold">{t('orders_rules')}</h2>
                        <fieldset>
                            <legend className="font-semibold">{t('ahead_title')}</legend>
                            <p className="mb-2.5 text-small text-muted">{t('ahead_hint')}</p>
                            <div className="flex flex-wrap gap-2">{aheads.map((one) => <Choice key={one} name="ahead" on={data.ahead === one} onChoose={() => form.setData({ ...data, ahead: one, ahead_amount: one === values.ahead ? values.ahead_amount : '' })}>{t(`ahead/${one}`)}</Choice>)}</div>
                            {data.ahead !== 'nothing' && !can_pay && <p className="mt-2.5 rounded-box bg-warn-soft px-3.5 py-3 text-small">{t('ahead_no_way')}</p>}
                        </fieldset>
                        {(data.ahead === 'sum' || data.ahead === 'percent') && <Field label={t(`ahead_${data.ahead}`)} error={errors.ahead_amount} after={t(data.ahead === 'sum' ? 'taka' : 'percent_mark')} inputMode="decimal" maxLength={20} autoComplete="off" className="tabular-nums" value={data.ahead_amount} onChange={(event) => form.setData('ahead_amount', event.target.value)} />}
                        <SwitchLine title={t('advance_title')} hint={t('advance_hint')} on={data.advance_on} onChange={(on) => form.setData('advance_on', on)} />
                        {data.advance_on && (
                            <div className="grid grid-cols-2 items-start gap-3">
                                <Field label={t('advance_under')} error={errors.advance_under} after={t('percent_mark')} inputMode="numeric" maxLength={6} autoComplete="off" className="tabular-nums" value={data.advance_under} onChange={(event) => form.setData('advance_under', event.target.value)} />
                                <Field label={t('advance_after')} error={errors.advance_after} after={t('advance_parcels')} inputMode="numeric" maxLength={6} autoComplete="off" className="tabular-nums" value={data.advance_after} onChange={(event) => form.setData('advance_after', event.target.value)} />
                            </div>
                        )}
                        <Field label={t('bill_foot')} hint={t('bill_foot_hint')} error={errors.bill_foot} maxLength={120} autoComplete="off" value={data.bill_foot} onChange={(event) => form.setData('bill_foot', event.target.value)} />
                        <Field label={t('return_days')} hint={t('return_days_hint')} error={errors.return_days} after={t('return_days_unit')} inputMode="numeric" maxLength={6} autoComplete="off" className="tabular-nums" value={data.return_days} onChange={(event) => form.setData('return_days', event.target.value)} />
                    </section>
                </div>
                <div className="mt-6">
                    {errors.seen && <Stale text={errors.seen} reload={`${base}/settings`} />}
                    <Button busy={processing}>{t('save')}</Button>
                </div>
            </form>
            {seat?.may.includes('close_shop') && shop?.status !== 'draft' && <OpenOrClosed base={base} open={shop?.status === 'live'} />}
            {seat?.may.includes('close_shop') && (
                <section className="mt-10 max-w-xl border-t border-line pt-4">
                    <h2 className="text-h3 font-semibold">{t('shops/another')}</h2>
                    <p className="mb-3 text-muted">{t('shops/another_hint')}</p>
                    <Link href="/start" className={buttonClass('plain')}>{t('new_shop')}</Link>
                </section>
            )}
        </Shell>
    );
}

function OpenOrClosed({ base, open }: { base: string; open: boolean }) {
    const t = useText();
    const box = useRef<HTMLDialogElement>(null);
    const form = useForm({});
    const problem = (form.errors as Record<string, string | undefined>).open;

    return (
        <section className="mt-10 max-w-xl border-t-2 border-ink pt-4">
            <h2 className="text-h3 font-semibold">{t(open ? 'shop_open_title' : 'shop_closed_title')}</h2>
            <p className="mb-3 text-muted">{t(open ? 'shop_open_hint' : 'shop_closed_hint')}</p>
            {problem && <p role="alert" className="mb-2 text-small text-bad">{problem}</p>}
            {open
                ? <Button type="button" look="plain" onClick={() => box.current?.showModal()}>{t('shop_pause')}</Button>
                : <Button type="button" busy={form.processing} onClick={() => form.post(`${base}/open`, { preserveScroll: true })}>{t('shop_open_go')}</Button>}
            <dialog ref={box} aria-labelledby="pause-text" className="m-auto w-[min(26rem,calc(100vw-2rem))] rounded-box bg-surface p-5 text-ink backdrop:bg-black/50">
                <p id="pause-text">{t('shop_pause_sure')}</p>
                <div className="mt-5 grid grid-cols-2 gap-2.5">
                    <Button type="button" look="plain" onClick={() => box.current?.close()}>{t('cancel')}</Button>
                    <Button type="button" onClick={() => { box.current?.close(); router.post(`${base}/pause`, {}, { preserveScroll: true }); }}>{t('shop_pause')}</Button>
                </div>
            </dialog>
        </section>
    );
}
