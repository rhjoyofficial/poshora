import { Link } from '@inertiajs/react';
import { CaretRightIcon } from '@phosphor-icons/react';
import { BinLink } from '@/kit/bin';
import { Badge, Nothing, Pages, Search, Thumb } from '@/kit/lists';
import { buttonClass } from '@/kit/parts';
import { useShared, useText } from '@/kit/shared';
import { Shell } from '@/kit/shell';
import { count, taka } from '@/kit/shop';

type State = 'live' | 'low' | 'out' | 'uncounted' | 'draft';
type Row = {
    id: number; name: string; photo: string | null; kinds: number; options: string[]; option: string | null; price: [number, number];
    cost?: [number, number] | null; on_hand: number; held: number; sold: number; state: State;
};
type Props = { tab: string; search: string; counts: Record<string, number>; products: Row[]; before: string | null; after: string | null };

const tones = { live: 'good', low: 'warn', out: 'bad', uncounted: 'warn', draft: 'quiet' } as const;
const quiet = ['low', 'uncounted', 'out', 'no_cost', 'draft'];

export default function Products({ tab, search, counts, products, before, after }: Props) {
    const { shop, seat } = useShared();
    const t = useText();
    const base = `/s/${shop?.slug}/products`;
    const costs = seat?.may.includes('costs') ?? false;
    const all = (counts.live ?? 0) + (counts.draft ?? 0);

    const range = ([from, to]: [number, number]) => (from === to ? taka(from) : t('price_from', { amount: taka(from) }));
    const kinds = (row: Row) => row.kinds === 1
        ? row.options[0] ?? ''
        : row.kinds <= 4 && row.options.length === row.kinds ? row.options.join(' / ') : t('kinds', { count: row.kinds });
    // "Everything sold" and "never counted" are not the same thing, so a number is only shown when somebody gave one.
    const stock = (row: Row) => (row.state === 'uncounted' ? t('state/uncounted') : row.state === 'out' ? t('state/out') : t('stock_is', { count: count(row.on_hand) }));

    const add = <Link href={`${base}/new`} className={buttonClass()}>{t('product_add')}</Link>;
    const bring = <Link href={`${base}/import`} className={buttonClass('plain')}>{t('import/short')}</Link>;

    if (all === 0) {
        return <Shell title={t('products')} action={add}><Nothing title={t('products_none')} hint={t('products_none_hint')} action={bring} /><BinLink kind="products" /></Shell>;
    }

    return (
        <Shell title={t('products')} action={<><Search value={search} label={t('search')} hint={t('search_hint')} keep={tab === 'live' ? {} : { tab }} />{bring}{add}</>}>
            <nav aria-label={t('col_state')} className="-mx-4 flex gap-6 overflow-x-auto [scrollbar-width:none] border-b border-line px-4 lg:mx-0 lg:px-0">
                {Object.entries(counts).filter(([name, number]) => name === tab || number > 0 || !quiet.includes(name)).map(([name, number]) => (
                    <Link
                        key={name} href={name === 'live' ? base : `${base}?tab=${name}`} aria-current={name === tab ? 'page' : undefined}
                        className="flex min-h-12 items-center whitespace-nowrap border-b-3 border-transparent text-muted hover:text-ink aria-[current=page]:border-ink aria-[current=page]:font-semibold aria-[current=page]:text-ink"
                    >
                        {t(`tab/${name}`)} {count(number)}
                    </Link>
                ))}
            </nav>

            {products.length === 0 && <Nothing title={t('products_none_found')} />}

            {products.length > 0 && (
                <table className="hidden w-full border-collapse lg:table">
                    <thead>
                        <tr className="border-b border-ink text-right text-small text-muted">
                            <th scope="col" className="py-2 text-left font-normal">{t('col_product')}</th>
                            <th scope="col" className="py-2 pl-4 font-normal">{t('col_price')}</th>
                            {costs && <th scope="col" className="py-2 pl-4 font-normal">{t('col_cost')}</th>}
                            <th scope="col" className="py-2 pl-4 font-normal">{t('col_stock')}</th>
                            <th scope="col" className="py-2 pl-4 font-normal">{t('col_held')}</th>
                            <th scope="col" className="py-2 pl-4 font-normal">{t('col_sold')}</th>
                            <th scope="col" className="w-40 py-2 pl-4 text-left font-normal">{t('col_state')}</th>
                        </tr>
                    </thead>
                    <tbody>
                        {products.map((row) => (
                            <tr key={row.id} className="relative border-b border-line text-right tabular-nums hover:bg-sunken">
                                <td className="py-2.5 text-left">
                                    <Link href={`${base}/${row.id}`} className="flex items-center gap-3 after:absolute after:inset-0">
                                        <Thumb src={row.photo} className="h-14 w-11" />
                                        <span className="min-w-0"><b className="block font-semibold wrap-anywhere">{row.name}</b><span className="text-small text-muted wrap-anywhere">{kinds(row)}</span></span>
                                    </Link>
                                </td>
                                <td className="pl-4">{range(row.price)}</td>
                                {costs && <td className="pl-4">{row.cost ? range(row.cost) : <span className="text-warn">{t('tab/no_cost')}</span>}</td>}
                                <td className="pl-4">{row.state === 'uncounted' && row.on_hand === 0 ? '' : count(row.on_hand)}</td>
                                <td className="pl-4">{count(row.held)}</td>
                                <td className="pl-4">{count(row.sold)}</td>
                                <td className="pl-4 text-left"><Badge tone={tones[row.state]}>{t(`state/${row.state}`)}</Badge></td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            )}

            <ul className="lg:hidden">
                {products.map((row) => (
                    <li key={row.id} className="border-b border-line">
                        <Link href={`${base}/${row.id}`} className="flex items-center gap-3.5 py-3">
                            <Thumb src={row.photo} className="h-20 w-16" />
                            <span className="min-w-0 flex-1">
                                <b className="block font-semibold wrap-anywhere">{row.name}</b>
                                <span className="block">৳ {range(row.price)}</span>
                                <span className={`block text-small wrap-anywhere ${{ good: 'text-muted', quiet: 'text-muted', warn: 'text-warn', bad: 'text-bad' }[tones[row.state]]}`}>
                                    {[stock(row), row.state === 'low' ? t('state/low') : kinds(row)].filter(Boolean).join(', ')}
                                </span>
                            </span>
                            <CaretRightIcon size={20} className="shrink-0" aria-hidden />
                        </Link>
                    </li>
                ))}
            </ul>

            {costs && tab === 'live' && !search && (counts.no_cost ?? 0) > 0 && (
                <section className="mt-6 max-w-md">
                    <h2 className="font-semibold">{t('no_cost_title', { count: count(counts.no_cost ?? 0) })}</h2>
                    <p className="text-small text-muted">{t('no_cost_why')}</p>
                    <Link href={`${base}?tab=no_cost`} className={`mt-3 ${buttonClass('plain')}`}>{t('no_cost_go')}</Link>
                </section>
            )}
            <Pages before={before} after={after} />
            <BinLink kind="products" />
        </Shell>
    );
}
