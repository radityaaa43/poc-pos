import { test, expect as baseExpect } from '../../support/fixtures.js';
import { roles } from '../../support/roles.js';

// Pages are slow when several agents share one machine: wait longer than the 15 s default.
const expect = baseExpect.configure({ timeout: 30_000 });

const manager = roles.find((role) => role.key === 'manager');

// The last row is this month, as of today: [bills, overdue in rupiah].
async function readThisMonth(page) {
    await page.goto('/dashboard/aging');
    await expect(page.getByRole('heading', { name: 'Tren piutang macet' })).toBeVisible();
    const row = page.locator('section', { hasText: 'Tren piutang macet' }).locator('tbody tr').last();
    const cells = await row.locator('td').allInnerTexts();

    return {
        count: Number(cells[1]),
        overdue: Number(cells[2].replace(/[^\d]/g, '')),
    };
}

test.describe('29-receivables', () => {
    test.describe.configure({ timeout: 120_000 });
    test.use({ actionTimeout: 30_000 });

    test('the overdue trend adds a bill once it is past due, whatever month it was sold in', async ({ asRole, arrange, uniq }) => {
        const page = await asRole(manager);
        const before = await readThisMonth(page);

        // Not yet overdue: due in the future.
        arrange('posops.receivable', { total: 30000, due_days: 5, customer: uniq('TrenNanti') });
        expect((await readThisMonth(page)).count, 'not yet due').toBe(before.count);

        // Overdue and sold this month, plus one sold two months ago with an older due date: both count today.
        arrange('posops.receivable', { total: 40000, due_days: -3, customer: uniq('TrenKini') });
        arrange('posops.receivable', { total: 50000, due_days: -70, created_days_ago: 70, customer: uniq('TrenLama') });

        const after = await readThisMonth(page);
        expect(after.count, 'overdue bills').toBe(before.count + 2);
        expect(after.overdue, 'overdue amount').toBe(before.overdue + 90000);
    });
});
