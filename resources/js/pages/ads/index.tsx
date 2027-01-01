import { Link, router, useForm } from '@inertiajs/react';
import { useRef, useState } from 'react';
import { Ask } from '@/kit/ask';
import { Finder } from '@/kit/finder';
import { Thumb } from '@/kit/lists';
import { Button, Field, Pick } from '@/kit/parts';
import { useFirstError, useShared, useText, when } from '@/kit/shared';
import { Shell } from '@/kit/shell';
import { taka } from '@/kit/shop';

type Account = { name: string; code: string; currency: string; rate: string | null; key_end: string; pages: { id: string; name: string }[]; page: string | null; state: 'ok' | 'refused' };
export type Row = { id: number; name: string; photo: string | null; state: 'draft' | 'asked' | 'made' | 'failed'; why: string | null; day: number | null; days: number | null; at: string; by: string };
type Good = { id: number; name: string; label: string; photo: string | null; price: number; from: boolean };
type Props = { account: Account | null; is_owner: boolean; practice: boolean; known: { code: string; rate: string | null } | null; ads: Row[]; before: string | null; after: string | null };

const quiet = 'inline-flex min-h-11 min-w-11 items-center gap-2 text-small font-semibold underline underline-offset-4';

export default function AdsPage({ account, is_owner: isOwner, practice, known, ads, before, after }: Props) {
    const { shop, locale } = useShared();
    const t = useText();
    const home = `/s/${shop?.slug}/made-ads`;
    const [problem, setProblem] = useState('');
    const start = (good: Good) => router.post(home, { product: good.id }, { onStart: () => setProblem(''), onError: (errors) => setProblem(Object.values(errors)[0] ?? '') });

    return (
        <Shell title={t('made_ad/title')}>
            <div className="grid max-w-5xl gap-10 lg:grid-cols-[1fr_21rem] lg:gap-x-14">
                <div className="min-w-0">
                    <p className="max-w-[60ch]">{t('made_ad/lead')}</p>
                    <div className="mt-5 max-w-xl">
                        <Finder<Good> from={`/s/${shop?.slug}/pictures/ad/goods`} label={t('made_ad/which')} hint={t('poster/which_hint')} none={t('poster/which_none')} about={() => ''} price={(good) => t(good.from ? 'poster/from' : 'poster/price', { amount: taka(good.price) })} onPick={start} />
                        {problem && <p role="alert" className="mt-2 text-bad">{problem}</p>}
                    </div>
                    {ads.length > 0 && (
                        <section className="mt-9">
                            <h2 className="text-h3 font-semibold">{t('made_ad/mine')}</h2>
                            <ul className="mt-2 grid gap-1">
                                {ads.map((ad) => (
                                    <li key={ad.id}>
                                        <Link href={`${home}/${ad.id}`} className="flex items-center gap-3.5 rounded-box py-2.5 hover:bg-sunken">
                                            <Thumb src={ad.photo} className="h-16 w-13" />
                                            <span className="min-w-0 flex-1">
                                                <b className="block font-semibold wrap-anywhere">{ad.name}</b>
                                                <span className={`block ${ad.state === 'failed' ? 'text-bad' : ''}`}>{t(`made_ad/state/${ad.state}`)}</span>
                                                <span className="block text-small text-muted">{[ad.day !== null && ad.days !== null && t('made_ad/sum_short', { day: taka(ad.day), many: String(ad.days) }), when(ad.at, locale), ad.by].filter(Boolean).join(', ')}</span>
                                            </span>
                                        </Link>
                                    </li>
                                ))}
                            </ul>
                            {(before || after) && <p className="mt-3 flex gap-6">{before && <Link href={before} className={quiet}>{t('library/newer')}</Link>}{after && <Link href={after} className={quiet}>{t('library/older')}</Link>}</p>}
                        </section>
                    )}
                </div>
                <aside><Joined account={account} isOwner={isOwner} known={known} practice={practice} home={home} /></aside>
            </div>
        </Shell>
    );
}

/** The ad account the ads go into. */
function Joined({ account, isOwner, known, practice, home }: { account: Account | null; isOwner: boolean; known: Props['known']; practice: boolean; home: string }) {
    const t = useText();
    const [again, setAgain] = useState(false);
    const leave = useRef<HTMLDialogElement>(null);
    const form = useForm({});
    const page = useForm({ page: account?.page ?? '' });
    const wants = isOwner && (!account || again || account.state === 'refused');

    return (
        <section>
            <h2 className="text-h3 font-semibold">{t('made_ad/account')}</h2>
            {!account && <p className="text-muted">{t(isOwner ? 'made_ad/account_lead' : 'made_ad/only_owner')}</p>}
            {account && (
                <>
                    <p className="wrap-anywhere">{account.name}</p>
                    <p className="text-small text-muted">{t('made_ad/account_about', { code: account.code, end: account.key_end })}{account.rate && ` ${t('made_ad/account_rate', { rate: account.rate })}`}</p>
                    {account.state === 'refused' && <p className="mt-2 text-bad">{t(isOwner ? 'made_ad/refused' : 'made_ad/refused_other')}</p>}
                    {isOwner && (account.pages.length > 1 || !account.page)
                        ? (
                            <div className="mt-4">
                                <Pick label={t('made_ad/page')} hint={account.page ? undefined : t('made_ad/page_first')} error={page.errors.page} value={page.data.page} disabled={page.processing} onChange={(event) => { const chosen = event.target.value; page.setData('page', chosen); page.transform(() => ({ page: chosen })); page.post(`${home}/account/page`, { preserveScroll: true }); }}>
                                    {!account.page && <option value="" disabled>{t('made_ad/page_none')}</option>}
                                    {account.pages.map((one) => <option key={one.id} value={one.id}>{one.name}</option>)}
                                </Pick>
                            </div>
                        )
                        : <p className={account.page ? '' : 'text-warn'}>{account.page ? t('made_ad/page_is', { name: account.pages.find((one) => one.id === account.page)?.name ?? account.page }) : t('made_ad/page_missing')}</p>}
                </>
            )}
            {wants && <Keys key={account?.code ?? 'new'} start={{ code: account?.code ?? known?.code ?? '', rate: account?.rate ?? known?.rate?.replace(/\.?0+$/, '') ?? '' }} practice={practice} home={home} onDone={() => setAgain(false)} />}
            {isOwner && account && (
                <p className="mt-2 flex flex-wrap gap-x-5">
                    {!wants && <button type="button" onClick={() => setAgain(true)} className={quiet}>{t('made_ad/other_key')}</button>}
                    <button type="button" onClick={() => leave.current?.showModal()} className={quiet}>{t('made_ad/leave')}</button>
                </p>
            )}
            <Ask box={leave} title={t('made_ad/leave_sure')} go={t('made_ad/leave')} danger busy={form.processing} onGo={() => form.delete(`${home}/account`, { preserveScroll: true, onSuccess: () => leave.current?.close() })}>
                <p className="text-muted">{t('made_ad/leave_hint')}</p>
            </Ask>
        </section>
    );
}

function Keys({ start, practice, home, onDone }: { start: { code: string; rate: string }; practice: boolean; home: string; onDone: () => void }) {
    const t = useText();
    const form = useForm({ code: start.code, keys: { token: '' }, rate: start.rate });
    const errors = form.errors as Record<string, string | undefined>;
    useFirstError(form.errors);

    return (
        <form noValidate className="mt-4 grid gap-5" onSubmit={(event) => { event.preventDefault(); form.post(`${home}/account`, { preserveScroll: true, onSuccess: onDone }); }}>
            <Field label={t('made_ad/code')} hint={t('made_ad/code_hint')} error={errors.code} inputMode="numeric" autoComplete="off" maxLength={40} value={form.data.code} onChange={(event) => form.setData('code', event.target.value)} />
            <Field label={t('made_ad/key')} hint={t(practice ? 'made_ad/key_practice' : 'made_ad/key_hint')} error={errors['keys.token']} type="password" autoComplete="off" maxLength={600} value={form.data.keys.token} onChange={(event) => form.setData('keys', { token: event.target.value })} />
            <Field label={t('made_ad/rate')} hint={t('made_ad/rate_hint')} error={errors.rate} after="৳" inputMode="decimal" autoComplete="off" maxLength={12} value={form.data.rate} onChange={(event) => form.setData('rate', event.target.value)} />
            <div><Button busy={form.processing}>{t('made_ad/join')}</Button></div>
        </form>
    );
}
