import { Link, useForm } from '@inertiajs/react';
import { PhoneIcon } from '@phosphor-icons/react';
import { Badge, Pages, Thumb } from '@/kit/lists';
import { Area, Button, SwitchLine, buttonClass } from '@/kit/parts';
import { useShared, useText, when } from '@/kit/shared';
import { Shell } from '@/kit/shell';
import { count, taka } from '@/kit/shop';
import { type Box, CallsBox } from '../calls/box';
import { type State, tones } from './kinds';

type Props = {
    customer: { id: number; name: string; phone: string; address: string | null; bought: number; took: number; parcels: number; first: string | null; no_sms: 'buyer' | 'shop' | null };
    orders: { id: number; number: number; state: State; total: number; at: string; goods: string[]; photo: string | null }[];
    notes: { id: number; text: string; by: string | null; at: string }[];
    before: string | null; after: string | null; calls: Box | null;
};

export default function Customer({ customer, orders, notes, before, after, calls }: Props) {
    const { shop, seat, locale } = useShared();
    const t = useText();
    const home = `/s/${shop?.slug}`;
    const writes = seat?.may.includes('orders') ?? false;
    const form = useForm({ text: '' });
    const sms = useForm({});
    const smsProblem = (sms.errors as Record<string, string | undefined>).on;
    const fact = (label: string, value: string) => <div className="flex items-baseline justify-between gap-4 border-b border-line py-2.5"><dt>{label}</dt><dd className="text-right font-semibold tabular-nums">{value}</dd></div>;
    const columns = 'lg:grid lg:grid-cols-[3.5rem_1fr_6.5rem_5rem_6rem] lg:gap-4';
    const row = (order: Props['orders'][number]) => (
        <>
            <span className="hidden font-semibold tabular-nums lg:block">{order.number}</span>
            <span className="flex min-w-0 flex-1 items-center gap-3">
                <Thumb src={order.photo} className="h-14 w-11" />
                <span className="min-w-0">
                    <span className="block font-semibold wrap-anywhere">{order.goods.join(', ')}</span>
                    <span className="text-small text-muted lg:hidden">{t('order/number', { number: order.number })}, {when(order.at, locale)}</span>
                </span>
            </span>
            <span className="hidden lg:block">{when(order.at, locale).split(',')[0]}</span>
            <span className="grid shrink-0 justify-items-end gap-1 lg:contents">
                <span className="font-semibold tabular-nums lg:text-right lg:font-normal">{taka(order.total)}</span>
                <span><Badge tone={tones[order.state]}>{t(`order/tabs/${order.state}`)}</Badge></span>
            </span>
        </>
    );

    return (
        <Shell title={customer.name} action={writes && <Link href={`${home}/orders/new?customer=${customer.id}`} className={buttonClass()}>{t('order/new')}</Link>}>
            <div className="grid gap-8 lg:grid-cols-[20rem_1fr] lg:grid-rows-[auto_1fr] lg:gap-x-10">
                <section className="min-w-0">
                    <a href={`tel:+88${customer.phone}`} className="inline-flex min-h-12 items-center gap-2 text-h3 font-semibold tabular-nums"><PhoneIcon size={20} aria-hidden />{customer.phone.replace(/^(\d{5})/, '$1-')}</a>
                    {customer.address && <p className="text-muted wrap-anywhere">{customer.address}</p>}
                    <dl className="mt-3">
                        {fact(t('customer/bought'), `৳ ${taka(customer.bought)}`)}
                        {fact(t('customer/took'), customer.parcels === 0 ? t('customer/no_parcels') : t('customer/took_of', { took: count(customer.took), all: count(customer.parcels) }))}
                        {customer.first && fact(t('customer/first'), when(customer.first, locale).split(',')[0] ?? '')}
                    </dl>
                    {customer.no_sms === 'buyer'
                        ? <p className="border-b border-line py-3"><b className="block font-semibold">{t('sms/buyer_off')}</b><span className="text-small text-muted">{t('sms/buyer_off_hint')}</span></p>
                        : <div className="-mt-px"><SwitchLine title={t('sms/customer')} hint={t('sms/customer_hint')} on={customer.no_sms === null} onChange={(on) => { sms.transform(() => ({ on })); sms.post(`${home}/customers/${customer.id}/sms`, { preserveScroll: true }); }} /></div>}
                    {smsProblem && <p role="alert" className="mt-1.5 text-small text-bad">{smsProblem}</p>}
                    {calls && <div className="mt-5"><CallsBox box={calls} buyer={{ phone: customer.phone, name: customer.name }} /></div>}
                </section>
                <section className="min-w-0 lg:col-start-2 lg:row-span-2 lg:row-start-1">
                    <h2 className="text-h3 font-semibold">{t('customer/earlier')}</h2>
                    <p aria-hidden className={`hidden pt-2 pb-1.5 text-small text-muted ${columns}`}>
                        <span>{t('orders')}</span><span>{t('order/goods')}</span><span>{t('order/date')}</span><span className="text-right">{t('order/total')}</span><span>{t('col_state')}</span>
                    </p>
                    <ul className="mt-1 border-t border-ink lg:mt-0">
                        {orders.map((order) => {
                            const look = `flex items-center gap-3 py-2.5 ${columns} lg:items-center`;

                            return (
                                <li key={order.id} className="border-b border-line">
                                    {writes ? <Link href={`${home}/orders/${order.id}`} className={`${look} hover:bg-sunken`}>{row(order)}</Link> : <span className={look}>{row(order)}</span>}
                                </li>
                            );
                        })}
                    </ul>
                    <Pages before={before} after={after} />
                </section>
                <section className="min-w-0">
                    <form noValidate onSubmit={(event) => { event.preventDefault(); form.post(`${home}/customers/${customer.id}/note`, { preserveScroll: true, onSuccess: () => form.reset() }); }}>
                        <Area label={t('customer/note_add')} hint={t('customer/note_hint')} error={form.errors.text} maxLength={300} rows={2} value={form.data.text} onChange={(event) => form.setData('text', event.target.value)} />
                        <Button look="plain" busy={form.processing} disabled={form.data.text.trim() === ''} className="mt-3">{t('save')}</Button>
                    </form>
                    <ul className="mt-4 grid gap-2.5">
                        {notes.map((note) => <li key={note.id} className="rounded-box bg-brand-soft px-3.5 py-3"><p className="wrap-anywhere">{note.text}</p><p className="text-small text-muted">{[note.by, when(note.at, locale)].filter(Boolean).join(', ')}</p></li>)}
                    </ul>
                </section>
            </div>
        </Shell>
    );
}
