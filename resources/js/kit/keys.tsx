import { router } from '@inertiajs/react';
import { type RefObject, useEffect, useRef } from 'react';
import { useShared, useText } from './shared';

const KEPT = 'poshora.keys';
const PLACES = { o: 'orders', p: 'products', s: 'stock', c: 'customers', t: '' } as const;
const NEEDS: Partial<Record<string, string>> = { o: 'orders', p: 'products', s: 'products', c: 'customers' };

/** Off at first: a single letter that jumps away is in the way of people who speak to their computer. */
export const keysOn = () => { try { return localStorage.getItem(KEPT) === '1'; } catch { return false; } };
export const setKeys = (on: boolean) => { try { if (on) localStorage.setItem(KEPT, '1'); else localStorage.removeItem(KEPT); } catch { /* A browser that keeps nothing has no shortcuts. */ } };

/** Shortcuts for people who sit at a keyboard all day. They never fire while something is typed. */
export function Keys({ find }: { find: RefObject<HTMLDialogElement | null> }) {
    const { shop, seat } = useShared();
    const t = useText();
    const list = useRef<HTMLDialogElement>(null);
    const may = (right?: string) => right === undefined || (seat?.may.includes(right) ?? false);
    const base = `/s/${shop?.slug}`;

    useEffect(() => {
        let going = 0;
        const press = (event: KeyboardEvent) => {
            const on = event.target instanceof HTMLElement ? event.target : null;
            if (!keysOn() || event.ctrlKey || event.metaKey || event.altKey || event.isComposing || event.repeat) return;
            if (on?.closest('input, textarea, select, [contenteditable="true"]') || document.querySelector('dialog[open]')) return;
            const go = PLACES[event.key as keyof typeof PLACES];
            if (going > Date.now() - 1500 && go !== undefined) {
                going = 0;
                if (may(NEEDS[event.key])) { event.preventDefault(); router.visit(go === '' ? base : `${base}/${go}`); }

                return;
            }
            going = event.key === 'g' ? Date.now() : 0;
            if (event.key === '/' && may('orders')) { event.preventDefault(); find.current?.showModal(); }
            if (event.key === 'n' && may('orders')) { event.preventDefault(); router.visit(`${base}/orders/new`); }
            if (event.key === '?') { event.preventDefault(); list.current?.showModal(); }
        };
        window.addEventListener('keydown', press);

        return () => window.removeEventListener('keydown', press);
    });

    const lines = [['/', 'find', 'orders'], ['N', 'new', 'orders'], ['G O', 'orders', 'orders'], ['G P', 'products', 'products'], ['G S', 'stock', 'products'], ['G C', 'customers', 'customers'], ['G T', 'today', undefined], ['?', 'list', undefined]] as const;

    return (
        <dialog ref={list} aria-label={t('keys/title')} onClick={() => list.current?.close()} className="m-auto w-[min(24rem,calc(100vw-2rem))] rounded-box bg-surface p-5 text-ink backdrop:bg-black/50">
            <h2 className="mb-2 text-h3 font-semibold">{t('keys/title')}</h2>
            <dl>{lines.filter(([, , right]) => may(right)).map(([key, what]) => <div key={what} className="flex justify-between gap-4 border-b border-line py-2"><dt>{t(`keys/${what}`)}</dt><dd className="font-semibold">{key.split(' ').map((one) => <kbd key={one} className="ml-1.5 inline-grid min-w-7 place-items-center rounded-box border border-line px-1.5 font-[inherit]">{one}</kbd>)}</dd></div>)}</dl>
            <button type="button" className="mt-3 min-h-11 w-full text-muted">{t('close')}</button>
        </dialog>
    );
}
