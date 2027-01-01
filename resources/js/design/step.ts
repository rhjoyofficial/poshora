import { router } from '@inertiajs/react';
import { useState } from 'react';
import { useShared } from '@/kit/shared';

export type Goods = { which: 'newest' | 'category' | 'chosen'; category: number | null; products: number[]; many: number };
export type Kind = 'main' | 'goods' | 'text' | 'picture' | 'notice' | 'tool' | 'list' | 'form' | 'posts';
export type Line = { name: string; text: string; price: number | null };
export type Group = { name: string; lines: Line[] };
export type Section = { id: string; kind: Kind; title?: string; text?: string; photo?: string; goods?: Goods; groups?: Group[]; ask?: string[] };
export type OwnPage = { address: string; title: string; text: string; foot: boolean };
export type Design = {
    look: string; colour: string | null; colour_used: string | null; headline: string; intro: string; photo: string | null;
    sections: Section[]; pages: OwnPage[];
};
export type Named = { id: number; name: string };

type More = { file?: File | null; picture?: number | null; spot?: string; page?: string | null; done?: () => void };
export type Step = {
    /** The place on this page that is being saved now. */
    busy: string | null;
    /** Why a change was not taken, and at which place. */
    problem: { at: string; text: string } | null;
    take: (at: string, step: Record<string, unknown>, more?: More) => void;
};

/** One change of the design. It goes into the draft, on top of the draft that is on the screen. */
export function useStep(seen: number, show: (spot: string, page: string | null) => void): Step {
    const { shop } = useShared();
    const [busy, setBusy] = useState<string | null>(null);
    const [problem, setProblem] = useState<Step['problem']>(null);

    const take: Step['take'] = (at, step, { file, picture, spot = '', page = null, done } = {}) => {
        router.post(`/s/${shop?.slug}/look/step`, { seen, step: JSON.stringify(step), ...(file ? { file } : picture ? { picture } : {}) }, {
            preserveScroll: true, preserveState: true, forceFormData: true,
            onStart: () => { setBusy(at); setProblem(null); },
            onFinish: () => setBusy(null),
            onError: (errors) => setProblem({ at, text: Object.values(errors)[0] ?? '' }),
            onSuccess: () => { show(spot, page); done?.(); },
        });
    };

    return { busy, problem, take };
}
