import { Link, useForm, useHttp } from '@inertiajs/react';
import { useRef, useState } from 'react';
import { Ask } from '@/kit/ask';
import { Pick } from '@/kit/parts';
import { useText } from '@/kit/shared';
import type { Order } from './kinds';

/** The ad that brought this order. Read from the link, or said by a person. */
export function CameFrom({ order, here, keep, base }: { order: Order; here: string; keep: string; base: string }) {
    const t = useText();
    const box = useRef<HTMLDialogElement>(null);
    const [all, setAll] = useState<{ id: number; name: string }[] | null>(null);
    const ask = useHttp<Record<string, never>, { id: number; name: string }[]>({});
    const form = useForm({ campaign: '', keep });
    // The list is long and seldom needed, so it comes only when somebody asks.
    const open = () => {
        box.current?.showModal();
        ask.get(`${base}/campaigns`, { onSuccess: (names) => { setAll(names); form.setData('campaign', String(names.find((one) => one.name === order.campaign)?.id ?? '')); } }).catch(() => undefined);
    };

    return (
        <>
            <p className="flex flex-wrap items-center gap-x-4 text-small">
                {order.campaign && <span className="wrap-anywhere">{t('ads_by/from_ad', { name: order.campaign })}</span>}
                {order.chat && <Link href={base.replace(/orders$/, `inbox/${order.chat}`)} className="inline-flex min-h-11 items-center font-semibold underline underline-offset-4">{t('inbox/open')}</Link>}
                <button type="button" onClick={open} className="inline-flex min-h-11 min-w-11 items-center font-semibold underline underline-offset-4">{t(order.campaign ? 'ads_by/other_ad' : 'ads_by/say_ad')}</button>
            </p>
            <Ask box={box} title={t('ads_by/say_ad')} go={t('save')} busy={form.processing || all === null} onGo={() => { form.transform((data) => ({ ...data, campaign: data.campaign || null })); form.post(`${here}/campaign`, { preserveScroll: true, onSuccess: () => box.current?.close() }); }}>
                {all?.length === 0 ? <p className="text-muted">{t('ads_by/no_campaigns')}</p> : (
                    <Pick label={t('ads_by/campaign')} value={form.data.campaign} disabled={all === null} onChange={(event) => form.setData('campaign', event.target.value)}>
                        <option value="">{t('ads_by/no_sign')}</option>
                        {all?.map((one) => <option key={one.id} value={one.id}>{one.name}</option>)}
                    </Pick>
                )}
            </Ask>
        </>
    );
}
