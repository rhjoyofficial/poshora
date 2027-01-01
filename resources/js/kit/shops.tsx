import { Link } from '@inertiajs/react';
import { CaretUpDownIcon, CheckIcon, PlusIcon, StorefrontIcon } from '@phosphor-icons/react';
import type { RefObject } from 'react';
import { useShared, useText } from './shared';

type Box = { box: RefObject<HTMLDialogElement | null> };

/** Which shop is open, for who has more than one. A press lists the others. */
export function ShopButton({ box, onBar = false }: Box & { onBar?: boolean }) {
    const { shop } = useShared();
    const t = useText();

    return (
        <button
            type="button" aria-haspopup="dialog" onClick={() => box.current?.showModal()}
            className={`flex min-h-11 max-w-full items-center gap-2 rounded-box text-left text-small font-semibold ${onBar ? 'w-full px-3 text-on-bar hover:bg-white/8' : 'text-muted hover:text-ink'}`}
        >
            <span className="min-w-0 truncate">{shop?.name}</span><CaretUpDownIcon size={18} aria-hidden className={`shrink-0 ${onBar ? 'ml-auto' : ''}`} /><span className="sr-only">{t('shops/change')}</span>
        </button>
    );
}

/** All shops of this person. From below on a phone, beside the menu on a computer. */
export function ShopList({ box }: Box) {
    const { shop, shops } = useShared();
    const t = useText();

    return (
        <dialog
            ref={box} aria-labelledby="shops-title" onClick={() => box.current?.close()}
            className="mx-0 mt-auto mb-0 max-h-[80dvh] w-full max-w-none overflow-y-auto rounded-t-box bg-surface px-4 pt-4 pb-[max(1rem,env(safe-area-inset-bottom))] text-ink backdrop:bg-black/50 lg:mt-16 lg:mb-auto lg:ml-3.5 lg:w-80 lg:rounded-box"
        >
            <h2 id="shops-title" className="px-2 text-h3 font-semibold">{t('shops/title')}</h2>
            <ul className="mt-2">
                {shops.map((one) => {
                    const here = one.slug === shop?.slug;

                    return (
                        <li key={one.slug}>
                            <Link href={`/s/${one.slug}`} aria-current={here ? 'true' : undefined} className="flex min-h-13 items-center gap-3 rounded-box px-2 py-1.5 hover:bg-sunken aria-[current=true]:bg-sunken">
                                <StorefrontIcon size={22} aria-hidden className="shrink-0" />
                                <span className="min-w-0 flex-1"><b className="block truncate font-semibold">{one.name}</b>{one.status !== 'live' && <span className="block text-small text-muted">{t(one.status === 'closed' ? 'leaving/closed_mark' : 'shops/not_open')}</span>}</span>
                                {here && <CheckIcon size={20} weight="bold" aria-hidden className="shrink-0" />}
                            </Link>
                        </li>
                    );
                })}
            </ul>
            <div className="mt-2 border-t border-line pt-2">
                <Link href="/start" className="flex min-h-13 items-center gap-3 rounded-box px-2 font-semibold hover:bg-sunken"><PlusIcon size={22} aria-hidden />{t('new_shop')}</Link>
            </div>
            <button type="button" className="mt-1 min-h-12 w-full text-muted lg:hidden">{t('close')}</button>
        </dialog>
    );
}
