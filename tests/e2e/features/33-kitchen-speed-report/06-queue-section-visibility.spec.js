import { test, expect } from '../../support/fixtures.js';
import { roles } from '../../support/roles.js';

const superAdmin = roles.find((role) => role.key === 'super-admin');
const report = (seed) => `/dashboard/reports/kitchen-speed?outlet_id=${seed.outlet_id}`;

// #719: each seed is an outlet of its own, so no other step's sales are in its figures.
test.describe('kitchen speed report: queue section', () => {
    test('shows for an outlet with queue numbers and stays hidden without them', { tag: ['@BR-1'] }, async ({ asRole, arrange }) => {
        const on = arrange('queue.metric-seed', { kind: 'coverage' });
        const off = arrange('queue.metric-seed', { kind: 'off' });
        const page = await asRole(superAdmin);

        await page.goto(report(on));
        await expect(page.getByRole('heading', { name: 'Nomor antrean' })).toBeVisible();

        await page.goto(report(off));
        await expect(page.getByRole('heading', { name: 'Laporan Kecepatan Dapur' }).first()).toBeVisible();
        await expect(page.getByRole('heading', { name: 'Nomor antrean' })).toHaveCount(0);
    });
});
