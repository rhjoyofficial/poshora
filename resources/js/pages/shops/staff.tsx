import { router, useForm } from '@inertiajs/react';
import { CaretDownIcon } from '@phosphor-icons/react';
import { useRef, useState } from 'react';
import { Button, Field, Switch } from '@/kit/parts';
import { type Role, useShared, useText, when } from '@/kit/shared';
import { Shell } from '@/kit/shell';

type Person = { id: number; name: string | null; phone: string; role: Role; status: 'active' | 'invited'; on: string[] };
type RoleInfo = { value: Role; on: string[] };
type Change = { id: number; action: string; at: string; who: string | null; by: string | null; by_role: Role | null };
type Props = { permissions: string[]; roles: RoleInfo[]; people: Person[]; history: Change[] };

export default function Staff({ permissions, roles, people, history }: Props) {
    const { shop, locale } = useShared();
    const t = useText();
    const [saving, setSaving] = useState<number | null>(null);
    const [leaving, setLeaving] = useState<Person | null>(null);
    const addBox = useRef<HTMLDialogElement>(null);
    const leaveBox = useRef<HTMLDialogElement>(null);
    const form = useForm({ name: '', phone: '', role: 'order_staff' as Role });
    const base = `/s/${shop?.slug}/staff`;

    const save = (person: Person, role: Role, on: string[]) =>
        router.patch(`${base}/${person.id}`, { role, on }, {
            preserveScroll: true, onStart: () => setSaving(person.id), onFinish: () => setSaving(null),
        });
    const flip = (person: Person, permission: string, on: boolean) =>
        save(person, person.role, on ? [...person.on, permission] : person.on.filter((item) => item !== permission));
    const nameOf = (person: Person) => person.name ?? person.phone;

    const switchFor = (person: Person, permission: string) => (
        <Switch
            on={person.on.includes(permission)} disabled={person.role === 'owner' || saving === person.id}
            label={`${nameOf(person)}: ${t(`may/${permission}`)}`} onChange={(on) => flip(person, permission, on)}
        />
    );
    const roleFor = (person: Person) => person.role === 'owner'
        ? <span className="text-small text-muted">{t('role/owner')}</span>
        : (
            <select
                aria-label={`${nameOf(person)}: ${t('staff_role')}`} value={person.role} disabled={saving === person.id}
                onChange={(event) => { const role = roles.find((item) => item.value === event.target.value); if (role) save(person, role.value, role.on); }}
                className="-ml-1 min-h-11 max-w-full rounded-box bg-transparent text-small text-muted hover:text-ink"
            >
                {roles.map((role) => <option key={role.value} value={role.value} className="bg-surface text-ink">{t(`role/${role.value}`)}</option>)}
            </select>
        );
    const removeFor = (person: Person) => person.role !== 'owner' && (
        <button type="button" onClick={() => { setLeaving(person); leaveBox.current?.showModal(); }} className="min-h-11 text-small text-bad underline-offset-4 hover:underline">{t('staff_remove')}</button>
    );

    return (
        <Shell title={t('staff_title')} action={<Button type="button" onClick={() => addBox.current?.showModal()}>{t('staff_add')}</Button>}>
            {people.length === 1 && <p className="mb-4 text-muted">{t('staff_only_you')}</p>}

            {/* Computer: one row for each kind of work, one column for each person. */}
            <div className="hidden overflow-x-auto lg:block">
                <table className="w-full border-collapse text-left">
                    <thead>
                        <tr className="border-b-2 border-ink align-top">
                            <th scope="col" className="min-w-64 py-2 text-small font-normal text-muted">{t('staff_job')}</th>
                            {people.map((person) => (
                                <th key={person.id} scope="col" className="min-w-40 py-2 pr-4 font-normal">
                                    <span className="block font-semibold">{nameOf(person)}</span>
                                    {roleFor(person)}
                                    {person.status === 'invited' && <span className="block text-small text-warn">{t('staff_waiting')}</span>}
                                </th>
                            ))}
                        </tr>
                    </thead>
                    <tbody>
                        {permissions.map((permission) => (
                            <tr key={permission} className="border-b border-line">
                                <th scope="row" className="py-2.5 pr-4 font-semibold">{t(`may/${permission}`)}</th>
                                {people.map((person) => <td key={person.id} className="py-2.5 pr-4 align-middle">{switchFor(person, permission)}</td>)}
                            </tr>
                        ))}
                        {people.length > 1 && <tr><td />{people.map((person) => <td key={person.id}>{removeFor(person)}</td>)}</tr>}
                    </tbody>
                </table>
            </div>

            {/* Phone: one person at a time. */}
            <ul className="border-t border-line lg:hidden">
                {people.map((person) => (
                    <li key={person.id} className="border-b border-line">
                        <details className="group">
                            <summary className="flex min-h-16 cursor-pointer list-none items-center justify-between gap-3 py-2">
                                <span className="min-w-0 flex-1">
                                    <b className="block truncate font-semibold">{nameOf(person)}</b>
                                    <span className="text-small text-muted">{person.phone}</span>
                                </span>
                                <span className="text-right text-small">{t(`role/${person.role}`)}{person.status === 'invited' && <span className="block text-warn">{t('staff_waiting')}</span>}</span>
                                <CaretDownIcon size={20} className="shrink-0 transition-transform group-open:rotate-180" aria-hidden />
                            </summary>
                            <div className="pb-3">
                                <div className="flex items-center justify-between">{roleFor(person)}{removeFor(person)}</div>
                                <ul>
                                    {permissions.map((permission) => (
                                        <li key={permission} className="flex min-h-12 items-center justify-between gap-3 border-t border-line">{t(`may/${permission}`)}{switchFor(person, permission)}</li>
                                    ))}
                                </ul>
                            </div>
                        </details>
                    </li>
                ))}
            </ul>

            {history.length > 0 && (
                <section className="mt-7">
                    <h2 className="text-h3 font-semibold">{t('staff_history')}</h2>
                    <ul>
                        {history.map((change) => (
                            <li key={change.id} className="grid gap-x-4 border-b border-line py-2.5 lg:grid-cols-[200px_1fr]">
                                <time dateTime={change.at} className="text-small text-muted lg:text-body">{when(change.at, locale)}</time>
                                <span>{t(`did/${change.action}`, { by: change.by ?? t(`role/${change.by_role ?? 'owner'}`), who: change.who ?? '' })}</span>
                            </li>
                        ))}
                    </ul>
                </section>
            )}

            <dialog ref={addBox} aria-labelledby="add-title" className="m-auto w-[min(28rem,calc(100vw-2rem))] rounded-box bg-surface p-5 text-ink backdrop:bg-black/50">
                <form noValidate className="grid gap-4" onSubmit={(event) => {
                    event.preventDefault();
                    form.post(base, { preserveScroll: true, onSuccess: () => { form.reset(); addBox.current?.close(); } });
                }}>
                    <h2 id="add-title" className="text-h3 font-semibold">{t('staff_add')}</h2>
                    <Field label={t('staff_name')} error={form.errors.name} value={form.data.name} maxLength={80} onChange={(event) => form.setData('name', event.target.value)} />
                    <Field label={t('phone_label')} hint={t('staff_waiting_hint')} error={form.errors.phone} type="tel" inputMode="tel" value={form.data.phone} onChange={(event) => form.setData('phone', event.target.value)} />
                    <fieldset>
                        <legend className="mb-1 text-small font-semibold">{t('staff_role')}</legend>
                        <div className="grid grid-cols-2 gap-2">
                            {roles.map((role) => (
                                <label key={role.value} className="flex min-h-12 cursor-pointer items-center gap-2.5 rounded-box border border-line px-3 has-checked:border-ink has-checked:bg-brand-soft has-focus-visible:outline-2">
                                    <input type="radio" name="role" className="size-4.5 accent-good" checked={form.data.role === role.value} onChange={() => form.setData('role', role.value)} />{t(`role/${role.value}`)}
                                </label>
                            ))}
                        </div>
                    </fieldset>
                    <div className="grid grid-cols-2 gap-2.5">
                        <Button type="button" look="plain" onClick={() => addBox.current?.close()}>{t('cancel')}</Button>
                        <Button busy={form.processing}>{t('add')}</Button>
                    </div>
                </form>
            </dialog>

            <dialog ref={leaveBox} aria-labelledby="leave-text" className="m-auto w-[min(26rem,calc(100vw-2rem))] rounded-box bg-surface p-5 text-ink backdrop:bg-black/50">
                <p id="leave-text">{leaving && t('staff_remove_sure', { name: nameOf(leaving) })}</p>
                <div className="mt-5 grid grid-cols-2 gap-2.5">
                    <Button type="button" look="plain" onClick={() => leaveBox.current?.close()}>{t('cancel')}</Button>
                    <Button type="button" look="danger" onClick={() => { if (leaving) router.delete(`${base}/${leaving.id}`, { preserveScroll: true }); leaveBox.current?.close(); }}>{t('staff_remove')}</Button>
                </div>
            </dialog>
        </Shell>
    );
}
