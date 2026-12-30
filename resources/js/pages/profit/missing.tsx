import { useForm } from '@inertiajs/react';
import { useState } from 'react';
import { Nothing } from '@/kit/lists';
import { Button, Field } from '@/kit/parts';
import { useShared, useText } from '@/kit/shared';
import { count, full, taka } from '@/kit/shop';
import { Accounts, type Frame } from './frame';

type Size = { id: number; product_id: number; name: string; label: string; orders: number };
type Filled = { id: number; name: string; label: string; cost: number };
type Order = { id: number; number: number; total: number; refused: boolean };

export default function Missing({ sizes, orders, filled, most, ...frame }: Frame & { sizes: Size[]; orders: Order[]; filled: Filled[]; most: number }) {
    const t = useText();

    return (
        <Accounts {...frame} tab={null}>
            {sizes.length === 0 && orders.length === 0 && <Nothing title={t('profit/missing_none')} hint={t('profit/missing_none_hint')} />}
            <div className="grid max-w-3xl gap-10">
                {sizes.length > 0 && (
                    <section>
                        <h2 className="text-h3 font-semibold">{t('profit/no_cost')}</h2>
                        <p className="mt-0.5 mb-3 text-muted">{t('profit/no_cost_hint')}</p>
                        <ul className="border-t border-ink">{sizes.map((size) => <SizeCost key={size.id} good={size} to={`missing/${size.id}`} about={size.orders > 0 ? t('profit/no_cost_orders', { count: count(size.orders) }) : null} />)}</ul>
                    </section>
                )}
                {orders.length > 0 && <Charges key={orders.map((order) => order.id).join()} orders={orders} most={most} />}
                {filled.length > 0 && (
                    <section>
                        <h2 className="text-h3 font-semibold">{t('profit/filled')}</h2>
                        <p className="mt-0.5 mb-3 text-muted">{t('profit/filled_hint')}</p>
                        <ul className="border-t border-ink">{filled.map((one) => <SizeCost key={one.id} good={one} to={`filled/${one.id}`} about={t('profit/filled_now', { cost: taka(one.cost) })} />)}</ul>
                    </section>
                )}
            </div>
        </Accounts>
    );
}

function SizeCost({ good, to, about }: { good: { name: string; label: string }; to: string; about: string | null }) {
    const { shop } = useShared();
    const t = useText();
    const form = useForm({ cost: '' });

    return (
        <li className="border-b border-line py-3">
            <form noValidate onSubmit={(event) => { event.preventDefault(); form.post(`/s/${shop?.slug}/accounts/${to}`, { preserveScroll: true, onSuccess: () => form.reset() }); }} className="grid items-start gap-x-4 gap-y-2 sm:grid-cols-[1fr_11rem_auto]">
                <p className="min-w-0"><b className="block font-semibold wrap-anywhere">{full(good)}</b>{about && <span className="text-small text-muted tabular-nums">{about}</span>}</p>
                <Field label={t('profit/cost_one')} {...(form.errors.cost ? { error: form.errors.cost } : {})} after={t('taka')} inputMode="decimal" maxLength={20} autoComplete="off" className="tabular-nums" value={form.data.cost} onChange={(event) => form.setData('cost', event.target.value)} />
                <Button look="plain" busy={form.processing} aria-label={`${t('save')}: ${full(good)}`} className="sm:mt-6.5">{t('save')}</Button>
            </form>
        </li>
    );
}

/** One charge for many orders, as a courier usually takes the same for each of them. */
function Charges({ orders, most }: { orders: Order[]; most: number }) {
    const { shop } = useShared();
    const t = useText();
    const [picked, setPicked] = useState<number[]>([]);
    const form = useForm({ charge: '' });
    const box = 'size-5 shrink-0 accent-ink';
    const flip = (id: number) => setPicked((now) => (now.includes(id) ? now.filter((one) => one !== id) : [...now, id]));

    return (
        <section>
            <h2 className="text-h3 font-semibold">{t('profit/no_charge')}</h2>
            <p className="mt-0.5 mb-3 text-muted">{t('profit/no_charge_hint')}</p>
            <form noValidate onSubmit={(event) => { event.preventDefault(); form.transform((now) => ({ ...now, orders: picked })); form.post(`/s/${shop?.slug}/accounts/charges`, { preserveScroll: true }); }}>
                <label className="flex min-h-12 cursor-pointer items-center gap-3 border-b border-ink font-semibold"><input type="checkbox" className={box} checked={picked.length === orders.length} onChange={() => setPicked(picked.length === orders.length ? [] : orders.map((order) => order.id))} />{t('profit/pick_all')}</label>
                <ul>
                    {orders.map((order) => (
                        <li key={order.id} className="border-b border-line">
                            <label className="flex min-h-12 cursor-pointer items-center gap-3 tabular-nums hover:bg-sunken"><input type="checkbox" className={box} checked={picked.includes(order.id)} onChange={() => flip(order.id)} /><span className="flex-1">{t('order/number', { number: order.number })}{order.refused && <span className="text-small text-bad">, {t('profit/came_back')}</span>}</span><span>{taka(order.total)}</span></label>
                        </li>
                    ))}
                </ul>
                {orders.length >= most && <p className="mt-2 text-small text-muted">{t('profit/no_charge_most', { count: most })}</p>}
                <div className="sticky bottom-15 grid grid-cols-[1fr_auto] items-start gap-3 border-t border-line bg-bg py-3 lg:bottom-0">
                    <Field label={t('profit/charge_each')} {...(form.errors.charge ? { error: form.errors.charge } : {})} after={t('taka')} inputMode="decimal" maxLength={20} autoComplete="off" className="tabular-nums" value={form.data.charge} onChange={(event) => form.setData('charge', event.target.value)} />
                    <Button busy={form.processing} disabled={picked.length === 0} className="mt-6.5">{t('profit/charge_go', { count: picked.length })}</Button>
                </div>
            </form>
        </section>
    );
}
