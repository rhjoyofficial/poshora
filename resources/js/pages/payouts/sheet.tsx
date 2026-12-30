import { useText } from '@/kit/shared';

export function SheetInput({ error, onFile }: { error?: string | undefined; onFile: (file: File | null) => void }) {
    const t = useText();

    return (
        <div>
            <label htmlFor="sheet" className="mb-1.5 block text-small font-semibold">{t('payouts/file')}</label>
            <input
                id="sheet" type="file" accept=".xlsx,.csv,text/csv" aria-invalid={!!error} aria-describedby="sheet-note" onChange={(event) => onFile(event.target.files?.[0] ?? null)}
                className="block w-full min-w-0 rounded-box border border-line bg-surface p-2.5 text-small file:mr-3 file:min-h-9 file:rounded-box file:border file:border-solid file:border-ink file:bg-surface file:px-3 file:font-semibold file:text-ink"
            />
            <p id="sheet-note" role={error ? 'alert' : undefined} className={`mt-1.5 text-small ${error ? 'text-bad' : 'text-muted'}`}>{error ?? t('payouts/file_hint')}</p>
        </div>
    );
}
