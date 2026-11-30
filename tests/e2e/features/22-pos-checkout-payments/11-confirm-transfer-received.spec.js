import { test, expect } from '../../support/fixtures.js';
import { artisan } from '../../support/cli.js';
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

        expect(artisan(['tinker', '--execute', `$t=App\Models\Transaction::where('invoice', '${invoice}')->firstOrFail(); echo $t->payment_status.'|'.$t->transfer_received_amount;`]).trim()).toBe('paid|10000');
    });

    test('a receipt below the transfer ask is refused with BR-6 wording', { tag: ['@BR-6'] }, async ({ arrange, uniq, browser, asRole }) => {
        const cashierPage = await asRole(cashier);
        const invoice = await transferSale(arrange, uniq, cashierPage);

        const boss = await (await browser.newContext({ locale: 'id-ID', serviceWorkers: 'block' })).newPage();
        await login(boss, manager.email);
        await expect(boss).toHaveURL(/\/dashboard/);
        await boss.goto(`/dashboard/transactions/${invoice}/print`);
        await expect(boss.getByText('Menunggu', { exact: true })).toBeVisible();

        await confirmTransfer(boss, { url: boss.url(), amount: 4000 });

        // The wording business fixed, word for word, under the field; nothing is recorded.
        await expect(boss.getByRole('alert')).toContainText('Jumlah diterima kurang dari tagihan transfer (Rp 10.000). Biarkan menunggu sampai kekurangannya masuk.');
        // A single-method transfer checkout writes no tender row, so the sale itself stays pending and unstamped.
        expect(artisan(['tinker', '--execute', `$t=App\Models\Transaction::where('invoice', '${invoice}')->firstOrFail(); echo $t->payment_status.'|'.($t->transfer_received_amount ?? 'null');`]).trim()).toBe('pending|null');
    });
});
