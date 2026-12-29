import { Link, useForm } from '@inertiajs/react';
import { PhoneIcon } from '@phosphor-icons/react';
import { Badge, Pages, Thumb } from '@/kit/lists';
import { Area, Button, buttonClass } from '@/kit/parts';
import { useShared, useText, when } from '@/kit/shared';
import { Shell } from '@/kit/shell';
import { count, taka } from '@/kit/shop';
import { type State, tones } from './kinds';

type Props = {
    customer: { id: number; name: string; phone: string; address: string | null; bought: number; took: number; parcels: number; first: string | null };
    orders: { id: number; number: number; state: State; total: number; at: string; goods: string[]; photo: string | null }[];
    notes: { id: number; text: string; by: string | null; at: string }[];
    before: string | null; after: string | null;
};

export default function Customer({ customer, orders, notes, before, after }: Props) {
    const { shop, seat, locale } = useShared();
    const t = useText();
    const home = `/s/${shop?.slug}`;
    const writes = seat?.may.includes('orders') ?? false;
    const form = useForm({ text: '' });
    const fact = (label: string, value: string) => <div><dt className="text-small text-muted">{label}</dt><dd className="font-semibold tabular-nums">{value}</dd></div>;
    const row = (order: Props['orders'][number]) => (
        <>
            <Thumb src={order.photo} className="h-12 w-9.5" />
            <span className="min-w-0 flex-1">
                <span className="block font-semibold wrap-anywhere">{order.goods.join(', ')}</span>
                <span className="text-small text-muted">{t('order/number', { number: order.number })}, {when(order.at, locale)}</span>
            </span>
            <span className="grid shrink-0 justify-items-end gap-1"><span className="font-semibold tabular-nums">{taka(order.total)}</span><Badge tone={tones[order.state]}>{t(`order/tabs/${order.state}`)}</Badge></span>
        </>
    );

    return (
        <Shell title={customer.name} action={writes && <Link href={`${home}/orders/new?customer=${customer.id}`} className={buttonClass()}>{t('order/new')}</Link>}>
            <div className="grid gap-8 lg:grid-cols-[7fr_4fr] lg:gap-12">
                <section className="min-w-0">
                    <a href={`tel:+88${customer.phone}`} className="inline-flex min-h-12 items-center gap-2 text-h3 font-semibold tabular-nums"><PhoneIcon size={20} aria-hidden />{customer.phone}</a>
                    {customer.address && <p className="text-muted wrap-anywhere">{customer.address}</p>}
                    <dl className="mt-4 grid grid-cols-2 gap-4 border-y border-line py-4 lg:grid-cols-3">
                        {fact(t('customer/took'), customer.parcels === 0 ? t('customer/no_parcels') : t('customer/took_of', { took: count(customer.took), all: count(customer.parcels) }))}
                        {fact(t('customer/bought'), taka(customer.bought))}
                        {customer.first && fact(t('customer/first'), when(customer.first, locale).split(',')[0] ?? '')}
                    </dl>
                    <h2 className="mt-6 text-h3 font-semibold">{t('customer/earlier')}</h2>
                    <ul className="mt-1 border-t border-ink">
                        {orders.map((order) => (
                            <li key={order.id} className="border-b border-line">
                                {writes ? <Link href={`${home}/orders/${order.id}`} className="flex items-center gap-3 py-2.5 hover:bg-sunken">{row(order)}</Link> : <span className="flex items-center gap-3 py-2.5">{row(order)}</span>}
                            </li>
                        ))}
                    </ul>
                    <Pages before={before} after={after} />
                </section>
                <section className="min-w-0">
                    <form noValidate onSubmit={(event) => { event.preventDefault(); form.post(`${home}/customers/${customer.id}/note`, { preserveScroll: true, onSuccess: () => form.reset() }); }}>
                        <Area label={t('customer/note_add')} hint={t('customer/note_hint')} error={form.errors.text} maxLength={300} rows={2} value={form.data.text} onChange={(event) => form.setData('text', event.target.value)} />
                        <Button look="plain" busy={form.processing} disabled={form.data.text.trim() === ''} className="mt-3">{t('save')}</Button>
                    </form>
                    <ul className="mt-4">
                        {notes.map((note) => <li key={note.id} className="border-t border-line py-3"><p className="wrap-anywhere">{note.text}</p><p className="text-small text-muted">{[note.by, when(note.at, locale)].filter(Boolean).join(', ')}</p></li>)}
                    </ul>
                </section>
            </div>
        </Shell>
    );
}
