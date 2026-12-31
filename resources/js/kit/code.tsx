/** One real input lies over six drawn boxes, so paste and the phone's own code filling keep working. */
export function CodeBoxes({ value, onChange, wrong, label, notes, length = 6 }: { value: string; onChange: (digits: string) => void; wrong: boolean; label: string; notes: string; length?: number }) {
    const active = Math.min(value.length, length - 1);

    return (
        <div className="relative">
            <input
                aria-label={label} aria-invalid={wrong} aria-describedby={notes}
                autoFocus inputMode="numeric" autoComplete="one-time-code" maxLength={12}
                value={value}
                onChange={(event) => onChange(digits(event.target.value).slice(0, length))}
                className="peer absolute inset-0 z-1 w-full opacity-0"
            />
            <div aria-hidden className="group grid grid-cols-6 gap-2">
                {Array.from({ length }, (_, index) => (
                    <span key={index} className={`grid h-15 place-items-center rounded-box border bg-surface text-[1.625rem] font-semibold ${wrong ? 'border-bad' : index === active ? 'border-ink ring-1 ring-ink' : 'border-line'}`}>
                        {value[index]}
                    </span>
                ))}
            </div>
        </div>
    );
}

/** Bangla digits count too. */
export const digits = (text: string) => text.replace(/[০-৯]/g, (digit) => String(digit.charCodeAt(0) - 0x09e6)).replace(/\D/g, '');
