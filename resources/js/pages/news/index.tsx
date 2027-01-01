import { Link } from '@inertiajs/react';
import { PlusIcon } from '@phosphor-icons/react';
import { Badge, Nothing, Pages } from '@/kit/lists';
import { buttonClass } from '@/kit/parts';
import { day, useShared, useText } from '@/kit/shared';
import { Shell } from '@/kit/shell';

type State = 'draft' | 'later' | 'live';
type Row = { id: number; title: string; begins: string; day: string; photo: string | null; state: State };
const tones = { draft: 'quiet', later: 'warn', live: 'good' } as const;

export default function News({ rows, before, after }: { rows: Row[]; before: string | null; after: string | null }) {
    const { shop, locale } = useShared();
    const t = useText();
    const base = `/s/${shop?.slug}/news`;
    const add = <Link href={`${base}/new`} className={buttonClass()}><PlusIcon size={20} aria-hidden />{t('news/add')}</Link>;

    return (
        <Shell title={t('news/title')} action={rows.length > 0 && add}>
            <p className="-mt-1 mb-4 max-w-2xl text-muted">{t('news/lead')}</p>
            {rows.length === 0 && <div className="mt-6 max-w-3xl"><Nothing title={t('news/none')} hint={t('news/none_hint')} action={add} /></div>}
            <ul className="grid max-w-3xl gap-1">
                {rows.map((row) => (
                    <li key={row.id}>
                        <Link href={`${base}/${row.id}`} className="-mx-3 flex items-start gap-4 rounded-box px-3 py-3 hover:bg-sunken">
                            {row.photo && <img src={row.photo} alt="" loading="lazy" className="size-18 shrink-0 rounded-box bg-sunken object-cover" />}
                            <span className="min-w-0 flex-1">
                                <span className="flex items-start justify-between gap-3"><span className="line-clamp-2 min-w-0 font-semibold wrap-anywhere">{row.title}</span><span className="shrink-0"><Badge tone={tones[row.state]}>{t(`news/state/${row.state}`)}</Badge></span></span>
                                <span className="mt-0.5 line-clamp-1 text-small text-muted wrap-anywhere">{row.begins}</span>
                                <span className="mt-0.5 block text-small text-muted">{day(row.day, locale)}</span>
                            </span>
                        </Link>
                    </li>
                ))}
            </ul>
            <div className="max-w-3xl"><Pages before={before} after={after} /></div>
        </Shell>
    );
}
