import { useState } from 'react';
import { Button, Field } from './parts';
import { useText } from './shared';

const same = (a: string, b: string) => a.toLowerCase() === b.toLowerCase();

/** The words that are chosen, and the one that is typed and not yet added. It is meant too when somebody saves. */
export function useTags(start: string[], all: string[]) {
    const [names, setNames] = useState(start);
    const [typed, setTyped] = useState('');
    const word = typed.trim();
    const full = word === '' || names.some((one) => same(one, word)) ? names : [...names, all.find((name) => same(name, word)) ?? word];

    return { names, setNames, typed, setTyped, full };
}

export function TagPick({ all, tags, hint, problem }: { all: string[]; tags: ReturnType<typeof useTags>; hint: string; problem: string | undefined }) {
    const t = useText();
    const { names, setNames, typed, setTyped, full } = tags;
    const choices = [...all, ...names.filter((name) => !all.some((one) => same(one, name)))];
    const add = () => { setNames(full); setTyped(''); };

    return (
        <>
            {choices.length > 0 && (
                <div className="flex flex-wrap gap-2">
                    {choices.map((name) => (
                        <button key={name} type="button" aria-pressed={names.includes(name)} onClick={() => setNames(names.includes(name) ? names.filter((one) => one !== name) : [...names, name])} className="min-h-11 rounded-box border border-line bg-surface px-3.5 text-small font-semibold wrap-anywhere hover:border-ink aria-pressed:border-ink aria-pressed:bg-brand-soft">{name}</button>
                    ))}
                </div>
            )}
            <div className="grid grid-cols-[1fr_auto] items-start gap-2.5">
                <Field label={t('order/tag_new')} hint={hint} error={problem} maxLength={30} autoComplete="off" value={typed} onChange={(event) => setTyped(event.target.value)} onKeyDown={(event) => { if (event.key === 'Enter') { event.preventDefault(); add(); } }} />
                <Button type="button" look="plain" className="mt-7.5" onClick={add}>{t('order/tag_put')}</Button>
            </div>
        </>
    );
}
