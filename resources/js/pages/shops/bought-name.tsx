import { Link, router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import { Button, buttonClass, Copy } from '@/kit/parts';
import { day, useShared, useText } from '@/kit/shared';
import { taka } from '@/kit/shop';

export type Bought = {
    name: string; state: 'waiting' | 'ours'; why: string | null; renewing: boolean; pointed: boolean; late: boolean; until: string | null; holder: string; mail: string;
    confirm: boolean; renew: number | null; moves_from: string | null; moves: boolean;
};

/** Money for a name that is on its way at bKash. asks = a machine still asks them, else a person has to look. */
export type Open = { amount: number; asks: boolean };

/** The name that this shop bought from us: how long it lasts, the next year, and the way out. */
export function BoughtPart({ bought, connected, open }: { bought: Bought; connected: boolean; open: Open | null }) {
    const { shop, locale } = useShared();
    const t = useText();
    const base = `/s/${shop?.slug}/address/name`;
    const form = useForm({});
    const [key, setKey] = useState(() => crypto.randomUUID());
    const [busy, setBusy] = useState(false);
    // Kept only here. In the page itself the browser would keep it and show it again when somebody goes back.
    const [code, setCode] = useState<string | null>(null);
    const wrong = Object.values(form.errors as Record<string, string>)[0];

    const renew = () => {
        form.transform(() => ({ key, seen: bought.renew }));
        form.post(`${base}/renew`, { preserveScroll: true, onError: () => setKey(crypto.randomUUID()) });
    };
    const press = (to: string) => router.post(`${base}/${to}`, {}, { preserveScroll: true, onStart: () => setBusy(true), onFinish: () => setBusy(false), onFlash: (flash) => setCode(typeof flash.name_code === 'string' ? flash.name_code : null) });

    return (
        <section className="mt-7 border-t-2 border-ink pt-4">
            <h2 className="text-small text-muted">{t('names/yours')}</h2>
            <p className="text-h3 font-semibold break-all">{bought.name}</p>
            {bought.state === 'waiting' && <p role="status" className="mt-1 max-w-prose">{t(bought.late ? 'names/getting_late' : 'names/getting')}</p>}
            {bought.state === 'ours' && (
                <>
                    <p>{t('names/until', { day: day(bought.until ?? '', locale) })}</p>
                    <p className="text-small text-muted wrap-anywhere">{t('names/belongs', { who: bought.holder })}</p>
                    {!bought.pointed && <p role="status" className="mt-2 max-w-prose">{t('names/setting')}</p>}
                    {bought.confirm && <p className="mt-3 max-w-prose rounded-box bg-warn-soft p-4 wrap-anywhere">{t('names/confirm', { mail: bought.mail })}</p>}
                    {bought.renewing && <p role="status" className="mt-3">{t(bought.late ? 'names/renewing_late' : 'names/renewing')}</p>}
                    {!bought.renewing && bought.why && <p className="mt-3 max-w-prose rounded-box bg-warn-soft p-4">{t('names/not_renewed')}</p>}
                    {(bought.renew !== null || (bought.pointed && !connected)) && (
                        <div className="mt-4 flex flex-wrap gap-3">
                            {bought.renew !== null && open === null && <Button type="button" busy={form.processing} onClick={renew}>{t('names/renew', { amount: taka(bought.renew) })}</Button>}
                            {bought.pointed && !connected && <Button type="button" look="plain" busy={busy} onClick={() => press('connect')}>{t('names/connect')}</Button>}
                        </div>
                    )}
                    {wrong && <p role="alert" className="mt-2 text-small text-bad">{wrong}</p>}
                    <details className="mt-4" open={code !== null}>
                        <summary className="min-h-11 cursor-pointer py-2.5 text-small underline-offset-4 hover:underline">{t('names/move')}</summary>
                        <p className="max-w-prose text-small text-muted">{bought.moves ? t('names/move_lead') : t('names/move_from', { day: day(bought.moves_from ?? '', locale) })}</p>
                        {bought.moves && code === null && <Button type="button" look="plain" busy={busy} className="mt-3" onClick={() => press('code')}>{t('names/move_show')}</Button>}
                        {code !== null && (
                            <div role="status" className="mt-3 rounded-box bg-sunken p-4">
                                <p className="text-small text-muted">{t('names/code', { name: bought.name })}</p>
                                <div className="flex flex-wrap items-center justify-between gap-2"><b className="font-semibold break-all">{code}</b><Copy text={code} label={t('names/code', { name: bought.name })} /></div>
                                <p className="text-small text-muted">{t('names/code_note')}</p>
                            </div>
                        )}
                    </details>
                </>
            )}
        </section>
    );
}

/** What became of money that was paid for a name, as long as the name is not here. */
export function NameMoney({ not, open }: { not: string | null; open: Open | null }) {
    const { shop } = useShared();
    const t = useText();

    return (
        <>
            {open !== null && <p role="status" className="mt-5 max-w-prose rounded-box bg-warn-soft p-4">{t(open.asks ? 'names/open' : 'plan/open_long', { amount: taka(open.amount) })}</p>}
            {not !== null && (
                <div className="mt-5 max-w-prose rounded-box bg-warn-soft p-4">
                    <p className="wrap-anywhere">{t('names/not', { name: not })}</p>
                    <Link href={`/s/${shop?.slug}/balance`} className={`${buttonClass('plain')} mt-3`}>{t('names/see_balance')}</Link>
                </div>
            )}
        </>
    );
}

export function NameBills({ bills }: { bills: { id: number; number: string; name: string; amount: number }[] }) {
    const { shop } = useShared();
    const t = useText();

    return bills.length > 0 && (
        <section className="mt-9">
            <h2 className="text-h3 font-semibold">{t('names/bills')}</h2>
            <ul className="mt-2">{bills.map((bill) => <li key={bill.id}><Link href={`/s/${shop?.slug}/plan/bills/${bill.id}`} className="flex min-h-11 flex-wrap items-center justify-between gap-x-6 rounded-box px-2 -mx-2 hover:bg-sunken"><span className="min-w-0 break-all">{bill.name} <span className="text-small text-muted">{bill.number}</span></span><span className="tabular-nums">৳ {taka(bill.amount)}</span></Link></li>)}</ul>
        </section>
    );
}
