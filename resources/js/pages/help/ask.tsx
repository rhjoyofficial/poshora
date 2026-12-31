import { LetIn, type Look } from '@/help/letin';
import { Talk, type TalkProps } from '@/help/talk';
import { Nothing } from '@/kit/lists';
import { useShared, useText } from '@/kit/shared';
import { Shell } from '@/kit/shell';

export default function Ask({ from, to, look, ...talk }: TalkProps & { look: Look | null }) {
    const { shop } = useShared();
    const t = useText();

    return (
        <Shell title={t('help/title')}>
            <p className="-mt-1 max-w-xl text-muted">{t('help/lead', { from, to })}</p>
            <p className="mb-6 max-w-xl text-small text-muted">{t('help/who')}</p>
            {talk.messages.length === 0 && <div className="mb-6 max-w-2xl"><Nothing title={t('help/none')} hint={t('help/none_about')} /></div>}
            <Talk at={`/s/${shop?.slug}/help`} label={t('help/write')} {...talk} />
            {look && <LetIn look={look} />}
        </Shell>
    );
}
