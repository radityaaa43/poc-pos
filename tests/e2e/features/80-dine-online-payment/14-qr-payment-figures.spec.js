import { test, expect } from '../../support/fixtures.js';
import { role } from '../../support/inventory.js';
import { roles } from '../../support/roles.js';

const URL = '/dashboard/reports/qr-payment';

// REQ-005 success metrics: the QR-payment report counts one month of accepted, settled bills.
test.describe('80-dine-online-payment: QR payment report figures', () => {
    test('a manager sees the month of the arranged outlet with its share, median and double-paid count', { tag: ['@BR-1', '@BR-2'] }, async ({ asRole, arrange }) => {
        // A month no other step shares (400 days ahead), so the figures are exact in the shared database.
        const month = arrange('dine.qr-report', {});

        // Super admin: the arranged outlet is not one a seeded manager is attached to, and an outlet_id it cannot
        // see would redirect instead of rendering the report.
        const page = await asRole(roles.find((role) => role.key === 'super-admin'));
        await page.goto(`${URL}?outlet_id=${month.outlet_id}&month=${month.month}`);

        const card = page.locator('section', { hasText: 'Pembayaran online QR meja' });
        // The card is a description list: each label sits in a dt with its value in the next dd.
        const value = (label) => card.locator('dt').filter({ hasText: new RegExp(`^${label}$`) }).locator('xpath=following-sibling::dd');
        await expect(value('Tagihan QR lunas')).toHaveText(String(month.paid));
        await expect(value('Dibayar online')).toHaveText(String(month.paid_online));
        await expect(value('Porsi online')).toHaveText('75,0%');
        await expect(value('Sampai masuk dapur')).toContainText('10,0');
        await expect(value('Sampai masuk dapur')).toContainText(String(month.timed));
        // The label is the shared late-refund badge text (em dash).
        await expect(value('Bayar ganda — refund manual')).toHaveText(String(month.double_paid));
    });

    // The same permission as the sales report, and labels in both languages (BR-3).
    test('a role without reports access gets a 403 and the report is also in English', { tag: ['@BR-3'] }, async ({ asRole }) => {
        const opname = await asRole(roles.find((entry) => entry.key === 'stock-opname'));
        const denied = await opname.goto(URL);
        expect(denied.status()).toBe(403);

        const page = await asRole(role('manager'));
        await page.context().addInitScript(() => localStorage.setItem('i18nextLng', 'en'));
        // A month no step sells in, so the card shows its empty note whatever earlier folders paid by QR.
        await page.goto(`${URL}?month=2001-01`);
        // The breadcrumb and the card repeat the words; the page heading is the h1 inside main.
        await expect(page.getByRole('main').getByRole('heading', { level: 1, name: 'QR Online Payment' })).toBeVisible();
        // The card heading is always there.
        await expect(page.getByRole('heading', { name: 'Table QR online payment' })).toBeVisible();
        await expect(page.getByText('No paid QR bills this month')).toBeVisible();
    });
});
