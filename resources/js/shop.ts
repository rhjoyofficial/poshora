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

export {};
