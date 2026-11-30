import { test, expect as baseExpect } from '../../support/fixtures.js';
import { roles } from '../../support/roles.js';

// Pages are slow when several agents share one machine: wait longer than the 15 s default.
const expect = baseExpect.configure({ timeout: 30_000 });

const manager = roles.find((role) => role.key === 'manager');

// The last row is this month, as of today: [bills, overdue in rupiah].
async function readThisMonth(page) {
    await page.goto('/dashboard/aging');
    await expect(page.getByRole('heading', { name: 'Tren piutang macet' })).toBeVisible();

    return readTrendRow(page);
}

// Reads the trend without navigating, so a chosen outlet filter stays in place.
async function readTrendRow(page) {
    const row = page.locator('section', { hasText: 'Tren piutang macet' }).locator('tbody tr').last();
    const cells = await row.locator('td').allInnerTexts();

    return {
        count: Number(cells[1]),
        overdue: Number(cells[2].replace(/[^\d]/g, '')),
    };
}

// The second-to-last row is the previous calendar month, the last is this month (as of today).
async function readTrendRows(page) {
    await page.goto('/dashboard/aging');
    await expect(page.getByRole('heading', { name: 'Tren piutang macet' })).toBeVisible();

    const rows = page.locator('section', { hasText: 'Tren piutang macet' }).locator('tbody tr');
    const total = await rows.count();
    const read = async (index) => {
        const cells = await rows.nth(index).locator('td').allInnerTexts();

        return {
            count: Number(cells[1]),
            overdue: Number(cells[2].replace(/[^\d]/g, '')),
        };
    };

    return { previous: await read(total - 2), current: await read(total - 1) };
}

// Sum of the four overdue receivable buckets on the aging page (1-30 Hari to 90+ Hari).
const BUCKET_LABELS = ['1-30 Hari', '31-60 Hari', '61-90 Hari', '90+ Hari'];

async function readOverdueBuckets(page) {
    await page.goto('/dashboard/aging');
    await expect(page.getByText('Aging Piutang Pelanggan')).toBeVisible();

    let sum = 0;
    for (const label of BUCKET_LABELS) {
        // Payables list the same labels first, then receivables: the second match is the receivable bucket.
        const text = await page.getByText(label, { exact: true }).nth(1).locator('xpath=..').innerText();
        sum += Number(/Rp\s*([\d.]+)/.exec(text)[1].replaceAll('.', ''));
    }

    return sum;
}

test.describe('29-receivables', () => {
    test.describe.configure({ timeout: 120_000 });
    test.use({ actionTimeout: 30_000 });

    test('the overdue trend adds a bill once it is past due, whatever month it was sold in', { tag: ['@REQ-007-BR-1'] }, async ({ asRole, arrange, uniq }) => {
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

    test('the outlet picker narrows the trend to that outlet (BR-2) and a role without access gets 403 (BR-3)', { tag: ['@REQ-007-BR-2', '@REQ-007-BR-3'] }, async ({ asRole, arrange }) => {
        // A receivable only in the second outlet: it shows in "all outlets" and not in the E2E outlet.
        arrange('reports.receivable', { outlet: 'other' });

        const page = await asRole(roles.find((role) => role.key === 'super-admin'));
        await page.goto('/dashboard/aging');
        const picker = page.locator('section', { hasText: 'Tren piutang macet' }).getByLabel('Outlet');
        await picker.selectOption({ label: 'Outlet E2E' });
        await page.waitForURL(/outlet_id=/);
        const oneOutlet = await readTrendRow(page);
        await picker.selectOption({ label: 'Semua outlet' });
        await page.waitForURL((url) => !url.search.includes('outlet_id='));
        const allOutlets = await readTrendRow(page);
        expect(allOutlets.overdue - oneOutlet.overdue).toBe(40000);

        const opname = await asRole(roles.find((role) => role.key === 'stock-opname'));
        const response = await opname.goto('/dashboard/aging');
        expect(response.status()).toBe(403);
    });

    test('the trend speaks English too (BR-3)', { tag: ['@REQ-007-BR-3'] }, async ({ asRole }) => {
        const page = await asRole(manager);
        await page.context().addInitScript(() => localStorage.setItem('i18nextLng', 'en'));
        await page.goto('/dashboard/aging');
        await expect(page.getByRole('heading', { name: 'Overdue receivables trend' })).toBeVisible();
        await expect(page.getByText('Past months can change when older sales are corrected.')).toBeVisible();
    });

    test(
        "a payment after the month end leaves that month's row unchanged and reduces this month's (BR-1)",
        { tag: ['@REQ-007-BR-1'] },
        async ({ asRole, arrange, uniq }) => {
            const page = await asRole(manager);
            const before = await readTrendRows(page);

            // A bill due in the previous month, paid in full today — after that month had already ended.
            const now = new Date();
            const previous = new Date(now.getFullYear(), now.getMonth() - 1, 1);
            const dueInPrevious = new Date(previous.getFullYear(), previous.getMonth(), 10);
            const dueDays = Math.round((dueInPrevious - new Date(now.getFullYear(), now.getMonth(), now.getDate())) / 86_400_000);
            const todayIso = `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}-${String(now.getDate()).padStart(2, '0')}`;

            arrange('posops.receivable', {
                total: 60000,
                due_days: dueDays,
                created_days_ago: -dueDays,
                payment_amount: 60000,
                paid_at: todayIso,
                customer: uniq('TrenBayar'),
            });

            const after = await readTrendRows(page);
            expect(after.previous.overdue, 'the past month still counts the bill').toBe(before.previous.overdue + 60000);
            expect(after.current.overdue, 'this month is not raised by the paid bill').toBe(before.current.overdue);
        }
    );

    test("this month's row equals the page's four overdue buckets (BR-2)", { tag: ['@REQ-007-BR-2'] }, async ({ asRole, arrange, uniq }) => {
        const page = await asRole(manager);

        // One bill in each overdue bucket, none due today.
        for (const dueDays of [-10, -45, -75, -120]) {
            arrange('posops.receivable', { total: 10000, due_days: dueDays, customer: uniq('TrenBucket') });
        }

        const buckets = await readOverdueBuckets(page);
        const trend = await readTrendRows(page);
        expect(trend.current.overdue, "this month's row equals the four overdue buckets").toBe(buckets);
    });
});
