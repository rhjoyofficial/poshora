// Counts for the ads of this shop: a page, a product, the bag, an order. It is loaded
// only in shops that have connected an ad account, and never where a buyer types a
// phone or an address, nor on the private page of an order.
type Goods = { id: string; name?: string; quantity: number; price: number };
type What = { name: 'ViewContent' | 'AddToCart' | 'InitiateCheckout' | 'Purchase'; id?: string; value: number; goods: Goods[] };
type Send = (what: What) => void;
type Queue = unknown[] & Record<string, unknown>;

const { codes, event: happened } = JSON.parse(document.body.dataset.ads ?? '{"codes":{}}') as { codes: { meta?: string; tiktok?: string; google?: string }; event?: What | null };
const page = window as unknown as { fbq?: unknown; _fbq?: unknown; ttq?: Queue; TiktokAnalyticsObject?: string; dataLayer?: unknown[] };
const outside: string[] = [];
const senders: Send[] = [];

if (codes.meta) {
    const id = codes.meta;
    type Pixel = { (...call: unknown[]): void; callMethod?: (...call: unknown[]) => void; queue: unknown[]; push: unknown; loaded: boolean; version: string; disablePushState: boolean };
    const fbq = ((...call: unknown[]) => { if (fbq.callMethod) fbq.callMethod(...call); else fbq.queue.push(call); }) as Pixel;
    Object.assign(fbq, { queue: [], push: fbq, loaded: true, version: '2.0', disablePushState: true });
    page.fbq = page._fbq = fbq;
    // Without this it reads what is pressed and written on the page by itself.
    fbq('set', 'autoConfig', false, id);
    fbq('init', id);
    fbq('track', 'PageView');
    senders.push(({ name, id: once, value, goods }) => fbq('track', name, {
        currency: 'BDT', value, content_type: 'product', content_ids: goods.map((one) => one.id),
        contents: goods.map((one) => ({ id: one.id, quantity: one.quantity, item_price: one.price })),
    }, once ? { eventID: once } : undefined));
    outside.push('https://connect.facebook.net/en_US/fbevents.js');
}

if (codes.tiktok) {
    const address = 'https://analytics.tiktok.com/i18n/pixel/events.js';
    const id = codes.tiktok;
    const later = (list: Queue) => {
        for (const name of ['page', 'track', 'identify', 'instances', 'debug', 'on', 'off', 'once', 'ready', 'alias', 'group', 'enableCookie', 'disableCookie', 'holdConsent', 'revokeConsent', 'grantConsent']) {
            list[name] = (...call: unknown[]) => { list.push([name, ...call]); };
        }
        return list;
    };
    const ttq = later([] as unknown as Queue);
    ttq.instance = (which: string) => later((ttq._i as Record<string, Queue>)[which] ?? ([] as unknown as Queue));
    ttq._i = { [id]: Object.assign([], { _u: address }) };
    ttq._t = { [id]: Date.now() };
    ttq._o = { [id]: {} };
    page.TiktokAnalyticsObject = 'ttq';
    page.ttq = ttq;
    (ttq.page as () => void)();
    senders.push(({ name, id: once, value, goods }) => ((page.ttq ?? ttq).track as (...call: unknown[]) => void)(name, {
        currency: 'BDT', value, content_type: 'product',
        contents: goods.map((one) => ({ content_id: one.id, content_name: one.name, quantity: one.quantity, price: one.price })),
    }, once ? { event_id: once } : undefined));
    outside.push(`${address}?sdkid=${id}&lib=ttq`);
}

if (codes.google) {
    const names = { ViewContent: 'view_item', AddToCart: 'add_to_cart', InitiateCheckout: 'begin_checkout', Purchase: 'purchase' };
    const layer = (page.dataLayer ??= []);
    layer.push({ 'gtm.start': Date.now(), event: 'gtm.js' });
    senders.push(({ name, id, value, goods }) => layer.push({ ecommerce: null }, {
        event: names[name], event_id: id,
        ecommerce: { currency: 'BDT', value, transaction_id: id, items: goods.map((one) => ({ item_id: one.id, item_name: one.name, quantity: one.quantity, price: one.price })) },
    }));
    outside.push(`https://www.googletagmanager.com/gtm.js?id=${codes.google}`);
}

const tell: Send = (what) => {
    for (const send of senders) {
        // One of them out of order must not stop the others, and never the shop.
        try { send(what); } catch { /* nothing to be done about it here */ }
    }
};

/** A page that is opened again must not count the same order twice. */
const isNew = (once?: string) => {
    if (!once) return true;
    try {
        if (sessionStorage.getItem('counted') === once) return false;
        sessionStorage.setItem('counted', once);
    } catch { /* a browser without memory: they know the order by its id */ }
    return true;
};

if (happened && isNew(happened.id)) tell(happened);

document.addEventListener('submit', ({ target, submitter }) => {
    const goods = target instanceof HTMLFormElement ? target.dataset.adGoods : undefined;
    if (!goods) return;
    const one = { quantity: 1, ...(JSON.parse(goods) as { id: string; name: string; price: number }) };
    tell({ name: 'AddToCart', value: one.price, goods: [one] });
    if (submitter?.getAttribute('name') === 'now') tell({ name: 'InitiateCheckout', value: one.price, goods: [one] });
});

document.querySelector<HTMLElement>('[data-ad-checkout]')?.addEventListener('click', ({ currentTarget }) => {
    const { value, goods } = JSON.parse((currentTarget as HTMLElement).dataset.adCheckout ?? '') as { value: number; goods: Goods[] };
    tell({ name: 'InitiateCheckout', value, goods });
});

// The shop comes first. Their programs are fetched when the page is there.
const nonce = document.querySelector<HTMLScriptElement>('script[nonce]')?.nonce;
const load = () => outside.forEach((src) => {
    const script = document.createElement('script');
    script.async = true;
    if (nonce) script.nonce = nonce;
    script.src = src;
    document.head.append(script);
});
if (document.readyState === 'complete') load();
else window.addEventListener('load', load, { once: true });
