import { Link, useForm } from '@inertiajs/react';
import { useRef } from 'react';
import { Ask } from '@/kit/ask';
import { Badge } from '@/kit/lists';
import { buttonClass } from '@/kit/parts';
import { useShared, useText } from '@/kit/shared';
import { Shell } from '@/kit/shell';

const quiet = 'inline-flex min-h-11 items-center text-small font-semibold underline underline-offset-4';

/** The shop's own bKash account, where the money of the buyers goes. */
export default function Account({ account, offered, practice }: { account: { end: string; ready: boolean } | null; offered: boolean; practice: boolean }) {
    const { shop } = useShared();
    const t = useText();
    const keys = `/s/${shop?.slug}/pay/keys`;
    const remove = useRef<HTMLDialogElement>(null);
    const form = useForm({});

    return (
        <Shell title={t('pay/title')}>
            <div className="max-w-2xl">
                <p className="text-muted">{t('pay/lead')}</p>
                {practice && <p className="mt-4 rounded-box bg-warn-soft px-3.5 py-3">{t('pay/practice')}</p>}
                <section className="mt-5 border-y border-line py-4">
                    <h2 className="flex flex-wrap items-center gap-x-3 text-h3 font-semibold">bKash <Badge tone={!account ? 'quiet' : account.ready ? 'good' : 'bad'}>{t(!account ? 'pay/off' : account.ready ? 'pay/on' : 'pay/stopped')}</Badge></h2>
                    {account
                        ? <p className="text-small text-muted">{t('pay/end', { end: account.end })}{!account.ready && <span className="block text-bad">{t('pay/stopped_hint')}</span>}</p>
                        : <p className="mt-1">{t(offered ? 'pay/need' : 'pay/not_yet')}</p>}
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
