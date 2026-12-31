import { Link, router } from '@inertiajs/react';
import { Desk } from '@/help/desk';
import { Talk, type TalkProps } from '@/help/talk';
import { Button } from '@/kit/parts';
import { useShared, useText, when } from '@/kit/shared';

export default function OneTalk({ of, waiting, look, from: _from, to: _to, ...talk }: TalkProps & { of: { name: string; slug: string }; waiting: boolean; look: string | null }) {
    const { locale } = useShared();
    const t = useText();
    const at = `/help-desk/${of.slug}`;

    return (
        <Desk title={of.name} back action={waiting && <Button type="button" look="plain" onClick={() => router.post(`${at}/done`)}>{t('help/done')}</Button>}>
            <p className="-mt-2 mb-5">{look
                ? <Link href={`/s/${of.slug}`} className="inline-flex min-h-11 items-center font-semibold underline underline-offset-4">{t('help/desk_look', { when: when(look, locale) })}</Link>
                : <span className="text-small text-muted">{t('help/desk_no_look')}</span>}</p>
            <Talk at={at} label={t('help/answer')} asUs {...talk} />
        </Desk>
    );
}
