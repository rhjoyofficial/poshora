import { Head, Link, useForm } from '@inertiajs/react';
import { ArrowLeftIcon, MinusIcon, PlusIcon } from '@phosphor-icons/react';
import { useId } from 'react';
import { Thumb } from '@/kit/lists';
import { Button } from '@/kit/parts';
import { useShared, useText } from '@/kit/shared';
import { count, latin } from '@/kit/shop';
import type { StockLine } from './index';

const reasons = ['damaged', 'lost', 'corrected'] as const;
type Props = { variant: StockLine; place: number | null; total: number | null };

function pieces(typed: string): number | null {
    const text = latin(typed).replace(/[,\s]/g, '');

    return /^\d{1,7}$/.test(text) ? Number(text) : null;
}

/** One question on the screen: how many do you see? A new variant starts the page afresh. */
export default function Count(props: Props) {
    return <CountOne key={props.variant.id} {...props} />;
}

function CountOne({ variant, place, total }: Props) {
    const { shop } = useShared();
    const t = useText();
    const id = useId();
    const base = `/s/${shop?.slug}/stock`;
    const one = place === null;
    const form = useForm<{ found: string; why: string | null; one: boolean }>({ found: variant.counted ? String(Math.max(0, variant.on_hand)) : '', why: null, one });

    const found = pieces(form.data.found);
    const gap = found === null || !variant.counted ? 0 : found - variant.on_hand;
    // From the newest number, not the one on the screen: thumbs are faster than a slow phone.
    const step = (by: number) => form.setData((now) => ({ ...now, found: String(Math.max(0, (pieces(now.found) ?? 0) + by)) }));
    // "seen" is the number that stands on the screen now. If somebody else counted
    // meanwhile, the page shows the new one and keeps what was typed.
    const send = (address: string) => {
        form.transform((data) => ({ ...data, seen: variant.on_hand }));
        form.post(address);
    };
    const round = 'grid size-14 shrink-0 place-items-center rounded-box border border-line bg-surface hover:bg-sunken active:translate-y-px disabled:opacity-50';
    const problem = form.errors.found ?? form.errors.why;

    return (
        <form noValidate onSubmit={(event) => { event.preventDefault(); send(`${base}/${variant.id}/count`); }} className="mx-auto flex min-h-dvh max-w-xl flex-col">
            <Head title={t('stock_counting')} />
            <header className="flex min-h-16 items-center gap-1 bg-bar px-2 text-on-bar lg:mt-6 lg:rounded-t-box">
                <Link href={one ? `${base}/${variant.id}` : base} aria-label={t('back')} className="grid size-12 place-items-center rounded-box hover:bg-white/8"><ArrowLeftIcon size={24} aria-hidden /></Link>
                <h1 className="flex-1 text-h3 font-semibold">{t('stock_counting')}</h1>
                {!one && <span className="pr-3 font-semibold tabular-nums">{place} / {total}</span>}
            </header>
            <Thumb src={variant.photo} className="aspect-[6/5] max-h-[38dvh] w-full rounded-none!" />

            <main className="flex-1 px-4 pt-4 pb-6">
                <h2 className="text-h3 font-semibold wrap-anywhere">{[variant.name, variant.label].filter(Boolean).join(', ')}</h2>
                <p className="text-muted">{variant.counted ? t('book_says', { count: count(variant.on_hand) }) : t('book_empty')}</p>
                {variant.held > 0 && <p className="text-muted">{t('book_held', { count: count(variant.held) })}</p>}

                <div className="mt-4 flex items-center gap-3">
                    <button type="button" aria-label={t('one_less')} disabled={found === 0} onClick={() => step(-1)} className={round}><MinusIcon size={24} aria-hidden /></button>
                    <label htmlFor={id} className="sr-only">{t('count_field')}</label>
                    <input
                        id={id} inputMode="numeric" autoComplete="off" maxLength={9} placeholder="0" aria-invalid={!!form.errors.found} aria-describedby={`${id}-note`}
                        value={form.data.found} onChange={(event) => form.setData('found', event.target.value)} onFocus={(event) => event.target.select()}
                        className="w-full min-w-0 rounded-box bg-transparent py-1 text-center text-h1 font-bold tabular-nums outline-none placeholder:text-muted focus-visible:ring-1 focus-visible:ring-ink"
                    />
                    <button type="button" aria-label={t('one_more')} onClick={() => step(1)} className={round}><PlusIcon size={24} aria-hidden /></button>
                </div>

                <div id={`${id}-note`} aria-live="polite" className="mt-5">
                    {problem
                        ? <p role="alert" className="rounded-box bg-bad-soft px-3.5 py-2.5 font-semibold text-bad">{problem}</p>
                        : gap < 0
                            ? <p className="rounded-box bg-bad-soft px-3.5 py-2.5 font-semibold text-bad">{t('fewer', { count: count(-gap) })}</p>
                            : gap > 0 && <p className="rounded-box bg-warn-soft px-3.5 py-2.5 font-semibold text-warn">{t('more_found', { count: count(gap) })}</p>}
                </div>
                {gap < 0 && (
                    <fieldset className="mt-3.5 flex flex-wrap gap-2">
                        <legend className="sr-only">{t('move_what')}</legend>
                        {reasons.map((why) => (
                            <label key={why} className="flex min-h-11 cursor-pointer items-center rounded-box border border-line bg-surface px-3.5 font-semibold has-checked:border-ink has-checked:bg-ink has-checked:text-bg has-focus-visible:outline-2 has-focus-visible:outline-offset-2 has-focus-visible:outline-ink">
                                <input type="radio" name="why" value={why} checked={form.data.why === why} onChange={() => form.setData('why', why)} className="sr-only" />{t(`why/${why}`)}
                            </label>
                        ))}
                    </fieldset>
                )}
            </main>

            <footer className="sticky bottom-0 grid gap-1 border-t border-line bg-surface px-4 py-3 pb-[max(0.75rem,env(safe-area-inset-bottom))]">
                <Button busy={form.processing} disabled={found === null || (gap < 0 && !form.data.why)}>{t(one ? 'count_save' : 'count_next')}</Button>
                {!one && <Link href={`${base}/count?after=${variant.id}`} className="grid min-h-11 place-items-center text-small text-muted hover:text-ink">{t('count_skip')}</Link>}
            </footer>
        </form>
    );
}
