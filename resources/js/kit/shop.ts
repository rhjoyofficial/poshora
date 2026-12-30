/** Whole poisha to the way people write taka here: 1,78,559 or 1,850.50. */
export function taka(poisha: number): string {
    return new Intl.NumberFormat('en-IN', { minimumFractionDigits: poisha % 100 === 0 ? 0 : 2, maximumFractionDigits: 2 }).format(poisha / 100);
}

export const count = (pieces: number) => new Intl.NumberFormat('en-IN').format(pieces);

/** A product with its size, in one line. */
export const full = (good: { name: string; label: string }) => [good.name, good.label].filter(Boolean).join(', ');

/** What a person is typing, to poisha. Null while it is not a clear amount; the server decides in the end. */
export function poisha(typed: string): number | null {
    const text = latin(typed).replace(/[\s৳]/g, '').replace(/^\d{1,3}(?:,\d{2,3})*,\d{3}(?=\.|$)/, (whole) => whole.replaceAll(',', ''));

    return /^\d{1,9}(\.\d{1,2})?$/.test(text) ? Math.round(Number(text) * 100) : null;
}

export const latin = (text: string) => text.replace(/[০-৯]/g, (digit) => String('০১২৩৪৫৬৭৮৯'.indexOf(digit)));

const LONGEST = 1600;
/** Eight of these still fit into what the server takes at once. */
const HEAVIEST = 4 * 1024 * 1024;

/**
 * Makes a photo small on the phone, before it is sent. A 5 MB photo becomes
 * about 300 KB, which matters on a slow line. Also turns it the right way up.
 * If this phone cannot open it, the server may try, unless it is too heavy: then null.
 */
export async function shrink(file: File): Promise<File | null> {
    const untouched = file.size <= HEAVIEST ? file : null;
    try {
        const picture = await createImageBitmap(file);
        const scale = Math.min(1, LONGEST / Math.max(picture.width, picture.height));
        const canvas = document.createElement('canvas');
        canvas.width = Math.max(1, Math.round(picture.width * scale));
        canvas.height = Math.max(1, Math.round(picture.height * scale));
        const pen = canvas.getContext('2d');
        if (!pen) return untouched;
        pen.fillStyle = '#fff';
        pen.fillRect(0, 0, canvas.width, canvas.height);
        pen.drawImage(picture, 0, 0, canvas.width, canvas.height);
        picture.close();
        const blob = await new Promise<Blob | null>((done) => canvas.toBlob(done, 'image/jpeg', 0.85));

        return blob ? new File([blob], 'photo.jpg', { type: 'image/jpeg' }) : untouched;
    } catch {
        return untouched;
    }
}

/** Kilograms as people write them, to whole grams. Zero while it is not clear; the server says what is wrong. */
export const grams = (typed: string) => {
    const text = latin(typed).trim().replace(',', '.');

    return /^\d{1,2}(\.\d{1,3})?$/.test(text) ? Math.round(Number(text) * 1000) : 0;
};
export const kilos = (weight: number) => String(weight / 1000);
