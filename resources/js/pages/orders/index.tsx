import { Link, router } from '@inertiajs/react';
import { ChatTextIcon, PrinterIcon } from '@phosphor-icons/react';
import { useEffect, useRef } from 'react';
import { BinLink } from '@/kit/bin';
import { Badge, Nothing, Pages, Search } from '@/kit/lists';
import { buttonClass } from '@/kit/parts';
import { shortly, useAsked, useShared, useText } from '@/kit/shared';
import { Shell } from '@/kit/shell';
import { count, taka } from '@/kit/shop';
import type { Box } from '../couriers/parcel';
import type { NewsBox } from '../messages/box';
import type { Earned } from '../profit/earned';
import type { Asked } from '../returns/asked';
import { type Mark as Marked, type Order, type Row, type State, tones } from './kinds';
import { type Box as Calls } from '../calls/box';
import { OneOrder } from './one';

type Props = { tab: State; search: string; keep: string; counts: Partial<Record<State, number>>; unfinished: number | null; rows: Row[]; before: string | null; after: string | null; order: Order | null; courier: Box | null; sms: NewsBox | null; calls: Calls | null; earned: Earned | null; asked: Asked[]; asking: number; marks: Marked[]; mark: Marked | null; tags: { id: number; name: string }[]; tag: number | null };

const newsOf: Partial<Record<State, string>> = { confirmed: 'confirmed', packed: 'confirmed', sent: 'sent', delivered: 'delivered' };

/** On a computer the list and one order stand side by side. On a phone they are two pages. */
export default function Orders({ tab, search, keep, counts, unfinished, rows, before, after, order, courier, sms, calls, earned, asked, asking, marks, mark, tags, tag }: Props) {
    const { shop, seat } = useShared();
    const t = useText();
    const base = `/s/${shop?.slug}/orders`;
    const writes = seat?.may.includes('orders') ?? false;
    const ever = Object.values(counts).some((number) => number > 0);
    const wide = search !== '' || tag !== null;
    const tells = writes && !wide && tab in newsOf && rows.length > 0;
    const prints = !wide && (tab === 'confirmed' || tab === 'packed') && rows.length > 0;

    const sought = useAsked();
    const actions = (
        <>
            <Search key={tab} value={search} label={t('search')} hint={t('order/search_hint')} keep={{ tab, ...(mark ? { mark } : {}), ...(tag ? { tag: String(tag) } : {}) }} />
            {writes && (
                <div className="flex w-full gap-2.5 lg:w-auto lg:gap-3">
                    <Link href={`${base}/message`} className={`${buttonClass('plain')} flex-1 whitespace-nowrap max-lg:px-2! lg:flex-none`}>{t('order/from_message')}</Link>
                    <Link href={`${base}/new`} className={`${buttonClass()} flex-1 whitespace-nowrap max-lg:px-2! lg:flex-none`}>{t('order/new')}</Link>
                </div>
            )}
        </>
    );

    return (
        <Shell title={t('orders')} action={actions} bare={order !== null}>
            <div className={order ? 'hidden lg:block' : ''}>
                <Tabs tab={wide ? null : tab} counts={counts} unfinished={unfinished} asking={asking} base={base} />
            </div>
            <div className="lg:grid lg:grid-cols-[minmax(20rem,5fr)_7fr]">
                <section aria-label={t('orders')} className={`min-w-0 lg:border-r lg:border-line ${order ? 'hidden lg:block' : ''}`}>
                    {marks.length + tags.length > 0 && <Only marks={marks} tags={tags} chosen={mark ? `mark=${mark}` : tag ? `tag=${tag}` : ''} here={`${base}?tab=${tab}${search ? `&q=${encodeURIComponent(sought)}` : ''}`} />}
                    {rows.length === 0 && (search || mark || tag
                        ? <Nothing title={t('order/none_found')} />
                        : <Nothing title={t(ever ? 'order/none' : 'order/none_ever')} {...(ever ? {} : { hint: t('order/none_ever_hint') })} />)}
                    <ul>
                        {rows.map((row) => <OrderRow key={row.id} row={row} href={`${base}/${row.id}?${keep}`} open={row.id === order?.id} />)}
                    </ul>
                    <div className="lg:pr-4">
                        <Pages before={before} after={after} />
                        {writes && !wide && (tab === 'new' || tab === 'cancelled') && <BinLink kind="orders" />}
                        {prints && <a href={`${base}/print?paper=label&ids=${rows.map((row) => row.id).join(',')}`} className="mt-3 mr-6 inline-flex min-h-12 items-center gap-2 font-semibold underline underline-offset-4"><PrinterIcon size={20} aria-hidden />{t('order/print_page')}</a>}
                        {tells && <Link href={`/s/${shop?.slug}/sms?news=${newsOf[tab]}`} className="mt-3 mr-6 inline-flex min-h-12 items-center gap-2 font-semibold underline underline-offset-4"><ChatTextIcon size={20} aria-hidden />{t('sms/page')}</Link>}
                    </div>
                </section>
                <section className={`min-w-0 ${order ? '' : 'hidden lg:block'}`}>
                    {order ? <OneOrder key={order.id} order={order} courier={courier} sms={sms} calls={calls} earned={earned} asked={asked} keep={keep} base={base} /> : rows.length > 0 && <p className="p-8 text-muted">{t('order/choose')}</p>}
                </section>
            </div>
        </Shell>
    );
}

function Tabs({ tab, counts, unfinished, asking, base }: { tab: State | null; counts: Partial<Record<State, number>>; unfinished: number | null; asking: number; base: string }) {
    const t = useText();
    const line = useRef<HTMLElement>(null);
    const look = 'flex min-h-12 shrink-0 items-center gap-1.5 border-b-[3px] border-transparent whitespace-nowrap text-muted hover:text-ink aria-[current=page]:border-ink aria-[current=page]:font-semibold aria-[current=page]:text-ink';

    // On a phone the open tab may stand outside the screen.
    useEffect(() => { line.current?.querySelector('[aria-current=page]')?.scrollIntoView({ block: 'nearest', inline: 'center' }); }, [tab]);

    return (
        <nav ref={line} aria-label={t('orders')} className="-mx-4 flex gap-5 overflow-x-auto border-b border-line px-4 [scrollbar-width:none] lg:mx-0 lg:gap-6 lg:px-0">
            {(Object.keys(counts) as State[]).map((state) => (
                <Link key={state} href={`${base}?tab=${state}`} aria-current={state === tab ? 'page' : undefined} className={look}>{t(`order/tabs/${state}`)} <span className="tabular-nums">{count(counts[state] ?? 0)}</span></Link>
            ))}
            {unfinished !== null && <Link href={`${base}/later`} className={look}>{t('order/later_title_short')}</Link>}
            {unfinished !== null && unfinished > 0 && <Link href={`${base}/unfinished`} className={look}>{t('order/unfinished')} <span className="tabular-nums">{count(unfinished)}</span></Link>}
            {asking > 0 && <Link href={`${base.replace(/orders$/, 'returns')}?tab=asked`} className={look}>{t('returns/asked')} <span className="tabular-nums">{count(asking)}</span></Link>}
        </nav>
    );
}

/** Only the orders with one mark or tag. */
function Only({ marks, tags, chosen, here }: { marks: Marked[]; tags: { id: number; name: string }[]; chosen: string; here: string }) {
    const t = useText();

    return (
        <label className="flex items-center gap-3 border-b border-line py-2 text-small lg:pr-3.5">
            <span className="text-muted">{t('order/show_only')}</span>
            <select value={chosen} onChange={(event) => router.get(event.target.value ? `${here}&${event.target.value}` : here, {}, { preserveScroll: true })} className="min-h-11 min-w-0 flex-1 rounded-box border border-line bg-surface px-3 font-semibold">
                <option value="">{t('order/show_all')}</option>
                {marks.length > 0 && <optgroup label={t('order/mark_title')}>{marks.map((one) => <option key={one} value={`mark=${one}`}>{t(`order/mark/${one}`)}</option>)}</optgroup>}
                {tags.length > 0 && <optgroup label={t('order/tags')}>{tags.map((one) => <option key={one.id} value={`tag=${one.id}`}>{one.name}</option>)}</optgroup>}
            </select>
        </label>
    );
}

/** The end of an address says where it goes. The whole of it stands in the order. */
const place = (address: string) => address.split(',').map((part) => part.trim()).filter(Boolean).slice(-2).join(', ');

function OrderRow({ row, href, open }: { row: Row; href: string; open: boolean }) {
    const { locale } = useShared();

    return (
        <li className="border-b border-line">
            <Link href={href} preserveScroll aria-current={open ? 'true' : undefined} className="grid min-h-19 grid-cols-[1fr_auto] items-center gap-x-3 py-2.5 hover:bg-sunken aria-[current=true]:bg-brand-soft lg:px-3.5">
                <span className="min-w-0">
                    <span className="flex items-center gap-2"><b className="min-w-0 truncate font-semibold">{row.name}</b><span className="shrink-0"><Mark row={row} /></span></span>
                    <span className="block truncate text-small text-muted">{place(row.address)}</span>
                </span>
                <span className="text-right whitespace-nowrap">
                    <b className="block font-semibold tabular-nums">{taka(row.amount)}</b>
                    <span className="text-tiny text-muted tabular-nums">{shortly(row.at, locale)}</span>
                </span>
            </Link>
        </li>
    );
}

/** Only the one thing worth knowing before the order is opened. */
function Mark({ row }: { row: Row }) {
    const t = useText();
    const waits = row.state === 'new' || row.state === 'confirmed';

    // What a person wrote about it comes before what we counted.
    if (row.mark) return <Badge tone="warn">{t(`order/mark/${row.mark}`)}</Badge>;
    if (waits && (row.returned ?? 0) > 1) return <Badge tone="warn">{t('order/returned_times', { count: row.returned ?? 0 })}</Badge>;
    if (waits && (row.twins ?? 0) > 0) return <Badge tone="quiet">{t('order/twice', { count: (row.twins ?? 0) + 1 })}</Badge>;
    if (waits && row.paid) return <Badge tone="good">{t('order/advance_given')}</Badge>;

    return <Badge tone={tones[row.state]}>{t(`order/tabs/${row.state}`)}</Badge>;
}
