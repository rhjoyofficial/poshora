import { useForm } from '@inertiajs/react';
import { useRef } from 'react';
import { Ask } from '@/kit/ask';
import { Button, Field } from '@/kit/parts';
import { day, useShared, useText } from '@/kit/shared';
import { Shell } from '@/kit/shell';
import { count, taka } from '@/kit/shop';
import { type DataFile, TakeAll } from '@/kit/takeall';

type Open = { orders: number; courier: number; paying: number; balance: number; name: string | null; name_from: string | null; until: string | null };

/** Taking all data along, and closing the shop. */
export default function Leaving({ file, open, days }: { file: DataFile; open: Open; days: number }) {
    const { shop, locale } = useShared();
    const t = useText();
    const box = useRef<HTMLDialogElement>(null);
    const form = useForm({ address: '' });
    const left = [
        open.orders > 0 && t('leaving/open_orders', { count: count(open.orders) }),
        open.courier > 0 && t('leaving/open_courier', { amount: taka(open.courier) }),
        open.paying > 0 && t('leaving/open_paying', { amount: taka(open.paying) }),
        open.balance > 0 && t('leaving/open_balance', { amount: taka(open.balance) }),
        open.name !== null && (open.name_from === null ? t('leaving/open_name', { name: open.name }) : t('leaving/open_name_new', { name: open.name, day: day(open.name_from, locale) })),
        open.until && t('leaving/open_plan', { day: day(open.until, locale) }),
    ].filter((line): line is string => typeof line === 'string');

    return (
        <Shell title={t('leaving/title')}>
            <div className="max-w-2xl">
                <section>
                    <h2 className="text-h3 font-semibold">{t('leaving/data')}</h2>
                    <p className="mt-1 mb-4">{t('leaving/data_what')}</p>
                    <TakeAll file={file} />
                </section>
                <section className="mt-9 border-t border-line pt-6">
                    <h2 className="text-h3 font-semibold">{t('leaving/close')}</h2>
                    <p className="mt-1">{t('leaving/close_what', { days: count(days) })}</p>
                    {left.length > 0 && (
                        <>
                            <h3 className="mt-4 font-semibold">{t('leaving/open_title')}</h3>
                            <ul className="mt-1 list-disc pl-5">{left.map((line) => <li key={line} className="py-0.5">{line}</li>)}</ul>
                        </>
                    )}
                    <p className="mt-4 text-small text-muted">{t('leaving/only_rest')}</p>
                    <div className="mt-4"><Button type="button" look="plain" onClick={() => box.current?.showModal()}>{t('leaving/close')}</Button></div>
                </section>
            </div>
            <Ask box={box} danger title={t('leaving/sure')} go={t('leaving/close')} busy={form.processing} onGo={() => form.post(`/s/${shop?.slug}/close`, { preserveScroll: true })}>
                <p>{t('leaving/sure_what', { days: count(days) })}</p>
                <Field label={t('leaving/type', { address: shop?.slug ?? '' })} error={form.errors.address} autoComplete="off" autoCapitalize="none" spellCheck={false} maxLength={80} value={form.data.address} onChange={(event) => form.setData('address', event.target.value)} />
            </Ask>
        </Shell>
    );
}
