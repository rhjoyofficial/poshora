import { Link, router, useForm } from '@inertiajs/react';
import { useRef, useState } from 'react';
import { Ask } from '@/kit/ask';
import { Nothing, Pages, Thumb } from '@/kit/lists';
import { Button } from '@/kit/parts';
import { useShared, useText, when } from '@/kit/shared';
import { Shell } from '@/kit/shell';
import { taka } from '@/kit/shop';

type Kind = 'orders' | 'products' | 'pages';
type Row = { id: number; until: string; name: string; number?: number; about?: string; total?: number; photo?: string | null };
type Props = { kind: Kind; kinds: Kind[]; rows: Row[]; may_empty: boolean; may_look: boolean; before: string | null; after: string | null };

export default function Bin({ kind, kinds, rows, may_empty: mayEmpty, may_look: mayLook, before, after }: Props) {
    const { shop, locale } = useShared();
    const t = useText();
    const base = `/s/${shop?.slug}/bin`;
    const sure = useRef<HTMLDialogElement>(null);
    const [chosen, setChosen] = useState<Row | null>(null);
    const form = useForm({});
    const problem = (form.errors as Record<string, string | undefined>).bin;
    const called = (row: Row) => (row.number ? t('order/number', { number: row.number }) : row.name);

    return (
        <Shell title={t('bin/title')}>
            <p className="-mt-1 mb-4 max-w-xl text-muted">{t('bin/lead')}</p>
            {kinds.length > 1 && (
                <nav aria-label={t('bin/title')} className="-mx-4 flex gap-6 overflow-x-auto border-b border-line px-4 [scrollbar-width:none] lg:mx-0 lg:px-0">
                    {kinds.map((one) => (
                        <Link
                            key={one} href={`${base}?kind=${one}`} aria-current={one === kind ? 'page' : undefined}
                            className="flex min-h-12 min-w-11 items-center justify-center border-b-3 border-transparent whitespace-nowrap text-muted hover:text-ink aria-[current=page]:border-ink aria-[current=page]:font-semibold aria-[current=page]:text-ink"
                        >
                            {t(`bin/kind/${one}`)}
                        </Link>
                    ))}
                </nav>
            )}
            {problem && <p role="alert" className="mt-4 text-bad">{problem}</p>}
            {rows.length === 0 && <div className="mt-6"><Nothing title={t('bin/none')} /></div>}
            <ul className="max-w-3xl">
                {rows.map((row) => (
                    <li key={row.id} className="grid gap-3 border-b border-line py-3.5 sm:grid-cols-[1fr_auto] sm:items-center">
                        <div className="flex min-w-0 items-center gap-3.5">
                            {row.photo !== undefined && <Thumb src={row.photo} className="h-16 w-13" />}
                            <div className="min-w-0">
                                <p className="font-semibold wrap-anywhere">{row.name}</p>
                                {(row.number || row.about) && <p className="text-small wrap-anywhere">{[row.number && t('order/number', { number: row.number }), row.about, row.total !== undefined && `৳ ${taka(row.total)}`].filter(Boolean).join(', ')}</p>}
                                <p className="text-small text-muted">{t('bin/until', { day: when(row.until, locale) })}</p>
                            </div>
                        </div>
                        <div className="flex gap-2.5">
                            <Button type="button" look="plain" busy={form.processing} className="flex-1 sm:flex-none" onClick={() => form.post(`${base}/${kind}/${row.id}/back`, { preserveScroll: true })}>{t('bin/back')}</Button>
                            {mayEmpty && <Button type="button" look="danger" className="flex-1 sm:flex-none" onClick={() => { setChosen(row); sure.current?.showModal(); }}>{t('bin/drop')}</Button>}
                        </div>
                    </li>
                ))}
            </ul>
            <div className="max-w-3xl"><Pages before={before} after={after} /></div>
            {kind === 'pages' && mayLook && <p className="mt-6 max-w-xl text-small text-muted">{t('bin/look')} <Link href={`/s/${shop?.slug}/look`} className="inline-flex min-h-11 items-center font-semibold text-ink underline underline-offset-4">{t('bin/look_go')}</Link></p>}
            <Ask
                box={sure} title={t('bin/drop_sure', { name: chosen ? called(chosen) : '' })} go={t('bin/drop')} danger
                onGo={() => { sure.current?.close(); if (chosen) router.delete(`${base}/${kind}/${chosen.id}`, { preserveScroll: true }); }}
            >
                <p className="text-muted">{t('bin/drop_hint')}{kind === 'orders' && ` ${t('bin/drop_order')}`}{kind === 'products' && ` ${t('bin/drop_product')}`}</p>
            </Ask>
        </Shell>
    );
}
