/** A roll printer feeds the whole page, so every bill gets a page as long as itself. */
const SHORTEST = 90; // Wider than long would be printed sideways.

function fitBills(): void {
    const sheet = new CSSStyleSheet();
    document.querySelectorAll<HTMLElement>('.bill').forEach((bill, index) => {
        const pixels = bill.getBoundingClientRect().height / (bill.currentCSSZoom ?? 1);
        const long = Math.max(SHORTEST, Math.ceil((pixels / 96) * 25.4) + 2);
        sheet.insertRule(`@page bill-${index} { size: 80mm ${long}mm; margin: 0; }`);
        bill.style.setProperty('page', `bill-${index}`);
    });
    document.adoptedStyleSheets = [sheet];
}

/** Goods that do not fit on a label are counted, never cut off. */
function countTheRest(): void {
    document.querySelectorAll<HTMLElement>('[data-more]').forEach((list) => {
        const all = list.children.length;
        const rest = document.createElement('li');
        while (list.scrollHeight > list.clientHeight + 1 && list.children.length > 1) {
            rest.remove();
            list.lastElementChild?.remove();
            rest.textContent = (list.dataset.more ?? '').replace('#', String(all - list.children.length));
            list.append(rest);
        }
    });
}

const ready = document.fonts.ready.then(() => { fitBills(); countTheRest(); });
document.querySelector('[data-print]')?.addEventListener('click', () => void ready.then(() => window.print()));
