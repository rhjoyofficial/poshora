import { router, useForm } from '@inertiajs/react';
import { useRef, useState } from 'react';
import { type Kept, PhotoPick } from '@/design/photo';
import { Ask } from '@/kit/ask';
import { Area, Button, buttonClass, Field, SwitchLine } from '@/kit/parts';
import { useFirstError, useShared, useText } from '@/kit/shared';
import { Editor, Note } from '@/kit/shell';

type Post = { id: number; title: string; text: string; day: string; live: boolean; photo: string | null; seen: string };

export default function EditPost({ post, today, claims }: { post: Post | null; today: string; claims: string[] }) {
    const { shop } = useShared();
    const t = useText();
    const list = `/s/${shop?.slug}/news`;
    const here = post ? `${list}/${post.id}` : list;
    const drop = useRef<HTMLDialogElement>(null);
    const [busy, setBusy] = useState(false);
    const [kept, setKept] = useState<Kept | null>(null);
    const form = useForm<{ title: string; text: string; day: string; live: boolean; file: File | null; picture: number | null; no_photo: boolean; seen: string }>({
        title: post?.title ?? '', text: post?.text ?? '', day: post?.day ?? today, live: post?.live ?? true, file: null, picture: null, no_photo: false, seen: post?.seen ?? '',
    });
    useFirstError(form.errors);
    const { data, setData } = form;
    const errors = form.errors as Record<string, string | undefined>;
    const photo = (next: { file?: File; picture?: Kept }) => {
        setKept(next.picture ?? null);
        setData({ ...data, file: next.file ?? null, picture: next.picture?.id ?? null, no_photo: !next.file && !next.picture });
    };
    const save = () => {
        // A tick goes as 1 or 0, because a photo can only be sent together with plain texts.
        form.transform((all) => ({ ...all, live: all.live ? 1 : 0, no_photo: all.no_photo ? 1 : 0 }));
        form.post(here, { preserveScroll: true, forceFormData: true, onSuccess: (page) => {
            setKept(null);
            // The page stays, so the next save has to know of this one, and must not send the photo again.
            const now = page.props.post as Post | null;
            setData((all) => ({ ...all, seen: now?.seen ?? '', file: null, picture: null, no_photo: false }));
        } });
    };

    return (
        <>
            <Editor
                title={t(post ? 'news/edit' : 'news/add')} back={list} problem={errors.seen ?? (Object.keys(errors).length > 0 ? t('fix_first') : undefined)} {...(errors.seen ? { reload: here } : {})} onSave={save}
                actions={(
                    <>
                        {post && <a href={`/s/${shop?.slug}/preview?news=${post.id}`} target="_blank" rel="noreferrer" className={buttonClass('plain')}>{t('news/see')}</a>}
                        <Button busy={form.processing} className="flex-1 lg:flex-none">{t('save')}</Button>
                    </>
                )}
            >
                <Note />
                {claims.length > 0 && <p className="rounded-box bg-warn-soft px-3.5 py-3 text-small"><b className="block font-semibold text-warn">{t('claims/found', { words: claims.join(', ') })}</b>{t('news/claims')}</p>}
                <Field label={t('news/headline')} error={errors.title} maxLength={120} value={data.title} onChange={(event) => setData('title', event.target.value)} />
                <div>
                    <p className="mb-1.5 text-small font-semibold">{t('photo')}</p>
                    <PhotoPick now={kept?.url ?? (data.no_photo ? null : post?.photo ?? null)} file={data.file} onFile={(file) => photo({ file })} onPicture={(picture) => photo({ picture })} onDrop={() => photo({})} />
                    {errors.file && <p role="alert" className="mt-1.5 text-small text-bad">{errors.file}</p>}
                </div>
                <Area label={t('news/text')} hint={t('news/text_hint')} error={errors.text} className="min-h-48" maxLength={20000} value={data.text} onChange={(event) => setData('text', event.target.value)} />
                <Field type="date" label={t('news/day')} hint={t('news/day_hint')} error={errors.day} value={data.day} onChange={(event) => setData('day', event.target.value)} />
                <SwitchLine title={t('news/live')} on={data.live} onChange={(on) => setData('live', on)} />
                {post && <button type="button" onClick={() => drop.current?.showModal()} className="min-h-11 justify-self-start text-bad underline-offset-4 hover:underline">{t('news/drop')}</button>}
            </Editor>
            {/* Its own form, so it cannot stand inside the one above. */}
            {post && (
                <Ask box={drop} title={t('news/drop_sure')} go={t('news/drop')} danger busy={busy} onGo={() => router.delete(here, { onStart: () => setBusy(true), onFinish: () => setBusy(false) })}>
                    <p className="text-muted">{t('news/drop_hint')}</p>
                </Ask>
            )}
        </>
    );
}
