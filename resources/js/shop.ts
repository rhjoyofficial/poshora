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

// A tool tells how high it is, and that is all it can say to this page. One that never
// comes to rest is left as it is.
const tools = [...document.querySelectorAll<HTMLIFrameElement>('[data-tool]')].map((frame) => ({ frame, left: 60 }));
if (tools.length > 0) {
    window.addEventListener('message', (event) => {
        const tool = tools.find(({ frame }) => frame.contentWindow === event.source);
        const height: unknown = tool && (event.data as { toolHeight?: unknown } | null)?.toolHeight;
        if (tool && typeof height === 'number' && height >= 20 && height <= 2000 && tool.left > 0 && tool.frame.height !== String(height)) {
            tool.left--;
            tool.frame.height = String(Math.round(height));
        }
    });
}

export {};
