import { test, expect } from '../../support/fixtures.js';
import { roles } from '../../support/roles.js';

const cashier = roles.find((role) => role.key === 'cashier');

test.describe('queue number: receipts', () => {
    test.describe.configure({ timeout: 240_000 });

    // Every step starts and leaves the outlet with the queue never set up: other steps share the database.
    test.beforeEach(({ arrange }) => arrange('queue.reset', {}));
    test.afterEach(({ arrange }) => arrange('queue.reset', {}));

    test('a numbered sale shows its number on the 80 mm and 58 mm receipts, not on the printed A4 invoice or the public invoice page', { tag: ['@REQ-012-AC-04'] }, async ({ asRole, arrange, page: guest }) => {
        arrange('public.reset-throttle');
        arrange('queue.setting', { queue_enabled: 1, queue_prefix: 'A', queue_digits: 3 });
        const { invoice, title } = arrange('queue.hold', { seq: 1 });
        const page = await asRole(cashier);
        await page.context().grantPermissions(['clipboard-read', 'clipboard-write']);
        await page.goto(`/dashboard/transactions/${invoice}/print`);
        const label = page.getByText('Nomor antrean', { exact: true });
        await expect(label.locator('xpath=following-sibling::span')).toHaveText('A001');

        // The A4 invoice as the browser prints it: its own content stays, the on-screen number goes. The PDF
        // invoice is binary and the suite has no PDF text reader, so its text is left to PHPUnit.
        await page.emulateMedia({ media: 'print' });
        await expect(page.getByText(invoice, { exact: true }).first()).toBeVisible();
        await expect(page.getByText(title, { exact: true })).toBeVisible();
        await expect(label).toBeHidden();
        await expect(page.getByText('A001', { exact: true })).toBeHidden();
        await page.emulateMedia({ media: 'screen' });

        // The link Share copies is the public invoice page.
        await page.getByRole('button', { name: 'Share' }).click();
        await expect(page.getByText('Link invoice disalin')).toBeVisible();
        await expect.poll(() => page.evaluate(() => navigator.clipboard.readText())).toContain(`/portal/transactions/${invoice}?token=`);

        for (const size of ['80mm', '58mm']) {
            await page.getByRole('button', { name: `Struk ${size}` }).click();
            await expect(page.getByRole('link', { name: `PDF Struk ${size}` })).toBeVisible();
            await expect(label.locator('xpath=following-sibling::p')).toHaveText('A001');
        }

        await guest.goto(await page.evaluate(() => navigator.clipboard.readText()));
        await expect(guest.getByText(invoice, { exact: true })).toBeVisible();
        await expect(guest.getByText(`${title} x1`)).toBeVisible();
        await expect(guest.getByText('Nomor antrean')).toHaveCount(0);
        await expect(guest.getByText('A001', { exact: true })).toHaveCount(0);
    });
});
