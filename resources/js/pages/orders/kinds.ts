import type { Claim } from '../payments/claims';
import type { Try } from '../payments/tries';
export type State = 'new' | 'confirmed' | 'packed' | 'sent' | 'delivered' | 'returned' | 'cancelled';

export type Mark = 'no_answer' | 'busy' | 'hold' | 'coming_back' | 'missing' | 'part';

export type Row = {
    id: number; number: number; name: string; address: string; state: State; at: string; amount: number;
    mark: Mark | null; paid?: boolean; twins?: number; returned?: number;
};

export type Said = { took: number; returned: number; last: string | null; weak: boolean };

export type Line = { id: number; name: string; label: string; quantity: number; photo: string | null; price?: number; back?: number; free?: number | null };

/** Everything after "steps" is missing for somebody who only packs. */
export type Order = {
    id: number; number: number; state: State; version: number; name: string; phone: string; phone2: string | null; mark: Mark | null; address: string; area: 'dhaka' | 'outside'; note: string | null; at: string; collect: number; steps: State[]; lines: Line[];
    source?: string; woo?: { shown: string; there: string; paid: boolean; url: string; ended: boolean } | null; subtotal?: number; discount?: number; coupon?: string | null; lowered?: number; delivery?: number; total?: number; paid?: number; untaken?: number; part?: { may: boolean; told: boolean; pieces: number; waits: boolean; opens: boolean; asked: number; over: number } | null; may_bin?: boolean; open?: boolean; may_pay?: boolean;
    tries?: Try[]; claims?: Claim[];
    payments?: { id: number; amount: number; how: string; reference: string | null; by: string | null; at: string }[];
    events?: { id: number; kind: string; by: string | null; note: string | null; at: string }[];
    twins?: { id: number; number: number }[]; track?: string; campaign?: string | null; chat?: number | null; ask?: number; ask_text?: string | null; customer_id?: number; around?: { id: number; number: number; name: string; state: State; at: string; total: number; why: 'phone' | 'address' }[]; around_more?: string | null; marks?: Mark[]; tags?: string[]; later?: { day: string; note: string | null; by: string | null } | null; history?: Said | null;
};

export type Good = { id: number; name: string; label: string; photo: string | null; price: number; free: number | null };

export const tones = { new: 'warn', confirmed: 'warn', packed: 'warn', sent: 'quiet', delivered: 'good', returned: 'bad', cancelled: 'quiet' } as const;
