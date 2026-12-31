import { useEffect, useRef, useState } from 'react';
import { useText } from '@/kit/shared';

/** The width that a computer page is drawn at before it is made small enough for its place. */
const COMPUTER = 1280;

/** The shop inside this page. Nothing in it can be pressed and no program runs in it. */
export function Shown({ src, wide, title }: { src: string; wide: boolean; title: string }) {
    const t = useText();
    const box = useRef<HTMLDivElement>(null);
    const [size, setSize] = useState({ width: 0, height: 0 });
    const [ready, setReady] = useState<string | null>(null);

    useEffect(() => {
        if (!box.current) return;
        const watch = new ResizeObserver(([entry]) => entry && setSize({ width: entry.contentRect.width, height: entry.contentRect.height }));
        watch.observe(box.current);

        return () => watch.disconnect();
    }, []);

    const scale = wide && size.width > 0 ? Math.min(1, size.width / COMPUTER) : 1;

    return (
        <div ref={box} aria-busy={ready !== src} className="relative h-full overflow-hidden rounded-box border border-line bg-sunken">
            <iframe
                key={src} src={src} title={title} sandbox="allow-same-origin" onLoad={() => setReady(src)}
                style={wide ? { width: COMPUTER, height: size.height / scale, transform: `scale(${scale})`, transformOrigin: '0 0' } : undefined}
                className={`block bg-white ${wide ? 'max-w-none' : 'mx-auto h-full w-full max-w-[390px]'}`}
            />
            {ready !== src && <p className="absolute inset-x-0 top-0 bg-sunken px-3 py-2 text-small text-muted">{t('design/loading')}</p>}
        </div>
    );
}
