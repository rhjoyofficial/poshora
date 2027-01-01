// The shop works without this file. It only lets the shop call back a buyer
// who typed a number and then left, which the page says above the field.
const phone = document.querySelector<HTMLInputElement>('[data-keep]');
let sent = '';

phone?.addEventListener('blur', () => {
    if (phone.form && phone.value.trim() !== '' && phone.value !== sent) {
        sent = phone.value;
        void fetch('/checkout/keep', { method: 'POST', body: new FormData(phone.form), keepalive: true }).catch(() => undefined);
    }
});

// The number to send money to is long, and one wrong digit sends it to a stranger.
document.querySelectorAll<HTMLButtonElement>('[data-copy]').forEach((button) => {
    button.hidden = navigator.clipboard === undefined;
    button.addEventListener('click', () => {
        void navigator.clipboard.writeText(button.dataset.copy ?? '').then(() => { button.textContent = button.dataset.copied ?? ''; }).catch(() => undefined);
    });
});

// A tool tells how high it is. Whatever else it says is not heard here. One that never
// comes to rest is left as it is for a while.
const tools = [...document.querySelectorAll<HTMLIFrameElement>('[data-tool]')].map((frame) => ({ frame, left: 20, since: 0 }));
if (tools.length > 0) {
    window.addEventListener('message', (event) => {
        const tool = tools.find(({ frame }) => frame.contentWindow === event.source);
        const height: unknown = tool && (event.data as { toolHeight?: unknown } | null)?.toolHeight;
        if (!tool || typeof height !== 'number' || !(height >= 20)) {
            return;
        }
        if (event.timeStamp - tool.since > 10_000) {
            [tool.left, tool.since] = [20, event.timeStamp];
        }
        const fits = String(Math.min(Math.round(height), 2000));
        if (tool.left > 0 && tool.frame.height !== fits) {
            tool.left--;
            tool.frame.height = fits;
        }
    });
    // One that was there before this file has spoken already.
    tools.forEach(({ frame }) => frame.contentWindow?.postMessage('height', '*'));
}

export {};
