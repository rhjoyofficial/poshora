import { Link, useForm, usePoll } from '@inertiajs/react';
import { CheckCircleIcon, PrinterIcon, WarningCircleIcon } from '@phosphor-icons/react';
import { useEffect, useRef, useState } from 'react';
import { Badge, Nothing, Pages } from '@/kit/lists';
import { Button, buttonClass } from '@/kit/parts';
import { useShared, useText } from '@/kit/shared';
import { Shell } from '@/kit/shell';
import { count, grams, kilos, taka } from '@/kit/shop';
import { type Account, AreaPick, NoPlace, type Parcel, ParcelLines, type Spot, quiet } from './parcel';

type Row = { id: number; number: number; seen: number; name: string; address: string; collect: number; packed: boolean; weight: number; no_weight: string[]; heavy: number | null; why: string | null };
type Known = Parcel & { order: { id: number; number: number; name: string; address: string } };
type Tab = 'book' | 'look' | 'away';
type Props = {
    tab: Tab; counts: Record<Tab, number>; orders: Row[]; parcels: Known[]; before: string | null; after: string | null; accounts: Account[];
    batch: { open: number; booked: number; orders: number[]; stopped: Known[] } | null;
    not_started: { order: number; number: number | null; name: string; why: string }[]; opens_orders: boolean;
};
type Filled = { chosen: boolean; weight: string; area: Spot | null };

export default function Couriers({ tab, counts, orders, parcels, before, after, accounts, batch, not_started: notStarted, opens_orders: opens }: Props) {
    const { shop, seat } = useShared();
    const t = useText();
    const base = `/s/${shop?.slug}`;
    const settings = seat?.may.includes('settings') ?? false;

    return (
        <Shell title={t('parcel/title')} action={settings && <Link href={`${base}/couriers/accounts`} className={quiet}>{t('parcel/accounts')}</Link>}>
            <nav aria-label={t('parcel/title')} className="-mx-4 flex gap-5 overflow-x-auto border-b border-line px-4 [scrollbar-width:none] lg:mx-0 lg:gap-6 lg:px-0">
                {(['book', 'look', 'away'] as const).map((one) => (
                    <Link key={one} href={`${base}/couriers?tab=${one}`} aria-current={one === tab ? 'page' : undefined} className="flex min-h-12 shrink-0 items-center gap-1.5 border-b-[3px] border-transparent whitespace-nowrap text-muted hover:text-ink aria-[current=page]:border-ink aria-[current=page]:font-semibold aria-[current=page]:text-ink">
                        {t(`parcel/tabs/${one}`)} <span className="tabular-nums">{count(counts[one])}</span>
                    </Link>
                ))}
            </nav>
            <Result batch={batch} notStarted={notStarted} base={base} opens={opens} />
            {tab === 'book'
                ? <ToBook orders={orders} accounts={accounts} base={base} settings={settings} opens={opens} />
                : (
                    <ul className="max-w-3xl">
                        {parcels.map((parcel) => (
                            <li key={parcel.id} className="border-b border-line py-3.5">
                                <p className="mb-1 wrap-anywhere"><OrderName order={parcel.order} base={base} opens={opens} /></p>
                                <ParcelLines parcel={parcel} base={base} />
                            </li>
                        ))}
                    </ul>
                )}
            {(tab === 'book' ? orders : parcels).length === 0 && !batch && <Nothing title={t(`parcel/none/${tab}`)} hint={t(`parcel/none_hint/${tab}`)} />}
            <div className="max-w-5xl"><Pages before={before} after={after} /></div>
        </Shell>
    );
}

function OrderName({ order, base, opens }: { order: { id: number; number: number | null; name: string }; base: string; opens: boolean }) {
    const t = useText();
    if (order.number === null) return null;
    const number = t('parcel/open_order', { number: order.number });

    return <><b className="font-semibold">{order.name}</b>, {opens ? <Link href={`${base}/orders/${order.id}`} className="relative underline underline-offset-4 after:absolute after:-inset-x-1 after:-inset-y-2">{number}</Link> : number}</>;
}

/** What became of the parcels that were sent off a moment ago. */
function Result({ batch, notStarted, base, opens }: { batch: Props['batch']; notStarted: Props['not_started']; base: string; opens: boolean }) {
    const t = useText();
    const open = batch?.open ?? 0;
    const { start, stop } = usePoll(2000, { only: ['batch', 'counts', 'orders', 'parcels', 'before', 'after'] }, { autoStart: false });
    useEffect(() => { if (open > 0) start(); else stop(); return stop; }, [open, start, stop]);
    const stopped = [...notStarted.map((one) => ({ key: `o${one.order}`, order: { id: one.order, number: one.number, name: one.name }, why: one.why })), ...(batch?.stopped ?? []).map((one) => ({ key: `p${one.id}`, order: one.order, why: one.why ?? '' }))];
    const unsure = batch?.stopped.some((one) => one.state === 'unsure') ?? false;

    if (!batch && stopped.length === 0) return null;

    return (
        <div className="mt-5 grid max-w-3xl gap-2.5" aria-live="polite">
            {batch && open > 0 && <p className="rounded-box bg-sunken px-3.5 py-3 font-semibold">{t('parcel/sending', { count: count(open) })}</p>}
            {batch && batch.booked > 0 && (
                <div className="flex flex-wrap items-center justify-between gap-x-4 rounded-box bg-good-soft px-3.5 py-2">
                    <p className="flex min-h-11 items-center gap-2 font-semibold text-good"><CheckCircleIcon size={20} aria-hidden />{t('parcel/went', { count: count(batch.booked) })}</p>
                    <a href={`${base}/orders/print?paper=label&ids=${batch.orders.join(',')}`} className={quiet}><PrinterIcon size={18} aria-hidden />{t('parcel/labels')}</a>
                </div>
            )}
            {stopped.length > 0 && (
                <div className="rounded-box bg-bad-soft px-3.5 py-3">
                    <p className="flex items-center gap-2 font-semibold text-bad"><WarningCircleIcon size={20} aria-hidden />{t('parcel/stopped', { count: count(stopped.length) })}</p>
                    <ul>{stopped.map((one) => <li key={one.key} className="py-1.5 wrap-anywhere"><OrderName order={one.order} base={base} opens={opens} /><span className="block text-small">{one.why}</span></li>)}</ul>
                    <p className="text-small">{t(unsure ? 'parcel/unsure_too' : 'parcel/free_of_charge')}</p>
                </div>
            )}
        </div>
    );
}

/** Everything that waits for a courier. What is packed is chosen from the start. */
function ToBook({ orders, accounts, base, settings, opens }: { orders: Row[]; accounts: Account[]; base: string; settings: boolean; opens: boolean }) {
    const t = useText();
    const [filled, setFilled] = useState<Record<number, Partial<Filled>>>({});
    const [picking, setPicking] = useState<number | null>(null);
    const areas = useRef<HTMLDialogElement>(null);
    const form = useForm({ account: accounts[0]?.id ?? 0 });
    const errors = form.errors as Record<string, string | undefined>;
    const account = accounts.find((one) => one.id === form.data.account) ?? accounts[0];

    if (orders.length === 0) return null;
    if (!account) {
        return <Nothing title={t('parcel/no_account')} hint={t('parcel/no_account_hint')} action={settings ? <Link href={`${base}/couriers/accounts`} className={buttonClass()}>{t('parcel/accounts')}</Link> : <p>{t('parcel/ask_owner')}</p>} />;
    }

    // One that was turned away before is not chosen again by itself: something has to be put right first.
    const of = (row: Row): Filled => ({ chosen: row.packed && row.why === null, weight: kilos(row.weight), area: null, ...filled[row.id] });
    const set = (id: number, change: Partial<Filled>) => setFilled((now) => ({ ...now, [id]: { ...now[id], ...change } }));
    const chosen = orders.filter((row) => of(row).chosen);
    const all = chosen.length === orders.length;
    const sum = chosen.reduce((total, row) => total + row.collect, 0);
    const wrong = (row: Row) => {
        const place = chosen.indexOf(row);

        return place < 0 ? undefined : Object.entries(errors).find(([key]) => key.startsWith(`rows.${place}.`))?.[1];
    };
    const book = () => {
        form.transform((data) => ({ ...data, rows: chosen.map((row) => { const mine = of(row); return { order: row.id, seen: row.seen, weight: grams(mine.weight), area: account.area ? mine.area : null }; }) }));
        form.post(`${base}/couriers/book`, { preserveScroll: true, onSuccess: () => { setFilled({}); window.scrollTo({ top: 0 }); } });
    };
    const box = 'size-5 shrink-0 accent-ink';

    return (
        <form noValidate onSubmit={(event) => { event.preventDefault(); book(); }} className="max-w-5xl pt-5">
            <fieldset className="grid gap-2.5 sm:grid-cols-3">
                <legend className="sr-only">{t('parcel/with')}</legend>
                {accounts.map((one) => (
                    <label key={one.id} className="cursor-pointer rounded-box border border-line bg-surface px-3.5 py-2.5 has-checked:border-ink has-checked:ring-1 has-checked:ring-ink has-focus-visible:outline-2 has-focus-visible:outline-offset-2">
                        <input type="radio" name="account" checked={one.id === account.id} onChange={() => form.setData('account', one.id)} className="sr-only" />
                        <b className="block font-semibold">{one.name}</b>
                        <span className="block truncate text-small text-muted">{one.id === account.id ? `${t('order/pieces_of', { count: count(chosen.length) })}, ৳ ${taka(sum)}` : one.place ?? ' '}</span>
                    </label>
                ))}
            </fieldset>
            {!account.ready && <div className="mt-3"><NoPlace account={account} base={base} settings={settings} /></div>}

            <div className="mt-5 flex min-h-11 items-center gap-3 border-b border-ink text-small text-muted">
                <label className="flex min-h-11 w-full cursor-pointer items-center gap-3 lg:w-auto lg:flex-1"><input type="checkbox" className={box} checked={all} ref={(node) => { if (node) node.indeterminate = !all && chosen.length > 0; }} onChange={() => setFilled((now) => Object.fromEntries(orders.map((row) => [row.id, { ...now[row.id], chosen: !all }])))} />{t('parcel/choose_all')}</label>
                {account.area && <span aria-hidden className="hidden w-44 lg:block">{t('parcel/area')}</span>}
                <span aria-hidden className="hidden w-28 lg:block">{t('parcel/weight')}</span>
                <span aria-hidden className="hidden w-28 text-right lg:block">{t('parcel/collect')}</span>
                <span aria-hidden className="hidden w-28 lg:block">{t('customer/state')}</span>
            </div>
            <ul>
                {orders.map((row) => {
                    const mine = of(row);
                    const problem = wrong(row);

                    return (
                        <li key={row.id} className="grid grid-cols-[auto_1fr_auto] items-center gap-x-3 gap-y-1.5 border-b border-line py-2.5 lg:flex">
                            {/* The whole square of a thumb reaches the small box. */}
                            <label className="-m-3 grid size-11 cursor-pointer place-items-center max-lg:row-span-2 max-lg:-mt-2 max-lg:self-start">
                                <input id={`row-${row.id}`} type="checkbox" className={box} aria-label={t('parcel/choose_one', { name: row.name })} checked={mine.chosen} onChange={() => set(row.id, { chosen: !mine.chosen })} />
                            </label>
                            <div className="min-w-0 lg:flex-1">
                                <p className="wrap-anywhere"><OrderName order={row} base={base} opens={opens} /></p>
                                <p className="text-small text-muted wrap-anywhere lg:truncate">{row.address}</p>
                                {row.heavy !== null && <p className="text-small text-warn">{t('parcel/too_heavy', { sum: kilos(row.heavy) })}</p>}
                                {row.no_weight.length > 0 && <p className="text-small text-muted wrap-anywhere">{t('parcel/no_weight', { names: row.no_weight.join(', ') })}</p>}
                                {(problem ?? row.why) && <p role={problem ? 'alert' : undefined} className="text-small text-bad">{problem ?? row.why}</p>}
                            </div>
                            <b className="self-start text-right font-semibold whitespace-nowrap tabular-nums lg:order-2 lg:w-28 lg:self-center">{taka(row.collect)}</b>
                            <div className="col-span-2 col-start-2 flex flex-wrap items-center gap-3 lg:contents">
                                {account.area && <button type="button" onClick={() => { setPicking(row.id); areas.current?.showModal(); }} className={`${quiet} min-w-0 text-left wrap-anywhere lg:w-44`}>{mine.area?.name ?? t('parcel/area_choose')}</button>}
                                <label className="flex min-h-11 w-28 items-center rounded-box border border-line bg-surface focus-within:border-ink focus-within:ring-1 focus-within:ring-ink">
                                    <span className="sr-only">{t('parcel/weight')}, {row.name}</span>
                                    <input inputMode="decimal" maxLength={6} autoComplete="off" value={mine.weight} onChange={(event) => set(row.id, { weight: event.target.value })} className="w-full min-w-0 bg-transparent px-3 outline-none tabular-nums" />
                                    <span className="pr-3 text-small text-muted">{t('parcel/kg')}</span>
                                </label>
                                <span className="lg:order-3 lg:w-28"><Badge tone={row.packed ? 'good' : 'quiet'}>{t(row.packed ? 'parcel/packed' : 'parcel/not_packed')}</Badge></span>
                            </div>
                        </li>
                    );
                })}
            </ul>
            <div className="sticky bottom-[calc(3.75rem+env(safe-area-inset-bottom))] z-10 -mx-4 mt-4 border-t border-line bg-surface px-4 py-3 lg:static lg:mx-0 lg:flex lg:items-center lg:justify-between lg:gap-5 lg:border-0 lg:bg-transparent lg:px-0">
                <p className="mb-2 text-small text-muted lg:mb-0">{t('parcel/alone')}</p>
                {(errors.rows ?? errors.account) && <p role="alert" className="mb-2 text-small text-bad">{errors.rows ?? errors.account}</p>}
                <Button busy={form.processing} disabled={chosen.length === 0 || !account.ready} className="w-full whitespace-nowrap lg:w-auto">{t('parcel/go_many', { count: count(chosen.length) })}</Button>
            </div>
            {account.area && <AreaPick box={areas} account={account.id} base={base} onPick={(area) => { if (picking !== null) set(picking, { area }); }} />}
        </form>
    );
}
