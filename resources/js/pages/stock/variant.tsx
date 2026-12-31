import { Link, useForm } from '@inertiajs/react';
import { BarcodeIcon, BellIcon } from '@phosphor-icons/react';
import { useId } from 'react';
import { Pages, Thumb } from '@/kit/lists';
import { buttonClass } from '@/kit/parts';
import { useShared, useText, when } from '@/kit/shared';
import { Shell } from '@/kit/shell';
import { count, taka } from '@/kit/shop';
import type { StockLine } from './index';

type Move = { id: number; at: string; kind: string; change: number; left: number; by: string | null; note: string | null; counted: boolean; cost?: number | null };
type Props = { variant: StockLine & { low_at: number | null; barcode: string | null }; moves: Move[]; before: string | null; after: string | null };

export default function VariantStock({ variant, moves, before, after }: Props) {
    const { shop, locale } = useShared();
    const t = useText();
    const id = useId();
    const base = `/s/${shop?.slug}`;
    const form = useForm({ low_at: variant.low_at === null ? '' : String(variant.low_at) });
    const save = () => { if (form.isDirty) form.patch(`${base}/stock/${variant.id}`, { preserveScroll: true, onSuccess: () => form.setDefaults() }); };

    const what = (move: Move) => [
        t(`move/${move.counted && move.kind === 'corrected' && move.change === 0 ? 'same' : move.kind}`),
        move.cost != null ? `৳ ${taka(move.cost)}` : null, move.note,
    ].filter(Boolean).join(', ');
    const change = (move: Move) => move.kind === 'cost' ? '' : move.change > 0 ? `+ ${count(move.change)}` : move.change < 0 ? `- ${count(-move.change)}` : '0';
    const tone = (move: Move) => (move.change > 0 ? 'text-good' : move.change < 0 ? 'text-bad' : '');
    const line = 'flex min-h-12 items-center justify-between gap-3 border-b border-line';

    return (
        <Shell
            title={[variant.name, variant.label].filter(Boolean).join(', ')}
            action={(
                <div className="flex gap-3">
                    <Link href={`${base}/products/${variant.product_id}`} className={buttonClass('plain')}>{t('edit_product')}</Link>
                    <Link href={`${base}/stock/count?only=${variant.id}`} className={buttonClass()}>{t('stock_count')}</Link>
                </div>
            )}
        >
            <div className="grid gap-8 lg:grid-cols-[300px_1fr] lg:gap-10">
                <section>
                    <Thumb src={variant.photo} className="aspect-[3/2] w-full lg:aspect-[30/34]" />
                    <dl className="mt-3 tabular-nums">
                        <div className={line}><dt>{t('in_hand')}</dt><dd className="font-semibold">{variant.counted ? count(variant.on_hand) : <span className="text-warn">{t('state/uncounted')}</span>}</dd></div>
                        <div className={line}><dt>{t('held')}</dt><dd className="font-semibold">{count(variant.held)}</dd></div>
                        <div className={line}><dt>{t('can_sell')}</dt><dd className="font-semibold">{variant.counted ? count(variant.on_hand - variant.held) : ''}</dd></div>
                    </dl>
                    <form noValidate onSubmit={(event) => { event.preventDefault(); save(); }} className={line}>
                        <label htmlFor={id} className="flex items-center gap-2"><BellIcon size={20} aria-hidden />{t('warn_label')}</label>
                        <input
                            id={id} inputMode="numeric" maxLength={7} aria-invalid={!!form.errors.low_at} aria-describedby={`${id}-note`} value={form.data.low_at}
                            onChange={(event) => form.setData('low_at', event.target.value)} onBlur={save}
                            className="min-h-11 w-20 rounded-box border border-line bg-surface px-3 text-right outline-none focus:border-ink focus:ring-1 focus:ring-ink aria-invalid:border-bad"
                        />
                    </form>
                    <p id={`${id}-note`} role={form.errors.low_at ? 'alert' : undefined} className={`mt-1.5 text-small ${form.errors.low_at ? 'text-bad' : 'text-muted'}`}>{form.errors.low_at ?? t('warn_off')}</p>
                    <Code id={variant.id} code={variant.barcode} />
                </section>

                <section>
                    <h2 className="text-h3 font-semibold">{t('moves_title')}</h2>
                    {moves.length === 0 && <p className="mt-2 border-t border-line py-5 text-muted">{t('moves_none')}</p>}
                    {moves.length > 0 && (
                        <table className="mt-1 w-full border-collapse">
                            <thead>
                                <tr className="border-b border-ink text-left text-small text-muted">
                                    <th scope="col" className="hidden py-2 pr-4 font-normal sm:table-cell">{t('move_when')}</th>
                                    <th scope="col" className="py-2 pr-4 font-normal">{t('move_what')}</th>
                                    <th scope="col" className="hidden py-2 pr-4 font-normal sm:table-cell">{t('move_who')}</th>
                                    <th scope="col" className="py-2 pl-3 text-right font-normal">{t('move_change')}</th>
                                    <th scope="col" className="py-2 pl-3 text-right font-normal">{t('move_left')}</th>
                                </tr>
                            </thead>
                            <tbody>
                                {moves.map((move) => (
                                    <tr key={move.id} className="border-b border-line tabular-nums">
                                        <td className="hidden py-3 pr-4 font-semibold whitespace-nowrap sm:table-cell"><time dateTime={move.at}>{when(move.at, locale)}</time></td>
                                        <td className="py-3 pr-4">{what(move)}<span className="block text-small text-muted sm:hidden">{[when(move.at, locale), move.by].filter(Boolean).join(', ')}</span></td>
                                        <td className="hidden py-3 pr-4 sm:table-cell">{move.by}</td>
                                        <td className={`py-3 pl-3 text-right font-semibold whitespace-nowrap ${tone(move)}`}>{change(move)}</td>
                                        <td className="py-3 pl-3 text-right">{count(move.left)}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    )}
                    <p className="mt-2 text-small text-muted">{t('moves_note')}</p>
                    <Pages before={before} after={after} />
                </section>
            </div>
        </Shell>
    );
}

/** Typed, or read by a scanner that types. */
function Code({ id, code }: { id: number; code: string | null }) {
    const { shop } = useShared();
    const t = useText();
    const field = useId();
    const at = `/s/${shop?.slug}/stock/${id}`;
    const form = useForm({ barcode: code ?? '' });
    const save = () => { if (form.isDirty) form.post(`${at}/barcode`, { preserveScroll: true, onSuccess: () => form.setDefaults() }); };

    return (
        <>
            <form noValidate onSubmit={(event) => { event.preventDefault(); save(); }} className="mt-3 flex min-h-14 items-center justify-between gap-3 border-y border-line">
                <label htmlFor={field} className="flex items-center gap-2"><BarcodeIcon size={20} aria-hidden />{t('count/barcode')}</label>
                <input
                    id={field} maxLength={48} autoComplete="off" autoCapitalize="none" spellCheck={false} aria-invalid={!!form.errors.barcode} aria-describedby={`${field}-note`} value={form.data.barcode}
                    onChange={(event) => form.setData('barcode', event.target.value.trim())} onBlur={save}
                    className="min-h-11 w-40 min-w-0 rounded-box border border-line bg-surface px-3 text-right tabular-nums outline-none focus:border-ink focus:ring-1 focus:ring-ink aria-invalid:border-bad"
                />
            </form>
            <p id={`${field}-note`} role={form.errors.barcode ? 'alert' : undefined} className={`mt-1.5 text-small ${form.errors.barcode ? 'text-bad' : 'text-muted'}`}>{form.errors.barcode ?? t('count/barcode_hint')}</p>
            <a href={`${at}/labels`} className="inline-flex min-h-11 items-center text-small font-semibold underline underline-offset-4">{t('count/labels')}</a>
        </>
    );
}
