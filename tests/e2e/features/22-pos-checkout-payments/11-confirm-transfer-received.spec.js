import { test, expect } from '../../support/fixtures.js';
import { login } from '../../support/login.js';
import { roles } from '../../support/roles.js';
import { addToCart, finish, openPos } from '../../support/pos.js';
import { confirmTransfer } from '../../support/transfer.js';

const cashier = roles.find((role) => role.key === 'cashier');
const manager = roles.find((role) => role.key === 'manager');

async function transferSale(arrange, uniq, page) {
    const product = arrange('product', { title: uniq('transfer'), stock: 10 });
    const bank = arrange('pos.bank-account', { bank: uniq('BCA') });
    arrange('pos.open-shift', { cash: 100000 });
    await openPos(page);
    await addToCart(page, product.title);
    await page.getByRole('button', { name: 'Transfer Bank' }).click();
    await page.getByRole('button', { name: new RegExp(bank.bank) }).click();

    return finish(page);
}

test.describe('POS checkout: confirm a transfer with the amount received', () => {
    test.describe.configure({ timeout: 240_000 });

    test('the dialog asks what the bank shows, prefilled with the transfer amount', { tag: ['@BR-4'] }, async ({ arrange, uniq, browser, asRole }) => {
        const cashierPage = await asRole(cashier);
        const invoice = await transferSale(arrange, uniq, cashierPage);

        const boss = await (await browser.newContext({ locale: 'id-ID', serviceWorkers: 'block' })).newPage();
        await login(boss, manager.email);
        await expect(boss).toHaveURL(/\/dashboard/);
        await boss.goto(`/dashboard/transactions/${invoice}/print`);
        await expect(boss.getByText('Menunggu', { exact: true })).toBeVisible();

        await confirmTransfer(boss, { url: boss.url(), prefill: /10000/ });
        await expect(boss.getByText('Lunas', { exact: true })).toBeVisible();

        expect(arrange('shiftclose.sale-state', { invoice }).payment_status).toBe('paid');
    });

    // #646, #647: pay-now sales take a short receipt (steps 14 and 17); a Bayar Belakangan bill still refuses it.
    test('a receipt below a bill\'s transfer ask is refused with BR-6 wording', { tag: ['@BR-4', '@BR-5', '@BR-6', '@BR-8'] }, async ({ arrange, browser }) => {
        arrange('pos.open-shift', { cash: 100000 });
        const { invoice } = arrange('posretry.pay-later-transfer');

        const boss = await (await browser.newContext({ locale: 'id-ID', serviceWorkers: 'block' })).newPage();
        await login(boss, manager.email);
        await expect(boss).toHaveURL(/\/dashboard/);
        await boss.goto(`/dashboard/transactions/${invoice}/print`);
        await expect(boss.getByText('Menunggu', { exact: true })).toBeVisible();

        await confirmTransfer(boss, { url: boss.url(), amount: 4000 });

        // The wording business fixed, word for word, under the field; nothing is recorded.
        await expect(boss.getByRole('alert')).toContainText('Jumlah diterima kurang dari tagihan transfer (Rp 10.000). Biarkan menunggu sampai kekurangannya masuk, atau tolak transfernya dan terima pembayaran dengan metode lain.');
        expect(arrange('shiftclose.sale-state', { invoice }).payment_status).toBe('pending');
    });
});
