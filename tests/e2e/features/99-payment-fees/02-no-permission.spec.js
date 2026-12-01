import { test, expect } from '../../support/fixtures.js';
import { roles } from '../../support/roles.js';

test.describe('99-payment-fees: no permission', () => {
    test('without payment-fees-manage the menu is hidden and the server answers 403', { tag: ['@REQ-013-AC-25'] }, async ({ asRole }) => {
        for (const key of ['manager', 'cashier']) {
            const page = await asRole(roles.find((role) => role.key === key));

            const response = await page.goto('/dashboard/payment-fees');
            expect(response.status()).toBe(403);

            await page.goto('/dashboard/access');
            const menu = page.locator('nav.dashboard-scrollbar');
            await expect(menu.getByRole('link', { name: 'Pelanggan', exact: true })).toBeVisible();
            await expect(menu.getByRole('link', { name: 'Biaya pembayaran', exact: true })).toHaveCount(0);

            // The save is refused too, sent the way the page would send it.
            const status = await page.evaluate(async () => {
                const xsrf = decodeURIComponent(document.cookie.split('; ').find((c) => c.startsWith('XSRF-TOKEN=')).split('=')[1]);
                const sent = await fetch('/dashboard/payment-fees', {
                    method: 'POST',
                    headers: { Accept: 'application/json', 'X-XSRF-TOKEN': xsrf },
                });

                return sent.status;
            });
            expect(status).toBe(403);
        }
    });
});
