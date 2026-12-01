import { test, expect } from '../../support/fixtures.js';
import { roles } from '../../support/roles.js';

const cashier = roles.find((role) => role.key === 'cashier');

test.describe('99-fixed-costs', () => {
    test('without fixed-costs-manage there is no menu entry and the server refuses', { tag: ['@REQ-013-AC-16'] }, async ({ asRole }) => {
        const page = await asRole(cashier);
        await page.goto('/dashboard/access');
        const menu = page.locator('nav.dashboard-scrollbar');
        await expect(menu.getByRole('link').first()).toBeVisible();
        await expect(menu.getByRole('link', { name: 'Biaya tetap' })).toHaveCount(0);

        // A direct POST with the page's session, as a script or a stale tab would send it.
        const saved = await page.evaluate(async () => {
            const xsrf = decodeURIComponent(document.cookie.split('; ').find((c) => c.startsWith('XSRF-TOKEN=')).split('=')[1]);
            const response = await fetch('/dashboard/fixed-costs', { method: 'POST', headers: { Accept: 'application/json', 'X-XSRF-TOKEN': xsrf } });

            return response.status;
        });
        expect(saved).toBe(403);
        expect((await page.goto('/dashboard/fixed-costs')).status()).toBe(403);
    });
});
