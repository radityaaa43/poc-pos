import { test, expect } from '../../support/fixtures.js';
import { roles } from '../../support/roles.js';

const superAdmin = roles.find((role) => role.key === 'super-admin');
const report = (seed) => `/dashboard/reports/kitchen-speed?outlet_id=${seed.outlet_id}`;

test.describe('kitchen speed report: queue section in English', () => {
    test('every queue text is shown in English', { tag: ['@BR-5'] }, async ({ asRole, arrange }) => {
        const seed = arrange('queue.metric-seed', { kind: 'coverage' });
        const page = await asRole(superAdmin);
        await page.goto(report(seed));
        await page.evaluate(() => localStorage.setItem('i18nextLng', 'en'));
        await page.reload();

        const section = page.getByRole('region', { name: 'Queue numbers' });
        const texts = [
            'Number coverage', '3 of 4 orders (75%)', 'Median ready to handed over', 'Left by the time limit',
            'Uses the current time limit (15 min).',
        ];
        for (const text of texts) {
            await expect(section.getByText(text, { exact: true })).toBeVisible();
        }
    });
});
