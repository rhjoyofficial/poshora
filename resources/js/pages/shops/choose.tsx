import { Head, Link } from '@inertiajs/react';
import { CaretRightIcon, StorefrontIcon } from '@phosphor-icons/react';
import { buttonClass, Logo, Step } from '@/kit/parts';
import { type Role, useText } from '@/kit/shared';

export default function Choose({ shops }: { shops: { name: string; slug: string; role: Role }[] }) {
    const t = useText();

    return (
        <Step actions={<Link href="/start" className={buttonClass('plain')}>{t('new_shop')}</Link>}>
            <Head title={t('choose_title')} />
            <Logo />
            <h1 className="mt-6 mb-4 text-h1 font-bold">{t('choose_title')}</h1>
            <ul>
                {shops.map((shop) => (
                    <li key={shop.slug} className="border-b border-line">
                        <Link href={`/s/${shop.slug}`} className="flex min-h-18 items-center gap-3 py-2 hover:bg-sunken">
                            <StorefrontIcon size={24} aria-hidden />
                            <span className="min-w-0 flex-1"><b className="block truncate font-semibold">{shop.name}</b><span className="text-small text-muted">{t(`role/${shop.role}`)}</span></span>
                            <CaretRightIcon size={20} aria-hidden />
                        </Link>
                    </li>
                ))}
            </ul>
        </Step>
    );
}
