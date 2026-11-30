import { test, expect } from '../../support/fixtures.js';
import { roles } from '../../support/roles.js';

const manager = roles.find((role) => role.key === 'manager');
const cashier = roles.find((role) => role.key === 'cashier');

test.describe('48-modifiers: success metrics', () => {
    test.describe.configure({ timeout: 180_000 });

    test('usage per month, an empty month, and line value before and after, with returns and dead sales left out', { tag: ['@BR-1', '@BR-2', '@BR-3', '@BR-4'] }, async ({ asRole, arrange }) => {
        const data = arrange('modifier-metrics');
        const page = await asRole(manager);

        const openPeriod = async (start, end) => {
            await page.goto('/dashboard/reports/modifiers');
            await page.getByLabel('Tanggal mulai').fill(start);
            await page.getByLabel('Tanggal akhir').fill(end);
            const reload = page.waitForResponse(
                (response) => response.request().method() === 'GET' && response.url().includes('/reports/modifiers'),
            );
            await page.getByRole('button', { name: 'Terapkan' }).click();
            await reload;
            await page.waitForLoadState('networkidle');
        };

        // BR-1 and BR-4: February holds three counted lines of the usage menu; the fully returned line and the
        // failed and expired sales in the same month are not counted.
        await openPeriod(data.start, data.end);
        await expect(page.getByRole('heading', { name: 'Pemakaian modifier' })).toBeVisible();
        const monthA = page.getByRole('row').filter({ hasText: data.month_a });
        await expect(monthA).toContainText('33,3% (1 dari 3 baris)');

        // BR-3: a month with no modifier line says so instead of 0%.
        const empty = page.getByRole('row').filter({ hasText: data.month_empty });
        await expect(empty).toContainText('Belum ada penjualan menu ber-modifier');
        await expect(empty).not.toContainText('0,0%');

        // BR-2: the value menu was set up on 2026-04-01: two lines before at 20.000, two after at 25.000; the
        // lines one day outside each window at 90.000 stay out.
        await expect(page.getByRole('heading', { name: 'Nilai baris' })).toBeVisible();
        const valueRow = page.getByRole('row').filter({ hasText: data.value_menu }).getByRole('cell');
        await expect(valueRow).toHaveText([data.value_menu, /Rp\s*20\.000/, /Rp\s*25\.000/, /\+Rp\s*5\.000 \(\+25,0%\)/]);
        await expect(page.getByText('Dibandingkan sejak modifier dipasang pada menu ini')).toBeVisible();
    });

    test('the metrics need reports-access and read in English', { tag: ['@BR-5'] }, async ({ asRole, arrange }) => {
        const data = arrange('modifier-metrics');
        const page = await asRole(manager);
        const period = `/dashboard/reports/modifiers?start_date=${data.month_a}-01&end_date=${data.month_a}-28`;
        await page.goto(period);
        await expect(page.getByRole('heading', { name: 'Pemakaian modifier' })).toBeVisible();
        // The first step's own February sales are still in the shared outlet, so read the shape, not the total.
        await expect(page.getByText(/\d+,\d% \(\d+ dari \d+ baris\)/)).toBeVisible();

        // A cashier has no reports-access: the report is refused in place.
        const refused = await asRole(cashier);
        const response = await refused.request.get('/dashboard/reports/modifiers', { maxRedirects: 0 });
        expect(response.status()).toBe(403);

        // Only the browser's language, as the option report step does.
        await page.addInitScript(() => localStorage.setItem('i18nextLng', 'en'));
        await page.goto(period);
        await expect(page.getByRole('heading', { name: 'Modifier usage' })).toBeVisible();
        await expect(page.getByText(/\d+,\d% \(\d+ of \d+ lines\)/)).toBeVisible();
        await expect(page.getByRole('heading', { name: 'Line value' })).toBeVisible();
    });
});
