import { type Area, lay, type Shape, SHAPES } from './poster';

/**
 * A short film without sound out of the photos of a product. It is made in the browser of the seller,
 * picture after picture, so a slow phone takes longer but makes the same film.
 */
export const MOST_PHOTOS = 5;
const RATE = 30;
const FADE = 0.45;
const CLOSER = 0.07;

/** Two seconds for a photo, but nobody reads name and price in less than six. */
export const long = (photos: number) => Math.min(10, Math.max(6, photos * 2));

const quality = async () => new (await import('mediabunny')).Quality('high');

export async function canFilm(shape: Shape): Promise<boolean> {
    try {
        const { canEncodeVideo } = await import('mediabunny');

        return await canEncodeVideo('avc', { ...SHAPES[shape], frameRate: RATE, quality: await quality() });
    } catch {
        return false;
    }
}

/** What is seen at this second. Every second photo goes the other way, so it does not look like a machine. */
function draw(pen: CanvasRenderingContext2D, base: HTMLCanvasElement, area: Area, photos: ImageBitmap[], at: number): void {
    const each = long(photos.length) / photos.length;
    const now = Math.min(photos.length - 1, Math.floor(at / each));
    const zoom = (which: number) => {
        const part = Math.max(0, at - which * each) / each;

        return 1 + CLOSER * (which % 2 === 0 ? part : 1 - part);
    };
    const [photo, next] = [photos[now], photos[now + 1]];
    const comes = next ? Math.max(0, (at - (now + 1) * each + FADE) / FADE) : 0;
    pen.drawImage(base, 0, 0);
    // A photo up to the edges is covered by the next one. In a frame the two can have another shape, so the first has to go.
    if (photo) lay(pen, area, photo, photo, zoom(now), area.way === 'fill' ? 1 : 1 - comes);
    if (next && comes > 0) lay(pen, area, next, next, zoom(now + 1), comes);
}

/** @returns null when it was stopped */
export async function film(base: HTMLCanvasElement, area: Area, photos: ImageBitmap[], stop: AbortSignal, onPart: (part: number) => void): Promise<File | null> {
    const { BufferTarget, CanvasSource, Mp4OutputFormat, Output } = await import('mediabunny');
    const canvas = Object.assign(document.createElement('canvas'), { width: base.width, height: base.height });
    const pen = canvas.getContext('2d', { alpha: false });
    if (!pen) throw new Error('no canvas');
    const target = new BufferTarget();
    const output = new Output({ format: new Mp4OutputFormat(), target });
    const source = new CanvasSource(canvas, { codec: 'avc', quality: await quality() });
    output.addVideoTrack(source, { frameRate: RATE });
    try {
        await output.start();
        const frames = long(photos.length) * RATE;
        for (let frame = 0; frame < frames; frame++) {
            if (stop.aborted) {
                await output.cancel();

                return null;
            }
            draw(pen, base, area, photos, frame / RATE);
            await source.add(frame / RATE, 1 / RATE);
            if (frame % 10 === 0) {
                onPart(frame / frames);
                // So that the page can still be used meanwhile.
                await new Promise((go) => setTimeout(go));
            }
        }
        await output.finalize();
    } catch (fault) {
        if (output.state !== 'canceled' && output.state !== 'finalized') await output.cancel().catch(() => undefined);
        throw fault;
    }

    return target.buffer && !stop.aborted ? new File([target.buffer], 'ad.mp4', { type: 'video/mp4' }) : null;
}
