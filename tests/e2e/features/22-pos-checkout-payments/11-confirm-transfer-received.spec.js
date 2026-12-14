import { test, expect } from '../../support/fixtures.js';
import { signedIn } from '../../support/short-transfer.js';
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

        const boss = await signedIn(browser, manager.email);
        await boss.goto(`/dashboard/transactions/${invoice}/print`);
        await expect(boss.getByText('Menunggu', { exact: true })).toBeVisible();

        await confirmTransfer(boss, { url: boss.url(), prefill: /10000/ });
        await expect(boss.getByText('Lunas', { exact: true })).toBeVisible();

        expect(arrange('shiftclose.sale-state', { invoice }).payment_status).toBe('paid');
    });

    // #648: no sale refuses a receipt for being short any more (short receipts: this folder 14 and 17, bills in
    // 23-pos-receivable and 38-dine-orders-queue). A receipt above a bill's ask is still flagged as an excess.
    test('a receipt above a bill\'s transfer ask pays the bill and flags the excess', { tag: ['@BR-3'] }, async ({ arrange, browser }) => {
        arrange('pos.open-shift', { cash: 100000 });
        const { invoice } = arrange('posretry.pay-later-transfer');
        const boss = await signedIn(browser, manager.email);

        await confirmTransfer(boss, { url: `/dashboard/transactions/${invoice}/print`, amount: 12000 });

        await expect(boss.getByText('Lunas', { exact: true })).toBeVisible();
        await expect(boss.getByRole('status').filter({ hasText: 'Kelebihan bayar' })).toContainText(/Rp\s*2\.000/);
        expect(arrange('shiftclose.sale-state', { invoice }).payment_status).toBe('paid');
    });
});
