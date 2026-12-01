import { test, expect } from '../../support/fixtures.js';
import { roles } from '../../support/roles.js';

const superAdmin = roles.find((role) => role.key === 'super-admin');
const report = (seed) => `/dashboard/reports/kitchen-speed?outlet_id=${seed.outlet_id}`;

test.describe('kitchen speed report: number coverage', () => {
    test('3 of 4 eligible orders got a number; the delivery order is not counted', { tag: ['@BR-2', '@BR-6'] }, async ({ asRole, arrange }) => {
        const seed = arrange('queue.metric-seed', { kind: 'coverage' });
        const page = await asRole(superAdmin);

        await page.goto(report(seed));

        const section = page.getByRole('region', { name: 'Nomor antrean' });
        await expect(section).toContainText('Cakupan nomor');
        await expect(section.getByText('3 dari 4 pesanan (75%)', { exact: true })).toBeVisible();
        // Nothing was marked ready: no median and no time-limit share.
        await expect(section.getByText('-', { exact: true })).toHaveCount(2);
    });
});
