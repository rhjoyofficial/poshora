import { router } from '@inertiajs/react';
import { Desk } from '@/help/desk';
import { Talk, type TalkProps } from '@/help/talk';
import { Button } from '@/kit/parts';
import { useText } from '@/kit/shared';

export default function OneTalk({ of, waiting, from: _from, to: _to, ...talk }: TalkProps & { of: { name: string; slug: string }; waiting: boolean }) {
    const t = useText();
    const at = `/help-desk/${of.slug}`;

    return (
        <Desk title={of.name} back action={waiting && <Button type="button" look="plain" onClick={() => router.post(`${at}/done`)}>{t('help/done')}</Button>}>
            <Talk at={at} label={t('help/answer')} asUs {...talk} />
        </Desk>
    );
}
