import { test, expect } from '../../support/fixtures.js';
import { roles } from '../../support/roles.js';

const manager = roles.find((role) => role.key === 'manager');
const cashier = roles.find((role) => role.key === 'cashier');

test.describe('double PPN report: read-only and access (BR-3, BR-4)', () => {
    test('the page offers no write action and visiting it changes no sale', { tag: ['@BR-3'] }, async ({ asRole, arrange }) => {
        const data = arrange('doublePpn.readonly');
        const page = await asRole(manager);
        const before = arrange('doublePpn.sale-total', { invoice: data.invoice });

        await page.goto('/dashboard/reports/double-ppn');
        await expect(page.getByRole('heading', { name: 'Laporan PPN Ganda' }).first()).toBeVisible();
        // The only control is the period filter: no refund, edit, delete or save action.
        await expect(page.getByRole('button', { name: /Refund|Kembalikan|Ubah|Hapus|Simpan/ })).toHaveCount(0);

        const after = arrange('doublePpn.sale-total', { invoice: data.invoice });
        expect(after.grand_total).toBe(before.grand_total);
    });

    test('reports-access sees it, another role is refused, and both languages render', { tag: ['@BR-4'] }, async ({ asRole, arrange }) => {
        const data = arrange('doublePpn.readonly');
        const page = await asRole(manager);

        await page.goto('/dashboard/reports/double-ppn');
        await expect(page.getByRole('heading', { name: 'Laporan PPN Ganda' }).first()).toBeVisible();
        // The other outlet's sale never reaches this user's page.
        await expect(page.getByText(data.other_invoice)).toHaveCount(0);

        // English text, not only Indonesian.
        await page.evaluate(() => localStorage.setItem('i18nextLng', 'en'));
        await page.reload();
        await expect(page.getByRole('heading', { name: 'Double PPN Report' }).first()).toBeVisible();
        // BR-5: the detection limit is stated in English too.
        await expect(page.getByTestId('double-ppn-limit')).toHaveText(
            "Computed with today's product tax settings; 'Needs checking' rows have no exact amount.",
        );

        // A cashier has no reports-access and is refused in place.
        const refused = await asRole(cashier);
        const response = await refused.request.get('/dashboard/reports/double-ppn', { maxRedirects: 0 });
        expect(response.status()).toBe(403);
    });
});
