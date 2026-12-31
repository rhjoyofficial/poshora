import { Link } from '@inertiajs/react';
import { ArrowLeftIcon } from '@phosphor-icons/react';
import { Nothing } from '@/kit/lists';
import { useShared, useText, when } from '@/kit/shared';
import { Shell } from '@/kit/shell';
import { taka } from '@/kit/shop';

type Row = { id: number; order: number; number: number; name: string; amount: number; why: 'silent' | 'differs' | 'no_place' | 'back'; at: string };

export default function Look({ rows }: { rows: Row[] }) {
    const { shop, locale } = useShared();
    const t = useText();
    const base = `/s/${shop?.slug}/orders`;

    return (
        <Shell title={t('pay/look_title')}>
            <Link href={base} className="-mt-2 inline-flex min-h-11 items-center gap-2 text-small font-semibold underline underline-offset-4"><ArrowLeftIcon size={18} aria-hidden />{t('orders')}</Link>
            {rows.length === 0 ? <Nothing title={t('pay/look_none')} hint={t('pay/look_none_hint')} /> : (
                <>
                    <p className="mb-4 max-w-xl text-muted">{t('pay/look_lead')}</p>
                    <ul className="max-w-3xl border-t border-ink">
                        {rows.map((row) => (
                            <li key={row.id} className="border-b border-line py-3.5">
                                <p className="flex flex-wrap justify-between gap-x-4"><b className="font-semibold wrap-anywhere">{row.name}</b><b className="font-semibold tabular-nums">৳ {taka(row.amount)}</b></p>
                                <p>{t(`pay/why/${row.why}`)}</p>
                                <p className="flex flex-wrap items-center gap-x-5 text-small text-muted"><Link href={`${base}/${row.order}`} className="inline-flex min-h-11 items-center font-semibold text-ink underline underline-offset-4">{t('order/number', { number: row.number })}</Link>{when(row.at, locale)}</p>
                            </li>
                        ))}
                    </ul>
                </>
            )}
        </Shell>
    );
}
