import { Head, Link, router } from '@inertiajs/react';
import { ArrowLeftIcon, ArrowUUpLeftIcon, BarcodeIcon, CalendarCheckIcon, ChatCircleTextIcon, ChatsCircleIcon, DotsThreeIcon, GearIcon, HandCoinsIcon, HouseIcon, NewspaperIcon, NotebookIcon, PackageIcon, PhoneIcon, ReceiptIcon, ShoppingCartIcon, ShieldCheckIcon, SignOutIcon, StarIcon, StorefrontIcon, TagIcon, TranslateIcon, TruckIcon, UsersIcon, UsersThreeIcon } from '@phosphor-icons/react';
import { type ReactNode, useEffect, useRef, useState } from 'react';
import { FindButton, FindOrder } from './find';
import { Keys } from './keys';
import { Looking } from './looking';
import { Losing } from './losing';
import { Logo } from './parts';
import { Room } from './room';
import { ShopButton, ShopList } from './shops';
import { useShared, useText } from './shared';
import { count } from './shop';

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

const IN_BAR = 4;
const barItem = 'flex min-h-15 flex-1 flex-col items-center justify-center text-tiny text-muted aria-[current=page]:font-semibold aria-[current=page]:text-ink';

/** A page where one thing is changed: the way back on top, the buttons always in reach. */
export function Editor({ title, back, problem, reload, onSave, actions, children }: { title: string; back: string; problem?: string | undefined; reload?: string; onSave: () => void; actions: ReactNode; children: ReactNode }) {
    const t = useText();

    return (
        <form noValidate onSubmit={(event) => { event.preventDefault(); onSave(); }} className="mx-auto flex min-h-dvh max-w-2xl flex-col">
            <Head title={title} />
            <header className="flex min-h-16 items-center gap-1 px-2 pt-2 lg:px-6">
                <Link href={back} aria-label={t('back')} className="grid size-12 shrink-0 place-items-center rounded-box hover:bg-sunken"><ArrowLeftIcon size={24} aria-hidden /></Link>
                <h1 className="min-w-0 truncate text-h3 font-semibold lg:text-h2">{title}</h1>
            </header>
            <main className="grid min-w-0 flex-1 content-start gap-5 px-4 pt-1 pb-8 lg:px-8">{children}</main>
            <footer className="sticky bottom-0 z-10 border-t border-line bg-surface px-4 py-3 pb-[max(0.75rem,env(safe-area-inset-bottom))] lg:px-8">
                {problem && <Stale text={problem} {...(reload ? { reload } : {})} />}
                <div className="flex flex-wrap items-center gap-3 lg:justify-end">{actions}</div>
            </footer>
        </form>
    );
}

/** Something new waits there. */
function News() {
    const t = useText();

    return <span className="ml-auto block size-2.5 rounded-full bg-brand in-aria-[current=page]:bg-on-brand"><span className="sr-only">{t('help/new')}</span></span>;
}

/** How many wait there for somebody. */
function Wait({ many }: { many: number }) {
    const t = useText();

    return many > 0 && <span className="ml-auto rounded-box bg-brand px-1.5 text-small font-semibold text-on-brand tabular-nums in-aria-[current=page]:bg-on-brand in-aria-[current=page]:text-brand">{count(Math.min(many, 999))}<span className="sr-only"> {t('inbox/tab/waits')}</span></span>;
}

/** Says that nothing was saved. With an address, also how to get the newest page. */
export function Stale({ text, reload }: { text: string; reload?: string }) {
    const t = useText();

    return <p role="alert" className="mb-2 text-small text-bad">{text} {reload && <a href={reload} className="font-semibold underline underline-offset-4">{t('open_new')}</a>}</p>;
}

/**
 * The frame around every page of a shop: side menu on a computer, bottom bar on a phone.
 * A bare page has its own top and bottom on a phone.
 */
export function Shell({ title, action, bare = false, children }: { title: string; action?: ReactNode; bare?: boolean; children: ReactNode }) {
    const { shop, seat, shops } = useShared();
    const { url } = { url: window.location.pathname };
    const t = useText();
    const home = `/s/${shop?.slug}`;

    const links = [
        { href: home, label: t('today'), Icon: HouseIcon, show: true },
        { href: `${home}/orders`, label: t('orders'), Icon: ReceiptIcon, show: seat?.may.includes('orders') || seat?.may.includes('packing') },
        { href: `${home}/inbox`, label: t('inbox/title'), Icon: ChatsCircleIcon, show: seat?.may.includes('inbox') },
        { href: `${home}/bookings`, label: t('booking/title'), Icon: CalendarCheckIcon, show: typeof seat?.bookings === 'number' },
        { href: `${home}/calls`, label: t('call/title'), Icon: PhoneIcon, show: typeof seat?.calls === 'number' },
        { href: `${home}/products`, label: t('products'), Icon: PackageIcon, show: seat?.may.includes('products') },
        { href: `${home}/stock`, label: t('stock'), Icon: BarcodeIcon, show: seat?.may.includes('products') },
        { href: `${home}/reviews`, label: t('reviews/title'), Icon: StarIcon, show: seat?.may.includes('products') },
        { href: `${home}/customers`, label: t('customer/title'), Icon: UsersThreeIcon, show: seat?.may.includes('customers') },
        { href: `${home}/couriers`, label: t('parcel/title'), Icon: TruckIcon, show: seat?.may.includes('couriers') },
        { href: `${home}/returns`, label: t('returns/title'), Icon: ArrowUUpLeftIcon, show: seat?.may.includes('packing') },
        { href: `${home}/payouts`, label: t('payouts/title'), Icon: HandCoinsIcon, show: seat?.may.includes('courier_money') },
        { href: `${home}/purchases`, label: t('buying/title'), Icon: ShoppingCartIcon, show: seat?.may.includes('purchases') },
        { href: `${home}/accounts`, label: t('profit/title'), Icon: NotebookIcon, show: seat?.may.includes('costs') },
        { href: `${home}/offers`, label: t('offers'), Icon: TagIcon, show: seat?.may.includes('products') },
        { href: `${home}/look`, label: t('look'), Icon: StorefrontIcon, show: seat?.may.includes('design') },
        { href: `${home}/news`, label: t('news/title'), Icon: NewspaperIcon, show: seat?.posts },
        { href: `${home}/staff`, label: t('staff'), Icon: UsersIcon, show: seat?.may.includes('staff') },
        { href: `${home}/settings`, label: t('settings'), Icon: GearIcon, show: seat?.may.includes('settings') },
        { href: `${home}/help`, label: t('help/title'), Icon: ChatCircleTextIcon, show: seat?.role !== 'support' && seat?.may.includes('settings') },
    // Hidden by the owner is not locked: the address still opens for who has the right.
    ].filter((link) => link.show && !shop?.menus_off.some((off) => link.href === `${home}/${off}`));
    // A page under a menu item keeps that item lit. The address belongs to the look of the shop.
    const here = (href: string) => url === href || (href !== home && url.startsWith(`${href}/`)) || (href === `${home}/look` && url === `${home}/address`);
    // A thumb can reach five things in the bar. The rest opens above it.
    const [inBar, inMore] = links.length <= IN_BAR ? [links, []] : [links.slice(0, IN_BAR - 1), links.slice(IN_BAR - 1)];
    const help = `${home}/help`;
    const waits = (href: string) => (href === `${home}/inbox` ? seat?.chats : href === `${home}/bookings` ? seat?.bookings : href === `${home}/calls` ? seat?.calls : 0) ?? 0;
    const more = useRef<HTMLDialogElement>(null);
    const find = useRef<HTMLDialogElement>(null);
    const choose = useRef<HTMLDialogElement>(null);
    const several = shops.length > 1;
    const finds = seat?.role !== 'support' && (seat?.may.includes('orders') ?? false);
    // The page of orders has a search of its own.
    const searches = url === `${home}/orders` || /\/orders\/\d+$/.test(url);

    return (
        <div className="min-h-dvh lg:grid lg:grid-cols-[220px_1fr]">
            <Head title={title} />
            <aside className="sticky top-0 hidden h-dvh flex-col overflow-y-auto bg-bar px-3.5 pt-6 pb-5 [scrollbar-width:thin] lg:flex">
                <Link href={home} className={`self-start px-2.5 ${several ? 'mb-2' : 'mb-5'}`}><Logo onBar /></Link>
                {several && <div className="mb-3"><ShopButton box={choose} onBar /></div>}
                <nav aria-label={t('menu')} className="grid gap-0.5">
                    {links.map(({ href, label, Icon }) => (
                        <Link
                            key={href} href={href} aria-current={here(href) ? 'page' : undefined}
                            className="flex min-h-11 items-center gap-3 rounded-box px-3 text-on-bar hover:bg-white/8 aria-[current=page]:bg-brand aria-[current=page]:font-semibold aria-[current=page]:text-on-brand"
                        >
                            <Icon size={20} aria-hidden />{label}{href === help && seat?.news && <News />}<Wait many={waits(href)} />
                        </Link>
                    ))}
                </nav>
                <div className="mt-auto px-2 pt-3">
                    <LanguageSwitch onBar />
                    <Link href="/me/security" className="flex min-h-11 items-center gap-2 px-2 text-small text-on-bar-muted hover:text-on-bar"><ShieldCheckIcon size={20} aria-hidden />{t('second/page')}</Link>
                    <Link href="/sign-out" method="post" as="button" className="flex min-h-11 items-center gap-2 px-2 text-small text-on-bar-muted hover:text-on-bar">
                        <SignOutIcon size={20} aria-hidden />{t('sign_out')}
                    </Link>
                    {!several && <p className="mt-3 truncate px-2 text-small font-semibold text-on-bar">{shop?.name}</p>}
                    <p className="truncate px-2 text-tiny text-on-bar-muted">{[seat?.name, t(`role/${seat?.role}`)].filter(Boolean).join(', ')}</p>
                </div>
            </aside>

            <div className={`min-w-0 lg:pb-8 ${bare ? '' : 'pb-24'}`}>
                <header className={`${bare ? 'hidden lg:flex' : 'flex'} min-h-20 flex-wrap items-center justify-between gap-3 px-4 pt-4 pb-3 lg:px-8`}>
                    {several && <div className="-mb-3 basis-full lg:hidden"><ShopButton box={choose} /></div>}
                    <h1 className="min-w-0 grow text-h2 font-semibold wrap-anywhere">{title}</h1>
                    {finds && !searches && <span className="lg:order-last"><FindButton box={find} /></span>}
                    <span className="flex flex-wrap items-center gap-2">{action}</span>
                </header>
                <main className="px-4 lg:px-8"><Looking /><Losing /><Room />{children}</main>
                {!bare && <footer className="mt-10 flex flex-wrap justify-between px-2 lg:hidden">
                    <LanguageSwitch />
                    <Link href="/me/security" className="inline-flex min-h-11 items-center gap-2 px-2 text-small text-muted"><ShieldCheckIcon size={20} aria-hidden />{t('second/page')}</Link>
                    <Link href="/sign-out" method="post" as="button" className="inline-flex min-h-11 items-center gap-2 px-2 text-small text-muted">
                        <SignOutIcon size={20} aria-hidden />{t('sign_out')}
                    </Link>
                </footer>}
            </div>

            <nav aria-label={t('menu')} className={`fixed inset-x-0 bottom-0 z-10 border-t border-line bg-surface pb-[env(safe-area-inset-bottom)] lg:hidden ${bare ? 'hidden' : 'flex'}`}>
                {inBar.map(({ href, label, Icon }) => (
                    <Link key={href} href={href} aria-current={here(href) ? 'page' : undefined} className={barItem}>
                        <span className="relative"><Icon size={24} weight={here(href) ? 'fill' : 'regular'} aria-hidden />{waits(href) > 0 && <span className="absolute -top-1.5 -right-3 min-w-4.5 rounded-full bg-brand px-1 text-center text-tiny font-semibold text-on-brand tabular-nums">{count(Math.min(waits(href), 99))}</span>}</span>{label}
                    </Link>
                ))}
                {inMore.length > 0 && (
                    <button type="button" aria-haspopup="dialog" aria-current={inMore.some((link) => here(link.href)) ? 'page' : undefined} onClick={() => more.current?.showModal()} className={barItem}>
                        <span className="relative"><DotsThreeIcon size={24} weight="bold" aria-hidden />{seat?.news && <span className="absolute -top-1 -right-2.5"><News /></span>}</span>{t('more')}
                    </button>
                )}
            </nav>
            {/* A tap beside the sheet closes it, as people expect. */}
            <dialog ref={more} aria-label={t('more')} onClick={() => more.current?.close()} className="mx-0 mt-auto mb-0 w-full max-w-none rounded-t-box bg-surface px-4 pt-3 pb-[max(1rem,env(safe-area-inset-bottom))] text-ink backdrop:bg-black/50 lg:hidden">
                <ul>
                    {inMore.map(({ href, label, Icon }) => (
                        <li key={href} className="border-b border-line">
                            <Link href={href} aria-current={here(href) ? 'page' : undefined} className="flex min-h-14 items-center gap-3.5 aria-[current=page]:font-semibold"><Icon size={24} weight={here(href) ? 'fill' : 'regular'} aria-hidden />{label}{href === help && seat?.news && <News />}<Wait many={waits(href)} /></Link>
                        </li>
                    ))}
                </ul>
                <button type="button" className="mt-2 min-h-12 w-full text-muted">{t('close')}</button>
            </dialog>
            {several && <ShopList box={choose} />}
            {finds && <FindOrder box={find} />}
            <Keys find={find} />
            <Note />
        </div>
    );
}
