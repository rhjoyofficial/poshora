import { Link, router, useForm, usePoll } from '@inertiajs/react';
import { ArrowSquareOutIcon, CheckCircleIcon, HourglassMediumIcon, WarningCircleIcon } from '@phosphor-icons/react';
import { type ReactNode, useRef, useState } from 'react';
import { Button, buttonClass, Copy, Field } from '@/kit/parts';
import { useShared, useText, when } from '@/kit/shared';
import { Shell } from '@/kit/shell';
import { type Bought, BoughtPart, NameBills, NameMoney, type Open } from './bought-name';

type Line = { type: string; name: string; value: string; ok: boolean; seen: string | null; hidden: boolean };
type Own = {
    host: string; url: string; state: 'waiting' | 'live' | 'failed'; reason: string | null;
    checked: string | null; trouble: boolean; certificate: boolean; records: Line[];
};
type Props = {
    free: { host: string; url: string }; domain: Own | null; sells: boolean; bought: Bought | null; not: string | null; open: Open | null;
    bills: { id: number; number: string; name: string; amount: number }[];
};

function State({ look, children }: { look: 'good' | 'wait' | 'bad'; children: ReactNode }) {
    const Icon = { good: CheckCircleIcon, wait: HourglassMediumIcon, bad: WarningCircleIcon }[look];

    return (
        <span className={`flex items-start gap-1.5 text-small ${{ good: 'text-good', wait: 'text-warn', bad: 'text-bad' }[look]}`}>
            <Icon size={18} className="mt-0.5 shrink-0" aria-hidden /><span className="min-w-0 break-words">{children}</span>
        </span>
    );
}

export default function Domain({ free, domain, sells, bought, not, open, bills }: Props) {
    const { shop, locale } = useShared();
    const t = useText();
    const base = `/s/${shop?.slug}/address`;
    const form = useForm({ domain: '' });
    const [looking, setLooking] = useState(false);
    const removeBox = useRef<HTMLDialogElement>(null);
    const working = bought !== null && (bought.state === 'waiting' || bought.renewing || !bought.pointed);
    usePoll(working ? 10000 : 30000, { only: ['domain', 'bought', 'not', 'open'] }, { autoStart: domain?.state === 'waiting' || working || open !== null });

    const look = () => router.post(`${base}/check`, {}, { preserveScroll: true, onStart: () => setLooking(true), onFinish: () => setLooking(false) });
    const stateOf = (line: Line) => {
        if (line.ok) return <State look="good">{t('dns_found')}</State>;
        if (line.hidden) return <State look="bad">{t('dns_hidden')}</State>;
        return line.seen ? <State look="bad">{t('dns_elsewhere', { seen: line.seen })}</State> : <State look="wait">{t('dns_not_yet')}</State>;
    };

    return (
        <Shell title={t('address')}>
            <div className="max-w-2xl">
                <section className="border-t-2 border-ink pt-4">
                    <h2 className="text-small text-muted">{t('address_free')}</h2>
                    <p className="text-h3 font-semibold break-all">{free.host}</p>
                    <div className="-ml-2 flex">
                        <Copy text={free.url} label={free.host} />
                        <a href={free.url} target="_blank" rel="noreferrer" className="inline-flex min-h-11 items-center gap-1.5 rounded-box px-2 text-small text-muted hover:bg-sunken hover:text-ink"><ArrowSquareOutIcon size={18} aria-hidden />{t('open_shop')}</a>
                    </div>
                    {domain?.state === 'live' && domain.certificate && <p className="text-small text-muted">{t('address_forwards', { host: domain.host })}</p>}
                </section>

                <NameMoney not={not} open={open} />
                {bought && <BoughtPart bought={bought} connected={domain !== null} open={open} />}

                {(domain !== null || bought === null) && <section className="mt-7 border-t-2 border-ink pt-4">
                    <h2 className={domain ? 'text-small text-muted' : 'text-h3 font-semibold'}>{t('domain_own')}</h2>

                    {domain === null && (
                        <form noValidate className="mt-1" onSubmit={(event) => { event.preventDefault(); form.post(base, { preserveScroll: true }); }}>
                            <p className="mb-4 max-w-prose text-muted">{t('domain_lead')}</p>
                            <div className="grid items-start gap-3 sm:grid-cols-[1fr_auto]">
                                <Field label={t('domain_label')} hint={t('domain_hint')} error={form.errors.domain} value={form.data.domain} inputMode="url" autoCapitalize="none" autoCorrect="off" spellCheck={false} onChange={(event) => form.setData('domain', event.target.value)} />
                                <Button busy={form.processing} className="sm:mt-7">{t('add')}</Button>
                            </div>
                        </form>
                    )}

                    {domain && (
                        <>
                            <p className="text-h3 font-semibold break-all">{domain.host}</p>
                            {domain.state === 'live' && <State look={domain.certificate ? 'good' : 'bad'}>{t(domain.certificate ? 'domain_live' : 'domain_shaky')}</State>}
                            {domain.state === 'failed' && <State look="bad">{t(domain.records.length > 0 ? `domain_failed/${domain.reason ?? 'late'}` : 'names/failed')}</State>}
                            {domain.state === 'waiting' && <p className="mt-1 max-w-prose text-muted">{t(domain.records.length > 0 ? 'domain_how' : 'names/set')}</p>}

                            <ul className="mt-4">
                                {domain.records.map((line) => (
                                    <li key={line.type} className="border-t border-line py-3">
                                        <div className="grid gap-x-4 gap-y-1 sm:grid-cols-[5rem_5rem_1fr]">
                                            <p><span className="block text-tiny text-muted">{t('dns_type')}</span><b className="font-semibold">{line.type}</b></p>
                                            <p><span className="block text-tiny text-muted">{t('dns_name')}</span><b className="font-semibold">{line.name}</b></p>
                                            <div className="min-w-0">
                                                <span className="block text-tiny text-muted">{t('dns_value')}</span>
                                                <div className="flex items-start justify-between gap-2"><b className="min-w-0 font-semibold break-all">{line.value}</b><span className="-my-2.5"><Copy text={line.value} label={line.type} /></span></div>
                                            </div>
                                        </div>
                                        <div className="mt-1.5">{stateOf(line)}</div>
                                        {line.type === 'A' && !line.ok && <p className="mt-1 text-small text-muted">{t('dns_bare_why', { host: domain.host.replace(/^www\./, '') })}</p>}
                                    </li>
                                ))}
                                {domain.records[0]?.ok && domain.state === 'waiting' && (
                                    <li className="border-t border-line py-3"><b className="block font-semibold">{t('certificate')}</b><State look="wait">{t('certificate_wait')}</State></li>
                                )}
                            </ul>

                            <div className="flex flex-wrap items-center gap-x-4 gap-y-2 border-t border-line pt-4">
                                {domain.state === 'live' && domain.certificate
                                    ? <a href={domain.url} target="_blank" rel="noreferrer" className={buttonClass('plain')}>{t('open_shop')}</a>
                                    : <Button type="button" busy={looking} onClick={look}>{t(looking ? 'looking' : 'look_now')}</Button>}
                                <button type="button" onClick={() => removeBox.current?.showModal()} className="min-h-11 text-small text-bad underline-offset-4 hover:underline">{t('domain_remove')}</button>
                            </div>
                            <p className="mt-2 text-small text-muted" role="status">
                                {domain.trouble ? t('look_trouble') : domain.checked && t('looked_at', { when: when(domain.checked, locale) })}
                            </p>
                        </>
                    )}
                </section>}

                {sells && domain === null && bought === null && open === null && (
                    <section className="mt-7 border-t-2 border-ink pt-4">
                        <h2 className="text-h3 font-semibold">{t('names/title')}</h2>
                        <p className="mt-1 mb-4 max-w-prose text-muted">{t('names/lead')}</p>
                        <Link href={`${base}/buy`} className={buttonClass('plain')}>{t('names/go')}</Link>
                    </section>
                )}
                <NameBills bills={bills} />
            </div>

            <dialog ref={removeBox} aria-labelledby="remove-text" className="m-auto w-[min(26rem,calc(100vw-2rem))] rounded-box bg-surface p-5 text-ink backdrop:bg-black/50">
                <p id="remove-text" className="break-words">{t('domain_remove_sure', { host: domain?.host ?? '', free: free.host })}</p>
                <div className="mt-5 grid grid-cols-2 gap-2.5">
                    <Button type="button" look="plain" onClick={() => removeBox.current?.close()}>{t('cancel')}</Button>
                    <Button type="button" look="danger" onClick={() => { removeBox.current?.close(); router.delete(base, { preserveScroll: true }); }}>{t('domain_remove')}</Button>
                </div>
            </dialog>
        </Shell>
    );
}
