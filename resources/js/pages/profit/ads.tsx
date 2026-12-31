import { router, useForm } from '@inertiajs/react';
import { useRef } from 'react';
import { Ask } from '@/kit/ask';
import { Nothing } from '@/kit/lists';
import { Button, Copy, Field, Pick } from '@/kit/parts';
import { useShared, useText, when } from '@/kit/shared';
import { count, taka } from '@/kit/shop';
import { Accounts, type Frame } from './frame';

type Row = { id: number | null; name: string | null; place: string | null; ads: number; placed: number; way: number; delivered: number; back: number; sales: number; goods: number; courier: number; waits: number; left: number; each: number | null };
type Account = { code: string; key_end: string; rate: string; state: 'new' | 'ok' | 'refused' | 'money'; read_at: string | null };
type Props = Frame & { rows: Row[]; other_ads: number; today: string; lines: Record<string, string>; days: number; campaigns: { id: number; name: string; place: string }[]; account: Account | null; mayConnect: boolean; told: number[]; twice: { id: number; name: string; amount: number }[] };

export default function Ads({ rows, other_ads, today, lines, days, campaigns, account, mayConnect, told, twice, ...frame }: Props) {
    const t = useText();
    const signed = rows.some((row) => row.id !== null);
    const waits = rows.reduce((sum, row) => sum + row.waits, 0);
    const cell = 'hidden py-2.5 pl-4 lg:table-cell';
    const minus = (amount: number) => `${amount < 0 ? '- ' : ''}${taka(Math.abs(amount))}`;

    return (
        <Accounts {...frame} tab="ads" action={<Spend today={today} month={frame.month} campaigns={campaigns} />}>
            {twice.map((one) => <Twice key={one.id} {...one} month={frame.month} />)}
            {!signed && <div className="max-w-3xl"><Nothing title={t('ads_by/none')} hint={t('ads_by/none_hint')} /></div>}
            {signed && (
                <>
                    {waits > 0 && <p className="mb-4 max-w-3xl rounded-box bg-warn-soft px-4 py-3">{t('ads_by/waits', { count: count(waits) })}</p>}
                    <table className="w-full max-w-5xl border-collapse tabular-nums">
                        <thead>
                            <tr className="border-b border-ink text-right text-small text-muted">
                                <th scope="col" className="py-2 text-left font-normal">{t('ads_by/campaign')}</th>
                                {(['ads', 'placed', 'delivered', 'back', 'sales', 'each'] as const).map((name) => <th key={name} scope="col" className={`${cell} py-2 font-normal`}>{t(`ads_by/col/${name}`)}</th>)}
                                <th scope="col" className="py-2 pl-4 font-normal">{t('ads_by/col/left')}</th>
                            </tr>
                        </thead>
                        <tbody>
                            {rows.map((row) => (
                                <tr key={row.id ?? 'none'} className="border-b border-line text-right">
                                    <td className="py-2.5 text-left">
                                        <b className={`wrap-anywhere ${row.id === null ? 'font-normal' : 'font-semibold'}`}>{row.name ?? t('ads_by/no_sign')}</b>
                                        <span className="block text-small text-muted">{[row.place && t(`ads_by/place/${row.place}`), row.way > 0 && t('ads_by/way', { count: count(row.way) }), row.waits > 0 && t('ads_by/waits_row', { count: count(row.waits) })].filter(Boolean).join(', ')}</span>
                                        <span className="block text-small text-muted lg:hidden">{[row.ads > 0 && `${t('ads_by/col/ads')} ${taka(row.ads)}`, `${t('ads_by/col/delivered')} ${count(row.delivered)}`, row.back > 0 && `${t('ads_by/col/back')} ${count(row.back)}`, row.each !== null && `${t('ads_by/col/each')} ${taka(row.each)}`].filter(Boolean).join(', ')}</span>
                                        {row.id !== null && !told.includes(row.id) && <Rename id={row.id} name={row.name ?? ''} />}
                                    </td>
                                    <td className={cell}>{row.ads > 0 && taka(row.ads)}</td>
                                    <td className={cell}>{count(row.placed)}</td>
                                    <td className={cell}>{count(row.delivered)}</td>
                                    <td className={cell}>{row.back > 0 && count(row.back)}</td>
                                    <td className={cell}>{taka(row.sales)}</td>
                                    <td className={cell}>{row.each !== null && taka(row.each)}</td>
                                    <td className={`py-2.5 pl-4 font-semibold whitespace-nowrap ${row.waits > 0 ? 'text-muted' : row.left < 0 ? 'text-bad' : ''}`}>{minus(row.left)}</td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                    <p className="mt-3 max-w-3xl text-small text-muted">{t('ads_by/how')}{other_ads > 0 && ` ${t('ads_by/other', { amount: taka(other_ads) })}`}</p>
                </>
            )}

            <section className="mt-9 max-w-3xl">
                <h2 className="text-h3 font-semibold">{t('ads_by/links')}</h2>
                <p className="mt-1 text-muted">{t('ads_by/links_hint', { days })}</p>
                <dl className="mt-3 border-t border-line">
                    {Object.entries(lines).map(([place, line]) => (
                        <div key={place} className="grid items-center gap-x-4 border-b border-line py-2 sm:grid-cols-[8rem_1fr_auto]">
                            <dt className="font-semibold">{t(`ads_by/place/${place}`)}</dt>
                            <dd className="min-w-0 font-mono text-small break-all">{line}</dd>
                            <dd className="-ml-2 sm:ml-0"><Copy text={line} label={t(`ads_by/place/${place}`)} /></dd>
                        </div>
                    ))}
                </dl>
            </section>
            {(account || mayConnect) && <Connect account={account} may={mayConnect} />}
        </Accounts>
    );
}

/** Typed by a person, on days for which the ad account tells the cost of all its campaigns. */
function Twice({ id, name, amount, month }: { id: number; name: string; amount: number; month: string }) {
    const { shop } = useShared();
    const t = useText();
    const form = useForm({ month, amount });
    const moved = (form.errors as Record<string, string | undefined>).twice;

    return (
        <div className="mb-4 max-w-3xl rounded-box bg-warn-soft px-4 py-3">
            <b className="block font-semibold">{t('ads_by/twice')}</b>
            <p className="wrap-anywhere">{t('ads_by/twice_say', { amount: taka(amount).replace(/^৳\s*/, ''), name })}</p>
            {moved && <p role="alert" className="mt-1 text-small text-bad">{moved}</p>}
            <div className="mt-2"><Button type="button" look="plain" busy={form.processing} onClick={() => { form.transform(() => ({ month, amount })); form.delete(`/s/${shop?.slug}/accounts/ads/${id}/typed`, { preserveScroll: true }); }}>{t('ads_by/twice_go')}</Button></div>
        </div>
    );
}

/** One that a person or a link named. The ad account keeps the names of its own. */
function Rename({ id, name }: { id: number; name: string }) {
    const { shop } = useShared();
    const t = useText();
    const box = useRef<HTMLDialogElement>(null);
    const form = useForm({ name });

    return (
        <>
            <button type="button" className="min-h-11 text-small underline underline-offset-4" onClick={() => { form.setData('name', name); form.clearErrors(); box.current?.showModal(); }} aria-label={`${t('ads_by/rename')}: ${name}`}>{t('ads_by/rename')}</button>
            <Ask box={box} title={t('ads_by/rename')} go={t('save')} busy={form.processing} onGo={() => form.post(`/s/${shop?.slug}/accounts/ads/${id}/name`, { preserveScroll: true, onSuccess: () => box.current?.close() })}>
                <Field label={t('ads_by/name')} hint={t('ads_by/name_hint')} {...(form.errors.name ? { error: form.errors.name } : {})} maxLength={120} autoComplete="off" value={form.data.name} onChange={(event) => form.setData('name', event.target.value)} />
            </Ask>
        </>
    );
}

function Spend({ today, month, campaigns }: { today: string; month: string; campaigns: Props['campaigns'] }) {
    const { shop } = useShared();
    const t = useText();
    const box = useRef<HTMLDialogElement>(null);
    const day = today.startsWith(month) ? today : `${month}-01`;
    const form = useForm({ campaign: '', name: '', place: 'meta', from: day, to: day, amount: '' });
    const wrong = (name: 'campaign' | 'name' | 'from' | 'to' | 'amount') => (form.errors[name] ? { error: form.errors[name] } : {});

    return (
        <>
            <Button type="button" onClick={() => { form.setData({ campaign: String(campaigns[0]?.id ?? ''), name: '', place: 'meta', from: day, to: day, amount: '' }); form.clearErrors(); box.current?.showModal(); }}>{t('ads_by/write')}</Button>
            <Ask box={box} title={t('ads_by/write')} go={t('save')} busy={form.processing} onGo={() => { form.transform((data) => ({ ...data, campaign: data.campaign || null })); form.post(`/s/${shop?.slug}/accounts/ads`, { preserveScroll: true, onSuccess: () => box.current?.close() }); }}>
                {campaigns.length > 0 && (
                    <Pick label={t('ads_by/campaign')} {...wrong('campaign')} value={form.data.campaign} onChange={(event) => form.setData('campaign', event.target.value)}>
                        {campaigns.map((one) => <option key={one.id} value={one.id}>{one.name}</option>)}
                        <option value="">{t('ads_by/new')}</option>
                    </Pick>
                )}
                {form.data.campaign === '' && (
                    <>
                        <Field label={t('ads_by/name')} hint={t('ads_by/name_hint')} {...wrong('name')} maxLength={120} autoComplete="off" value={form.data.name} onChange={(event) => form.setData('name', event.target.value)} />
                        <Pick label={t('ads_by/where')} value={form.data.place} onChange={(event) => form.setData('place', event.target.value)}>{['meta', 'tiktok', 'google', 'other'].map((place) => <option key={place} value={place}>{t(`ads_by/place/${place}`)}</option>)}</Pick>
                    </>
                )}
                <div className="grid grid-cols-2 gap-3">
                    <Field label={t('ads_by/from')} {...wrong('from')} type="date" max={today} value={form.data.from} onChange={(event) => form.setData((now) => ({ ...now, from: event.target.value, to: now.to < event.target.value ? event.target.value : now.to }))} />
                    <Field label={t('ads_by/to')} {...wrong('to')} type="date" max={today} value={form.data.to} onChange={(event) => form.setData('to', event.target.value)} />
                </div>
                <Field label={t('ads_by/amount')} hint={t('ads_by/amount_hint')} {...wrong('amount')} after={t('taka')} inputMode="decimal" maxLength={20} autoComplete="off" className="tabular-nums" value={form.data.amount} onChange={(event) => form.setData('amount', event.target.value)} />
            </Ask>
        </>
    );
}

/** The account that tells the cost by itself. */
function Connect({ account, may }: { account: Account | null; may: boolean }) {
    const { shop, locale } = useShared();
    const t = useText();
    const box = useRef<HTMLDialogElement>(null);
    const off = useRef<HTMLDialogElement>(null);
    const at = `/s/${shop?.slug}/accounts/ads/account`;
    const form = useForm({ code: '', keys: { token: '' }, rate: '', again: false });
    const errors = form.errors as Record<string, string | undefined>;
    const wrong = (name: string) => (errors[name] ? { error: errors[name] } : {});
    const open = () => { form.setData({ code: account?.code ?? '', keys: { token: '' }, rate: account?.rate ?? '', again: false }); form.clearErrors(); box.current?.showModal(); };

    return (
        <section className="mt-9 max-w-3xl">
            <h2 className="text-h3 font-semibold">{t('ads_by/account')}</h2>
            <p className="mt-1 text-muted">{t('ads_by/account_hint')}</p>
            {account && (
                <p className={`mt-3 rounded-box px-4 py-3 ${account.state === 'refused' || account.state === 'money' ? 'bg-bad-soft text-bad' : 'bg-sunken'}`}>
                    <b className="block font-semibold tabular-nums">{account.code}</b>
                    {t(`ads_by/state/${account.state}`)}{account.read_at && ` ${t('ads_by/read_at', { at: when(account.read_at, locale) })}`} {t('ads_by/rate_is', { rate: account.rate })}
                </p>
            )}
            {may && <div className="mt-3 flex flex-wrap gap-3">
                <Button type="button" look="plain" onClick={open}>{t(account ? 'ads_by/change' : 'ads_by/connect')}</Button>
                {account && <Button type="button" look="danger" onClick={() => off.current?.showModal()}>{t('ads_by/off')}</Button>}
            </div>}
            <Ask box={box} title={t('ads_by/account')} go={t('save')} busy={form.processing} onGo={() => form.post(at, { preserveScroll: true, onSuccess: () => { form.reset(); box.current?.close(); } })}>
                <Field label={t('ads_by/code')} hint={t('ads_by/code_hint')} {...wrong('code')} maxLength={40} autoComplete="off" spellCheck={false} value={form.data.code} onChange={(event) => form.setData('code', event.target.value)} />
                <Field label={t('ads_by/key')} hint={account ? t('ads_by/key_kept', { end: account.key_end }) : t('ads_by/key_hint')} {...wrong('keys.token')} type="password" maxLength={600} autoComplete="off" value={form.data.keys.token} onChange={(event) => form.setData('keys', { token: event.target.value })} />
                <Field label={t('ads_by/rate')} hint={t('ads_by/rate_hint')} {...wrong('rate')} after={t('taka')} inputMode="decimal" maxLength={12} autoComplete="off" value={form.data.rate} onChange={(event) => form.setData('rate', event.target.value)} />
                {account?.read_at && <label className="flex min-h-11 items-center gap-3"><input type="checkbox" className="size-6 shrink-0 accent-good" checked={form.data.again} onChange={(event) => form.setData('again', event.target.checked)} />{t('ads_by/again')}</label>}
            </Ask>
            <Ask box={off} title={t('ads_by/off_sure')} go={t('ads_by/off')} danger onGo={() => router.delete(at, { preserveScroll: true, onFinish: () => off.current?.close() })}><p className="text-muted">{t('ads_by/off_hint')}</p></Ask>
        </section>
    );
}
