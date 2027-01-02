// The ways that must never break, in a real browser: a buyer orders, the shop signs in and works on the order, the owner
// pays the plan, a packer sees only what a packer may see. Every page is also read by axe, which finds what people with a
// screen reader or weak eyes would stumble over.
//
//   php artisan migrate:fresh --seed --database=owner && php artisan serve
//   npm run build && npm run test:browser
//
// BASE is the address of the app, SHOPS the ending of the shop names, CHROME a browser to use if there is no Chrome.
import { createRequire } from 'node:module';
import fs from 'node:fs';
import assert from 'node:assert/strict';
import { chromium } from 'playwright-core';

const axe = fs.readFileSync(createRequire(import.meta.url).resolve('axe-core/axe.min.js'), 'utf8');
const BASE = process.env.BASE ?? 'http://localhost:8000';
const SHOPS = process.env.SHOPS ?? 'poshora.localhost';
const SMS = process.env.SMS_LOG ?? 'storage/logs/sms.log';
const SHOP = new URL(BASE);
SHOP.hostname = `rongdhonu.${SHOPS}`;
const shop = SHOP.origin;
const inside = `${BASE}/s/rongdhonu`;
const pictures = process.env.PICTURES;

const browser = await chromium.launch({
    ...(process.env.CHROME ? { executablePath: process.env.CHROME } : { channel: 'chrome' }),
    args: ['--host-resolver-rules=MAP *.localhost 127.0.0.1'],
});
const faults = [];
let looked = 0;

/** A new visitor with a telephone in hand. */
async function visitor({ lang = 'en', dark = false } = {}) {
    const context = await browser.newContext({ viewport: { width: 390, height: 844 }, colorScheme: dark ? 'dark' : 'light', ignoreHTTPSErrors: true, reducedMotion: 'reduce' });
    await context.addCookies([BASE, shop].map((url) => ({ name: 'lang', value: lang, url })));
    const page = await context.newPage();
    page.setDefaultTimeout(15000);
    page.on('pageerror', (error) => faults.push(`${page.url()}: script error: ${error.message}`));
    page.on('console', (said) => said.type() === 'error' && !/status of 4(03|09|22)/.test(said.text()) && faults.push(`${page.url()}: ${said.text()} ${said.location().url}`));

    return page;
}

/** Reads the page with axe, and looks whether it is wider than the telephone. */
async function look(page, name) {
    await page.waitForLoadState('networkidle');
    await page.evaluate(axe);
    const found = await page.evaluate(async () => {
        const { violations } = await globalThis.axe.run(document, { runOnly: ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa', 'best-practice'] });

        return violations.map((fault) => `${fault.id}: ${fault.help} (${fault.nodes.slice(0, 3).map((node) => node.target.join(' ')).join(' | ')})`);
    });
    const wider = await page.evaluate(() => document.documentElement.scrollWidth - innerWidth);
    faults.push(...found.map((fault) => `${name}: ${fault}`), ...(wider > 0 ? [`${name}: ${wider} pixels too wide`] : []));
    looked++;
    if (pictures) await page.screenshot({ path: `${pictures}/${String(looked).padStart(2, '0')}-${name.replace(/[^a-z0-9]+/gi, '-')}.png`, fullPage: true });
}

/** The code of a sign-in goes into a file here and not to a telephone. */
async function code(phone, after) {
    for (let turn = 0; turn < 50; turn++) {
        const line = fs.existsSync(SMS) ? fs.readFileSync(SMS, 'utf8').slice(after).split('\n').find((text) => text.includes(phone.slice(1))) : undefined;
        const found = line?.slice(line.indexOf(phone.slice(1)) + phone.length - 1).match(/(?<!\d)\d{3}[ -]?\d{3}(?!\d)/);
        if (found) return found[0].replace(/\D/g, '');
        await new Promise((done) => setTimeout(done, 200));
    }
    throw new Error(`no code came for ${phone}`);
}

async function signIn(page, phone) {
    const before = fs.existsSync(SMS) ? fs.readFileSync(SMS, 'utf8').length : 0;
    await page.goto(`${BASE}/sign-in`);
    await page.locator('input[name=phone]').fill(phone);
    await page.locator('input[name=phone]').press('Enter');
    await page.waitForURL(/sign-in\/code/);
    await page.locator('input[autocomplete=one-time-code], input[inputmode=numeric]').first().click();
    await page.keyboard.type(await code(phone, before));
    await page.keyboard.press('Enter');
    await page.waitForURL((url) => !url.pathname.startsWith('/sign-in'));
}

/** The language belongs to the person, so it is chosen with the button at the foot of a page. */
async function speak(page, words) {
    await page.getByRole('button', { name: words, exact: true }).last().click();
    await page.getByRole('button', { name: words, exact: true }).first().waitFor({ state: 'detached' });
}

async function way(name, steps) {
    const began = Date.now();
    try {
        await steps();
    } catch (error) {
        console.log(`BAD  ${name}: ${error.message}\n     ${error.stack?.match(/paths\.mjs:\d+/)?.[0]}`);
        for (const [i, page] of browser.contexts().flatMap((context) => context.pages()).entries()) {
            console.log(`     a page stood at ${page.url()}`);
            if (pictures) await page.screenshot({ path: `${pictures}/end-${i}.png` }).catch(() => {});
        }
        for (const fault of faults) console.log(`BAD  ${fault}`);
        await browser.close();
        process.exit(1);
    }
    console.log(`ok   ${name} (${((Date.now() - began) / 1000).toFixed(1)} s)`);
}

let order;
const buyer = await visitor();
const owner = await visitor();

await way('the owner signs in and opens the shop', async () => {
    await buyer.goto(shop);
    await look(buyer, 'shop that is not open');
    await owner.goto(`${BASE}/sign-in`);
    await look(owner, 'sign in');
    await signIn(owner, '01700000001');
    await owner.goto(`${inside}/settings`);
    await speak(owner, 'English');
    await look(owner, 'settings');
    await owner.getByLabel('Inside Dhaka').fill('70');
    await owner.getByLabel('Outside Dhaka').fill('130');
    await owner.getByRole('button', { name: 'Save', exact: true }).first().click();
    await owner.getByText('Saved').first().waitFor();
    await owner.goto(inside);
    await look(owner, 'before the first order');
    await owner.getByRole('button', { name: 'Open to buyers' }).first().click();
    await owner.getByRole('button', { name: 'Open to buyers' }).waitFor({ state: 'detached' });
});

await way('a buyer orders', async () => {
    await buyer.goto(shop);
    await look(buyer, 'shop');
    await buyer.locator('a[href^="/product/2"]').first().click();
    await buyer.waitForURL(/\/product\//);
    await look(buyer, 'product');
    await buyer.locator('form[action="/basket"] button[name=now]').first().click();
    await buyer.waitForURL(/\/checkout/);
    await look(buyer, 'checkout');

    // A wrong number is said at once, and what was typed stays.
    await buyer.locator('[name=name]').fill('Sumaiya Akter');
    await buyer.locator('[name=phone]').fill('0171');
    await buyer.locator('[name=address]').fill('House 12, Road 5, Dhanmondi, Dhaka');
    await buyer.locator('#area-dhaka').check();
    await buyer.getByRole('button', { name: 'Send order' }).click();
    await buyer.locator('[name=phone][aria-invalid=true]').waitFor();
    assert.equal(await buyer.locator('[name=name]').inputValue(), 'Sumaiya Akter');
    await look(buyer, 'checkout with a fault');

    await buyer.locator('[name=phone]').fill('01712345678');
    await buyer.getByRole('button', { name: 'Send order' }).click();
    await buyer.waitForURL(/\/o\/[0-9a-f]{32}/);
    await look(buyer, 'order of the buyer');
    order = (await buyer.locator('main').innerText()).match(/\b1\d{3}\b/)?.[0];
    assert.ok(order, 'the buyer sees the number of the order');
});

await way('the shop packs it', async () => {
    await owner.goto(inside);
    await look(owner, 'today');
    await owner.goto(`${inside}/orders`);
    await look(owner, 'orders');
    await owner.getByRole('link', { name: /Sumaiya Akter/ }).first().click();
    await owner.waitForURL(/\/orders\/\d+/);
    await owner.getByText(order).first().waitFor();
    await look(owner, 'one order');
    await owner.getByRole('button', { name: 'Confirm', exact: true }).first().click();
    await owner.getByRole('button', { name: 'Packed', exact: true }).first().click();
    await owner.getByRole('button', { name: 'Handed to courier' }).first().waitFor();

    // And the buyer sees it.
    await buyer.reload();
    await buyer.getByText('Your order is confirmed').first().waitFor();
});

await way('the owner pays the plan', async () => {
    await owner.goto(`${inside}/plan`);
    await look(owner, 'plan');
    await owner.locator('input[name=plan]').first().check();
    await owner.locator('form button:not([type=button])').last().click();
    await owner.waitForURL(/\/practice-pay\//);
    await owner.locator('[data-end=paid]').click();
    await owner.waitForURL(/\/plan/);
    await owner.locator('a[href*="/plan/bills/"]').first().waitFor();
    await look(owner, 'plan, paid');
});

await way('a packer sees only the work of a packer', async () => {
    const packer = await visitor();
    await signIn(packer, '01700000002');
    await packer.goto(`${BASE}/shops`);
    await look(packer, 'invitation');
    await packer.getByRole('button', { name: 'যোগ দিন', exact: true }).first().click();
    await packer.waitForURL(/\/s\/rongdhonu/);
    assert.equal((await packer.goto(`${inside}/orders`)).status(), 200);
    for (const closed of ['accounts', 'staff', 'plan', 'payouts', 'customers']) {
        assert.equal((await packer.goto(`${inside}/${closed}`)).status(), 403, `${closed} is closed to a packer`);
    }
    await packer.context().close();
});

await way('everything in Bangla and in the dark', async () => {
    const night = await visitor({ lang: 'bn', dark: true });
    for (const path of ['', '/products', '/basket']) {
        await night.goto(shop + path);
        await look(night, `shop${path}, dark`);
    }
    await owner.goto(`${inside}/settings`);
    await speak(owner, 'বাংলা');
    await night.context().addCookies((await owner.context().cookies(BASE)).filter((cookie) => cookie.name !== 'lang'));
    for (const path of ['', '/orders', '/orders/new', '/products', '/customers', '/stock', '/accounts', '/payouts', '/staff', '/settings', '/plan', '/help']) {
        const answer = await night.goto(inside + path);
        assert.equal(answer.status(), 200, path);
        await look(night, `${path || 'today'}, dark`);
    }
});

await browser.close();
for (const fault of faults) console.log(`BAD  ${fault}`);
console.log(`${looked} pages read, ${faults.length} faults`);
process.exit(faults.length === 0 ? 0 : 1);
