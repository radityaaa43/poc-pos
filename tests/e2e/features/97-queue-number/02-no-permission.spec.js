import { test, expect } from '../../support/fixtures.js';
import { signIn } from '../../support/platform.js';

// REQ-012 AC-02: seeing the outlets is not changing their queue settings.
test.describe('queue number settings without outlets-update', () => {
    test.setTimeout(240_000);

    test('no edit button, and the server refuses the change', { tag: ['@REQ-012-AC-02'] }, async ({ page, arrange, uniq }) => {
        const role = arrange('platform.role', { name: uniq('outlet-viewer'), permissions: 'dashboard-access,outlets-access' });
        const viewer = arrange('platform.user', { role: role.name });
        const before = arrange('queue.settings-state', {});

        await signIn(page, viewer.email);
        await page.goto('/dashboard/settings/outlets');
        const row = page.locator('div.p-4').filter({ has: page.getByRole('heading', { name: 'Outlet E2E', level: 2 }) });
        await expect(row).toBeVisible();
        // The row's only buttons are edit and delete: a viewer has neither, so the settings form cannot be opened.
        await expect(row.getByRole('button')).toHaveCount(0);
        await expect(page.getByRole('heading', { name: 'Layar Pesanan Siap' })).toHaveCount(0);

        const status = await page.evaluate(async (outletId) => {
            const token = decodeURIComponent(document.cookie.match(/XSRF-TOKEN=([^;]+)/)[1]);
            const response = await fetch(`/dashboard/settings/outlets/${outletId}`, {
                method: 'PUT',
                headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-XSRF-TOKEN': token },
                body: JSON.stringify({ name: 'Outlet E2E', code: 'E2E', queue_enabled: true }),
            });

            return response.status;
        }, before.outlet_id);

        expect(status).toBe(403);
        const after = arrange('queue.settings-state', {});
        expect(after.values.queue_enabled).toBe(false);
        expect(after.audits).toBe(before.audits);
    });
});
