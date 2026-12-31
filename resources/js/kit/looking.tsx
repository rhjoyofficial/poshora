import { Link } from '@inertiajs/react';
import { useShared, useText, when } from './shared';

/** For one of us, on every page of a shop that is not ours. */
export function Looking() {
    const { looks_until, shop, locale } = useShared();
    const t = useText();
    if (!looks_until) return null;

    return (
        <section className="mb-5 max-w-3xl rounded-box bg-warn-soft p-4">
            <p>{t('help/looking', { shop: shop?.name ?? '', when: when(looks_until, locale) })}</p>
            <Link href={`/help-desk/${shop?.slug}`} className="inline-flex min-h-11 items-center font-semibold underline underline-offset-4">{t('help/stop_looking')}</Link>
        </section>
    );
}
