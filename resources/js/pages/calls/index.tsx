import { Link, router, useForm } from '@inertiajs/react';
import { useRef, useState } from 'react';
import { Nothing, Pages, Search } from '@/kit/lists';
import { Button, buttonClass, Field, SwitchLine } from '@/kit/parts';
import { useShared, useText } from '@/kit/shared';
import { Shell } from '@/kit/shell';
import { count, latin } from '@/kit/shop';
import { apart, AskCall, type Buyer, type Call, How, Sound, type Start, Terms, useLive, WriteNote } from './box';

const tabs = ['missed', 'all'] as const;
type Row = Call & { name: string | null; times: number; order: { id: number; number: number } | null };
type Person = { id: number; name: string | null; rings: boolean };
type Props = { tab: (typeof tabs)[number]; q: string; waiting: number; start: Start | null; rows: Row[]; before: string | null; after: string | null; people: Person[] | null; records: boolean | null; practice: boolean };

const quiet = 'inline-flex min-h-11 min-w-11 items-center font-semibold underline underline-offset-4';

export default function Calls({ tab, q, waiting, start, rows, before, after, people, records, practice }: Props) {
    const { shop } = useShared();
    const t = useText();
    const home = `/s/${shop?.slug}`;
    const [to, setTo] = useState<Buyer | null>(null);
    const [about, setAbout] = useState<Row | null>(null);
    const ask = useRef<HTMLDialogElement>(null);
    const note = useRef<HTMLDialogElement>(null);
    useLive(rows.some((row) => row.open), ['rows', 'waiting', 'start', 'seat']);
    const call = (buyer: Buyer) => { setTo(buyer); ask.current?.showModal(); };

    if (start === null) {
        return <Shell title={t('call/title')}><div className="max-w-2xl"><Nothing title={t('call/no_line')} hint={t('call/no_line_hint')} />{practice && <Practice rows={[]} line={false} />}</div></Shell>;
    }

    const settings = people && <div className="grid gap-6"><Ring key={people.map((one) => one.rings).join()} people={people} line={start.line} />{records !== null && <SwitchLine title={t('call/record')} hint={t('call/record_hint')} on={records} onChange={(on) => router.post(`${home}/calls/record`, { on }, { preserveScroll: true })} />}</div>;
    // On a phone, people who wait come before the field for a number.
    const dial = <aside className="grid content-start gap-7 lg:col-start-2 lg:row-span-2 lg:row-start-1"><Dial start={start} /><div className="hidden lg:block">{settings}</div></aside>;

    return (
        <Shell title={t('call/title')} action={<Search value={q} label={t('call/find')} hint={t('call/find')} />}>
            <div className="grid max-w-5xl gap-8 lg:grid-cols-[1fr_19rem] lg:grid-rows-[auto_1fr] lg:gap-x-12">
                {waiting === 0 && dial}
                <div className="min-w-0 lg:col-start-1 lg:row-start-1">
                    <nav aria-label={t('call/title')} className="flex gap-5 border-b border-line">
                        {tabs.map((name) => <Link key={name} href={`${home}/calls?tab=${name}`} aria-current={name === tab ? 'page' : undefined} className="flex min-h-12 min-w-11 items-center gap-1.5 border-b-3 border-transparent whitespace-nowrap text-muted hover:text-ink aria-[current=page]:border-ink aria-[current=page]:font-semibold aria-[current=page]:text-ink">{t(`call/tabs/${name}`)}{name === 'missed' && waiting > 0 && <span className="tabular-nums">{count(waiting)}</span>}</Link>)}
                    </nav>
                    {rows.length === 0 && <div className="mt-6"><Nothing title={t(q ? 'call/none_found' : `call/none/${tab}`)} /></div>}
                    <ul>
                        {rows.map((row) => (
                            <li key={row.id} className="border-b border-line py-3.5">
                                <p className="flex flex-wrap items-baseline gap-x-3"><b className="text-h3 font-semibold wrap-anywhere">{row.name ?? (row.phone ? apart(row.phone) : t('call/hidden'))}</b>{row.name && row.phone && <span className="text-muted tabular-nums">{apart(row.phone)}</span>}{row.times > 1 && <span className="text-small font-semibold text-warn">{t('call/times', { count: row.times })}</span>}</p>
                                <div className="mt-0.5"><How call={row} /></div>
                                <Sound call={row} />
                                {row.note && <p className="mt-1 ml-7.5 wrap-anywhere">{row.note}</p>}
                                <p className="mt-1.5 flex flex-wrap items-center gap-x-5 gap-y-1">
                                    {row.can && <button type="button" onClick={() => call({ phone: row.phone ?? '', name: row.name, ...(row.order ? { order: row.order.id } : {}) })} className={row.waits ? buttonClass('main') : quiet}>{t(row.waits ? 'call/back' : 'call/go')}</button>}
                                    {row.order && <Link href={`${home}/orders/${row.order.id}`} className={quiet}>{t('call/order', { number: row.order.number })}</Link>}
                                    <button type="button" onClick={() => { setAbout(row); note.current?.showModal(); }} className={quiet}>{t('call/write')}</button>
                                    {row.waits && <button type="button" onClick={() => router.post(`${home}/calls/${row.id}`, { done: true }, { preserveScroll: true })} className={quiet}>{t('call/done')}</button>}
                                </p>
                            </li>
                        ))}
                    </ul>
                    <Pages before={before} after={after} />
                </div>
                {waiting > 0 && dial}
                <div className="lg:col-start-1">
                    <div className="lg:hidden">{settings}</div>
                    {practice && <Practice rows={rows} line />}
                </div>
            </div>
            <AskCall box={ask} start={start} to={to} />
            <WriteNote box={note} call={about} />
        </Shell>
    );
}

/** Any number of Bangladesh. On a phone the field opens the number keys by itself. */
function Dial({ start }: { start: Start }) {
    const { shop } = useShared();
    const t = useText();
    const form = useForm({ phone: '' });

    return (
        <form noValidate onSubmit={(event) => { event.preventDefault(); form.post(`/s/${shop?.slug}/calls`, { preserveScroll: true, onSuccess: () => form.reset() }); }} className="grid gap-3">
            <Field label={t('call/number')} type="tel" inputMode="tel" autoComplete="off" maxLength={20} value={form.data.phone} error={form.errors.phone} onChange={(event) => form.setData('phone', latin(event.target.value))} />
            <div><Button busy={form.processing} disabled={start.minutes < 1}>{t('call/go')}</Button></div>
            <div className="grid gap-2 text-small"><Terms start={start} />{start.minutes > 0 && start.comes < 15 && <p className="text-muted">{t('call/comes', { minutes: start.comes })}</p>}</div>
        </form>
    );
}

function Ring({ people, line }: { people: Person[]; line: string }) {
    const { shop } = useShared();
    const t = useText();
    const form = useForm({ ring: people.filter((one) => one.rings).map((one) => one.id) });
    const problem = Object.values(form.errors as Record<string, string>)[0];
    const turn = (id: number, on: boolean) => form.setData('ring', on ? [...form.data.ring, id] : form.data.ring.filter((one) => one !== id));

    return (
        <form noValidate onSubmit={(event) => { event.preventDefault(); form.post(`/s/${shop?.slug}/calls/ring`, { preserveScroll: true }); }}>
            <fieldset>
                <legend className="font-semibold">{t('call/ring')}</legend>
                <p className="mt-0.5 text-small text-muted">{t('call/ring_hint', { line })}</p>
                <div className="mt-1.5">{people.map((one) => <label key={one.id} className="flex min-h-11 cursor-pointer items-center gap-3"><input type="checkbox" checked={form.data.ring.includes(one.id)} onChange={(event) => turn(one.id, event.target.checked)} className="size-5 shrink-0 accent-ink" />{one.name}</label>)}</div>
                {form.data.ring.length === 0 && <p className="text-small text-warn">{t('call/ring_none')}</p>}
                {problem && <p role="alert" className="text-small text-bad">{problem}</p>}
                {form.isDirty && <div className="mt-2"><Button look="plain" busy={form.processing}>{t('save')}</Button></div>}
            </fieldset>
        </form>
    );
}

/** Only where no real telephone company stands behind it. */
function Practice({ rows, line }: { rows: Row[]; line: boolean }) {
    const { shop } = useShared();
    const t = useText();
    const [phone, setPhone] = useState('01819336200');
    const open = rows.find((row) => row.open);
    const go = (what: string, more: Record<string, string | number> = {}) => router.post(`/s/${shop?.slug}/calls/practice`, { what, ...more }, { preserveScroll: true });

    return (
        <section className="mt-9 rounded-box bg-sunken p-4">
            <h2 className="font-semibold">{t('call/practice')}</h2>
            <p className="text-small text-muted">{t('call/practice_hint')}</p>
            <div className="mt-3 flex flex-wrap items-end gap-3">
                {!line && <button type="button" onClick={() => go('line')} className={buttonClass('plain')}>{t('call/practice_line')}</button>}
                {line && !open && <><Field label={t('call/number')} type="tel" value={phone} onChange={(event) => setPhone(event.target.value)} /><button type="button" onClick={() => go('in', { phone })} className={buttonClass('plain')}>{t('call/practice_in')}</button></>}
                {open && <><button type="button" onClick={() => go('took', { call: open.id })} className={buttonClass('plain')}>{t('call/practice_took')}</button><button type="button" onClick={() => go('nobody', { call: open.id })} className={buttonClass('plain')}>{t('call/practice_nobody')}</button></>}
            </div>
        </section>
    );
}
