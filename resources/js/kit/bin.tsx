import { Link, useForm } from '@inertiajs/react';
import { TrashIcon } from '@phosphor-icons/react';
import { useRef } from 'react';
import { Ask } from './ask';
import { useShared, useText } from './shared';

type Kind = 'orders' | 'products' | 'pages';
const quiet = 'inline-flex min-h-11 items-center gap-2 text-small font-semibold underline underline-offset-4';

/** Puts one thing in the bin, after a question. */
export function ToBin({ kind, id, seen }: { kind: Kind; id: number; seen?: number }) {
    const { shop } = useShared();
    const t = useText();
    const box = useRef<HTMLDialogElement>(null);
    const form = useForm({ seen: seen ?? null });
    const problem = (form.errors as Record<string, string | undefined>).bin;

    return (
        <div className="justify-self-start">
            <button type="button" onClick={() => box.current?.showModal()} className={`${quiet} text-bad`}><TrashIcon size={18} aria-hidden />{t('bin/put')}</button>
            {problem && <p role="alert" className="text-small text-bad">{problem}</p>}
            <Ask
                box={box} title={t(`bin/sure/${kind}`)} go={t('bin/put')} danger busy={form.processing}
                onGo={() => { form.transform(() => ({ seen: seen ?? null })); form.post(`/s/${shop?.slug}/bin/${kind}/${id}`, { preserveScroll: true, onFinish: () => box.current?.close() }); }}
            >
                <p className="text-muted">{t(`bin/sure_hint/${kind}`)}</p>
            </Ask>
        </div>
    );
}

/** The way to what was thrown away, under the list it came from. */
export function BinLink({ kind }: { kind: Kind }) {
    const { shop } = useShared();
    const t = useText();

    return <Link href={`/s/${shop?.slug}/bin?kind=${kind}`} className={`mt-3 ${quiet}`}><TrashIcon size={18} aria-hidden />{t('bin/open')}</Link>;
}
