import { Link } from '@inertiajs/react';
import { CaretRightIcon, CheckIcon, GlobeSimpleIcon, PackageIcon, StorefrontIcon, UsersIcon } from '@phosphor-icons/react';
import { useShared, useText } from '@/kit/shared';
import { Shell } from '@/kit/shell';

export default function Today({ has_products: hasProducts }: { has_products: boolean }) {
    const { shop, seat } = useShared();
    const t = useText();

    if (!seat?.may.includes('staff')) {
        return <Shell title={t('today')}><p className="border-t border-line py-6 text-muted">{t('nothing_yet')}</p></Shell>;
    }

    return (
        <Shell title={t('today')}>
            <div className="max-w-xl">
                <section className="rounded-box bg-brand p-4 text-on-brand">
                    <h2 className="text-h2 font-semibold">{t('opened_title')}</h2>
                    <a href={shop?.url} target="_blank" rel="noreferrer" className="break-all underline underline-offset-4">{shop?.address}</a>
                </section>
                <h2 className="mt-5 text-h3 font-semibold">{t('before_first_order')}</h2>
                <ul>
                    <li className="flex min-h-19 items-center gap-3.5 border-b border-line">
                        <StorefrontIcon size={24} aria-hidden />
                        <span className="flex-1"><b className="block font-semibold">{t('task_name')}</b><span className="text-small text-muted">{t('task_name_done')}</span></span>
                        <CheckIcon size={22} className="text-good" aria-hidden />
                    </li>
                    <li className="border-b border-line">
                        <Link href={`/s/${shop?.slug}/products`} className="flex min-h-19 items-center gap-3.5 hover:bg-sunken">
                            <PackageIcon size={24} aria-hidden />
                            <span className="flex-1"><b className="block font-semibold">{t('task_products')}</b><span className="text-small text-muted">{t(hasProducts ? 'task_name_done' : 'task_products_hint')}</span></span>
                            {hasProducts ? <CheckIcon size={22} className="text-good" aria-hidden /> : <CaretRightIcon size={20} aria-hidden />}
                        </Link>
                    </li>
                    <li className="border-b border-line">
                        <Link href={`/s/${shop?.slug}/address`} className="flex min-h-19 items-center gap-3.5 hover:bg-sunken">
                            <GlobeSimpleIcon size={24} aria-hidden />
                            <span className="flex-1"><b className="block font-semibold">{t('domain_own')}</b><span className="text-small text-muted">{t('task_domain_hint')}</span></span>
                            <CaretRightIcon size={20} aria-hidden />
                        </Link>
                    </li>
                    <li className="border-b border-line">
                        <Link href={`/s/${shop?.slug}/staff`} className="flex min-h-19 items-center gap-3.5 hover:bg-sunken">
                            <UsersIcon size={24} aria-hidden />
                            <span className="flex-1"><b className="block font-semibold">{t('task_staff')}</b><span className="text-small text-muted">{t('task_staff_hint')}</span></span>
                            <CaretRightIcon size={20} aria-hidden />
                        </Link>
                    </li>
                </ul>
            </div>
        </Shell>
    );
}
