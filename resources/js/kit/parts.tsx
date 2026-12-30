import { CopyIcon } from '@phosphor-icons/react';
import { type ButtonHTMLAttributes, type InputHTMLAttributes, type ReactNode, type SelectHTMLAttributes, type TextareaHTMLAttributes, useId, useState } from 'react';
import { useText } from './shared';

const looks = {
    main: 'bg-brand text-on-brand border-transparent hover:brightness-95',
    plain: 'bg-surface text-ink border-ink hover:bg-sunken',
    danger: 'bg-surface text-bad border-bad hover:bg-bad-soft',
};

type ButtonProps = ButtonHTMLAttributes<HTMLButtonElement> & { look?: keyof typeof looks; busy?: boolean };

export const buttonClass = (look: keyof typeof looks = 'main') =>
    `inline-flex min-h-12 items-center justify-center gap-2 rounded-box border px-5 py-2.5 font-semibold transition active:translate-y-px disabled:opacity-60 ${looks[look]}`;

export function Button({ look = 'main', busy = false, className = '', children, type = 'submit', disabled, ...rest }: ButtonProps) {
    return (
        <button type={type} disabled={disabled || busy} aria-busy={busy} className={`${buttonClass(look)} ${className}`} {...rest}>
            {children}
        </button>
    );
}

type FieldProps = InputHTMLAttributes<HTMLInputElement> & { label: string; hint?: string; error?: string; after?: string };

export function Field({ label, hint, error, after, className = '', ...rest }: FieldProps) {
    const id = useId();
    const notes = error ? `${id}-error` : hint ? `${id}-hint` : undefined;

    return (
        <div>
            <label htmlFor={id} className="mb-1.5 block text-small font-semibold">{label}</label>
            <div className={`flex min-h-12 items-center rounded-box border bg-surface focus-within:border-ink focus-within:ring-1 focus-within:ring-ink ${error ? 'border-bad' : 'border-line'}`}>
                <input id={id} aria-invalid={!!error} aria-describedby={notes} className={`w-full min-w-0 bg-transparent px-3.5 py-2.5 outline-none ${className}`} {...rest} />
                {after && <span className="shrink-0 pr-3.5 text-muted">{after}</span>}
            </div>
            {error
                ? <p id={`${id}-error`} role="alert" className="mt-1.5 text-small text-bad">{error}</p>
                : hint && <p id={`${id}-hint`} className="mt-1.5 text-small text-muted">{hint}</p>}
        </div>
    );
}

type AreaProps = TextareaHTMLAttributes<HTMLTextAreaElement> & { label: string; hint?: string; error?: string };

export function Area({ label, hint, error, className = '', id: given, ...rest }: AreaProps) {
    const made = useId();
    const id = given ?? made;
    const notes = error ? `${id}-error` : hint ? `${id}-hint` : undefined;

    return (
        <div className="min-w-0">
            <label htmlFor={id} className="mb-1.5 block text-small font-semibold">{label}</label>
            <textarea id={id} aria-invalid={!!error} aria-describedby={notes} className={`field-sizing-content w-full rounded-box border bg-surface px-3.5 py-2.5 outline-none wrap-anywhere focus:border-ink focus:ring-1 focus:ring-ink ${error ? 'border-bad' : 'border-line'} ${className}`} {...rest} />
            {error
                ? <p id={`${id}-error`} role="alert" className="mt-1 text-small text-bad">{error}</p>
                : hint && <p id={`${id}-hint`} className="mt-1 text-small text-muted">{hint}</p>}
        </div>
    );
}

/** One of a few answers, all in sight. */
export function Choice({ name, on, wrong = false, onChoose, children }: { name: string; on: boolean; wrong?: boolean; onChoose: () => void; children: ReactNode }) {
    return (
        <label className="inline-flex min-h-11 cursor-pointer items-center rounded-box border border-line bg-surface px-3.5 has-aria-invalid:border-bad has-checked:border-ink has-checked:bg-brand-soft has-checked:font-semibold has-focus-visible:outline-2 has-focus-visible:outline-offset-2">
            <input type="radio" name={name} checked={on} aria-invalid={wrong} onChange={onChoose} className="sr-only" />{children}
        </label>
    );
}

type PickProps = SelectHTMLAttributes<HTMLSelectElement> & { label: string; hint?: string; error?: string };

/** One out of many, the way the phone itself asks for it. */
export function Pick({ label, hint, error, children, ...rest }: PickProps) {
    const id = useId();

    return (
        <div className="min-w-0">
            <label htmlFor={id} className="mb-1.5 block text-small font-semibold">{label}</label>
            <select id={id} aria-invalid={!!error} aria-describedby={error || hint ? `${id}-note` : undefined} className={`min-h-12 w-full rounded-box border bg-surface px-3 outline-none focus:border-ink focus:ring-1 focus:ring-ink ${error ? 'border-bad' : 'border-line'}`} {...rest}>{children}</select>
            {(error || hint) && <p id={`${id}-note`} role={error ? 'alert' : undefined} className={`mt-1.5 text-small ${error ? 'text-bad' : 'text-muted'}`}>{error || hint}</p>}
        </div>
    );
}

/** One yes or no with its explanation, the switch at the end of the line. */
export function SwitchLine({ title, hint, on, onChange }: { title: string; hint?: string; on: boolean; onChange: (on: boolean) => void }) {
    return (
        <div className="flex min-h-12 items-center justify-between gap-4 border-y border-line py-3">
            <span><b className="block font-semibold">{title}</b>{hint && <span className="text-small text-muted">{hint}</span>}</span>
            <Switch on={on} label={title} onChange={onChange} />
        </div>
    );
}

type SwitchProps = { on: boolean; onChange?: (on: boolean) => void; label: string; disabled?: boolean };

export function Switch({ on, onChange, label, disabled }: SwitchProps) {
    return (
        <button
            type="button" role="switch" aria-checked={on} aria-label={label} disabled={disabled}
            onClick={() => onChange?.(!on)}
            className={`relative h-6.5 w-11 shrink-0 rounded-box border transition-colors after:absolute after:inset-y-[-9px] after:inset-x-0 disabled:cursor-not-allowed ${on ? 'border-good bg-good' : 'border-line bg-sunken'} ${disabled ? 'opacity-55' : ''}`}
        >
            <span className={`absolute top-[2px] left-[2px] size-5 rounded-[4px] transition-transform ${on ? 'translate-x-[18px] bg-surface' : 'bg-muted'}`} />
        </button>
    );
}

/** Puts a text into the clipboard and says so. */
export function Copy({ text, label }: { text: string; label: string }) {
    const t = useText();
    const [done, setDone] = useState(false);
    const copy = async () => {
        await navigator.clipboard.writeText(text);
        setDone(true);
        setTimeout(() => setDone(false), 2000);
    };

    return (
        <button type="button" onClick={copy} aria-label={`${label}: ${t('copy')}`} className="inline-flex min-h-11 shrink-0 items-center gap-1.5 rounded-box px-2 text-small text-muted hover:bg-sunken hover:text-ink">
            <CopyIcon size={18} aria-hidden /><span aria-live="polite">{t(done ? 'copied' : 'copy')}</span>
        </button>
    );
}

export function Logo({ onBar = false }: { onBar?: boolean }) {
    const t = useText();

    return (
        <span className={`inline-block border-b-[5px] border-brand text-h2 font-bold leading-[1.3] ${onBar ? 'text-on-bar' : 'text-ink'}`}>{t('brand')}</span>
    );
}

/** One screen, one question: the text on top, the action within thumb reach. */
export function Step({ children, actions, photo }: { children: ReactNode; actions: ReactNode; photo?: ReactNode }) {
    return (
        <main className={`mx-auto flex min-h-dvh flex-col lg:grid ${photo ? 'lg:grid-cols-2' : 'max-w-xl lg:content-center'}`}>
            {photo}
            <div className="flex flex-1 flex-col lg:justify-center">
                <div className={`w-full flex-1 px-4 pt-5 pb-8 lg:flex-none ${photo ? 'lg:mx-auto lg:max-w-lg' : ''}`}>{children}</div>
                <div className={`sticky bottom-0 grid w-full gap-2.5 border-t border-line bg-surface px-4 py-3 lg:static lg:border-0 lg:bg-transparent ${photo ? 'lg:mx-auto lg:max-w-lg' : ''}`}>{actions}</div>
            </div>
        </main>
    );
}
