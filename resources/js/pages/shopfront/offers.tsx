import { Link } from '@inertiajs/react';
import { CaretRightIcon, CheckIcon, CopyIcon, EyeIcon } from '@phosphor-icons/react';
import { useState } from 'react';
import { BinLink } from '@/kit/bin';
import { Badge, Nothing, Pages } from '@/kit/lists';
import { buttonClass } from '@/kit/parts';
import { day, useShared, useText } from '@/kit/shared';
import { Shell } from '@/kit/shell';
import { count, taka } from '@/kit/shop';

type Coupon = { id: number; code: string; kind: 'taka' | 'percent'; value: number; least_total: number; used: number; use_limit: number | null; last_day: string; state: 'on' | 'off' | 'over' | 'used_up' | 'later' };
type Page = { id: number; headline: string; product: string; url: string; slug: string; orders: number; state: 'on' | 'off' | 'no_product' };
type Ends = [string | null, string | null];

const tones = { on: 'good', off: 'quiet', over: 'quiet', used_up: 'quiet', later: 'warn', no_product: 'bad' } as const;
const icon = 'relative grid size-11 place-items-center rounded-box text-muted hover:bg-sunken hover:text-ink';

export default function Offers({ coupons, pages, more }: { coupons: Coupon[]; pages: Page[]; more: { coupons: Ends; pages: Ends } }) {
    const { shop, locale } = useShared();
    const t = useText();
    const base = `/s/${shop?.slug}/offers`;
    const off = (coupon: Coupon) => (coupon.kind === 'percent' ? `${coupon.value}%` : `${taka(coupon.value)} ${t('taka')}`);
    const used = (coupon: Coupon) => (coupon.use_limit === null ? count(coupon.used) : t('used_of', { used: count(coupon.used), limit: count(coupon.use_limit) }));

    return (
        <Shell title={t('offers_title')}>
            <section>
                <div className="flex flex-wrap items-center justify-between gap-3 pb-3">
                    <h2 className="text-h3 font-semibold">{t('coupons')}</h2>
                    <Link href={`${base}/coupon/new`} className={buttonClass()}>{t('coupon_new')}</Link>
                </div>
                {coupons.length === 0 && <Nothing title={t('coupons_none')} hint={t('coupons_none_hint')} />}
                {coupons.length > 0 && (
                    <table className="w-full border-collapse">
                        <thead>
                            <tr className="border-b border-ink text-right text-small text-muted">
                                <th scope="col" className="py-2 text-left font-normal">{t('coupon_code')}</th>
                                <th scope="col" className="py-2 pl-4 font-normal">{t('col_off')}</th>
                                <th scope="col" className="hidden py-2 pl-4 font-normal sm:table-cell">{t('col_used')}</th>
                                <th scope="col" className="hidden py-2 pl-8 text-left font-normal sm:table-cell">{t('col_ends')}</th>
                                <th scope="col" className="w-32 py-2 pl-4 text-left font-normal">{t('col_state')}</th>
                                <th className="hidden w-8 sm:table-cell"><span className="sr-only">{t('address_see')}</span></th>
                            </tr>
                        </thead>
                        <tbody>
                            {coupons.map((coupon) => (
                                <tr key={coupon.id} className="relative border-b border-line text-right tabular-nums hover:bg-sunken">
                                    <td className="py-3 text-left">
                                        <Link href={`${base}/coupon/${coupon.id}`} className="font-semibold wrap-anywhere after:absolute after:inset-0">{coupon.code}</Link>
                                        {coupon.least_total > 0 && <span className="block text-small text-muted">{t('coupon_over', { amount: taka(coupon.least_total) })}</span>}
                                        <span className="block text-small text-muted sm:hidden">{t('col_used')} {used(coupon)}</span>
                                    </td>
                                    <td className="pl-4">{off(coupon)}</td>
                                    <td className="hidden pl-4 sm:table-cell">{used(coupon)}</td>
                                    <td className="hidden pl-8 text-left sm:table-cell">{coupon.last_day ? day(coupon.last_day, locale) : t('no_end')}</td>
                                    <td className="pl-4 text-left"><Badge tone={tones[coupon.state]}>{t(`offer_state/${coupon.state}`)}</Badge></td>
                                    <td className="hidden sm:table-cell"><CaretRightIcon size={18} className="ml-auto text-muted" aria-hidden /></td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                )}
                <Pages before={more.coupons[0]} after={more.coupons[1]} />
            </section>

            <section className="mt-10">
                <div className="flex flex-wrap items-center justify-between gap-3 pb-3">
                    <h2 className="text-h3 font-semibold">{t('landings')}</h2>
                    <Link href={`${base}/page/new`} className={buttonClass('plain')}>{t('landing_new')}</Link>
                </div>
                {pages.length === 0 && <Nothing title={t('landings_none')} hint={t('landings_none_hint')} />}
                {pages.length > 0 && (
                    <ul className="border-t border-ink">
                        {pages.map((page) => (
                            <li key={page.id} className="relative flex flex-wrap items-center gap-x-4 gap-y-1 border-b border-line py-3 hover:bg-sunken">
                                <div className="min-w-0 flex-[1_1_16rem]">
                                    <Link href={`${base}/page/${page.id}`} className="font-semibold wrap-anywhere after:absolute after:inset-0">{page.headline}</Link>
                                    <span className="block text-small text-muted wrap-anywhere">{page.product}, /offer/{page.slug}</span>
                                </div>
                                <span className="tabular-nums">{t('landing_orders')} {count(page.orders)}</span>
                                <Badge tone={tones[page.state]}>{t(`offer_state/${page.state}`)}</Badge>
                                <span className="flex">
                                    <a href={`/s/${shop?.slug}/preview?offer=${page.slug}`} target="_blank" rel="noreferrer" aria-label={`${t('look_see')}: ${page.headline}`} title={t('look_see')} className={icon}><EyeIcon size={20} aria-hidden /></a>
                                    <CopyLink url={page.url} name={page.headline} />
                                </span>
                            </li>
                        ))}
                    </ul>
                )}
                <Pages before={more.pages[0]} after={more.pages[1]} />
                <BinLink kind="pages" />
            </section>
        </Shell>
    );
}

function CopyLink({ url, name }: { url: string; name: string }) {
    const t = useText();
    const [done, setDone] = useState(false);
    const copy = async () => {
        await navigator.clipboard.writeText(url);
        setDone(true);
        setTimeout(() => setDone(false), 2000);
    };

    return (
        <button type="button" onClick={copy} aria-label={`${t('copy')}: ${name}`} title={t(done ? 'copied' : 'copy')} className={icon}>
            {done ? <CheckIcon size={20} className="text-good" aria-hidden /> : <CopyIcon size={20} aria-hidden />}
            <span aria-live="polite" className="sr-only">{done && t('copied')}</span>
        </button>
    );
}
