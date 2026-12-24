import { test, expect } from '../../support/fixtures.js';
import { login } from '../../support/login.js';

test.describe('46-stock-transfers', () => {
    // The receiving warehouse must not outlive the step: other folders list every active warehouse.
    test.afterEach(({ arrange }) => arrange('inventory.transfer-done'));

    test('a user of only the receiving warehouse opens an in-transit transfer and receives it', async ({ page, arrange, uniq }) => {
        const { transfer_id, document } = arrange('inventory.transfer-receiver', { prefix: uniq('Rcv') });

        await login(page, 'xfer-receiver@e2e.test');
        await page.waitForURL((url) => !url.pathname.includes('/login'));
        await page.goto('/dashboard/stock-transfers');
        await expect(page.getByRole('row').filter({ hasText: document })).toContainText('In Transit');

        await page.goto(`/dashboard/stock-transfers/${transfer_id}`);
        await expect(page.getByRole('main').getByRole('heading', { level: 1 })).toHaveText(document);
        await expect(page.getByText('In Transit', { exact: true })).toBeVisible();
        // The receiver may receive, not cancel the sender's shipment.
        await expect(page.getByRole('button', { name: /Batalkan|Kirim Barang/ })).toHaveCount(0);

        await page.getByRole('button', { name: /Terima Barang/ }).click();
        await page.getByRole('dialog').getByRole('button', { name: 'Terima', exact: true }).click();
        await expect(page.getByText('Selesai', { exact: true }).first()).toBeVisible();
        await expect(page.getByRole('button', { name: /Kirim Barang|Terima Barang|Batalkan/ })).toHaveCount(0);
    });

    test('a user of neither warehouse gets 404 on the transfer', async ({ page, arrange, uniq }) => {
        const { transfer_id } = arrange('inventory.transfer-receiver', { prefix: uniq('Out') });

        await login(page, 'xfer-outsider@e2e.test');
        await page.waitForURL((url) => !url.pathname.includes('/login'));
        const shown = await page.goto(`/dashboard/stock-transfers/${transfer_id}`);
        expect(shown.status()).toBe(404);
    });
});
