import { Link } from '@inertiajs/react';
import { Nothing } from '@/kit/lists';
import { buttonClass } from '@/kit/parts';
import { useShared, useText } from '@/kit/shared';
import { Shell } from '@/kit/shell';
import { count, taka } from '@/kit/shop';
import { LetGo } from './let-go';

type Row = { id: number; order: number | null; number: number; name: string; code: string | null; owed: number; collect: number; charge: number | null; paid: number; refused: boolean; days: number | null };

export default function Owed({ courier, dues }: { courier: string; dues: { owed: number; rows: Row[]; more: number } }) {
    const { shop } = useShared();
    const t = useText();
    const home = `/s/${shop?.slug}`;

    return (
        <Shell title={t('payouts/owed_by', { courier })} action={<Link href={`${home}/payouts`} className={buttonClass('plain')}>{t('payouts/title')}</Link>}>
            {dues.rows.length === 0 && <Nothing title={t('payouts/all_paid')} />}
            {dues.rows.length > 0 && (
                <div className="max-w-4xl">
                    <p className="flex items-baseline justify-between gap-4 pb-2.5 text-h3 font-semibold"><span>{t('payouts/owed')}</span><span className="tabular-nums">{dues.owed < 0 ? '- ' : ''}৳ {taka(Math.abs(dues.owed))}</span></p>
                    <ul className="border-t border-ink">
                        {dues.rows.map((row) => (
                            <li key={row.id} className="grid grid-cols-[1fr_auto] items-start gap-x-4 border-b border-line py-2.5">
                                <div className="min-w-0">
                                    {row.order ? <Link href={`${home}/orders/${row.order}`} className="relative font-semibold underline underline-offset-4 after:absolute after:-inset-x-1 after:-inset-y-2">{row.number}</Link> : <b className="font-semibold">{row.number}</b>} <span className="wrap-anywhere">{row.name}</span>
                                    <p className="text-small text-muted wrap-anywhere">{[row.code, row.refused ? t('payouts/came_back') : t('payouts/collect', { amount: taka(row.collect) }), row.charge !== null && t('payouts/charge_of', { amount: taka(row.charge) }), row.paid !== 0 && t('payouts/paid_of', { amount: taka(row.paid) })].filter(Boolean).join(', ')}</p>
                                    {row.charge === null && row.paid === 0 && <p className="text-small text-warn">{t('payouts/no_charge')}</p>}
                                    {row.owed > 0 && <LetGo parcel={row.id} number={row.number} owed={row.owed} />}
                                </div>
                                <div className="text-right"><b className="font-semibold tabular-nums">{row.owed < 0 ? '- ' : ''}{taka(Math.abs(row.owed))}</b>{row.days !== null && <p className={`text-small ${row.days > 7 ? 'text-bad' : 'text-muted'}`}>{row.days === 0 ? t('payouts/today') : t('payouts/days', { days: count(row.days) })}</p>}</div>
                            </li>
                        ))}
                    </ul>
                    {dues.more > 0 && <p className="pt-3 text-muted">{t('payouts/more', { count: count(dues.more) })}</p>}
                </div>
            )}
        </Shell>
    );
}
