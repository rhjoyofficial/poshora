import { Head, Link, router } from '@inertiajs/react';
import { CaretRightIcon, StorefrontIcon } from '@phosphor-icons/react';
import { useState } from 'react';
import { Losing } from '@/kit/losing';
import { Button, buttonClass, Logo, Step } from '@/kit/parts';
import { type Role, useText } from '@/kit/shared';

type Props = {
    shops: { name: string; slug: string; status: string; role: Role }[];
    invites: { id: number; shop: string; role: Role }[];
};

export default function Choose({ shops, invites }: Props) {
    const t = useText();
    const title = t(shops.length > 0 ? 'choose_title' : 'invite_title');
    const [busy, setBusy] = useState(false);
    const answer = (id: number, yes: boolean, report = false) => router.post(`/invites/${id}`, { yes, report }, { onStart: () => setBusy(true), onFinish: () => setBusy(false) });

    return (
        <Step actions={<Link href="/start" className={buttonClass('plain')}>{t('new_shop')}</Link>}>
            <Head title={title} />
            <Logo />
            <h1 className="mt-6 mb-4 text-h1 font-bold">{title}</h1>
            <Losing />
            {invites.map((invite) => (
                <section key={invite.id} className="mb-3 rounded-box bg-brand-soft p-4">
                    {shops.length > 0 && <p className="text-small text-muted">{t('invite_title')}</p>}
                    <h2 className="text-h3 font-semibold break-words">{invite.shop}</h2>
                    <p className="text-small text-muted">{t('invite_as', { role: t(`role/${invite.role}`) })}</p>
                    <div className="mt-3 grid grid-cols-2 gap-2.5">
                        <Button type="button" busy={busy} look="plain" onClick={() => answer(invite.id, false)}>{t('invite_no')}</Button>
                        <Button type="button" busy={busy} onClick={() => answer(invite.id, true)}>{t('invite_yes')}</Button>
                    </div>
                    <button type="button" disabled={busy} onClick={() => answer(invite.id, false, true)} className="mt-1 min-h-11 text-small text-muted underline underline-offset-4">{t('invite_report')}</button>
                </section>
            ))}
            <ul>
                {shops.map((shop) => (
                    <li key={shop.slug} className="border-b border-line">
                        <Link href={`/s/${shop.slug}`} className="flex min-h-18 items-center gap-3 py-2 hover:bg-sunken">
                            <StorefrontIcon size={24} aria-hidden />
                            <span className="min-w-0 flex-1"><b className="block truncate font-semibold">{shop.name}</b><span className="text-small text-muted">{t(`role/${shop.role}`)}{shop.status === 'closed' && `, ${t('leaving/closed_mark')}`}</span></span>
                            <CaretRightIcon size={20} aria-hidden />
                        </Link>
                    </li>
                ))}
            </ul>
            <Link href="/me/security" className="mt-4 inline-flex min-h-11 items-center text-small text-muted underline underline-offset-4">{t('second/page')}</Link>
        </Step>
    );
}
