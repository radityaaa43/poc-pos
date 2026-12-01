import { test, expect } from '../../support/fixtures.js';
import { roles } from '../../support/roles.js';
import { sentWith, setUpPrintDevice } from '../../support/kitchen.js';
import { fakePrinter, INIT } from '../../support/webusb.js';

const cashier = roles.find((role) => role.key === 'cashier');

// ESC/POS "GS ! n" character sizes (resources/js/Utils/escpos.js).
const TRIPLE = [0x1d, 0x21, 0x22];
const DOUBLE = [0x1d, 0x21, 0x11];
const NORMAL = [0x1d, 0x21, 0x00];

test.describe('queue number: kitchen', () => {
    test.describe.configure({ timeout: 240_000 });

    // Every step starts and leaves the outlet with the queue never set up: other steps share the database.
    test.beforeEach(({ arrange }) => arrange('queue.reset', {}));
    test.afterEach(({ arrange }) => arrange('queue.reset', {}));

    test('a numbered sale leads its kitchen card and ticket with the number, and an unnumbered one looks as before', { tag: ['@REQ-012-AC-12'] }, async ({ asRole, arrange, uniq }) => {
        arrange('open-shift', { cash: 100000 });
        const page = await asRole(cashier);
        await fakePrinter(page);
        // The print device is named first: it prints only what reaches the kitchen after it was named.
        await setUpPrintDevice(page, uniq('Dapur'));

        const plain = arrange('kitchen-sale', { prefix: uniq('Biasa') }); // sold while the queue is off
        arrange('queue.setting', { queue_enabled: 1, queue_prefix: 'A', queue_digits: 3 });
        const numbered = arrange('queue.hold', { seq: 1 });

        const card = page.locator('article', { hasText: numbered.invoice });
        const number = card.getByText('Nomor antrean A001', { exact: true });
        const heading = card.getByRole('heading', { name: numbered.invoice, exact: true });
        await expect(number).toBeVisible({ timeout: 30_000 });
        await expect(heading).toBeVisible();
        // Large (twice the heading) and above the order's name.
        await expect(number).toHaveCSS('font-size', '48px');
        await expect(heading).toHaveCSS('font-size', '24px');
        const [top, below] = [await number.boundingBox(), await heading.boundingBox()];
        expect(top.y + top.height).toBeLessThanOrEqual(below.y);

        const old = page.locator('article', { hasText: plain.invoice });
        await expect(old.getByRole('heading', { name: plain.invoice, exact: true })).toBeVisible();
        await expect(old).toContainText(`1 × ${plain.flagged[0]}`);
        await expect(old).not.toContainText('Nomor antrean');
        await expect(old.locator('header p')).toHaveCount(0);

        await expect.poll(() => sentWith(page, numbered.invoice), { timeout: 30_000 }).toBeDefined();
        const ticket = await sentWith(page, numbered.invoice);
        const start = [...INIT, ...TRIPLE, ...Buffer.from('A001\n'), ...NORMAL, ...DOUBLE, ...Buffer.from(numbered.invoice)];
        expect(ticket.slice(0, start.length)).toEqual(start);

        await expect.poll(() => sentWith(page, plain.invoice), { timeout: 30_000 }).toBeDefined();
        const before = [...INIT, ...DOUBLE, ...Buffer.from(plain.invoice)];
        expect((await sentWith(page, plain.invoice)).slice(0, before.length)).toEqual(before);
    });
});
