import { test, expect } from '../../support/fixtures.js';
import { roles } from '../../support/roles.js';

const superAdmin = roles.find((role) => role.key === 'super-admin');
const report = (seed) => `/dashboard/reports/kitchen-speed?outlet_id=${seed.outlet_id}`;

test.describe('kitchen speed report: handover and time limit', () => {
    test('the median counts handed-over orders; late and never handed over left by the time limit', { tag: ['@BR-3', '@BR-4'] }, async ({ asRole, arrange }) => {
        const seed = arrange('queue.metric-seed', { kind: 'handover' });
        const page = await asRole(superAdmin);

        await page.goto(report(seed));

        const section = page.getByRole('region', { name: 'Nomor antrean' });
        await expect(section).toContainText('Median siap sampai diserahkan');
        await expect(section.getByText('11,0 menit', { exact: true })).toBeVisible();
        await expect(section).toContainText('Keluar karena batas waktu');
        await expect(section.getByText('2 dari 3 (67%)', { exact: true })).toBeVisible();
        await expect(section.getByText('Memakai batas waktu saat ini (15 menit).', { exact: true })).toBeVisible();
    });
});
