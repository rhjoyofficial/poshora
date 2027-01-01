import { ArrowUpIcon, PlusIcon, XIcon } from '@phosphor-icons/react';
import { useText } from '@/kit/shared';
import { small } from './photo';
import type { Group } from './step';

/** As it is typed: a price is a text until it is saved. */
export type Typed = { id: number; name: string; lines: { id: number; name: string; text: string; price: string }[] }[];

const LINES = 60;
const GROUPS = 12;
const icon = 'grid size-11 shrink-0 place-items-center rounded-box text-muted hover:bg-sunken hover:text-ink disabled:opacity-35';
const box = 'min-h-11 w-full min-w-0 rounded-box border border-line bg-surface px-3 outline-none focus:border-ink focus:ring-1 focus:ring-ink';

let last = 0;
const line = () => ({ id: ++last, name: '', text: '', price: '' });
const taka = (poisha: number) => (poisha % 100 === 0 ? String(poisha / 100) : (poisha / 100).toFixed(2));

export const typed = (groups: Group[] | undefined): Typed => groups === undefined
    ? [{ id: ++last, name: '', lines: [line(), line(), line()] }]
    : groups.map((group) => ({ id: ++last, name: group.name, lines: group.lines.map((one) => ({ id: ++last, name: one.name, text: one.text, price: one.price === null ? '' : taka(one.price) })) }));

/** A menu card, courses or services: groups with a name, a few words and a price on each line. */
export function Listing({ groups, onChange }: { groups: Typed; onChange: (groups: Typed) => void }) {
    const t = useText();
    const many = groups.reduce((sum, group) => sum + group.lines.length, 0);
    const set = (at: number, change: Partial<Typed[number]>) => onChange(groups.map((group, n) => (n === at ? { ...group, ...change } : group)));

    return (
        <>
            {groups.map((group, at) => {
                const change = (n: number, part: Partial<Typed[number]['lines'][number]>) => set(at, { lines: group.lines.map((one, m) => (m === n ? { ...one, ...part } : one)) });

                return (
                    <fieldset key={group.id} className="min-w-0 border-t border-line pt-3">
                        <legend className="sr-only">{group.name || t('design/list/group')}</legend>
                        <div className="flex items-end gap-1">
                            <label className="min-w-0 flex-1"><span className="mb-1.5 block text-small font-semibold">{t('design/list/group')}</span><input value={group.name} maxLength={60} onChange={(event) => set(at, { name: event.target.value })} className={box} /></label>
                            {groups.length > 1 && <button type="button" aria-label={`${t('design/list/drop_group')}: ${group.name}`} title={t('design/list/drop_group')} onClick={() => onChange(groups.filter((_, n) => n !== at))} className={icon}><XIcon size={18} aria-hidden /></button>}
                        </div>
                        <ol className="mt-4 grid gap-4">
                            {group.lines.map((one, n) => {
                                const which = one.name || String(n + 1);

                                return (
                                    <li key={one.id} className="grid grid-cols-[1fr_auto] gap-x-1">
                                        <div className="grid min-w-0 grid-cols-[1fr_5.5rem] gap-2">
                                            <label className="min-w-0"><span className={n === 0 ? 'mb-1.5 block text-small font-semibold' : 'sr-only'}>{t('design/list/name')}</span><input value={one.name} maxLength={80} onChange={(event) => change(n, { name: event.target.value })} className={box} /></label>
                                            <label className="min-w-0"><span className={n === 0 ? 'mb-1.5 block text-small font-semibold' : 'sr-only'}>{t('design/list/price')}</span><input value={one.price} inputMode="decimal" maxLength={14} onChange={(event) => change(n, { price: event.target.value })} className={box} /></label>
                                            <label className="col-span-2 min-w-0"><span className={n === 0 ? 'mb-1.5 block text-small font-semibold' : 'sr-only'}>{t('design/list/about')}</span><input value={one.text} maxLength={160} onChange={(event) => change(n, { text: event.target.value })} className={box} /></label>
                                        </div>
                                        <div className={`flex flex-col justify-between ${n === 0 ? 'pt-6.5' : ''}`}>
                                            <button type="button" aria-label={`${t('design/list/drop')}: ${which}`} title={t('design/list/drop')} onClick={() => set(at, { lines: group.lines.filter((_, m) => m !== n) })} className={icon}><XIcon size={18} aria-hidden /></button>
                                            <button type="button" disabled={n === 0} aria-label={`${t('design/up')}: ${which}`} title={t('design/up')} onClick={() => set(at, { lines: [...group.lines.slice(0, n - 1), one, ...group.lines.slice(n - 1, n), ...group.lines.slice(n + 1)] })} className={icon}><ArrowUpIcon size={18} aria-hidden /></button>
                                        </div>
                                    </li>
                                );
                            })}
                        </ol>
                        <button type="button" disabled={many >= LINES} onClick={() => set(at, { lines: [...group.lines, line()] })} className={`${small} mt-3`}><PlusIcon size={16} aria-hidden />{t('design/list/add')}</button>
                    </fieldset>
                );
            })}
            {groups.length < GROUPS && many < LINES && <p><button type="button" onClick={() => onChange([...groups, { id: ++last, name: '', lines: [line()] }])} className={small}><PlusIcon size={16} aria-hidden />{t('design/list/add_group')}</button></p>}
        </>
    );
}
