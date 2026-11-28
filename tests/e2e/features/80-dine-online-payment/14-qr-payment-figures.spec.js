import { test, expect } from '../../support/fixtures.js';
import { role } from '../../support/inventory.js';

const URL = '/dashboard/reports/qr-payment';

// REQ-005 success metrics: the QR-payment report counts one month of accepted, settled bills.
test.describe('80-dine-online-payment: QR payment report figures', () => {
    test('a manager sees the month of the arranged outlet with its share, median and double-paid count', async ({ asRole, arrange }) => {
        // A month no other step shares (400 days ahead), so the figures are exact in the shared database.
        const month = arrange('dine.qr-report', {});

        const page = await asRole(role('manager'));
        await page.goto(`${URL}?outlet_id=${month.outlet_id}&month=${month.month}`);

        const card = page.locator('section', { hasText: 'Pembayaran online QR meja' });
        // The card is a description list: each label sits in a dt with its value in the next dd.
        const value = (label) => card.locator('dt').filter({ hasText: new RegExp(`^${label}$`) }).locator('xpath=following-sibling::dd');
        await expect(value('Tagihan QR lunas')).toHaveText(String(month.paid));
        await expect(value('Dibayar online')).toHaveText(String(month.paid_online));
        await expect(value('Porsi online')).toHaveText('75,0%');
        await expect(value('Sampai masuk dapur')).toContainText('10,0');
        await expect(value('Sampai masuk dapur')).toContainText(String(month.timed));
        await expect(value('Bayar ganda')).toHaveText(String(month.double_paid));
    });
});
