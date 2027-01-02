import { useText } from './shared';

/** Words that promise more than a shop may say without a proof. It stops nobody, it only points at them. */
export function Promises({ words }: { words: string[] }) {
    const t = useText();

    return words.length > 0 && <p className="rounded-box bg-warn-soft px-3.5 py-3 text-small"><b className="block font-semibold text-warn">{t('claims/found', { words: words.join(', ') })}</b>{t('news/claims')}</p>;
}
