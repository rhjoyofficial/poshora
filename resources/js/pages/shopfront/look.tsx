import { Link, router, usePage, usePoll } from '@inertiajs/react';
import { ArrowCounterClockwiseIcon, ArrowSquareOutIcon } from '@phosphor-icons/react';
import { useEffect, useState } from 'react';
import { Chat, type Talk } from '@/design/chat';
import { ByHand, Part } from '@/design/hand';
import { small } from '@/design/photo';
import { Shown } from '@/design/shown';
import { type Design, type Named, useStep } from '@/design/step';
import { Badge } from '@/kit/lists';
import { Button, Choice } from '@/kit/parts';
import { useShared, useText, when } from '@/kit/shared';
import { Shell } from '@/kit/shell';

type Address = { host: string; url: string; state: 'live' | 'waiting' | 'failed'; own: boolean };
type Version = { id: number; by: string | null; at: string };
type Props = {
    looks: string[]; design: Design; draft: { seen: number; changes: number; busy: boolean }; claims: string[];
    categories: Named[]; goods: Named[]; versions: Version[]; addresses: Address[]; chat: Talk | null;
};

const tones = { live: 'good', waiting: 'warn', failed: 'bad' } as const;

export default function Look({ looks, design, draft, claims, categories, goods, versions, addresses, chat }: Props) {
    const { shop, seat, locale } = useShared();
    const t = useText();
    const base = `/s/${shop?.slug}`;
    const errors = usePage().props.errors as Record<string, string | undefined>;
    const owner = seat?.may.includes('domain') ?? false;

    const [way, setWay] = useState<'chat' | 'hand'>(chat ? 'chat' : 'hand');
    const [side, setSide] = useState<'tools' | 'shop'>('tools');
    const [wide, setWide] = useState(false);
    const [old, setOld] = useState<Version | null>(null);
    const [at, setAt] = useState({ page: '', spot: '' });
    const [sending, setSending] = useState<string | null>(null);
    const [sure, setSure] = useState(false);
    const step = useStep(draft.seen, (spot, page) => { setOld(null); setAt((now) => ({ page: page ?? (spot ? '' : now.page), spot })); });

    const send = (button: string, more: Record<string, number> = {}) => router.post(`${base}/look/${button}`, { seen: draft.seen, ...more }, {
        preserveScroll: true, preserveState: true, onStart: () => setSending(button), onFinish: () => { setSending(null); setSure(false); }, onSuccess: () => setOld(null),
    });
    const go = (to: 'chat' | 'hand') => { setWay(to); setSide('tools'); };
    // Only a phone can be at the shop alone.
    const place = side === 'shop' ? 'shop' : way;
    const has = draft.seen > 0;
    const page = design.pages.some((one) => one.address === at.page) ? at.page : '';
    // A new section stands at the end, and only the server knows its name.
    const spot = at.spot === 'end' ? design.sections.at(-1)?.id ?? '' : at.spot;
    const shows = old ? `version-${old.id}` : has ? `draft-${draft.seen}` : 'live';
    const src = `${base}/look/frame/${shows}${page && !old ? `/${page}` : ''}${!has && !old ? `?v=${versions[0]?.id ?? 0}` : ''}${spot && !page && !old ? `#s-${spot}` : ''}`;
    // While a wish is worked on, the page asks for the answer.
    const { start, stop } = usePoll(1500, { only: ['chat', 'design', 'draft', 'claims'] }, { autoStart: false });
    useEffect(() => {
        if (draft.busy) start(); else stop();

        return stop;
    }, [draft.busy, start, stop]);
    const waits = sending !== null || step.busy !== null || draft.busy;

    return (
        <Shell title={t('look')} action={<nav className="flex flex-wrap gap-x-5"><Link href={`${base}/pictures`} className="inline-flex min-h-11 min-w-11 items-center text-small font-semibold underline-offset-4 hover:underline">{t('library/title')}</Link><a href={`${base}/preview${has ? '?draft=1' : ''}`} target="_blank" rel="noreferrer" className="inline-flex min-h-11 items-center gap-1.5 text-small font-semibold underline-offset-4 hover:underline"><ArrowSquareOutIcon size={18} aria-hidden />{t('design/in_tab')}</a></nav>}>
            <div className="sticky top-0 z-10 -mx-4 border-y border-line bg-bg px-4 py-2.5 lg:-mx-8 lg:px-8">
                <div className="flex flex-wrap items-center gap-x-2.5 gap-y-2 sm:gap-x-4">
                    <p aria-live="polite" className="mr-auto text-small max-sm:w-full">
                        {has ? <><b className="font-semibold">{t(draft.changes === 1 ? 'design/draft_one' : 'design/draft_many', { count: draft.changes })}</b> <span className="text-muted">{t('design/not_live')}</span></> : t('design/is_live')}
                    </p>
                    {has && (sure
                        ? (
                            <span className="flex items-center gap-2 text-small">
                                {t('design/drop_sure')}
                                <button type="button" disabled={waits} onClick={() => send('drop')} className={`${small} border-bad text-bad`}>{t('design/drop_yes')}</button>
                                <button type="button" onClick={() => setSure(false)} className={small}>{t('design/drop_no')}</button>
                            </span>
                        )
                        : (
                            <>
                                <button type="button" disabled={waits} onClick={() => setSure(true)} className="min-h-11 text-small text-bad underline-offset-4 hover:underline disabled:opacity-60">{t('design/drop')}</button>
                                <button type="button" disabled={waits} onClick={() => send('undo')} className={small}><ArrowCounterClockwiseIcon size={18} aria-hidden />{t('design/undo')}</button>
                                <Button type="button" busy={sending === 'live'} disabled={waits} onClick={() => send('live')} className="min-h-11! py-1.5!">{t('design/put_live')}</Button>
                            </>
                        ))}
                </div>
                {errors.step && step.problem === null && <p role="alert" className="mt-2 text-small text-bad">{errors.step}</p>}
            </div>

            {claims.length > 0 && <p className="mt-4 rounded-box bg-warn-soft px-3.5 py-3 text-small"><b className="block font-semibold text-warn">{t('claims/found', { words: claims.join(', ') })}</b>{t('design/claims')}</p>}

            {/* On a phone the shop is a third place beside the two ways. On a computer it always stands there. */}
            <div role="group" aria-label={t('design/chat/way')} className={`mt-4 flex gap-2 ${chat ? '' : 'lg:hidden'}`}>
                {chat && <Choice name="way" on={place === 'chat'} onChoose={() => go('chat')}>{t('design/chat/tab')}</Choice>}
                <Choice name="way" on={place === 'hand'} onChoose={() => go('hand')}>{t(chat ? 'design/chat/by_hand' : 'design/change')}</Choice>
                <span className="contents lg:hidden"><Choice name="way" on={place === 'shop'} onChoose={() => setSide('shop')}>{t('look_see')}</Choice></span>
            </div>

            <div className="mt-4 lg:grid lg:grid-cols-[minmax(20rem,25rem)_minmax(0,1fr)] lg:gap-8">
                <div className={side === 'tools' ? '' : 'max-lg:hidden'}>
                    {chat && way === 'chat' && <Chat talk={chat} seen={draft.seen} waits={waits} onSent={() => { setOld(null); setAt({ page: '', spot: '' }); }} />}
                    {way === 'hand' && <ByHand {...{ looks, design, categories, goods, step }} />}
                    {way === 'hand' && versions.length > 0 && (
                        <Part title={t('design/part/history')} now={when(versions[0]?.at ?? '', locale)}>
                            <ol className="border-t border-line">
                                {versions.map((one, n) => (
                                    <li key={one.id} className="flex min-h-14 flex-wrap items-center gap-x-3 gap-y-1 border-b border-line py-2">
                                        <span className="min-w-0 flex-1 text-small"><b className="block font-semibold">{when(one.at, locale)}</b><span className="text-muted">{one.by ?? t('design/before_all')}</span></span>
                                        {n === 0
                                            ? <span className="text-small text-good">{t('look_now_on')}</span>
                                            : (
                                                <>
                                                    <button type="button" aria-label={`${t('look_see')}: ${when(one.at, locale)}`} onClick={() => { setOld(one); setSide('shop'); }} className={small}>{t('look_see')}</button>
                                                    <button type="button" disabled={waits} aria-label={`${t('design/bring_back')}: ${when(one.at, locale)}`} onClick={() => send('back', { version: one.id })} className={small}>{t('design/bring_back')}</button>
                                                </>
                                            )}
                                    </li>
                                ))}
                            </ol>
                        </Part>
                    )}
                </div>

                <section aria-label={t('design/shop')} className={`min-w-0 lg:sticky lg:top-20 lg:block lg:h-[calc(100dvh-6.5rem)] ${chat ? 'lg:-mt-15' : ''} ${side === 'shop' ? '' : 'hidden'}`}>
                    <div className="flex h-[calc(100dvh-17rem)] min-h-[26rem] flex-col gap-3 lg:h-full">
                        <div className="flex flex-wrap items-center gap-2">
                            {old
                                ? (
                                    <>
                                        <p className="mr-auto text-small font-semibold">{when(old.at, locale)}</p>
                                        <button type="button" disabled={waits} onClick={() => send('back', { version: old.id })} className={small}>{t('design/bring_back')}</button>
                                        <button type="button" onClick={() => setOld(null)} className={small}>{t('close')}</button>
                                    </>
                                )
                                : design.pages.length > 0 && (
                                    <select aria-label={t('design/which_page')} value={page} onChange={(event) => setAt({ page: event.target.value, spot: '' })} className="min-h-11 max-w-56 rounded-box border border-line bg-surface px-3 text-small">
                                        <option value="">{t('look_texts')}</option>
                                        {design.pages.map((one) => <option key={one.address} value={one.address}>{one.title}</option>)}
                                    </select>
                                )}
                            <div role="group" aria-label={t('design/width')} className="ml-auto hidden gap-2 lg:flex">
                                <Choice name="width" on={!wide} onChoose={() => setWide(false)}>{t('design/phone')}</Choice>
                                <Choice name="width" on={wide} onChoose={() => setWide(true)}>{t('design/computer')}</Choice>
                            </div>
                        </div>
                        <div className="min-h-0 flex-1"><Shown src={src} wide={wide} title={t('design/shop')} /></div>
                    </div>
                </section>
            </div>

            <section className="mt-9">
                <h2 className="text-h3 font-semibold">{t('look_addresses')}</h2>
                <ul className="mt-2 border-t border-ink">
                    {addresses.map((address) => (
                        <li key={address.host} className="flex min-h-15 flex-wrap items-center gap-x-4 gap-y-1 border-b border-line py-2.5">
                            <a href={address.url} target="_blank" rel="noreferrer" className="flex min-h-11 min-w-0 flex-[1_1_15rem] items-center font-semibold wrap-anywhere underline-offset-4 hover:underline">{address.host}</a>
                            <Badge tone={tones[address.state]}>{t(`address_state/${address.state}`)}</Badge>
                            {owner && <Link href={`${base}/address`} aria-label={`${t('address_see')}: ${address.host}`} className={small}>{t('address_see')}</Link>}
                        </li>
                    ))}
                </ul>
                {owner && !addresses.some((address) => address.own) && <Link href={`${base}/address`} className="inline-flex min-h-12 items-center font-semibold underline underline-offset-4">{t('address_add_own')}</Link>}
            </section>
        </Shell>
    );
}
