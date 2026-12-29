import { Link, useForm } from '@inertiajs/react';
import { CaretRightIcon, CheckIcon, GlobeSimpleIcon, type Icon, PackageIcon, StorefrontIcon, SwatchesIcon, TruckIcon, UsersIcon } from '@phosphor-icons/react';
import { Button } from '@/kit/parts';
import { useShared, useText } from '@/kit/shared';
import { Shell } from '@/kit/shell';

export default function Today({ has_products: hasProducts, ready }: { has_products: boolean; ready: { product: boolean; delivery: boolean } }) {
    const { shop, seat } = useShared();
    const t = useText();
    const form = useForm({});
    const base = `/s/${shop?.slug}`;
    const problem = (form.errors as Record<string, string | undefined>).open;

    if (!seat?.may.includes('staff')) {
        return <Shell title={t('today')}><p className="border-t border-line py-6 text-muted">{t('nothing_yet')}</p></Shell>;
    }

    const live = shop?.status === 'live';
    const canOpen = ready.product && ready.delivery;

    return (
        <Shell title={t('today')}>
            <div className="max-w-xl">
                <section className="rounded-box bg-brand p-4 text-on-brand">
                    <h2 className="text-h2 font-semibold">{t(live ? 'opened_title' : shop?.status === 'paused' ? 'shop_closed_title' : 'arrange_title')}</h2>
                    {live
                        ? <a href={shop?.url} target="_blank" rel="noreferrer" className="flex min-h-11 items-center break-all underline underline-offset-4">{shop?.address}</a>
                        : <p className="wrap-anywhere">{shop?.status === 'paused' ? t('shop_closed_hint') : t('arrange_lead', { address: shop?.address ?? '' })}</p>}
                </section>
                <h2 className="mt-5 text-h3 font-semibold">{t('before_first_order')}</h2>
                <ul>
                    <Task Icon={StorefrontIcon} title={t('task_name')} done />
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
