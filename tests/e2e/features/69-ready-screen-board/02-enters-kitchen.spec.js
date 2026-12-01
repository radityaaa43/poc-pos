import { test, expect } from '../../support/fixtures.js';
import { confirmTransfer } from '../../support/kitchen.js';
import { closeBoard, numbers, openBoard, order } from '../../support/ready-screen.js';

// REQ-012 AC-14: a number shows once its items are in the kitchen, oldest first; an unconfirmed transfer is not.
test.describe('69-ready-screen-board', () => {
    test.describe.configure({ timeout: 120_000 });
    test.afterEach(({ arrange }) => closeBoard(arrange));

    test('numbers appear in the making column oldest first, a transfer only once it is confirmed', { tag: ['@REQ-012-AC-14'] }, async ({ page, browser, arrange, uniq }) => {
        const [token] = openBoard(arrange);
        const later = order(arrange, { prefix: uniq('Baru') });
        const earlier = order(arrange, { prefix: uniq('Lama') });
        arrange('kitchen.set-item', { invoice: earlier.invoice, status: 'accepted', accepted_ago: 300 });
        const transfer = arrange('kitchen-sale', { prefix: uniq('Transfer'), status: 'pending' });

        await page.goto(`/layar/${token}`);
        await expect(numbers(page, 'Sedang dibuat')).toHaveText([earlier.number, later.number]);

        await confirmTransfer(browser, transfer.invoice);
        const { sale } = arrange('queue.state', { invoice: transfer.invoice });
        await expect(numbers(page, 'Sedang dibuat')).toHaveText([earlier.number, later.number, sale.queue_number], { timeout: 12_000 });
    });
});
