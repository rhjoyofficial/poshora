import { Head, router } from '@inertiajs/react';
import { Button } from '@/kit/parts';
import { taka } from '@/kit/shop';

const ends: Record<string, string> = { paid: 'Pay', broke: 'Not enough money', late: 'Pay, but the answer gets lost', lost: 'Do not pay, and the answer gets lost', leave: 'Go back without paying' };

/** Local work only: stands in for the page of the payment company. No money moves. */
export default function Practice({ id, amount, ends: shown }: { id: string; amount: number; ends: string[] }) {
    return (
        <main className="mx-auto grid max-w-md gap-3 px-4 py-10">
            <Head title="Practice page" />
            <h1 className="text-h2 font-semibold">Practice page instead of bKash</h1>
            <p className="text-h3 font-semibold tabular-nums">৳ {taka(amount)}</p>
            {shown.map((end) => <Button key={end} type="button" look={end === 'paid' ? 'main' : 'plain'} data-end={end} onClick={() => router.post(`/practice-pay/${id}`, { end })}>{ends[end]}</Button>)}
        </main>
    );
}
