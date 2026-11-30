import { test, expect } from '../../support/fixtures.js';
import { roles } from '../../support/roles.js';

const manager = roles.find((role) => role.key === 'manager');
const cashier = roles.find((role) => role.key === 'cashier');

test.describe('95-split-bill-report', () => {
    // BR-1/BR-3: the split share of the paid table bills, in id and en; the cashier is refused.
    test('shows paid and split table bills with the split share, in both languages', { tag: ['@BR-1', '@BR-3'] }, async ({ asRole, arrange }) => {
        const data = arrange('split-bill-metrics');
        const page = await asRole(manager);
        await page.goto('/dashboard/reports/split-bill');
        await page.getByLabel('Bulan').fill(data.month);
        const reload = page.waitForResponse(
            (response) => response.request().method() === 'GET' && response.url().includes('/reports/split-bill'),
        );
        await page.getByRole('button', { name: 'Terapkan' }).click();
        await reload;

        await expect(page.getByRole('main').getByRole('heading', { name: 'Laporan Split Bill' })).toBeVisible();
        await expect(page.getByText('Ringkasan ' + data.month)).toBeVisible();
        const value = (label) => page.locator('dl > div', { hasText: label }).locator('dd');
        await expect(value('Tagihan meja lunas')).toHaveText('2');
        await expect(value('Dibayar dengan split')).toHaveText('1');
        await expect(value('Bagi rata')).toHaveText('1');
        await expect(value('Per item')).toHaveText('0');
        await expect(value('Persentase split')).toHaveText('50,0%');

        // The cashier has no reports-access.
        const refused = await asRole(cashier);
        const response = await refused.request.get('/dashboard/reports/split-bill', { maxRedirects: 0 });
        expect(response.status()).toBe(403);

        // Only the browser's language.
        await page.addInitScript(() => localStorage.setItem('i18nextLng', 'en'));
        await page.goto(`/dashboard/reports/split-bill?month=${data.month}`);
        await expect(page.getByRole('main').getByRole('heading', { name: 'Split Bill Report' })).toBeVisible();
        await expect(page.getByText(`${data.month} summary`)).toBeVisible();
        await expect(page.locator('dl > div', { hasText: 'Split percentage' }).locator('dd')).toHaveText('50.0%');
    });
});
