import { Link } from '@inertiajs/react';
import { GearIcon } from '@phosphor-icons/react';
import { Nothing, Pages, Search } from '@/kit/lists';
import { useAsked, useShared, useText, shortly } from '@/kit/shared';
import { Shell } from '@/kit/shell';
import { count } from '@/kit/shop';
import { type About, Talk, type TalkOf } from './talk';

type Row = { id: number; name: string; place: 'messenger' | 'whatsapp'; unread: number; at: string; text: string | null; kind: string | null; from_us: boolean };
type Props = { tab: 'all' | 'waits'; q: string; connected: boolean; maySet: boolean; practice: boolean; chats: Row[]; before: string | null; after: string | null; chat: About | null; talk: TalkOf | null };

export default function Inbox({ tab, q, connected, maySet, chats, before, after, chat, talk }: Props) {
    const { shop, locale } = useShared();
    const t = useText();
    const base = `/s/${shop?.slug}/inbox`;
    const asked = useAsked();
    const keep = new URLSearchParams({ ...(tab === 'waits' ? { tab } : {}), ...(q ? { q: asked } : {}) }).toString();
    const tail = keep ? `?${keep}` : '';
    const action = maySet && <Link href={`${base}/lines`} aria-label={t('inbox/lines/title')} title={t('inbox/lines/title')} className="grid size-12 place-items-center rounded-box hover:bg-sunken"><GearIcon size={24} aria-hidden /></Link>;

    if (!connected) {
        return (
            <Shell title={t('inbox/title')} action={action}>
                <Nothing title={t('inbox/off')} hint={t(maySet ? 'inbox/off_hint' : 'inbox/off_staff')} {...(maySet ? { action: <Link href={`${base}/lines`} className="inline-flex min-h-12 items-center rounded-box bg-brand px-5 font-semibold text-on-brand hover:bg-brand-hover">{t('inbox/connect')}</Link> } : {})} />
            </Shell>
        );
    }

    return (
        <Shell title={t('inbox/title')} action={action} bare={chat !== null}>
            <div className="lg:grid lg:grid-cols-[minmax(18rem,24rem)_minmax(0,1fr)] lg:gap-8">
                <section aria-label={t('inbox/title')} className={`lg:sticky lg:top-0 lg:max-h-dvh lg:self-start lg:overflow-y-auto lg:pb-4 [&_label]:lg:w-full ${chat ? 'hidden lg:block' : ''}`}>
                    <div className="p-0.5"><Search value={q} label={t('inbox/search')} hint={t('inbox/search_hint')} keep={tab === 'waits' ? { tab } : {}} /></div>
                    <nav aria-label={t('inbox/title')} className="flex gap-5 border-b border-line">
                        {(['all', 'waits'] as const).map((name) => <Link key={name} href={`${base}${name === 'waits' ? '?tab=waits' : ''}`} aria-current={name === tab ? 'page' : undefined} className="flex min-h-12 min-w-11 items-center border-b-3 border-transparent text-muted hover:text-ink aria-[current=page]:border-ink aria-[current=page]:font-semibold aria-[current=page]:text-ink">{t(`inbox/tab/${name}`)}</Link>)}
                    </nav>
                    {chats.length === 0 && <div className="mt-6"><Nothing title={t(q ? 'inbox/none_found' : tab === 'waits' ? 'inbox/none_waits' : 'inbox/none')} {...(q || tab === 'waits' ? {} : { hint: t('inbox/none_hint') })} /></div>}
                    <ul>
                        {chats.map((row) => (
                            <li key={row.id} className="border-b border-line">
                                <Link href={`${base}/${row.id}${tail}`} preserveScroll aria-current={row.id === chat?.id ? 'true' : undefined} className="block px-2 py-3 hover:bg-sunken aria-[current=true]:bg-brand-soft">
                                    <span className="flex items-baseline justify-between gap-3">
                                        <b className={`min-w-0 truncate ${row.unread > 0 ? 'font-bold' : 'font-semibold'}`}>{row.name || t('inbox/buyer')}</b>
                                        <span className="shrink-0 text-small text-muted">{shortly(row.at, locale)}</span>
                                    </span>
                                    <span className="mt-0.5 flex items-baseline justify-between gap-3">
                                        <span className={`min-w-0 truncate ${row.unread > 0 ? 'text-ink' : 'text-muted'}`}>{row.from_us && `${t('inbox/you')}: `}{row.text ?? t(`inbox/short/${row.kind ?? 'other'}`)}</span>
                                        {row.unread > 0 && <span className="shrink-0 rounded-box bg-brand px-1.5 text-small font-semibold text-on-brand tabular-nums">{count(row.unread)}</span>}
                                    </span>
                                    <span className="block text-small text-muted">{t(`inbox/place/${row.place}`)}</span>
                                </Link>
                            </li>
                        ))}
                    </ul>
                    <Pages before={before} after={after} />
                </section>
                {chat && talk
                    ? <Talk key={chat.id} chat={chat} talk={talk} base={base} tail={tail} maySet={maySet} />
                    : <div className="hidden lg:block"><Nothing title={t('inbox/pick')} hint={t('inbox/pick_hint')} /></div>}
            </div>
        </Shell>
    );
}
