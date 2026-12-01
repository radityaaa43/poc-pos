import { test, expect } from '../../support/fixtures.js';
import { login } from '../../support/login.js';
import { confirmTransfer } from '../../support/transfer.js';
import { roles } from '../../support/roles.js';

const manager = roles.find((role) => role.key === 'manager');

// #509 BR-4: a denied split keeps its cash part and its pending transfer. The transfer is confirmed in full (its
// ask), the sale stays Belum Lunas with the unpaid cash part, and Bayar selisih collects exactly the rest.
test.describe('POS checkout: a denied split settles', () => {
    test.describe.configure({ timeout: 240_000 });

    test('#509 BR-4: the denied split confirms its transfer, then collects the rest', { tag: ['@BR-5'] }, async ({ arrange, browser }) => {
        const sale = arrange('posops.denied-split', { total: 25000, discount: 5000 });
        // Collecting the rest takes money in the collector's shift, like every cash payment.
        arrange('open-shift', { cashier: manager.email, cash: 100000 });

        const boss = await (await browser.newContext({ locale: 'id-ID', serviceWorkers: 'block' })).newPage();
        await login(boss, manager.email);
        await expect(boss).toHaveURL(/\/dashboard/);
        await boss.goto(`/dashboard/transactions/${sale.invoice}/print`);

        // Confirm the transfer at its full ask through the shared helper: it handles the password step-up and the
        // dialog the GET redirect closes, and reopens the receipt until the confirm settles.
        await confirmTransfer(boss, { url: boss.url(), prefill: /10000/ });

        // The cash part is still unpaid: the sale stays Belum Lunas.
        await expect(boss.getByText('Belum Lunas')).toBeVisible();

        // The retry panel opens its form only after "Bayar dengan cara lain"; the method defaults to Tunai.
        await boss.getByRole('button', { name: 'Bayar dengan cara lain' }).click();
        await expect(boss.getByRole('combobox', { name: 'Metode pembayaran' })).toHaveValue('cash');

        // Bayar selisih: short of what is owed is refused with the cash_amount rule's message, the exact rest settles it.
        await boss.getByLabel('Uang diterima').fill('500');
        await boss.getByRole('button', { name: 'Bayar', exact: true }).click();
        await expect(boss.getByRole('alert')).toContainText('cash amount field must be at least 5000');
        await expect(boss.getByText('Belum Lunas')).toBeVisible();

        await boss.getByLabel('Uang diterima').fill('5000');
        await boss.getByRole('button', { name: 'Bayar', exact: true }).click();
        await expect(boss.getByText('Lunas', { exact: true })).toBeVisible();

        // Money in once: cash 10.000 + rest 5.000 + the confirmed transfer 10.000 = the 25.000 the deny restored.
        expect(arrange('shiftclose.sale-state', { invoice: sale.invoice }).payment_status).toBe('paid');
    });
});
