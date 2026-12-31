import { CameraSlashIcon } from '@phosphor-icons/react';
import { useEffect, useRef, useState } from 'react';
import { useText } from './shared';

/** Between two readings of the same code. Shorter, and one piece in front of the camera counts twice. */
const AGAIN = 1300;

/** Reads barcodes. Phones without a reader of their own get one from our server, and only on this page. */
export function Camera({ onCode }: { onCode: (code: string) => void }) {
    const t = useText();
    const video = useRef<HTMLVideoElement>(null);
    const tell = useRef(onCode);
    const [problem, setProblem] = useState<'refused' | 'none' | null>(null);

    useEffect(() => { tell.current = onCode; }, [onCode]);

    useEffect(() => {
        let stopped = false;
        let stream: MediaStream | null = null;
        let timer: ReturnType<typeof setTimeout>;
        let last = { code: '', at: 0 };

        const start = async () => {
            if (!('mediaDevices' in navigator)) { setProblem('none'); return; }
            try {
                stream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: 'environment', width: { ideal: 1280 } }, audio: false });
            } catch (error) {
                setProblem(error instanceof DOMException && error.name === 'NotAllowedError' ? 'refused' : 'none');
                return;
            }
            const [{ BarcodeDetector, prepareZXingModule }, { default: wasm }] = await Promise.all([import('barcode-detector/ponyfill'), import('zxing-wasm/reader/zxing_reader.wasm?url')]);
            // The person may have gone on while all this was coming.
            if (stopped || !video.current) { stream.getTracks().forEach((track) => track.stop()); return; }
            prepareZXingModule({ overrides: { locateFile: (path: string, from: string) => (path.endsWith('.wasm') ? wasm : from + path) } });
            const reader = new BarcodeDetector({ formats: ['ean_13', 'ean_8', 'upc_a', 'upc_e', 'code_128', 'code_39', 'itf', 'qr_code'] });
            video.current.srcObject = stream;
            await video.current.play().catch(() => undefined);

            const look = async () => {
                if (stopped || !video.current) return;
                try {
                    const code = (await reader.detect(video.current))[0]?.rawValue.trim();
                    const now = Date.now();
                    if (code && (code !== last.code || now - last.at > AGAIN)) {
                        last = { code, at: now };
                        navigator.vibrate?.(40);
                        tell.current(code);
                    }
                } catch {
                    // One picture that could not be read. The next one comes in a moment.
                }
                timer = setTimeout(look, 150);
            };
            void look();
        };
        void start().catch(() => { if (!stopped) setProblem('none'); });

        return () => { stopped = true; clearTimeout(timer); stream?.getTracks().forEach((track) => track.stop()); };
    }, []);

    if (problem) return <p className="flex items-start gap-3 rounded-box bg-sunken px-3.5 py-3"><CameraSlashIcon size={22} className="mt-0.5 shrink-0" aria-hidden />{t(`count/camera_${problem}`)}</p>;

    return <video ref={video} muted playsInline aria-label={t('count/camera')} className="aspect-[4/3] max-h-[42dvh] w-full rounded-box bg-bar object-cover" />;
}
