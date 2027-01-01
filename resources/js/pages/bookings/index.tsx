import { Link, router, useForm } from '@inertiajs/react';
import { PhoneIcon } from '@phosphor-icons/react';
import { useRef, useState } from 'react';
import { Ask } from '@/kit/ask';
import { Badge, Nothing, Pages, Search } from '@/kit/lists';
import { Area, buttonClass, Choice } from '@/kit/parts';
import { clock, day, useShared, useText, when } from '@/kit/shared';
import { Shell } from '@/kit/shell';
import { count } from '@/kit/shop';

const states = ['new', 'called', 'agreed', 'done', 'not_coming'] as const;
const tones = { new: 'warn', called: 'quiet', agreed: 'good', done: 'quiet', not_coming: 'quiet' } as const;
const tabs = ['new', 'coming', 'all'] as const;
type State = (typeof states)[number];
type Said = { name: string; day: string | null; people: number | null; message: string | null };
type Row = Said & {
    id: number; title: string; phone: string; phone_here: string; at: string | null; state: State; wrote_again: boolean;
    again: (Said & { at_time: string | null; at: string })[]; not_kept: number; note: string | null; came: string; seen: string;
};
type Props = { tab: (typeof tabs)[number]; q: string; waiting: number; has_form: boolean; rows: Row[]; before: string | null; after: string | null };

const quiet = 'inline-flex min-h-11 min-w-11 items-center font-semibold underline underline-offset-4';

export default function Bookings({ tab, q, waiting, has_form, rows, before, after }: Props) {
    const { shop, locale } = useShared();
    const t = useText();
    const base = `/s/${shop?.slug}/bookings`;
    const [one, setOne] = useState<Row | null>(null);
    const write = useRef<HTMLDialogElement>(null);
    const drop = useRef<HTMLDialogElement>(null);
    const [busy, setBusy] = useState(false);
    const form = useForm<{ state: State; note: string; seen: string }>({ state: 'called', note: '', seen: '' });
    const open = (row: Row) => {
        setOne(row);
        // Whoever opens it has mostly just called.
        form.setData({ state: row.state === 'new' ? 'called' : row.state, note: row.note ?? '', seen: row.seen });
        form.clearErrors();
        write.current?.showModal();
    };
    const wanted = (said: Said, at: string | null) => [said.day && day(said.day, locale), at && clock(at), said.people && t(said.people === 1 ? 'booking/person' : 'booking/people', { count: said.people })].filter(Boolean).join(', ');
    const problem = form.errors.seen ?? form.errors.state ?? form.errors.note;

    return (
        <Shell title={t('booking/title')} action={<Search value={q} label={t('booking/find')} hint={t('booking/find')} />}>
            <p className="-mt-1 mb-3 max-w-2xl text-muted">{t('booking/lead')}</p>
            <nav aria-label={t('booking/title')} className="-mx-4 mb-2 flex max-w-3xl gap-5 overflow-x-auto border-b border-line px-4 [scrollbar-width:none] lg:mx-0 lg:px-0">
                {tabs.map((name) => <Link key={name} href={`${base}?tab=${name}`} aria-current={name === tab ? 'page' : undefined} className="flex min-h-12 min-w-11 items-center gap-1.5 border-b-3 border-transparent whitespace-nowrap text-muted hover:text-ink aria-[current=page]:border-ink aria-[current=page]:font-semibold aria-[current=page]:text-ink">{t(`booking/tabs/${name}`)}{name === 'new' && waiting > 0 && <span className="tabular-nums">{count(waiting)}</span>}</Link>)}
            </nav>
            {rows.length === 0 && <div className="mt-6 max-w-3xl"><Nothing title={t(q ? 'booking/none_found' : `booking/none/${tab}`)} {...(q || has_form ? {} : { hint: t('booking/no_form') })} /></div>}
            <ul className="max-w-3xl">
                {rows.map((row) => (
                    <li key={row.id} className="border-b border-line py-4">
                        <div className="flex items-start justify-between gap-4">
                            <p className="min-w-0 text-h3 font-semibold wrap-anywhere">{wanted(row, row.at) || row.title}</p>
                            <span className="flex shrink-0 flex-wrap justify-end gap-2">{row.wrote_again && <Badge tone="warn">{t('booking/again')}</Badge>}<Badge tone={tones[row.state]}>{t(`booking/state/${row.state}`)}</Badge></span>
                        </div>
                        <p className="mt-0.5 wrap-anywhere">{row.name}</p>
                        {row.message && <p className="mt-1 whitespace-pre-line wrap-anywhere">{row.message}</p>}
                        {row.again.map((said, i) => (
                            <div key={`${said.at} ${i}`} className="mt-2 rounded-box bg-sunken px-3.5 py-2.5 wrap-anywhere">
                                <p className="text-small text-muted">{t('booking/wrote', { at: when(said.at, locale) })}</p>
                                <p>{[said.name, wanted(said, said.at_time)].filter(Boolean).join(', ')}</p>
                                {said.message && <p className="whitespace-pre-line">{said.message}</p>}
                            </div>
                        ))}
                        {row.wrote_again && row.not_kept > 0 && <p className="text-small text-warn">{t('booking/not_kept', { count: String(row.not_kept) })}</p>}
                        {row.note && <p className="mt-2 border-l-2 border-line pl-3 whitespace-pre-line text-muted wrap-anywhere">{row.note}</p>}
                        <p className="mt-1.5 text-small text-muted wrap-anywhere">{t('booking/came', { title: row.title, at: when(row.came, locale) })}</p>
                        <p className="mt-2 flex flex-wrap items-center gap-x-5 gap-y-1">
                            <a href={`tel:${row.phone}`} className={buttonClass(row.state === 'new' || row.wrote_again ? 'main' : 'plain')}><PhoneIcon size={20} aria-hidden />{row.phone_here}</a>
                            <button type="button" onClick={() => open(row)} className={quiet}>{t('booking/write')}</button>
                            <button type="button" onClick={() => { setOne(row); drop.current?.showModal(); }} className={quiet}>{t('booking/drop')}</button>
                        </p>
                    </li>
                ))}
            </ul>
            <div className="max-w-3xl"><Pages before={before} after={after} /></div>

            <Ask box={write} title={t('booking/what_now')} go={t('save')} busy={form.processing} onGo={() => form.post(`${base}/${one?.id}`, { preserveScroll: true, onSuccess: () => write.current?.close() })}>
                <div role="radiogroup" aria-label={t('booking/what_now')} className="flex flex-wrap gap-2">{states.map((state) => <Choice key={state} name="state" on={form.data.state === state} onChoose={() => form.setData('state', state)}>{t(`booking/state/${state}`)}</Choice>)}</div>
                <Area label={t('booking/note')} hint={t('booking/note_hint')} rows={2} maxLength={300} value={form.data.note} onChange={(event) => form.setData('note', event.target.value)} />
                {problem && <p role="alert" className="text-small text-bad">{problem}</p>}
            </Ask>
            <Ask box={drop} title={t('booking/drop_sure', { name: one?.name ?? '' })} go={t('booking/drop')} danger busy={busy} onGo={() => router.delete(`${base}/${one?.id}`, { preserveScroll: true, onStart: () => setBusy(true), onFinish: () => { setBusy(false); drop.current?.close(); } })}>
                <p className="text-muted">{t('booking/drop_hint')}</p>
            </Ask>
        </Shell>
    );
}
