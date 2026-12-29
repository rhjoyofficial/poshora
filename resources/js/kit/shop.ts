/** Whole poisha to the way people write taka here: 1,78,559 or 1,850.50. */
export function taka(poisha: number): string {
    return new Intl.NumberFormat('en-IN', { minimumFractionDigits: poisha % 100 === 0 ? 0 : 2, maximumFractionDigits: 2 }).format(poisha / 100);
}

export const count = (pieces: number) => new Intl.NumberFormat('en-IN').format(pieces);

/** What a person is typing, to poisha. Null while it is not a clear amount; the server decides in the end. */
export function poisha(typed: string): number | null {
    const text = latin(typed).replace(/[,\s৳]/g, '');

    return /^\d{1,9}(\.\d{1,2})?$/.test(text) ? Math.round(Number(text) * 100) : null;
}

export const latin = (text: string) => text.replace(/[০-৯]/g, (digit) => String('০১২৩৪৫৬৭৮৯'.indexOf(digit)));

const LONGEST = 1600;

/**
 * Makes a photo small on the phone, before it is sent. A 5 MB photo becomes
 * about 300 KB, which matters on a slow line. Also turns it the right way up.
 */
export async function shrink(file: File): Promise<File> {
    try {
        const picture = await createImageBitmap(file);
        const scale = Math.min(1, LONGEST / Math.max(picture.width, picture.height));
        const canvas = document.createElement('canvas');
        canvas.width = Math.max(1, Math.round(picture.width * scale));
        canvas.height = Math.max(1, Math.round(picture.height * scale));
        const pen = canvas.getContext('2d');
        if (!pen) return file;
        pen.fillStyle = '#fff';
        pen.fillRect(0, 0, canvas.width, canvas.height);
        pen.drawImage(picture, 0, 0, canvas.width, canvas.height);
        picture.close();
        const blob = await new Promise<Blob | null>((done) => canvas.toBlob(done, 'image/jpeg', 0.85));

        return blob ? new File([blob], 'photo.jpg', { type: 'image/jpeg' }) : file;
    } catch {
        // The server looks at it again and says what is wrong.
        return file;
    }
}
