/**
 * Draws an ad picture. Here and not on the server, because only a browser puts Bangla letters
 * together the right way. The photo is never changed: it is made smaller, and "fill" cuts its edges.
 */
export type Shape = 'square' | 'tall' | 'story';
export type Size = { width: number; height: number };
export type Facts = { name: string; price: string; was: string | null };
export type Sign = { name: string; colour: string; logo: CanvasImageSource | null; logoSize: { width: number; height: number } };
export type Plan = { shape: Shape; fill: boolean; ground: 'light' | 'colour'; line: string };
/** A drawn place behind the photo. The photo is laid on it like a print, so nobody takes the two for one. */
export type Scene = { picture: CanvasImageSource; size: Size } | null;

export const SHAPES: Record<Shape, { width: number; height: number }> = { square: { width: 1080, height: 1080 }, tall: { width: 1080, height: 1350 }, story: { width: 1080, height: 1920 } };

/** In a story the phone puts its own things over the top and the bottom. Words stay out of there. */
const COVERED = { top: 250, bottom: 340 };
const PAD = 64;
const INK = '#15201b';
const MUTED = '#57635c';
const PAPER = '#fdfefd';
const font = (size: number, weight: number) => `${weight} ${size}px "Anek Bangla Variable"`;
const LINE = 1.24;

type Block = { rows: string[]; size: number; weight: number; colour: string };

const letters = new Intl.Segmenter('bn', { granularity: 'grapheme' });

/** Into rows of so much width. A word that is too long alone is cut between letters, never inside one. */
function rows(pen: CanvasRenderingContext2D, text: string, width: number): string[] {
    const fits = (part: string) => pen.measureText(part).width <= width;
    const made: string[] = [];
    let row = '';
    for (const word of text.split(/\s+/).filter(Boolean)) {
        const longer = row ? `${row} ${word}` : word;
        if (fits(longer)) { row = longer; continue; }
        if (row) made.push(row);
        row = '';
        for (const { segment } of letters.segment(word)) {
            if (row && !fits(row + segment)) { made.push(row); row = segment; } else row += segment;
        }
    }
    if (row) made.push(row);

    return made;
}

/** The largest letters with which it fits. Nothing is ever left out: in the worst case it takes more rows. */
function block(pen: CanvasRenderingContext2D, text: string, width: number, sizes: [number, number][], weight: number, colour: string): Block {
    let last: string[] = [];
    let size = 0;
    for (const [tried, most] of sizes) {
        size = tried;
        pen.font = font(size, weight);
        last = rows(pen, text, width);
        if (last.length <= most) break;
    }

    return { rows: last, size, weight, colour };
}

const high = (one: Block) => one.rows.length * one.size * LINE;

function write(pen: CanvasRenderingContext2D, one: Block, left: number, top: number): number {
    pen.font = font(one.size, one.weight);
    pen.fillStyle = one.colour;
    one.rows.forEach((row, i) => pen.fillText(row, left, top + (i * LINE + 0.92) * one.size));

    return top + high(one);
}

/** Where the photo stands: up to the edges, in whole, or as a print on a drawn place. */
export type Area = Size & { x: number; y: number; way: 'fill' | 'whole' | 'print' };

/** @param zoom 1 or a little more, for a film. Only the cut gets smaller, the photo keeps its shape. */
export function lay(pen: CanvasRenderingContext2D, area: Area, photo: CanvasImageSource, from: Size, zoom = 1, alpha = 1): void {
    const scale = (area.way === 'fill' ? Math.max : Math.min)(area.width / from.width, area.height / from.height);
    const [width, height] = area.way === 'fill' ? [area.width, area.height] : [from.width * scale, from.height * scale];
    const [left, top] = [area.x + (area.width - width) / 2, area.y + (area.height - height) / 2];
    const [cutWidth, cutHeight] = [width / scale / zoom, height / scale / zoom];
    pen.save();
    pen.globalAlpha = alpha;
    if (area.way === 'print') {
        pen.save();
        pen.shadowColor = 'rgb(21 32 27 / 0.28)';
        pen.shadowBlur = 36;
        pen.shadowOffsetY = 14;
        pen.fillStyle = PAPER;
        pen.beginPath();
        pen.roundRect(left - 14, top - 14, width + 28, height + 28, 26);
        pen.fill();
        pen.restore();
    }
    if (area.way !== 'fill') {
        pen.beginPath();
        pen.roundRect(left, top, width, height, area.way === 'print' ? 14 : 20);
        pen.clip();
    }
    pen.drawImage(photo, (from.width - cutWidth) / 2, (from.height - cutHeight) / 2, cutWidth, cutHeight, left, top, width, height);
    pen.restore();
}

export async function ready(text: string): Promise<void> {
    await Promise.all([500, 700].map((weight) => document.fonts.load(font(60, weight), text)));
}

export function drawPoster(canvas: HTMLCanvasElement, plan: Plan, facts: Facts, sign: Sign, photo: CanvasImageSource | null, size: Size, scene: Scene = null): Area | null {
    const pen = canvas.getContext('2d');
    if (!pen) return null;
    const { width, height } = SHAPES[plan.shape];
    [canvas.width, canvas.height] = [width, height];
    const story = plan.shape === 'story';
    const dark = plan.ground === 'colour' && !scene;
    const [ground, ink, soft, strong] = dark ? [sign.colour, PAPER, PAPER, PAPER] : [PAPER, INK, MUTED, sign.colour];
    const room = width - PAD * 2;

    const name = block(pen, facts.name, room, [[68, 1], [60, 2], [52, 2], [46, 3], [40, 3], [34, 4]], 700, ink);
    const line = plan.line ? block(pen, plan.line, room, [[42, 1], [38, 2], [34, 3]], 500, soft) : null;
    // The price stays in one row, with the shop beside it or, when there is no room, under it.
    pen.font = font(84, 700);
    const price = { text: facts.price, width: pen.measureText(facts.price).width };
    pen.font = font(44, 500);
    const was = facts.was ? pen.measureText(facts.was).width : 0;
    const taken = price.width + (was ? was + 28 : 0);
    const logo = !dark && sign.logo ? fitted(sign.logoSize, { width: 300, height: 84 }) : null;
    const mark = block(pen, sign.name, room, [[36, 1], [32, 2]], 700, ink);
    pen.font = font(mark.size, mark.weight);
    const markWidth = logo?.width ?? Math.max(...mark.rows.map((row) => pen.measureText(row).width));
    const beside = markWidth <= room - taken - 48;
    const markHeight = logo?.height ?? high(mark);

    const textHeight = high(name) + (line ? 8 + high(line) : 0) + 20 + 84 * LINE + (beside ? 0 : 16 + markHeight);
    const band = textHeight + 48 + (story ? COVERED.bottom : 52);
    const top = height - band;

    pen.fillStyle = ground;
    pen.fillRect(0, 0, width, height);
    const all: Area = { x: 0, y: 0, width, height: top, way: 'fill' };
    const edge = story ? COVERED.top : scene ? 84 : PAD;
    const area: Area = scene
        ? { x: 110, y: edge, width: width - 220, height: top - edge - 84, way: 'print' }
        : plan.fill ? all : { x: PAD, y: edge, width: room, height: top - edge, way: 'whole' };
    if (scene) lay(pen, all, scene.picture, scene.size);
    if (photo) lay(pen, area, photo, size);

    let y = write(pen, name, PAD, top + 48);
    if (line) y = write(pen, line, PAD, y + 8);
    y += 20;
    const base = y + 84 * 0.95;
    pen.font = font(84, 700);
    pen.fillStyle = strong;
    pen.fillText(price.text, PAD, base);
    if (facts.was) {
        pen.font = font(44, 500);
        pen.fillStyle = pen.strokeStyle = soft;
        const left = PAD + price.width + 28;
        pen.fillText(facts.was, left, base);
        pen.lineWidth = 4;
        pen.beginPath();
        pen.moveTo(left - 4, base - 14);
        pen.lineTo(left + was + 4, base - 14);
        pen.stroke();
    }
    const markTop = beside ? base + 10 - markHeight : y + 84 * LINE + 16;
    const markLeft = beside ? width - PAD - markWidth : PAD;
    if (logo && sign.logo) pen.drawImage(sign.logo, markLeft, markTop, logo.width, logo.height);
    else write(pen, mark, markLeft, markTop);

    return area;
}

function fitted(from: Size, room: Size): Size {
    const scale = Math.min(room.width / from.width, room.height / from.height);

    return { width: from.width * scale, height: from.height * scale };
}

export const toFile = (canvas: HTMLCanvasElement): Promise<File | null> => new Promise((done) => canvas.toBlob((blob) => done(blob && new File([blob], 'ad.jpg', { type: 'image/jpeg' })), 'image/jpeg', 0.93));

/** A picture of our own address, opened and ready to be drawn. Null if it cannot be opened. */
export async function opened(url: string): Promise<ImageBitmap | null> {
    try {
        const answer = await fetch(url);

        return answer.ok ? await createImageBitmap(await answer.blob()) : null;
    } catch {
        return null;
    }
}
