import { usePage } from '@inertiajs/react';
import { useEffect } from 'react';

export type Role = 'owner' | 'manager' | 'order_staff' | 'packer' | 'accounts' | 'support';

type Texts = { [key: string]: string | string[] | Texts };

export type Shared = {
    locale: 'bn' | 'en';
    texts: Texts;
    note: string | null;
    person: { name: string | null; phone: string; losing: string | null } | null;
    shop: { name: string; slug: string; address: string; url: string; status: string; menus_off: string[] } | null;
    seat: { name: string | null; role: Role; may: string[]; news: boolean; chats: number; bookings: number | null; calls: number | null; posts: boolean; ads: boolean } | null;
    /** One of us looks into the shop. Nothing can be changed. */
    looks_until: string | null;
    /** All shops of the person, the open one among them. */
    shops: { name: string; slug: string; status: string }[];
    plan: { state: 'near' | 'ending' | 'over' | 'stopped'; plan: string; used: number | null; most: number | null; until: string | null; stops: string | null; shops: number } | null;
};

export const useShared = () => usePage().props as unknown as Shared;

/** Words to look for, sent beside the address and not in it. */
export const saying = (words: string) => ({ 'X-Words': encodeURIComponent(words) });

/** What was looked for, as it may stand in an address. */
export const useAsked = () => new URLSearchParams(usePage().url.split('?')[1] ?? '').get('q') ?? '';

/** Finds a text by its path, such as `role.owner`, and fills in `:name` parts. */
export function useText() {
    const { texts } = useShared();

    return (path: string, fill: Record<string, string | number> = {}): string => {
        // Change-log keys contain a dot themselves ("staff.invited").
        const [group, ...rest] = path.split('/');
        let found: unknown = texts[group ?? ''];
        for (const part of rest) {
            found = (found as Record<string, unknown> | undefined)?.[part];
        }

        return typeof found === 'string'
            ? Object.entries(fill).reduce((text, [key, value]) => text.replaceAll(`:${key}`, String(value)), found)
            : path;
    };
}

/** Why a question from an open form got no answer, in words. Nothing that was typed is lost by it. */
export function useRefused() {
    const t = useText();

    return ({ status }: { status: number }): string => t(status === 429 ? 'problem/429/1' : status === 401 || status === 419 ? 'page_expired' : 'problem/500/1');
}

/** Once the page shows the errors: the first wrong field, so nobody has to look for it. */
export function useFirstError(errors: object) {
    useEffect(() => {
        if (Object.keys(errors).length > 0) document.querySelector<HTMLElement>('[aria-invalid=true]')?.focus();
    }, [errors]);
}

const months = ['জানুয়ারি', 'ফেব্রুয়ারি', 'মার্চ', 'এপ্রিল', 'মে', 'জুন', 'জুলাই', 'আগস্ট', 'সেপ্টেম্বর', 'অক্টোবর', 'নভেম্বর', 'ডিসেম্বর'];

/** A month written as 2026-12, the way people say it. */
export function monthName(text: string, locale: 'bn' | 'en'): string {
    const [year, month] = text.split('-').map(Number);
    const name = locale === 'bn' ? months[(month ?? 1) - 1] : new Intl.DateTimeFormat('en-US', { month: 'long', timeZone: 'UTC' }).format(new Date(Date.UTC(2000, (month ?? 1) - 1, 1)));

    return `${name} ${year}`;
}

/** A day written as 2026-12-31, the way people say it. */
export function day(text: string, locale: 'bn' | 'en'): string {
    const [year, month, date] = text.split('-').map(Number);
    const name = locale === 'bn' ? months[(month ?? 1) - 1] : new Intl.DateTimeFormat('en-US', { month: 'long', timeZone: 'UTC' }).format(new Date(Date.UTC(2000, (month ?? 1) - 1, 1)));

    return `${date} ${name}${year === new Date().getFullYear() ? '' : ` ${year}`}`;
}

/** Dhaka time, 12-hour clock, Latin digits in both languages. */
export function when(iso: string, locale: 'bn' | 'en'): string {
    const date = new Date(iso);
    const parts = new Intl.DateTimeFormat('en-US', {
        timeZone: 'Asia/Dhaka', day: 'numeric', month: 'numeric', hour: 'numeric', minute: '2-digit', hour12: true,
    }).formatToParts(date);
    const get = (type: string) => parts.find((part) => part.type === type)?.value ?? '';
    const month = Number(get('month')) - 1;
    const name = locale === 'bn'
        ? months[month]
        : new Intl.DateTimeFormat('en-US', { month: 'long', timeZone: 'Asia/Dhaka' }).format(date);

    return `${get('day')} ${name}, ${get('hour')}:${get('minute')} ${get('dayPeriod')}`;
}

/** "19:30" as people say it: 7:30 PM. */
export function clock(time: string): string {
    const [hour = 0, minute = ''] = [Number(time.slice(0, 2)), time.slice(3, 5)];

    return `${hour % 12 || 12}:${minute} ${hour < 12 ? 'AM' : 'PM'}`;
}

/** In a list: the hour for today, the day for everything before. */
export function shortly(iso: string, locale: 'bn' | 'en'): string {
    const [day = '', hour = ''] = when(iso, locale).split(', ');

    return day === when(new Date().toISOString(), locale).split(', ')[0] ? hour : day;
}
