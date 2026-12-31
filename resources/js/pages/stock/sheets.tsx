import { Link, useForm } from '@inertiajs/react';
import { Nothing } from '@/kit/lists';
import { Button, Pick, buttonClass } from '@/kit/parts';
import { useShared, useText, when } from '@/kit/shared';
import { Shell } from '@/kit/shell';
import { count } from '@/kit/shop';

type Props = {
    open: { id: number; category: string | null; by_name: string | null } | null; categories: { id: number; name: string }[];
    sheets: { id: number; category: string | null; by: string | null; at: string; sizes: number }[];
};

export default function Sheets({ open, categories, sheets }: Props) {
    const { shop, locale } = useShared();
    const t = useText();
    const base = `/s/${shop?.slug}/stock`;
    const form = useForm({ category: '' });

    return (
        <Shell title={t('count/title')}>
            <p className="-mt-1 max-w-xl text-muted">{t('count/lead')}</p>
            {open ? (
                <section className="mt-5 grid max-w-xl gap-3 rounded-box bg-warn-soft px-4 py-4">
                    <p><b className="block font-semibold">{t('count/going')}</b>{[open.category ?? t('count/everything'), open.by_name].filter(Boolean).join(', ')}</p>
                    <Link href={`${base}/sheets/${open.id}`} className={`${buttonClass()} justify-self-start`}>{t('count/join')}</Link>
                </section>
            ) : (
                <form noValidate onSubmit={(event) => { event.preventDefault(); form.post(`${base}/sheets`); }} className="mt-5 grid max-w-xl gap-4">
                    {categories.length > 0 && (
                        <Pick label={t('count/what')} value={form.data.category} onChange={(event) => form.setData('category', event.target.value)}>
                            <option value="">{t('count/everything')}</option>
                            {categories.map((one) => <option key={one.id} value={one.id}>{one.name}</option>)}
                        </Pick>
                    )}
                    <Button busy={form.processing} className="justify-self-start">{t('count/start')}</Button>
                </form>
            )}
            <p className="mt-6"><Link href={`${base}/count`} className="inline-flex min-h-11 items-center font-semibold underline underline-offset-4">{t('count/one_by_one')}</Link></p>

            <h2 className="mt-8 text-h3 font-semibold">{t('count/before')}</h2>
            {sheets.length === 0 && <div className="mt-2 max-w-xl"><Nothing title={t('count/none')} /></div>}
            <ul className="max-w-xl">
                {sheets.map((sheet) => (
                    <li key={sheet.id} className="relative border-b border-line py-3 hover:bg-sunken">
                        <Link href={`${base}/sheets/${sheet.id}/review`} className="font-semibold after:absolute after:inset-0">{when(sheet.at, locale)}</Link>
                        <p className="text-small text-muted">{[sheet.category ?? t('count/everything'), t('count/sizes', { count: count(sheet.sizes) }), sheet.by].filter(Boolean).join(', ')}</p>
                    </li>
                ))}
            </ul>
        </Shell>
    );
}
