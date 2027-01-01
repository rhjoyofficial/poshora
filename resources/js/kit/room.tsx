import { Link, usePage } from '@inertiajs/react';
import { buttonClass } from './parts';
import { day, useShared, useText, when } from './shared';
import { count } from './shop';

/** Too many orders for the plan, or its paid time ends. On every page once it is serious, before that only where the day starts. */
export function Room({ early = false }: { early?: boolean }) {
    const { plan, shop, seat, locale } = useShared();
    const t = useText();
    const here = usePage().url.split('?')[0];
    if (!plan || early !== ['near', 'ending'].includes(plan.state)) return null;

    const words = { used: count(plan.used), most: count(plan.most ?? 0), until: plan.until ? day(plan.until, locale) : '', stops: plan.stops ? when(plan.stops, locale) : '' };
    const shared = plan.shops > 1 && plan.state !== 'ending';
    const serious = plan.state === 'stopped';

    return (
        <section role={early ? undefined : 'alert'} className={`mb-5 max-w-3xl rounded-box p-4 ${serious ? 'border border-bad bg-bad-soft' : 'bg-warn-soft'}`}>
            <h2 className="font-semibold">{t(`plan/notice/${plan.state}`, words)}</h2>
            <p className="mt-1">{t(`plan/notice/${plan.state}_hint`, words)}</p>
            {shared && <p className="mt-1">{t('plan/notice/shared', { shops: count(plan.shops) })}</p>}
            {here === `/s/${shop?.slug}/plan` ? null : seat?.may.includes('billing')
                ? <Link href={`/s/${shop?.slug}/plan`} className={`${buttonClass('plain')} mt-3`}>{t('plan/notice/go')}</Link>
                : <p className="mt-1">{t('plan/notice/ask')}</p>}
        </section>
    );
}
