import { Link, router } from '@inertiajs/react';
import { useRef, useState } from 'react';
import type { Good } from '@/pages/orders/kinds';
import { Finder } from '@/kit/finder';
import { Nothing, Pages, Thumb } from '@/kit/lists';
import { Button } from '@/kit/parts';
import { useShared, useText } from '@/kit/shared';
import { Shell } from '@/kit/shell';
import { count, full, taka } from '@/kit/shop';
import type { Counts } from './index';

type Row = { id: number; name: string; code: string | null; there: number | null; here: number | null; trouble: boolean; ours: { name: string; label: string; photo: string | null } | null };
type Props = { tab: keyof Counts; page: number; counts: Counts; rows: Row[]; listed: boolean; before: string | null; after: string | null };

const tabs = ['open', 'changes', 'empties', 'trouble', 'all'] as const;
const quiet = 'inline-flex min-h-11 min-w-11 items-center text-small font-semibold underline underline-offset-4';

export default function WooGoods({ tab, page, counts, rows, listed, before, after }: Props) {
    const { shop } = useShared();
    const t = useText();
    const home = `/s/${shop?.slug}/woo`;
    const box = useRef<HTMLDialogElement>(null);
    const [about, setAbout] = useState<Row | null>(null);
    const choose = (variant: number | null) => router.post(`${home}/goods/${about?.id}`, { variant }, { preserveScroll: true, onSuccess: () => box.current?.close() });

    return (
        <Shell title={t('woo/goods_title')} action={<Link href={home} className={quiet}>{t('woo/back')}</Link>}>
            <div className="max-w-4xl">
                <nav aria-label={t('woo/goods_title')} className="flex gap-5 overflow-x-auto border-b border-line">
                    {tabs.filter((name) => name === tab || name === 'open' || name === 'all' || counts[name] > 0).map((name) => (
                        <Link key={name} href={`${home}/goods?tab=${name}`} aria-current={name === tab ? 'page' : undefined} className="flex min-h-12 min-w-11 items-center gap-1.5 border-b-3 border-transparent whitespace-nowrap text-muted hover:text-ink aria-[current=page]:border-ink aria-[current=page]:font-semibold aria-[current=page]:text-ink">
                            {t(`woo/tabs/${name}`)}<span className="tabular-nums">{count(counts[name])}</span>
                        </Link>
                    ))}
                </nav>
                {rows.length > 0 && <p className="mt-4 max-w-[60ch] text-muted">{t(`woo/about/${tab}`)}</p>}
                {rows.length === 0 && <div className="mt-6"><Nothing title={t(!listed ? 'woo/reading' : page > 1 ? 'woo/end' : `woo/none/${tab}`)} /></div>}
                <ul className="mt-3">
                    {rows.map((row) => (
                        <li key={row.id} className="grid gap-x-8 gap-y-2 border-b border-line py-4 md:grid-cols-[1fr_1fr_9rem]">
                            <div className="min-w-0">
                                <b className="block font-semibold wrap-anywhere">{row.name}</b>
                                <span className="text-small text-muted wrap-anywhere">{row.code ? t('woo/code', { code: row.code }) : t('woo/no_code')}</span>
                            </div>
                            <div className="min-w-0">
                                {row.ours && <span className="flex items-center gap-3"><Thumb src={row.ours.photo} className="h-11 w-9" /><span className="min-w-0 wrap-anywhere"><span className="sr-only">{t('woo/ours')}: </span>{full(row.ours)}</span></span>}
                                <button type="button" onClick={() => { setAbout(row); box.current?.showModal(); }} className={quiet}>{t(row.ours ? 'woo/change' : 'woo/choose')}<span className="sr-only">: {row.name}</span></button>
                            </div>
                            <dl className="grid grid-cols-[auto_1fr] content-start gap-x-3 text-small md:justify-self-end">
                                {row.ours && <><dt className="text-muted">{t('woo/here')}</dt><dd className="text-right font-semibold tabular-nums">{row.here === null ? t('woo/not_counted') : count(row.here)}</dd></>}
                                <dt className="text-muted">{t('woo/there')}</dt><dd className="text-right font-semibold tabular-nums">{row.there === null ? t('woo/not_counted') : count(row.there)}</dd>
                                {row.trouble && <dd className="col-span-2 text-bad">{t('woo/not_taken')}</dd>}
                            </dl>
                        </li>
                    ))}
                </ul>
                <Pages before={before} after={after} />
            </div>
            <dialog ref={box} aria-labelledby="which" className="mx-auto mt-[8dvh] mb-auto max-h-[80dvh] w-[min(34rem,calc(100vw-2rem))] overflow-y-auto rounded-box bg-surface p-5 text-ink backdrop:bg-black/50">
                <h2 id="which" className="mb-3 text-h3 font-semibold wrap-anywhere">{t('woo/which', { name: about?.name ?? '' })}</h2>
                <Finder<Good>
                    key={about?.id} from={`/s/${shop?.slug}/orders/goods`} label={t('woo/find')} hint={t('woo/find_hint')} none={t('woo/find_none')}
                    about={(good) => (good.free === null ? t('woo/not_counted') : t('woo/free', { count: count(good.free) }))} price={(good) => t('woo/taka', { amount: taka(good.price) })} onPick={(good) => choose(good.id)}
                />
                <div className="mt-5 flex flex-wrap gap-2.5">
                    <Button type="button" look="plain" onClick={() => box.current?.close()}>{t('order/not_now')}</Button>
                    {about?.ours && <Button type="button" look="danger" onClick={() => choose(null)}>{t('woo/none_of_ours')}</Button>}
                </div>
            </dialog>
        </Shell>
    );
}
