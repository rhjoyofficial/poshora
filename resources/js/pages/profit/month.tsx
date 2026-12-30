import { useText } from '@/kit/shared';
import { count, taka } from '@/kit/shop';
import { Accounts, Empty, type Frame, MissingNote } from './frame';

type Khata = {
    delivered: number; sales: number; goods: number; courier: number; back_orders: number; back: number; refused_orders: number; refused: number; kept: number; damaged: number;
    costs: Record<'ads' | 'packing' | 'staff' | 'rent' | 'other', number>; left: number; on_the_way: { orders: number; total: number }; missing: { cost: number; charge: number; damaged: number };
};

/** The month the way a shopkeeper writes it: what came in, each thing it cost, a double line, what is left. */
export default function Month({ khata, ...frame }: Frame & { khata: Khata }) {
    const t = useText();
    const costs = Object.entries(khata.costs).filter(([, amount]) => amount !== 0);
    const off = [
        ...(khata.kept > 0 ? [[t('profit/kept'), -khata.kept] as const] : []),
        ...(khata.back_orders > 0 ? [[t('profit/back', { count: count(khata.back_orders) }), khata.back] as const] : []),
        ...(khata.goods !== 0 ? [[t('profit/goods'), khata.goods] as const] : []),
        ...(khata.courier !== 0 ? [[t('profit/courier'), khata.courier] as const] : []),
        ...(khata.refused_orders > 0 ? [[t('profit/refused', { count: count(khata.refused_orders) }), khata.refused] as const] : []),
        ...(khata.damaged !== 0 ? [[t('profit/damaged'), khata.damaged] as const] : []),
        ...costs.map(([kind, amount]) => [t(`profit/kind/${kind}`), amount] as const),
    ];
    const lost = khata.left < 0;

    return (
        <Accounts {...frame} tab="month">
            <div className="grid gap-8 lg:grid-cols-[minmax(0,36rem)_minmax(0,22rem)] lg:gap-12">
                {khata.delivered === 0 && off.length === 0
                    ? <Empty missing={khata.missing} />
                    : (
                        <dl className="tabular-nums">
                            <div className="flex items-baseline justify-between gap-4 pb-2.5 text-h3 font-semibold"><dt>{t('profit/sales', { count: count(khata.delivered) })}</dt><dd className="whitespace-nowrap">{taka(khata.sales)}</dd></div>
                            {off.map(([label, amount]) => <div key={label} className="flex items-baseline justify-between gap-4 border-t border-line py-2.5"><dt>{label}</dt><dd className="whitespace-nowrap">{amount < 0 ? '+ ' : '- '}{taka(Math.abs(amount))}</dd></div>)}
                            <div className={`mt-1 flex items-baseline justify-between gap-4 border-t-4 border-double border-ink pt-3 text-h2 font-semibold ${lost ? 'text-bad' : ''}`}><dt>{t(lost ? 'profit/lost' : 'profit/left')}</dt><dd className="whitespace-nowrap">৳ {taka(Math.abs(khata.left))}</dd></div>
                        </dl>
                    )}
                <div className="grid content-start gap-6">
                    <MissingNote missing={khata.missing} month={frame.month} />
                    {khata.on_the_way.orders > 0 && (
                        <section>
                            <h2 className="flex items-baseline justify-between gap-4 font-semibold"><span>{t('profit/on_the_way')}</span><span className="tabular-nums">৳ {taka(khata.on_the_way.total)}</span></h2>
                            <p className="mt-0.5 text-small text-muted">{t('profit/on_the_way_hint', { count: count(khata.on_the_way.orders) })}</p>
                        </section>
                    )}
                </div>
            </div>
        </Accounts>
    );
}
