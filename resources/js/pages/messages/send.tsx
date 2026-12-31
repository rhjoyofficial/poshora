import { Link, useForm } from '@inertiajs/react';
import { WarningCircleIcon } from '@phosphor-icons/react';
import { useState } from 'react';
import { Nothing } from '@/kit/lists';
import { Button } from '@/kit/parts';
import { useShared, useText } from '@/kit/shared';
import { Shell } from '@/kit/shell';
import { count } from '@/kit/shop';

type News = 'confirmed' | 'sent' | 'delivered';
type Row = { id: number; number: number; name: string; text: string; parts: number; why: string | null; failed: 'failed' | 'unsure' | null };
type Props = { news: News; counts: Record<News, number>; left: number; enough: number | null; auto: boolean; rows: Row[]; not_sent: { id: number; number: number; name: string; why: string }[] };

const box = 'size-5 shrink-0 accent-ink';

/** Every buyer who has not heard yet, with the very text they would get. */
export default function Send({ news, counts, left, enough, auto, rows, not_sent: notSent }: Props) {
    const { shop, seat } = useShared();
    const t = useText();
    const base = `/s/${shop?.slug}`;

    return (
        <Shell title={t('sms/page')} action={seat?.may.includes('settings') && <Link href={`${base}/sms/texts`} className="inline-flex min-h-11 items-center text-small font-semibold underline underline-offset-4">{t('sms/change_texts')}</Link>}>
            <nav aria-label={t('sms/page')} className="-mx-4 flex gap-5 overflow-x-auto border-b border-line px-4 [scrollbar-width:none] lg:mx-0 lg:gap-6 lg:px-0">
                {(['confirmed', 'sent', 'delivered'] as const).map((one) => (
                    <Link key={one} href={`${base}/sms?news=${one}`} aria-current={one === news ? 'page' : undefined} className="flex min-h-12 shrink-0 items-center gap-1.5 border-b-[3px] border-transparent whitespace-nowrap text-muted hover:text-ink aria-[current=page]:border-ink aria-[current=page]:font-semibold aria-[current=page]:text-ink">
                        {t(`sms/news/${one}`)} <span className="tabular-nums">{count(counts[one])}</span>
                    </Link>
                ))}
            </nav>
            {auto && <p className="mt-4 max-w-3xl text-small text-muted">{t('sms/auto_on')}</p>}
            {notSent.length > 0 && (
                <div role="status" className="mt-5 max-w-3xl rounded-box bg-bad-soft px-3.5 py-3">
                    <p className="flex items-center gap-2 font-semibold text-bad"><WarningCircleIcon size={20} aria-hidden />{t('sms/not_sent', { count: count(notSent.length) })}</p>
                    <ul>{notSent.map((one) => <li key={one.id} className="py-1.5 wrap-anywhere"><b className="font-semibold">{one.name}</b>, {t('parcel/open_order', { number: one.number })}<span className="block text-small">{one.why}</span></li>)}</ul>
                </div>
            )}
            {rows.length === 0
                ? <Nothing title={t('sms/none')} hint={t('sms/none_hint')} />
                : <Choose key={`${news} ${rows.map((row) => row.id).join()}`} news={news} rows={rows} left={enough === null ? left : Math.min(left, enough)} short={enough !== null && enough < left} base={base} />}
        </Shell>
    );
}

function Choose({ news, rows, left, short, base }: { news: News; rows: Row[]; left: number; short: boolean; base: string }) {
    const t = useText();
    const can = rows.filter((row) => row.why === null);
    // One that failed before is looked at first, so it is not chosen by itself.
    const [chosen, setChosen] = useState(() => new Set(can.filter((row) => !row.failed).map((row) => row.id)));
    const form = useForm({});
    const errors = Object.values(form.errors as Record<string, string | undefined>);
    const parts = can.reduce((sum, row) => sum + (chosen.has(row.id) ? row.parts : 0), 0);
    const all = can.length > 0 && chosen.size === can.length;
    const turn = (id: number) => setChosen((now) => { const next = new Set(now); if (!next.delete(id)) next.add(id); return next; });
    const send = () => {
        form.transform(() => ({ news, orders: [...chosen] }));
        form.post(`${base}/sms`, { onSuccess: () => window.scrollTo({ top: 0 }) });
    };

    return (
        <form noValidate onSubmit={(event) => { event.preventDefault(); send(); }} className="max-w-3xl pt-2">
            <label className="flex min-h-12 cursor-pointer items-center gap-3 border-b border-ink text-small text-muted">
                <input type="checkbox" className={box} checked={all} disabled={can.length === 0} ref={(node) => { if (node) node.indeterminate = !all && chosen.size > 0; }} onChange={() => setChosen(new Set(all ? [] : can.map((row) => row.id)))} />{t('parcel/choose_all')}
            </label>
            <ul>
                {rows.map((row) => (
                    <li key={row.id} className="border-b border-line">
                        <label className={`flex items-start gap-3 py-3 ${row.why ? '' : 'cursor-pointer'}`}>
                            <input type="checkbox" className={`${box} mt-1`} disabled={row.why !== null} checked={chosen.has(row.id)} onChange={() => turn(row.id)} />
                            <span className="min-w-0 flex-1">
                                <span className="flex items-baseline justify-between gap-3"><span className="min-w-0 wrap-anywhere"><b className="font-semibold">{row.name}</b>, {t('parcel/open_order', { number: row.number })}</span><span className="shrink-0 text-small text-muted tabular-nums">{t('sms/parts', { parts: count(row.parts) })}</span></span>
                                <span className="block text-small text-muted wrap-anywhere">{row.text}</span>
                                {row.why && <span className="block text-small text-bad">{row.why}</span>}
                                {!row.why && row.failed && <span className="block text-small text-bad">{t(`sms/${row.failed}`)}</span>}
                            </span>
                        </label>
                    </li>
                ))}
            </ul>
            <div className="sticky bottom-[calc(3.75rem+env(safe-area-inset-bottom))] z-10 -mx-4 mt-4 border-t border-line bg-surface px-4 py-3 lg:static lg:mx-0 lg:flex lg:items-center lg:justify-between lg:gap-5 lg:border-0 lg:bg-transparent lg:px-0">
                <p className={`mb-2 text-small lg:mb-0 ${parts > left ? 'text-bad' : 'text-muted'}`}>{t(short ? 'sms/enough_for' : parts > left ? 'sms/too_many' : 'sms/left', { left: count(left) })}</p>
                {errors.length > 0 && <p role="alert" className="mb-2 text-small text-bad">{errors[0]}</p>}
                <Button busy={form.processing} disabled={chosen.size === 0} className="w-full whitespace-nowrap lg:w-auto">{t('sms/go_many', { people: count(chosen.size), parts: count(parts) })}</Button>
            </div>
        </form>
    );
}
