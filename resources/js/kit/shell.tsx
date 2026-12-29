import { Head, Link, router } from '@inertiajs/react';
import { BarcodeIcon, GlobeSimpleIcon, HouseIcon, PackageIcon, SignOutIcon, TranslateIcon, UsersIcon } from '@phosphor-icons/react';
import { type ReactNode, useEffect, useState } from 'react';
import { Logo } from './parts';
import { useShared, useText } from './shared';

export function Note() {
    const { note } = useShared();
    const [shown, setShown] = useState(note);

    useEffect(() => {
        setShown(note);
        if (!note) return;
        const timer = setTimeout(() => setShown(null), 5000);

        return () => clearTimeout(timer);
    }, [note]);

    return (
        <div role="status" className="pointer-events-none fixed inset-x-4 bottom-20 z-20 flex justify-center lg:bottom-6">
            {shown && <p className="rounded-box bg-bar px-4 py-2.5 text-on-bar">{shown}</p>}
        </div>
    );
}

export function LanguageSwitch({ onBar = false }: { onBar?: boolean }) {
    const { locale } = useShared();
    const t = useText();

    return (
        <button
            type="button" lang={locale === 'bn' ? 'en' : 'bn'}
            onClick={() => router.post('/language', { locale: locale === 'bn' ? 'en' : 'bn' }, { preserveScroll: true })}
            className={`inline-flex min-h-11 items-center gap-2 rounded-box px-2 text-small ${onBar ? 'text-on-bar-muted hover:text-on-bar' : 'text-muted hover:text-ink'}`}
        >
            <TranslateIcon size={20} aria-hidden />{t('language')}
        </button>
    );
}

/** The frame around every page of a shop: side menu on a computer, bottom bar on a phone. */
export function Shell({ title, action, children }: { title: string; action?: ReactNode; children: ReactNode }) {
    const { shop, seat } = useShared();
    const { url } = { url: window.location.pathname };
    const t = useText();
    const home = `/s/${shop?.slug}`;

    const links = [
        { href: home, label: t('today'), Icon: HouseIcon, show: true },
        { href: `${home}/products`, label: t('products'), Icon: PackageIcon, show: seat?.may.includes('products') },
        { href: `${home}/stock`, label: t('stock'), Icon: BarcodeIcon, show: seat?.may.includes('products') },
        { href: `${home}/address`, label: t('address'), Icon: GlobeSimpleIcon, show: seat?.may.includes('domain') },
        { href: `${home}/staff`, label: t('staff'), Icon: UsersIcon, show: seat?.may.includes('staff') },
    ].filter((link) => link.show);
    // A page under a menu item keeps that item lit.
    const here = (href: string) => url === href || (href !== home && url.startsWith(`${href}/`));

    return (
        <div className="min-h-dvh lg:grid lg:grid-cols-[220px_1fr]">
            <Head title={title} />
            <aside className="sticky top-0 hidden h-dvh flex-col bg-bar px-3.5 pt-6 pb-5 lg:flex">
                <Link href={home} className="mb-5 self-start px-2.5"><Logo onBar /></Link>
                <nav aria-label={t('menu')} className="grid gap-0.5">
                    {links.map(({ href, label, Icon }) => (
                        <Link
                            key={href} href={href} aria-current={here(href) ? 'page' : undefined}
                            className="flex min-h-11 items-center gap-3 rounded-box px-3 text-on-bar hover:bg-white/8 aria-[current=page]:bg-brand aria-[current=page]:font-semibold aria-[current=page]:text-on-brand"
                        >
                            <Icon size={20} aria-hidden />{label}
                        </Link>
                    ))}
                </nav>
                <div className="mt-auto px-2">
                    <LanguageSwitch onBar />
                    <Link href="/sign-out" method="post" as="button" className="flex min-h-11 items-center gap-2 px-2 text-small text-on-bar-muted hover:text-on-bar">
                        <SignOutIcon size={20} aria-hidden />{t('sign_out')}
                    </Link>
                    <p className="mt-3 truncate px-2 text-small font-semibold text-on-bar">{shop?.name}</p>
                    <p className="truncate px-2 text-tiny text-on-bar-muted">{[seat?.name, t(`role/${seat?.role}`)].filter(Boolean).join(', ')}</p>
                </div>
            </aside>

            <div className="min-w-0 pb-24 lg:pb-8">
                <header className="flex min-h-20 flex-wrap items-center justify-between gap-3 px-4 pt-4 pb-3 lg:px-8">
                    <h1 className="min-w-0 text-h2 font-semibold wrap-anywhere">{title}</h1>
                    {action}
                </header>
                <main className="px-4 lg:px-8">{children}</main>
                <footer className="mt-10 flex justify-between px-2 lg:hidden">
                    <LanguageSwitch />
                    <Link href="/sign-out" method="post" as="button" className="inline-flex min-h-11 items-center gap-2 px-2 text-small text-muted">
                        <SignOutIcon size={20} aria-hidden />{t('sign_out')}
                    </Link>
                </footer>
            </div>

            <nav aria-label={t('menu')} className="fixed inset-x-0 bottom-0 z-10 flex border-t border-line bg-surface pb-[env(safe-area-inset-bottom)] lg:hidden">
                {links.map(({ href, label, Icon }) => (
                    <Link
                        key={href} href={href} aria-current={here(href) ? 'page' : undefined}
                        className="flex min-h-15 flex-1 flex-col items-center justify-center text-tiny text-muted aria-[current=page]:font-semibold aria-[current=page]:text-ink"
                    >
                        <Icon size={24} weight={here(href) ? 'fill' : 'regular'} aria-hidden />{label}
                    </Link>
                ))}
            </nav>
            <Note />
        </div>
    );
}
