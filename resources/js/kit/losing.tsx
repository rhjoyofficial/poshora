import { router } from '@inertiajs/react';
import { Button } from './parts';
import { useShared, useText, when } from './shared';

/** Somebody with this person's phone says the second step is lost. If that was a thief, the SMS went to the thief too, so it stands here. */
export function Losing() {
    const { person, locale } = useShared();
    const t = useText();

    return person?.losing
        ? (
            <section role="alert" className="mb-4 rounded-box border border-bad bg-bad-soft p-4">
                <h2 className="font-semibold">{t('second/losing')}</h2>
                <p className="mt-1">{t('second/losing_what', { time: when(person.losing, locale) })}</p>
                <Button type="button" look="danger" className="mt-3" onClick={() => router.post('/me/security/keep', {}, { preserveScroll: true })}>{t('second/stop')}</Button>
            </section>
        )
        : null;
}
