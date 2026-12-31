import { Link, usePoll } from '@inertiajs/react';
import { Desk } from '@/help/desk';
import { Nothing } from '@/kit/lists';
import { useShared, useText, when } from '@/kit/shared';

type Props = { talks: { name: string; slug: string; body: string | null; photo: boolean; at: string; waiting: boolean }[] };

export default function Questions({ talks }: Props) {
    const { locale } = useShared();
    const t = useText();
    usePoll(20000, { only: ['talks'] });

    return (
        <Desk title={t('help/desk')}>
            {talks.length === 0 && <Nothing title={t('help/desk_none')} />}
            <ul className="border-t border-line">
                {talks.map((talk) => (
                    <li key={talk.slug} className="border-b border-line">
                        <Link href={`/help-desk/${talk.slug}`} className="grid gap-1 py-3.5 hover:bg-sunken">
                            <span className="flex flex-wrap items-baseline justify-between gap-x-4">
                                <b className="min-w-0 font-semibold wrap-anywhere">{talk.name}</b>
                                <span className="text-small text-muted">{when(talk.at, locale)}</span>
                            </span>
                            <span className="line-clamp-2 wrap-anywhere">{talk.body ?? t('help/only_photo')}</span>
                            {talk.waiting && <span className="text-small font-semibold text-warn">{t('help/waits')}</span>}
                        </Link>
                    </li>
                ))}
            </ul>
        </Desk>
    );
}
