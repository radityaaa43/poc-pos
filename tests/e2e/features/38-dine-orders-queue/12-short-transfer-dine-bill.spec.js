import { test, expect } from '../../support/fixtures.js';
import { openPos, rupiah } from '../../support/pos.js';
import { roles } from '../../support/roles.js';
import { cashSales, nonCash, signedIn } from '../../support/short-transfer.js';
import { confirmTransfer } from '../../support/transfer.js';

const cashier = roles.find((role) => role.key === 'cashier');
const manager = roles.find((role) => role.key === 'manager');

const openRow = async (page, invoice) => {
    await openPos(page);
    await page.getByRole('button', { name: /Belum Lunas/ }).click();

    return page.getByTestId('open-bills').getByRole('listitem').filter({ hasText: invoice });
};

// #648: a transfer received short on a dine-in bill leaves the order in progress, owing the rest. Its money is on
// that one bill, so the bill is not split.
test.describe('38-dine-orders-queue', () => {
    test.describe.configure({ timeout: 240_000 });

    test('a dine bill received short asks only the rest, refuses a split, and cash completes it', { tag: ['@BR-1', '@BR-2', '@BR-4', '@BR-5'] }, async ({ arrange, uniq, browser, asRole }) => {
        const { table_id, table_name, token } = arrange('dine.table', { area: uniq('Area'), name: uniq('M') });
        const { product_id } = arrange('product', { title: uniq('Kerupuk'), stock: 5 });
        const { shift_id } = arrange('pos.open-shift', { cash: 100000 });
        const bank = arrange('pos.bank-account', { bank: uniq('BCA') });
        const { invoice, access_token } = arrange('dine.order', { token, product_id, qty: 2, accept: 1 });
        const till = await asRole(cashier);

        await (await openRow(till, invoice)).getByRole('button', { name: 'Bayar', exact: true }).click();
        const claim = till.getByRole('dialog');
        await claim.getByLabel('Metode pembayaran').selectOption('bank_transfer');
        await claim.getByLabel('Rekening tujuan').selectOption(String(bank.bank_account_id));
        await claim.getByRole('button', { name: 'Bayar', exact: true }).click();
        await till.waitForURL(new RegExp(`/transactions/${invoice}/print`));

        const boss = await signedIn(browser, manager.email);
        await confirmTransfer(boss, { url: `/dashboard/transactions/${invoice}/print`, amount: 6000 });
        await expect(boss.getByText(`Pembayaran sebagian untuk invoice ${invoice} dicatat: Rp 6.000 dari Rp 20.000. Sisa Rp 14.000 ditagih dengan Bayar selisih.`)).toBeVisible();
        expect(arrange('dine.order-state', { access_token })).toMatchObject({ status: 'accepted', payment_status: 'unpaid' });

        await till.goto(`/dashboard/dine/tables/${table_id}/bill`);
        await expect(till.getByText(invoice)).toBeVisible();
        await till.getByTestId('create-split').click();
        await expect(till.getByText(`Tagihan ${invoice} sudah menerima sebagian pembayaran. Tagih sisanya dari tagihan itu di kasir.`)).toBeVisible();
        await expect(till.getByTestId('cancel-split')).toHaveCount(0);
        expect(arrange('dine.split-state', { name: table_name })).toMatchObject({ splits: 0, parts: 0 });

        const row = await openRow(till, invoice);
        await expect(row).toContainText(rupiah(14000));
        await row.getByRole('button', { name: 'Bayar selisih' }).click();
        const dialog = till.getByRole('dialog');
        await dialog.getByLabel('Uang diterima').fill('14000');
        await dialog.getByRole('button', { name: 'Bayar', exact: true }).click();
        await till.waitForURL(new RegExp(`/transactions/${invoice}/print`));

        expect(arrange('dine.order-state', { access_token })).toMatchObject({ status: 'completed', payment_status: 'paid' });
        await boss.goto(`/dashboard/cashier-shifts/${shift_id}`);
        await expect(nonCash(boss)).toHaveText(/Rp\s*6\.000/);
        await expect(cashSales(boss)).toHaveText(/Rp\s*14\.000/);
    });
});
