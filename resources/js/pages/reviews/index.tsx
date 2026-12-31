import { Link, router, useForm } from '@inertiajs/react';
import { StarIcon } from '@phosphor-icons/react';
import { useRef, useState } from 'react';
import { Ask } from '@/kit/ask';
import { Badge, Nothing, Pages } from '@/kit/lists';
import { Area, Choice } from '@/kit/parts';
import { useShared, useText, when } from '@/kit/shared';
import { Shell } from '@/kit/shell';
import { count } from '@/kit/shop';

type Row = {
    id: number; stars: number; name: string; words: string | null; photos: number[]; state: 'shown' | 'held' | 'hidden'; reason: string | null; answer: string | null; at: string; product: string; returned: boolean;
    claims: string[]; order?: { id: number; number: number };
};
const tabs = ['new', 'held', 'hidden', 'all'] as const;
const quiet = 'inline-flex min-h-11 items-center font-semibold underline underline-offset-4';

export default function Reviews({ tab, held, reasons, rows, before, after }: { tab: (typeof tabs)[number]; held: number; reasons: string[]; rows: Row[]; before: string | null; after: string | null }) {
    const { shop, locale } = useShared();
    const t = useText();
    const base = `/s/${shop?.slug}/reviews`;
    const [one, setOne] = useState<Row | null>(null);
    const boxes = { answer: useRef<HTMLDialogElement>(null), hide: useRef<HTMLDialogElement>(null), show: useRef<HTMLDialogElement>(null) };
    const answer = useForm({ body: '' });
    const hide = useForm({ reason: '' });
    const [busy, setBusy] = useState(false);
    const show = (row: Row) => router.post(`${base}/${row.id}/show`, {}, { preserveScroll: true, onStart: () => setBusy(true), onFinish: () => { setBusy(false); boxes.show.current?.close(); } });
    const open = (row: Row, box: keyof typeof boxes) => { setOne(row); answer.setData('body', row.answer ?? ''); answer.clearErrors(); hide.setData('reason', ''); hide.clearErrors(); boxes[box].current?.showModal(); };

    return (
        <Shell title={t('reviews/title')}>
            <p className="-mt-1 mb-3 max-w-2xl text-muted">{t('reviews/lead')}</p>
            <nav aria-label={t('reviews/title')} className="-mx-4 mb-2 flex max-w-3xl gap-5 overflow-x-auto border-b border-line px-4 [scrollbar-width:none] lg:mx-0 lg:px-0">
                {tabs.map((name) => <Link key={name} href={`${base}?tab=${name}`} aria-current={name === tab ? 'page' : undefined} className="flex min-h-12 min-w-11 items-center gap-1.5 border-b-3 border-transparent whitespace-nowrap text-muted hover:text-ink aria-[current=page]:border-ink aria-[current=page]:font-semibold aria-[current=page]:text-ink">{t(`reviews/tabs/${name}`)}{name === 'held' && held > 0 && <span className="tabular-nums">{count(held)}</span>}</Link>)}
            </nav>
            {rows.length === 0 && <div className="mt-6 max-w-3xl"><Nothing title={t(`reviews/none/${tab}`)} /></div>}
            <ul className="max-w-3xl">
                {rows.map((row) => (
                    <li key={row.id} className="border-b border-line py-4">
                        <div className="flex flex-wrap items-center justify-between gap-x-4 gap-y-1">
                            <span className="flex items-center" role="img" aria-label={t('reviews/of_five', { count: row.stars })}>{[1, 2, 3, 4, 5].map((n) => <StarIcon key={n} size={18} weight="fill" className={n <= row.stars ? 'text-ink' : 'text-line'} aria-hidden />)}</span>
                            <span className="flex gap-2">{row.returned && <Badge tone="quiet">{t('reviews/returned')}</Badge>}{row.state !== 'shown' && <Badge tone={row.state === 'held' ? 'warn' : 'quiet'}>{t(row.state === 'hidden' && row.reason ? `reviews/reasons/${row.reason}` : 'reviews/tabs/held')}</Badge>}</span>
                        </div>
                        <p className="mt-1 font-semibold wrap-anywhere">{row.product}</p>
                        {row.words && <p className="mt-1 whitespace-pre-line wrap-anywhere">{row.words}</p>}
                        {row.photos.length > 0 && <p className="mt-2 flex gap-2">{row.photos.map((which) => <a key={which} href={`${base}/${row.id}/photo/${which}`} target="_blank" rel="noreferrer" className="block"><img src={`${base}/${row.id}/photo/${which}`} alt={t('reviews/photo', { name: row.name })} loading="lazy" width={80} height={80} className="size-20 rounded-box object-cover" /></a>)}</p>}
                        <p className="mt-1.5 text-small text-muted wrap-anywhere">{row.name}, {when(row.at, locale)}{row.order && <>, <Link href={`/s/${shop?.slug}/orders/${row.order.id}`} className="inline-flex min-h-11 items-center underline underline-offset-4">{t('order/number', { number: row.order.number })}</Link></>}</p>
                        {row.claims.length > 0 && <p className="mt-2 rounded-box bg-warn-soft px-3.5 py-2.5 text-small text-warn">{t('reviews/claims', { words: row.claims.join(', ') })}</p>}
                        {row.answer && <p className="mt-2 rounded-box bg-sunken px-3.5 py-2.5 whitespace-pre-line wrap-anywhere"><b className="block text-small font-semibold">{t('reviews/you_said')}</b>{row.answer}</p>}
                        <p className="mt-1 flex flex-wrap gap-x-5 text-small">
                            <button type="button" onClick={() => open(row, 'answer')} className={quiet}>{t(row.answer ? 'reviews/change' : 'reviews/answer')}</button>
                            {row.state !== 'shown' && <button type="button" disabled={busy} onClick={() => (row.claims.length > 0 ? open(row, 'show') : show(row))} className={quiet}>{t('reviews/show')}</button>}
                            {row.state !== 'hidden' && <button type="button" onClick={() => open(row, 'hide')} className={quiet}>{t('reviews/hide')}</button>}
                        </p>
                    </li>
                ))}
            </ul>
            <div className="max-w-3xl"><Pages before={before} after={after} /></div>

            <Ask box={boxes.answer} title={t('reviews/answer')} go={t('reviews/save')} busy={answer.processing} onGo={() => answer.post(`${base}/${one?.id}/answer`, { preserveScroll: true, onSuccess: () => boxes.answer.current?.close() })}>
                <Area label={t('reviews/your_words')} hint={t('reviews/your_words_hint')} rows={4} maxLength={400} {...(answer.errors.body ? { error: answer.errors.body } : {})} value={answer.data.body} onChange={(event) => answer.setData('body', event.target.value)} />
            </Ask>
            <Ask box={boxes.hide} title={t('reviews/hide_sure')} go={t('reviews/hide')} busy={hide.processing} onGo={() => hide.post(`${base}/${one?.id}/hide`, { preserveScroll: true, onSuccess: () => boxes.hide.current?.close() })}>
                <p className="text-muted">{t('reviews/hide_hint')}</p>
                <fieldset><legend className="mb-2 font-semibold">{t('reviews/why')}</legend><div className="flex flex-wrap gap-2">{reasons.map((reason) => <Choice key={reason} name="reason" on={hide.data.reason === reason} wrong={!!hide.errors.reason} onChoose={() => hide.setData('reason', reason)}>{t(`reviews/reasons/${reason}`)}</Choice>)}</div></fieldset>
                {hide.errors.reason && <p role="alert" className="text-small text-bad">{hide.errors.reason}</p>}
            </Ask>
            <Ask box={boxes.show} title={t('reviews/show_sure')} go={t('reviews/show')} busy={busy} onGo={() => one && show(one)}><p className="text-muted">{t('reviews/show_hint')}</p></Ask>
        </Shell>
    );
}
