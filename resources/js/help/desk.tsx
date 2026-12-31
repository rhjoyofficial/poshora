import { Head, Link } from '@inertiajs/react';
import type { ReactNode } from 'react';
import { Logo } from '@/kit/parts';
import { useText } from '@/kit/shared';
import { LanguageSwitch } from '@/kit/shell';

/** The frame of our own pages. It has nothing of a shop in it. */
export function Desk({ title, back = false, action, children }: { title: string; back?: boolean; action?: ReactNode; children: ReactNode }) {
    const t = useText();

    return (
        <div className="mx-auto min-h-dvh max-w-3xl px-4 pb-10">
            <Head title={title} />
            <header className="flex items-center justify-between gap-3 border-b border-line py-3">
                <Link href="/help-desk"><Logo /></Link>
                <LanguageSwitch />
            </header>
            <main>
                {back && <Link href="/help-desk" className="mt-3 inline-flex min-h-11 items-center underline underline-offset-4">{t('help/back')}</Link>}
                <div className={`${back ? 'mt-1' : 'mt-6'} mb-5 flex flex-wrap items-center justify-between gap-3`}>
                    <h1 className="min-w-0 text-h2 font-semibold wrap-anywhere">{title}</h1>
                    {action}
                </div>
                {children}
            </main>
        </div>
    );
}
