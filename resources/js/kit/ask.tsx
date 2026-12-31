import { type ReactNode, type RefObject, useId } from 'react';
import { createPortal } from 'react-dom';
import { Button } from './parts';
import { useText } from './shared';

/**
 * One question over the page. Enter answers it, Escape or the left button goes back. It stands
 * outside the page's own form, because a browser sends nothing from a form inside a form.
 */
export function Ask({ box, title, go, danger = false, busy = false, onGo, children }: { box: RefObject<HTMLDialogElement | null>; title: string; go: string; danger?: boolean; busy?: boolean; onGo: () => void; children?: ReactNode }) {
    const t = useText();
    const id = useId();

    return createPortal(
        <dialog ref={box} aria-labelledby={id} className="m-auto w-[min(27rem,calc(100vw-2rem))] rounded-box bg-surface p-5 text-ink backdrop:bg-black/50">
            <form noValidate onSubmit={(event) => { event.preventDefault(); event.stopPropagation(); onGo(); }}>
                <h2 id={id} className="text-h3 font-semibold">{title}</h2>
                <div className="mt-2 grid gap-4">{children}</div>
                <div className="mt-5 grid grid-cols-2 gap-2.5">
                    <Button type="button" look="plain" onClick={() => box.current?.close()}>{t('order/not_now')}</Button>
                    <Button look={danger ? 'danger' : 'main'} busy={busy}>{go}</Button>
                </div>
            </form>
        </dialog>,
        document.body,
    );
}
