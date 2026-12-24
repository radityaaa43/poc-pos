import { test, expect as baseExpect } from '../../support/fixtures.js';
import { roles } from '../../support/roles.js';

const expect = baseExpect.configure({ timeout: 30_000 });
const cashier = roles.find((role) => role.key === 'cashier');
const manager = roles.find((role) => role.key === 'manager');

async function deny(page, invoice) {
    await page.goto('/dashboard/discount-approvals');
    const card = page.locator('div').filter({ hasText: invoice }).filter({ has: page.getByRole('button', { name: 'Tolak' }) }).last();
    await card.getByRole('button', { name: 'Tolak' }).click();
    await page.getByRole('dialog').getByRole('button', { name: 'Tolak', exact: true }).click();
    await expect(page.getByText(invoice)).toHaveCount(0);
}

// A normal close: the denied sale no longer holds it, its rest is collected later (#509 BR-1, TC-2).
async function closeShift(page, shiftId, actualCash) {
    await page.goto(`/dashboard/cashier-shifts/${shiftId}`);
    await expect(page.getByText('Shift Aktif', { exact: true })).toBeVisible();
    await page.getByRole('spinbutton').fill(String(actualCash));
    await page.getByRole('button', { name: 'Finalisasi Closing' }).click();
    await expect(page.getByText('Shift Closed', { exact: true })).toBeVisible();
}

// The receipt of a denied sale asks for the difference, with the paid part kept.
async function payDifference(page, invoice, cash) {
    await page.goto(`/dashboard/transactions/${invoice}/print`);
    await expect(page.getByText('Bayar selisih')).toBeVisible();
    await page.getByRole('button', { name: 'Bayar dengan cara lain' }).click();
    await page.getByLabel('Metode pembayaran').selectOption('cash');
    await page.getByLabel('Uang diterima').fill(String(cash));
    await page.getByRole('button', { name: 'Bayar', exact: true }).click();
}

test.describe('POS receipt: pay the difference after a denied discount', () => {
    test.describe.configure({ timeout: 240_000 });

    // #509 BR-1, BR-3, TC-1, TC-2: the cash taken stays in its shift's recap, the denied sale never holds the close
    // (it keeps Bayar selisih after it), and Bayar selisih collects the rest later.
    test('a denied cash discount keeps the cash in its shift and collects the difference', { tag: ['@BR-1', '@BR-3', '@TC-1', '@TC-2'] }, async ({ asRole, arrange }) => {
        const shift = arrange('open-shift', { cash: 100000 });
        const sale = arrange('posops.pending-discount', {
            cashier: 'cashier@e2e.test', shift_id: shift.shift_id, total: 20000, discount: 5000,
        });

        const managerPage = await asRole(manager);
        await deny(managerPage, sale.invoice);

        // The received cash is kept: the sale is Belum Lunas with Bayar selisih, not an unpaid sale that lost its money.
        const cashierPage = await asRole(cashier);
        await cashierPage.goto(`/dashboard/transactions/history?invoice=${sale.invoice}`);
        const row = cashierPage.getByRole('row').filter({ hasText: sale.invoice });
        await expect(row).toContainText('Belum Lunas');
        await expect(row.getByRole('link', { name: 'Bayar selisih' })).toHaveAttribute('href', new RegExp(`/dashboard/transactions/${sale.invoice}/print$`));

        // TC-1: the shift keeps exactly what it took (Rp 15.000) and closes; nothing is booked as a shortfall.
        await closeShift(cashierPage, shift.shift_id, 115000);
        expect(arrange('shiftclose.state', { shift_id: shift.shift_id })).toMatchObject({
            status: 'closed', cash_sales_total: 15000, expected_cash: 115000, cash_difference: 0,
        });

        // TC-2 failure path: less than the rest is refused, so the sale still owes it.
        const next = arrange('open-shift', { cash: 0 });
        await payDifference(cashierPage, sale.invoice, 4000);
        // The request is refused by the cash_amount rule before the tender check: the field must cover the rest.
        await expect(cashierPage.getByRole('alert').filter({ hasText: /cash amount field must be at least/ })).toBeVisible();
        expect(arrange('shiftclose.sale-state', { invoice: sale.invoice })).toMatchObject({ payment_status: 'unpaid' });

        // TC-2 main path: the exact amount settles it, counted in the shift that took it.
        await payDifference(cashierPage, sale.invoice, 5000);
        await expect(cashierPage.getByText('Lunas', { exact: true })).toBeVisible();
        expect(arrange('shiftclose.sale-state', { invoice: sale.invoice })).toMatchObject({ payment_status: 'paid' });

        await closeShift(cashierPage, next.shift_id, 5000);
        expect(arrange('shiftclose.state', { shift_id: next.shift_id })).toMatchObject({
            status: 'closed', cash_sales_total: 5000, expected_cash: 5000, cash_difference: 0,
        });
        // The closed shift's stored recap is unchanged by the later collection.
        expect(arrange('shiftclose.state', { shift_id: shift.shift_id })).toMatchObject({
            cash_sales_total: 15000, expected_cash: 115000, cash_difference: 0,
        });
    });

    // #509 BR-2: the rule covers every method — a denied transfer keeps its money in the non-cash recap.
    test('a denied non-cash discount keeps the money in the non-cash recap', { tag: ['@BR-2'] }, async ({ asRole, arrange }) => {
        const shift = arrange('open-shift', { cash: 100000 });
        const sale = arrange('posops.pending-discount', {
            cashier: 'cashier@e2e.test', shift_id: shift.shift_id, total: 20000, discount: 5000, method: 'bank_transfer',
        });

        const managerPage = await asRole(manager);
        await deny(managerPage, sale.invoice);

        // After the denial the row says it still owes and asks for the difference, not for the transfer again.
        const cashierPage = await asRole(cashier);
        await cashierPage.goto(`/dashboard/transactions/history?invoice=${sale.invoice}`);
        const row = cashierPage.getByRole('row').filter({ hasText: sale.invoice });
        await expect(row).toContainText('Belum Lunas');
        await expect(row.getByRole('link', { name: 'Bayar selisih' })).toBeVisible();
        // The transfer received before the denial stays in the non-cash bucket of its own shift.
        await closeShift(cashierPage, shift.shift_id, 100000);
        expect(arrange('shiftclose.state', { shift_id: shift.shift_id })).toMatchObject({
            status: 'closed', cash_sales_total: 0, non_cash_sales_total: 15000, expected_cash: 100000, cash_difference: 0,
        });

        // Bayar selisih collects the rest in cash in a later shift.
        const next = arrange('open-shift', { cash: 0 });
        // Failure path: less than the rest is refused with the tender's own wording, the sale still owes it.
        await payDifference(cashierPage, sale.invoice, 4000);
        // The request is refused by the cash_amount rule before the tender check: the field must cover the rest.
        await expect(cashierPage.getByRole('alert').filter({ hasText: /cash amount field must be at least/ })).toBeVisible();
        expect(arrange('shiftclose.sale-state', { invoice: sale.invoice })).toMatchObject({ payment_status: 'unpaid' });
        await payDifference(cashierPage, sale.invoice, 5000);
        await expect(cashierPage.getByText('Lunas', { exact: true })).toBeVisible();
        await closeShift(cashierPage, next.shift_id, 5000);
        expect(arrange('shiftclose.state', { shift_id: next.shift_id })).toMatchObject({
            status: 'closed', cash_sales_total: 5000, expected_cash: 5000,
        });
    });
});
