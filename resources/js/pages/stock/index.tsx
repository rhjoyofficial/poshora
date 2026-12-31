import { Link } from '@inertiajs/react';
import { CaretRightIcon } from '@phosphor-icons/react';
import { Nothing, Pages, Search, Thumb } from '@/kit/lists';
import { buttonClass } from '@/kit/parts';
import { useShared, useText } from '@/kit/shared';
import { Shell } from '@/kit/shell';
import { count } from '@/kit/shop';

export type StockLine = { id: number; product_id: number; name: string; label: string; sku: string | null; photo: string | null; on_hand: number; held: number; counted: boolean; low: boolean };

export default function Stock({ search, variants, before, after }: { search: string; variants: StockLine[]; before: string | null; after: string | null }) {
    const { shop } = useShared();
    const t = useText();
    const base = `/s/${shop?.slug}/stock`;

    if (variants.length === 0 && !search && !before) {
        return <Shell title={t('stock')}><Nothing title={t('products_none')} hint={t('stock_none')} action={<Link href={`/s/${shop?.slug}/products/new`} className={buttonClass()}>{t('product_add')}</Link>} /></Shell>;
    }

    const tone = (line: StockLine) => (!line.counted ? 'text-warn' : line.on_hand - line.held <= 0 ? 'text-bad' : line.low ? 'text-warn' : '');

    return (
        <Shell title={t('stock')} action={<><Search value={search} label={t('search')} hint={t('search_hint')} /><Link href={`${base}/sheets`} className={buttonClass()}>{t('stock_count')}</Link></>}>
            {variants.length === 0 && <Nothing title={t('products_none_found')} />}
            {variants.length > 0 && (
                <table className="w-full border-collapse">
                    <thead>
                        <tr className="border-b border-ink text-right text-small text-muted">
                            <th scope="col" className="py-2 text-left font-normal">{t('col_product')}</th>
                            <th scope="col" className="hidden py-2 pl-4 font-normal sm:table-cell">{t('in_hand')}</th>
                            <th scope="col" className="hidden py-2 pl-4 font-normal sm:table-cell">{t('held')}</th>
                            <th scope="col" className="py-2 pl-4 font-normal">{t('can_sell')}</th>
                            <th className="w-8"><span className="sr-only">{t('moves_title')}</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        {variants.map((line) => (
                            <tr key={line.id} className="relative border-b border-line text-right tabular-nums hover:bg-sunken">
                                <td className="py-2.5 text-left">
                                    <Link href={`${base}/${line.id}`} className="flex items-center gap-3 after:absolute after:inset-0">
                                        <Thumb src={line.photo} className="h-14 w-11" />
                                        <span className="min-w-0"><b className="block font-semibold wrap-anywhere">{line.name}</b><span className="text-small text-muted wrap-anywhere">{[line.label, line.sku].filter(Boolean).join(', ')}</span></span>
                                    </Link>
                                </td>
                                <td className="hidden pl-4 sm:table-cell">{line.counted ? count(line.on_hand) : ''}</td>
                                <td className="hidden pl-4 sm:table-cell">{count(line.held)}</td>
                                <td className={`pl-4 font-semibold ${tone(line)}`}>{line.counted ? count(line.on_hand - line.held) : t('state/uncounted')}</td>
                                <td><CaretRightIcon size={18} className="ml-auto text-muted" aria-hidden /></td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            )}
            <Pages before={before} after={after} />
        </Shell>
    );
}
