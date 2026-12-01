import { test, expect } from '../../support/fixtures.js';
import { login } from '../../support/login.js';
import { roles } from '../../support/roles.js';
import { addToCart, finish, openPos } from '../../support/pos.js';
import { rejectTransfer } from '../../support/transfer.js';

const cashier = roles.find((role) => role.key === 'cashier');
const manager = roles.find((role) => role.key === 'manager');

async function transferSale(arrange, uniq, page) {
    const product = arrange('product', { title: uniq('reject'), stock: 10 });
    const bank = arrange('pos.bank-account', { bank: uniq('BCA') });
    arrange('pos.open-shift', { cash: 100000 });
    await openPos(page);
    await addToCart(page, product.title);
    await page.getByRole('button', { name: 'Transfer Bank' }).click();
    await page.getByRole('button', { name: new RegExp(bank.bank) }).click();

    return finish(page);
}

async function managerOnReceipt(browser, invoice) {
    const boss = await (await browser.newContext({ locale: 'id-ID', serviceWorkers: 'block' })).newPage();
    await login(boss, manager.email);
    await expect(boss).toHaveURL(/\/dashboard/);
    await boss.goto(`/dashboard/transactions/${invoice}/print`);
    await expect(boss.getByText('Menunggu', { exact: true })).toBeVisible();

    return boss;
}

test.describe('POS checkout: reject a pending transfer', () => {
    test.describe.configure({ timeout: 240_000 });

    test('a rejected transfer shows as failed and is paid by another method', { tag: ['@BR-5', '@BR-7'] }, async ({ arrange, uniq, browser, asRole }) => {
        const cashierPage = await asRole(cashier);
        const invoice = await transferSale(arrange, uniq, cashierPage);
        // Paying the sale again takes money in the payer's shift.
        arrange('open-shift', { cashier: manager.email, cash: 100000 });
        const boss = await managerOnReceipt(browser, invoice);

        await rejectTransfer(boss, { url: boss.url(), reason: 'Pelanggan batal transfer' });

        await expect(boss.getByText(`Transfer untuk invoice ${invoice} ditolak. Penjualan dapat dibayar dengan metode lain.`)).toBeVisible();
        await expect(boss.getByText('Gagal', { exact: true })).toBeVisible();
        // The reason is audit-only: the receipt never shows it.
        await expect(boss.getByText('Pelanggan batal transfer')).toHaveCount(0);
        expect(arrange('shiftclose.sale-state', { invoice }).payment_status).toBe('failed');

        await boss.getByRole('button', { name: 'Bayar dengan cara lain' }).click();
        await boss.getByLabel('Metode pembayaran').selectOption('cash');
        await boss.getByLabel('Uang diterima').fill('10000');
        await boss.getByRole('button', { name: 'Bayar', exact: true }).click();

        await expect(boss.getByText('Lunas', { exact: true })).toBeVisible();
        expect(arrange('shiftclose.sale-state', { invoice }).payment_status).toBe('paid');
    });

    test('a reason under 3 characters is refused and the transfer keeps waiting', { tag: ['@BR-5'] }, async ({ arrange, uniq, browser, asRole }) => {
        const cashierPage = await asRole(cashier);
        const invoice = await transferSale(arrange, uniq, cashierPage);
        const boss = await managerOnReceipt(browser, invoice);

        await rejectTransfer(boss, { url: boss.url(), reason: 'ab' });

        await expect(boss.getByRole('alert')).toContainText('Alasan penolakan wajib diisi (minimal 3 huruf).');
        expect(arrange('shiftclose.sale-state', { invoice }).payment_status).toBe('pending');
    });

    test('a cashier without the transfer permission gets no reject action', { tag: ['@BR-5'] }, async ({ arrange, uniq, asRole }) => {
        const cashierPage = await asRole(cashier);
        const invoice = await transferSale(arrange, uniq, cashierPage);

        await cashierPage.goto(`/dashboard/transactions/${invoice}/print`);

        await expect(cashierPage.getByText('Menunggu', { exact: true })).toBeVisible();
        // The dialog that holds Tolak transfer cannot even be opened.
        await expect(cashierPage.getByRole('button', { name: 'Konfirmasi Bayar' })).toHaveCount(0);
        await expect(cashierPage.getByRole('button', { name: 'Tolak transfer' })).toHaveCount(0);
    });
});
