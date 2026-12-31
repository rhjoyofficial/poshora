import { router, useForm } from '@inertiajs/react';
import { useRef, useState } from 'react';
import { Ask } from '@/kit/ask';
import { Badge, Nothing } from '@/kit/lists';
import { Area, Button, Field, Pick } from '@/kit/parts';
import { useShared, useText, when } from '@/kit/shared';
import { Shell } from '@/kit/shell';
import { count } from '@/kit/shop';

type Line = { id: number; place: 'messenger' | 'whatsapp'; name: string; state: 'ok' | 'refused'; heard_at: string | null; paid_ok: boolean; sent: number | null };
const quiet = 'inline-flex min-h-11 items-center font-semibold underline underline-offset-4';

export default function Lines({ lines, practice, free }: { lines: Line[]; practice: boolean; free: number }) {
    const { shop, seat, locale } = useShared();
    const t = useText();
    const base = `/s/${shop?.slug}/inbox/lines`;
    const [one, setOne] = useState<Line | null>(null);
    const [busy, setBusy] = useState(false);
    const add = useRef<HTMLDialogElement>(null);
    const drop = useRef<HTMLDialogElement>(null);
    const form = useForm({ place: 'messenger', name: '' });
    const wait = { preserveScroll: true, onStart: () => setBusy(true), onFinish: () => setBusy(false) };

    return (
        <Shell title={t('inbox/lines/title')} action={practice && <Button type="button" onClick={() => { form.reset(); form.clearErrors(); add.current?.showModal(); }}>{t('inbox/lines/add')}</Button>}>
            <div className="max-w-3xl">
                <p className="-mt-1 mb-4 text-muted">{t(practice ? 'inbox/lines/add_hint' : 'inbox/lines/lead')}</p>
                {!practice && <div className="mb-5"><Nothing title={t('inbox/lines/soon')} hint={t('inbox/lines/soon_hint')} /></div>}
                {practice && lines.length === 0 && <Nothing title={t('inbox/lines/none')} />}
                <ul>
                    {lines.map((line) => (
                        <li key={line.id} className="border-t border-line py-4 last:border-b">
                            <div className="flex flex-wrap items-center justify-between gap-x-4 gap-y-1">
                                <b className="min-w-0 font-semibold wrap-anywhere">{line.name}</b>
                                <Badge tone={line.state === 'ok' ? 'good' : 'bad'}>{t(`inbox/lines/${line.state}`)}</Badge>
                            </div>
                            <p className="text-small text-muted">{t(`inbox/place/${line.place}`)}, {line.heard_at ? t('inbox/lines/heard', { at: when(line.heard_at, locale) }) : t('inbox/lines/quiet')}</p>
                            {line.sent !== null && (
                                <div className="mt-3 max-w-2xl">
                                    <p className="font-semibold">{t('inbox/lines/pay')}</p>
                                    <p className="text-muted">{t('inbox/lines/used', { count: count(line.sent), free: count(free) })} {t('inbox/lines/pay_hint', { free: count(free) })}</p>
                                    {seat?.may.includes('billing') && <button type="button" disabled={busy} onClick={() => router.post(`${base}/${line.id}/paid`, { on: !line.paid_ok }, wait)} className={quiet}>{t(line.paid_ok ? 'inbox/lines/pay_no' : 'inbox/lines/pay_yes', { free: count(free) })}</button>}
                                </div>
                            )}
                            {practice && <Buyer at={`${base}/${line.id}/buyer`} />}
                            <button type="button" onClick={() => { setOne(line); drop.current?.showModal(); }} className={`${quiet} mt-2 text-bad`}>{t('inbox/lines/drop')}</button>
                        </li>
                    ))}
                </ul>
            </div>
            <Ask box={add} title={t('inbox/lines/add')} go={t('save')} busy={form.processing} onGo={() => form.post(base, { preserveScroll: true, onSuccess: () => add.current?.close() })}>
                <Pick label={t('inbox/lines/where')} value={form.data.place} onChange={(event) => form.setData('place', event.target.value)}>{['messenger', 'whatsapp'].map((place) => <option key={place} value={place}>{t(`inbox/place/${place}`)}</option>)}</Pick>
                <Field label={t('inbox/lines/name')} error={form.errors.name} maxLength={120} autoComplete="off" value={form.data.name} onChange={(event) => form.setData('name', event.target.value)} />
            </Ask>
            <Ask box={drop} title={t('inbox/lines/drop_sure', { name: one?.name ?? '' })} go={t('inbox/lines/drop')} danger busy={busy} onGo={() => router.delete(`${base}/${one?.id}`, { ...wait, onFinish: () => { setBusy(false); drop.current?.close(); } })}><p className="text-muted">{t('inbox/lines/drop_hint')}</p></Ask>
        </Shell>
    );
}

/** Only on a practice line: a message as it would come from a buyer. */
function Buyer({ at }: { at: string }) {
    const t = useText();
    const form = useForm({ who: '1', body: '', photo: false });
    const send = (photo: boolean) => { form.transform((data) => ({ ...data, photo })); form.post(at, { preserveScroll: true, onSuccess: () => form.setData((now) => ({ ...now, body: now.body === form.data.body ? '' : now.body })) }); };

    return (
        <details className="mt-3">
            <summary className="min-h-11 cursor-pointer py-2.5 font-semibold">{t('inbox/lines/try')}</summary>
            <div className="grid max-w-xl gap-3 py-2">
                <Pick label={t('inbox/lines/who')} value={form.data.who} onChange={(event) => form.setData('who', event.target.value)}>{[1, 2, 3, 4, 5].map((n) => <option key={n} value={n}>{count(n)}</option>)}</Pick>
                <Area label={t('inbox/lines/say')} rows={3} maxLength={2000} error={form.errors.body} value={form.data.body} onChange={(event) => form.setData('body', event.target.value)} />
                <div className="flex flex-wrap gap-3">
                    <Button type="button" look="plain" busy={form.processing} onClick={() => send(false)}>{t('inbox/lines/send')}</Button>
                    <Button type="button" look="plain" busy={form.processing} onClick={() => send(true)}>{t('inbox/lines/photo')}</Button>
                </div>
            </div>
        </details>
    );
}
