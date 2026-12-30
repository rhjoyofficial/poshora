import { router } from '@inertiajs/react';
import { type ReactNode, useEffect, useState } from 'react';
import { createPortal } from 'react-dom';
import { useText } from './shared';

/** Around every page. */
export function Frame({ children }: { children: ReactNode }) {
    return <>{children}<NoLine /></>;
}

/** The connection was lost while saving. The page and everything typed stay as they are. */
function NoLine() {
    const t = useText();
    // An open question covers the page, so then it is said inside of it.
    const [where, setWhere] = useState<Element | null>(null);

    useEffect(() => {
        const stops = [router.on('networkError', () => {
            const box = document.querySelector('dialog[open]');
            setWhere(box ?? document.body);
            // Some questions close by themselves when the answer is on its way.
            box?.addEventListener('close', () => setWhere((now) => (now === box ? document.body : now)), { once: true });

            return false;
        }), router.on('start', () => setWhere(null))];

        return () => stops.forEach((stop) => stop());
    }, []);

    return where && createPortal(
        <div role="alert" className="pointer-events-none fixed inset-x-4 top-4 z-30 flex justify-center">
            <p className="rounded-box bg-bar px-4 py-2.5 text-on-bar">{t('no_line')}</p>
        </div>,
        where,
    );
}
