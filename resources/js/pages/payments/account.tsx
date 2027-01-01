import { Link, useForm } from '@inertiajs/react';
import { useRef, useState } from 'react';
import { Ask } from '@/kit/ask';
import { Badge } from '@/kit/lists';
import { Button, buttonClass } from '@/kit/parts';
import { useShared, useText, when } from '@/kit/shared';
import { count } from '@/kit/shop';
import { Shell } from '@/kit/shell';

const quiet = 'inline-flex min-h-11 items-center text-small font-semibold underline underline-offset-4';

type Phone = { id: number; name: string; heard: string | null; silent: boolean; deaf: boolean; strange: string | null };
type Own = Record<string, { number: string; is_on: boolean; charge: string | null; bank: string | null } | undefined>;

/** Where the money of the buyers goes: the seller's own numbers, and the merchant account at bKash. */
export default function Account({ account, numbers, ways, phones, code, app, most, mostADay, offered, practice }: { account: { end: string; ready: boolean } | null; numbers: Own; ways: string[]; phones: Phone[] | null; code: string | null; app: string; most: number; mostADay: number; offered: boolean; practice: boolean }) {
    const { shop } = useShared();
    const t = useText();
    const keys = `/s/${shop?.slug}/pay/keys`;
    const remove = useRef<HTMLDialogElement>(null);
    const form = useForm({});

    return (
        <Shell title={t('pay/title')}>
            <div className="max-w-2xl">
                <p className="text-muted">{t('pay/lead')}</p>
                <section className="mt-6">
                    <h2 className="text-h3 font-semibold">{t('pay/number/title')}</h2>
                    <p className="text-small text-muted">{t('pay/number/lead')}</p>
                    <ul className="mt-3 border-t border-line">
                        {ways.map((how) => {
                            const one = numbers[how];

                            return (
                                <li key={how} className="flex min-h-14 items-center justify-between gap-4 border-b border-line py-2">
                                    <span className="min-w-0">
                                        <b className="font-semibold">{t(`order/ways/${how}`)}</b>
                                        {one && <span className="block text-small text-muted wrap-anywhere">{[one.bank, one.number, one.charge && t('pay/number/charge_is', { percent: one.charge }), !one.is_on && t('pay/number/off')].filter(Boolean).join(', ')}</span>}
                                    </span>
                                    <Link href={`/s/${shop?.slug}/pay/numbers/${how}`} className={`${quiet} min-w-11 shrink-0 justify-end`}>{t(one ? 'pay/number/change' : 'pay/number/set')}</Link>
                                </li>
                            );
                        })}
                    </ul>
                </section>
                {phones && <Phones phones={phones} code={code} app={app} most={most} mostADay={mostADay} />}
                <section className="mt-8 border-y border-line py-4">
                    <h2 className="flex flex-wrap items-center gap-x-3 text-h3 font-semibold">{t('pay/bkash_title')} <Badge tone={!account ? 'quiet' : account.ready ? 'good' : 'bad'}>{t(!account ? 'pay/off' : account.ready ? 'pay/on' : 'pay/stopped')}</Badge></h2>
                    {account
                        ? <p className="text-small text-muted">{t('pay/end', { end: account.end })}{!account.ready && <span className="block text-bad">{t('pay/stopped_hint')}</span>}</p>
                        : <p className="mt-1">{t(offered ? 'pay/need' : 'pay/not_yet')}</p>}
                    {practice && <p className="mt-3 rounded-box bg-warn-soft px-3.5 py-3">{t('pay/practice')}</p>}
                    {offered && (account
                        ? <p className="mt-1 flex flex-wrap gap-x-5"><Link href={keys} className={quiet}>{t('pay/change')}</Link><button type="button" onClick={() => remove.current?.showModal()} className={quiet}>{t('pay/remove')}</button></p>
                        : <Link href={keys} className={`${buttonClass()} mt-4`}>{t('pay/add')}</Link>)}
                </section>
            </div>
            <Ask box={remove} title={t('pay/remove_sure')} go={t('pay/remove')} danger busy={form.processing} onGo={() => form.delete(keys, { preserveScroll: true, onFinish: () => remove.current?.close() })}>
                <p className="text-muted">{t('pay/remove_hint')}</p>
            </Ask>
        </Shell>
    );
}

/** The phones that look for the money by themselves. */
function Phones({ phones, code, app, most, mostADay }: { phones: Phone[]; code: string | null; app: string; most: number; mostADay: number }) {
    const { shop, locale } = useShared();
    const t = useText();
    const base = `/s/${shop?.slug}/pay/phones`;
    const form = useForm({});
    const off = useRef<HTMLDialogElement>(null);
    const [gone, setGone] = useState<Phone | null>(null);

    return (
        <section className="mt-8 border-t border-line pt-4">
            <h2 className="text-h3 font-semibold">{t('pay/phone/title')}</h2>
            <p>{t('pay/phone/lead', { most: count(most), day: count(mostADay) })}</p>
            <p className="mt-1 text-small text-muted">{t('pay/phone/private')}</p>
            {code && (
                <div role="status" className="mt-4 rounded-box bg-warn-soft px-4 py-3.5">
                    <p className="font-semibold">{t('pay/phone/code')}</p>
                    <p className="text-h1 font-bold tracking-wider tabular-nums select-all">{code.slice(0, 4)} {code.slice(4)}</p>
                    <p className="text-small">{t('pay/phone/code_hint')}</p>
                </div>
            )}
            {phones.length > 0 && (
                <ul className="mt-4 border-t border-line">
                    {phones.map((one) => (
                        <li key={one.id} className="flex min-h-14 items-center justify-between gap-4 border-b border-line py-2">
                            <span className="min-w-0">
                                <b className="font-semibold wrap-anywhere">{one.name}</b>
                                <span className="block text-small text-muted">{one.heard ? t('pay/phone/heard', { when: when(one.heard, locale) }) : t('pay/phone/never')}</span>
                                {one.deaf && <span className="block text-small text-bad">{t('pay/phone/deaf')}</span>}
                                {one.silent && <span className="block text-small text-bad">{t('pay/phone/silent')}</span>}
                                {one.strange && <span className="block text-small text-bad">{t('pay/phone/strange', { how: t(`order/ways/${one.strange}`) })}</span>}
                            </span>
                            <button type="button" onClick={() => { setGone(one); off.current?.showModal(); }} className={`${quiet} min-w-11 shrink-0 justify-end`}>{t('pay/phone/off')}</button>
                        </li>
                    ))}
                </ul>
            )}
            <p className="mt-4 flex flex-wrap items-center gap-x-5 gap-y-2">
                <Button type="button" look="plain" busy={form.processing} onClick={() => form.post(base, { preserveScroll: true })}>{t('pay/phone/add')}</Button>
                {app ? <a href={app} className={quiet}>{t('pay/phone/get')}</a> : <span className="text-small text-muted">{t('pay/phone/soon')}</span>}
            </p>
            <Ask box={off} title={t('pay/phone/off_sure', { name: gone?.name ?? '' })} go={t('pay/phone/off')} danger busy={form.processing} onGo={() => gone && form.delete(`${base}/${gone.id}`, { preserveScroll: true, onFinish: () => off.current?.close() })}>
                <p className="text-muted">{t('pay/phone/off_hint')}</p>
            </Ask>
        </section>
    );
}
