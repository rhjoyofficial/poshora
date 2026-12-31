import { Head, Link, router } from '@inertiajs/react';
import { useState } from 'react';
import { Losing } from '@/kit/losing';
import { Button, Logo } from '@/kit/parts';
import { useShared, useText, when } from '@/kit/shared';
import { Note } from '@/kit/shell';
import { type DataFile, TakeAll } from '@/kit/takeall';

/** The one page of a closed shop. */
export default function Closed({ owner, until, file, bills }: { owner: boolean; until: string; file: DataFile | null; bills: { id: number; number: string }[] }) {
    const { shop, locale } = useShared();
    const t = useText();
    const [busy, setBusy] = useState(false);
    const base = `/s/${shop?.slug}`;

    return (
        <main className="mx-auto max-w-xl px-4 py-8">
            <Head title={t('leaving/is_closed', { shop: shop?.name ?? '' })} />
            <Logo />
            <h1 className="mt-6 text-h1 font-bold break-words">{t('leaving/is_closed', { shop: shop?.name ?? '' })}</h1>
            <Losing />
            {owner && file ? (
                <>
                    <p className="mt-2">{t('leaving/until', { when: when(until, locale) })}</p>
                    <div className="mt-5"><Button type="button" busy={busy} onClick={() => router.post(`${base}/reopen`, {}, { onStart: () => setBusy(true), onFinish: () => setBusy(false) })}>{t('leaving/reopen')}</Button></div>
                    <section className="mt-8 border-t border-line pt-5">
                        <h2 className="text-h3 font-semibold">{t('leaving/data')}</h2>
                        <p className="mt-1 mb-4">{t('leaving/data_what')}</p>
                        <TakeAll file={file} />
                    </section>
                    {bills.length > 0 && (
                        <section className="mt-8 border-t border-line pt-5">
                            <h2 className="text-h3 font-semibold">{t('plan/bills')}</h2>
                            <ul className="mt-1 flex flex-wrap gap-x-5">{bills.map((bill) => <li key={bill.id}><Link href={`${base}/plan/bills/${bill.id}`} className="inline-flex min-h-11 items-center underline underline-offset-4">{bill.number}</Link></li>)}</ul>
                        </section>
                    )}
                </>
            ) : <p className="mt-2">{t('leaving/ask_owner')}</p>}
            <nav className="mt-8 flex flex-wrap gap-x-5 border-t border-line pt-4 text-small">
                <Link href="/shops" className="inline-flex min-h-11 items-center underline underline-offset-4">{t('leaving/my_shops')}</Link>
                <Link href="/start" className="inline-flex min-h-11 items-center underline underline-offset-4">{t('new_shop')}</Link>
                <Link href="/sign-out" method="post" as="button" className="inline-flex min-h-11 items-center underline underline-offset-4">{t('sign_out')}</Link>
            </nav>
            <Note />
        </main>
    );
}
