/**
 * First logos out of the name of a shop. They are drawn in the browser, because only a browser
 * puts Bangla letters together the right way. Each one is a plain picture with nothing behind it.
 */
export type Mark = { file: File; url: string; alone: boolean };

/** A shape and where the name goes. Without a shape it is the name itself. */
type Plan = { shape: 'box' | 'round' | 'ring' | 'plate' | null; name: boolean };

const PLANS: Plan[] = [
    { shape: 'box', name: false }, { shape: 'round', name: false }, { shape: 'ring', name: false },
    { shape: null, name: true }, { shape: 'plate', name: true }, { shape: 'box', name: true },
];
/** With the name in it, a longer one would be too small to read at the top of a phone. */
const LONGEST = 22;
const SIDE = 480;
const GAP = 48;
const INK = '#19203f';
const PAPER = '#fdfefd';
const font = (size: number) => `700 ${size}px "Anek Bangla Variable"`;

/** The first letter as people see it: a Bangla letter with its signs is one. */
export function first(name: string): string {
    const clean = name.trim();
    for (const { segment } of new Intl.Segmenter('bn', { granularity: 'grapheme' }).segment(clean)) {
        if (/[\p{L}\p{N}]/u.test(segment)) return segment.toLocaleUpperCase('en');
    }

    return clean.slice(0, 1);
}

function write(pen: CanvasRenderingContext2D, text: string, size: number, left: number, middle: number, colour: string) {
    pen.font = font(size);
    const box = pen.measureText(text);
    pen.fillStyle = colour;
    // By what is really drawn and not by the line, so that signs above and below are counted.
    pen.fillText(text, left + box.actualBoundingBoxLeft, middle + (box.actualBoundingBoxAscent - box.actualBoundingBoxDescent) / 2);

    return box.actualBoundingBoxLeft + box.actualBoundingBoxRight;
}

const wide = (pen: CanvasRenderingContext2D, text: string, size: number) => {
    pen.font = font(size);
    const box = pen.measureText(text);

    return { width: box.actualBoundingBoxLeft + box.actualBoundingBoxRight, height: box.actualBoundingBoxAscent + box.actualBoundingBoxDescent };
};

/** The largest letters that fit into so much room. */
function fitting(pen: CanvasRenderingContext2D, text: string, width: number, height: number): number {
    const at = wide(pen, text, 100);

    return Math.floor(100 * Math.min(width / at.width, height / at.height));
}

async function draw(plan: Plan, name: string, colour: string): Promise<Mark | null> {
    const canvas = document.createElement('canvas');
    const pen = canvas.getContext('2d');
    if (!pen) return null;
    const letter = first(name);
    const beside = plan.name ? wide(pen, name, 240) : { width: 0, height: 0 };
    const alone = plan.name;

    if (plan.shape === null) {
        canvas.width = Math.ceil(beside.width) + 8;
        canvas.height = Math.ceil(beside.height) + 8;
        write(pen, name, 240, 4, canvas.height / 2, colour);
    } else if (plan.shape === 'plate') {
        canvas.width = Math.ceil(beside.width) + 160;
        canvas.height = Math.max(SIDE * 0.8, Math.ceil(beside.height) + 120);
        pen.fillStyle = colour;
        pen.beginPath();
        pen.roundRect(0, 0, canvas.width, canvas.height, 36);
        pen.fill();
        write(pen, name, 240, 80, canvas.height / 2, PAPER);
    } else {
        canvas.width = SIDE + (plan.name ? GAP + Math.ceil(beside.width) + 4 : 0);
        canvas.height = SIDE;
        const line = 30;
        pen.beginPath();
        if (plan.shape === 'box') pen.roundRect(0, 0, SIDE, SIDE, 60);
        else pen.arc(SIDE / 2, SIDE / 2, SIDE / 2 - (plan.shape === 'ring' ? line / 2 : 0), 0, Math.PI * 2);
        pen.fillStyle = pen.strokeStyle = colour;
        pen.lineWidth = line;
        if (plan.shape === 'ring') pen.stroke();
        else pen.fill();
        const room = SIDE * (plan.shape === 'box' ? 0.62 : 0.54);
        const size = fitting(pen, letter, room, room);
        write(pen, letter, size, (SIDE - wide(pen, letter, size).width) / 2, SIDE / 2, plan.shape === 'ring' ? colour : PAPER);
        if (plan.name) write(pen, name, 240, SIDE + GAP, SIDE / 2, INK);
    }
    const blob = await new Promise<Blob | null>((done) => canvas.toBlob(done, 'image/png'));

    return blob && { file: new File([blob], 'logo.png', { type: 'image/png' }), url: URL.createObjectURL(blob), alone };
}

/** Give the addresses back with URL.revokeObjectURL when they are not shown any more. */
export async function marks(name: string, colour: string): Promise<Mark[]> {
    const clean = name.trim();
    await document.fonts.load(font(100), `${clean}${first(clean)}`);
    const made = await Promise.all(PLANS.filter((plan) => !plan.name || clean.length <= LONGEST).map((plan) => draw(plan, clean, colour)));

    return made.filter((one) => one !== null);
}
