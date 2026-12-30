import { Link } from '@inertiajs/react';
import { Thumb } from '@/kit/lists';
import { useShared, useText } from '@/kit/shared';
import { count, taka } from '@/kit/shop';
import { Accounts, Empty, type Frame, MissingNote } from './frame';

type Row = { id: number; name: string; photo: string | null; pieces: number; back: number; sales: number; goods: number; courier: number; ads: number; left: number };
type Props = Frame & { rows: Row[]; ads_left: number; missing: { cost: number; charge: number; damaged: number }; others: Record<string, number>; left: number };

const LOSERS = 3;

export default function Products({ rows, ads_left, missing, others, left, ...frame }: Props) {
    const { shop, seat } = useShared();
    const t = useText();
    const losers = rows.filter((row) => row.left < 0).slice(-LOSERS).reverse();
    const rest = Object.values(others).reduce((sum, amount) => sum + amount, 0);
    const cell = 'hidden py-2.5 pl-4 lg:table-cell';
    const minus = (amount: number) => `${amount < 0 ? '+' : '-'} ${taka(Math.abs(amount))}`;

    return (
        <Accounts {...frame} tab="products">
            <div className="mb-5 grid max-w-3xl gap-3">
                <MissingNote missing={missing} month={frame.month} />
                {losers.map((row) => (
                    <section key={row.id} className="rounded-box bg-bad-soft px-4 py-3.5">
                        <h2 className="flex items-baseline justify-between gap-4 font-semibold"><span className="wrap-anywhere">{t('profit/loses', { name: row.name })}</span><span className="whitespace-nowrap text-bad tabular-nums">- {taka(-row.left)}</span></h2>
                        <p className="mt-0.5 text-small">{t('profit/loses_why', { sales: taka(row.sales), goods: taka(row.goods), courier: taka(row.courier), ads: taka(row.ads) })}</p>
                    </section>
                ))}
            </div>
            {rows.length === 0 && <Empty missing={missing} />}
            {rows.length > 0 && (
                <table className="w-full border-collapse">
                    <thead>
                        <tr className="border-b border-ink text-right text-small text-muted">
                            <th scope="col" className="py-2 text-left font-normal">{t('col_product')}</th>
                            {(['pieces', 'back', 'sales', 'goods', 'courier', 'ads'] as const).map((name) => <th key={name} scope="col" className={`${cell} py-2 font-normal`}>{t(`profit/col/${name}`)}</th>)}
                            <th scope="col" className="py-2 pl-4 font-normal">{t('profit/col/left')}</th>
                            <th scope="col" className={`${cell} py-2 font-normal`}>{t('profit/col/each')}</th>
                        </tr>
                    </thead>
                    <tbody>
                        {rows.map((row) => (
                            <tr key={row.id} className="border-b border-line text-right tabular-nums">
                                <td className="py-2.5 text-left">
                                    <span className="flex items-center gap-3">
                                        <Thumb src={row.photo} className="h-14 w-11" />
                                        <span className="min-w-0">
                                            {seat?.may.includes('products') ? <Link href={`/s/${shop?.slug}/products/${row.id}`} className="relative font-semibold wrap-anywhere after:absolute after:-inset-x-1 after:-inset-y-2 hover:underline">{row.name}</Link> : <b className="font-semibold wrap-anywhere">{row.name}</b>}
                                            <span className="block text-small text-muted lg:hidden">{t('profit/col/pieces')} {count(row.pieces)}{row.back > 0 && `, ${t('profit/col/back')} ${count(row.back)}`}, {t('profit/col/sales')} {taka(row.sales)}</span>
                                        </span>
                                    </span>
                                </td>
                                <td className={cell}>{count(row.pieces)}</td>
                                <td className={cell}>{row.back > 0 && count(row.back)}</td>
                                <td className={cell}>{taka(row.sales)}</td>
                                <td className={cell}>{taka(row.goods)}</td>
                                <td className={cell}>{taka(row.courier)}</td>
                                <td className={cell}>{taka(row.ads)}</td>
                                <td className={`py-2.5 pl-4 font-semibold whitespace-nowrap ${row.left < 0 ? 'text-bad' : ''}`}>{row.left < 0 && '- '}{taka(Math.abs(row.left))}</td>
                                <td className={`${cell} text-muted`}>{row.pieces > 0 && `${row.left < 0 ? '- ' : ''}${taka(Math.round(Math.abs(row.left) / row.pieces / 100) * 100)}`}</td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            )}
            {rows.length > 0 && (
                <dl className="mt-5 tabular-nums sm:ml-auto sm:w-96">
                    {ads_left !== 0 && <div className="flex justify-between gap-4 py-1.5"><dt>{t('profit/ads_left')}</dt><dd className="whitespace-nowrap">{minus(ads_left)}</dd></div>}
                    {rest !== 0 && <div className="flex justify-between gap-4 py-1.5"><dt>{t('profit/others')}</dt><dd className="whitespace-nowrap">{minus(rest)}</dd></div>}
                    <div className={`flex items-baseline justify-between gap-4 border-t-4 border-double border-ink pt-2.5 text-h3 font-semibold ${left < 0 ? 'text-bad' : ''}`}><dt>{t(left < 0 ? 'profit/lost' : 'profit/same_end')}</dt><dd className="whitespace-nowrap">৳ {taka(Math.abs(left))}</dd></div>
                </dl>
            )}
        </Accounts>
    );
}
