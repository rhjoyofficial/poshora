import { Link, useForm } from '@inertiajs/react';
import { ArrowsClockwiseIcon, ArrowUUpLeftIcon, CalendarCheckIcon, CaretRightIcon, ChatTextIcon, CheckIcon, GlobeSimpleIcon, HandWavingIcon, type Icon, MoneyIcon, PackageIcon, PhoneIcon, PlugsIcon, StorefrontIcon, SwatchesIcon, TruckIcon, UsersIcon, WarningIcon } from '@phosphor-icons/react';
import { Button } from '@/kit/parts';
import { Room } from '@/kit/room';
import { useShared, useText } from '@/kit/shared';
import { Shell } from '@/kit/shell';
import { count } from '@/kit/shop';

type Waiting = { pack: number; pack_since: string | null; packed: number; any?: boolean; call?: number; call_since?: string | null; unfinished?: number; look?: number; asked?: number; asked_since?: string | null; back?: number; later?: number; money?: number; woo?: { waits: number; ended: number; stopped: boolean } | null };

export default function Today({ has_products: hasProducts, ready, work, fresh }: { has_products: boolean; fresh: boolean; ready: { product: boolean; delivery: boolean }; work: Waiting | null }) {
    const { shop, seat } = useShared();
    const t = useText();
    const form = useForm({});
    const base = `/s/${shop?.slug}`;
    const problem = (form.errors as Record<string, string | undefined>).open;

    const live = shop?.status === 'live';
    // Once orders come in, the day starts with them and not with the list for a new shop.
    if (!seat?.may.includes('staff') || (live && work?.any)) {
        return <Shell title={t('today')}><Room early />{work ? <Work work={work} base={base} /> : <p className="border-t border-line py-6 text-muted">{t('nothing_yet')}</p>}</Shell>;
    }

    const canOpen = ready.product && ready.delivery;

    return (
        <Shell title={t('today')}>
            <Room early />
            <div className="max-w-xl">
                {work?.any && <div className="mb-8"><Work work={work} base={base} /></div>}
                <section className="rounded-box bg-brand p-4 text-on-brand">
                    <h2 className="text-h2 font-semibold">{t(live ? 'opened_title' : shop?.status === 'paused' ? 'shop_closed_title' : 'arrange_title')}</h2>
                    {live
                        ? <a href={shop?.url} target="_blank" rel="noreferrer" className="flex min-h-11 items-center break-all underline underline-offset-4">{shop?.address}</a>
                        : <p className="wrap-anywhere">{shop?.status === 'paused' ? t('shop_closed_hint') : t('arrange_lead', { address: shop?.address ?? '' })}</p>}
                </section>
                <h2 className="mt-5 text-h3 font-semibold">{t('before_first_order')}</h2>
                <ul>
                    <Task Icon={StorefrontIcon} title={t('task_name')} done />
                    {fresh && shop?.status === 'draft' && <Task Icon={ChatTextIcon} title={t('first/task')} hint={t('first/task_hint')} href={`${base}/begin`} />}
                    <Task Icon={PackageIcon} title={t('task_products')} hint={t('task_products_hint')} href={`${base}/products`} done={hasProducts && ready.product} />
                    <Task Icon={TruckIcon} title={t('task_delivery')} hint={t('task_delivery_hint')} href={`${base}/settings`} done={ready.delivery} />
                    <Task Icon={SwatchesIcon} title={t('task_look')} hint={t('task_look_hint')} href={`${base}/look`} />
                    <Task Icon={GlobeSimpleIcon} title={t('domain_own')} hint={t('task_domain_hint')} href={`${base}/address`} />
                    <Task Icon={UsersIcon} title={t('task_staff')} hint={t('task_staff_hint')} href={`${base}/staff`} />
                </ul>
                {!live && (
                    <div className="mt-5">
                        <div className="flex flex-wrap gap-3">
                            <Button type="button" busy={form.processing} disabled={!canOpen} onClick={() => form.post(`${base}/open`, { preserveScroll: true })}>{t('shop_open_go')}</Button>
                            <a href={`${base}/preview`} target="_blank" rel="noreferrer" className="inline-flex min-h-12 items-center px-2 font-semibold underline underline-offset-4">{t('preview')}</a>
                        </div>
                        {problem ? <p role="alert" className="mt-2 text-small text-bad">{problem}</p> : !canOpen && <p className="mt-2 text-small text-muted">{t('task_open_hint')}</p>}
                    </div>
                )}
            </div>
        </Shell>
    );
}

/** What waits for this person now, the oldest first. */
function Work({ work, base }: { work: Waiting; base: string }) {
    const t = useText();
    const orders = `${base}/orders`;
    const age = (since: string | null | undefined) => {
        if (!since) return undefined;
        const minutes = Math.max(1, Math.floor((Date.now() - new Date(since).getTime()) / 60_000));

        return minutes < 60 ? t('oldest/minutes', { count: minutes }) : minutes < 48 * 60 ? t('oldest/hours', { count: Math.floor(minutes / 60) }) : t('oldest/days', { count: Math.floor(minutes / 1440) });
    };
    const lines = [
        { Icon: MoneyIcon, number: work.money ?? 0, text: 'work_money', hint: t('work_money_hint'), href: `${orders}/payments` },
        { Icon: WarningIcon, number: work.look ?? 0, text: 'work_look', hint: t('work_look_hint'), href: `${base}/couriers?tab=look` },
        { Icon: ArrowsClockwiseIcon, number: work.asked ?? 0, text: 'work_asked', hint: age(work.asked_since), href: `${base}/returns?tab=asked` },
        { Icon: PhoneIcon, number: work.call ?? 0, text: 'work_call', hint: age(work.call_since), href: `${orders}?tab=new` },
        { Icon: CalendarCheckIcon, number: work.later ?? 0, text: 'work_later', hint: t('order/later_title'), href: `${orders}/later` },
        { Icon: PackageIcon, number: work.pack, text: 'work_pack', hint: age(work.pack_since), href: `${orders}?tab=confirmed` },
        { Icon: TruckIcon, number: work.packed, text: 'work_send', hint: t('work_send_hint'), href: `${orders}?tab=packed` },
        { Icon: ArrowUUpLeftIcon, number: work.back ?? 0, text: 'work_back', hint: t('work_back_hint'), href: `${base}/returns` },
        { Icon: PlugsIcon, number: work.woo?.stopped ? 1 : 0, text: 'woo/work_stopped', hint: t('woo/work_stopped_hint'), href: `${base}/woo` },
        { Icon: PlugsIcon, number: work.woo?.ended ?? 0, text: 'woo/work_ended', hint: t('woo/work_ended_hint'), href: `${base}/woo` },
        { Icon: PlugsIcon, number: work.woo?.waits ?? 0, text: 'woo/work_waits', hint: t('woo/work_waits_hint'), href: `${base}/woo` },
        { Icon: HandWavingIcon, number: work.unfinished ?? 0, text: 'work_left', hint: t('work_left_hint'), href: `${orders}/unfinished` },
    ].filter((line) => line.number > 0);

    return (
        <section className="max-w-xl">
            <h2 className="border-b border-ink pb-2 text-h3 font-semibold">{t(lines.length > 0 ? 'work_title' : 'work_none')}</h2>
            {lines.length === 0 && <p className="py-3 text-muted">{t('work_none_hint')}</p>}
            <ul>{lines.map(({ Icon, number, text, hint, href }) => <Task key={text} Icon={Icon} title={t(text, { count: count(number) })} {...(hint ? { hint } : {})} href={href} />)}</ul>
        </section>
    );
}

function Task({ Icon, title, hint, href, done = false }: { Icon: Icon; title: string; hint?: string; href?: string; done?: boolean }) {
    const t = useText();
    const line = (
        <>
            <Icon size={24} className="shrink-0" aria-hidden />
            <span className="min-w-0 flex-1"><b className="block font-semibold">{title}</b><span className="text-small text-muted">{done ? t('task_name_done') : hint}</span></span>
            {done ? <CheckIcon size={22} className="text-good" aria-hidden /> : <CaretRightIcon size={20} aria-hidden />}
        </>
    );

    return (
        <li className="border-b border-line">
            {href ? <Link href={href} className="flex min-h-19 items-center gap-3.5 py-2.5 hover:bg-sunken">{line}</Link> : <div className="flex min-h-19 items-center gap-3.5 py-2.5">{line}</div>}
        </li>
    );
}
