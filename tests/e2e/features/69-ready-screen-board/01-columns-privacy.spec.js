import { test, expect } from '../../support/fixtures.js';
import { closeBoard, numbers, openBoard, order } from '../../support/ready-screen.js';

// REQ-012 AC-13: two columns of queue numbers, and nothing about the order behind a number, on the page or on the wire.
test.describe('69-ready-screen-board', () => {
    test.describe.configure({ timeout: 120_000 });
    test.afterEach(({ arrange }) => closeBoard(arrange));

    test('the screen and its answers hold queue numbers only', { tag: ['@REQ-012-AC-13', '@BR-9'] }, async ({ page, arrange, uniq }) => {
        const [token] = openBoard(arrange);
        const sale = order(arrange, { prefix: uniq('Rahasia'), pay_later: 1 });

        await page.goto(`/layar/${token}`);

        await expect(numbers(page, 'Sedang dibuat')).toHaveText([sale.number]);
        await expect(page.getByRole('heading', { level: 2 })).toHaveText(['Sedang dibuat', 'Siap diambil']);
        await expect(page.getByRole('heading', { level: 1 })).toHaveText('Outlet E2E');
        await expect(page.getByText(/^Diperbarui \d{2}:\d{2}$/)).toBeVisible();
        const answer = await (await page.request.get(`/layar/${token}/state`)).json();
        expect(Object.keys(answer)).toEqual(['state', 'outlet', 'clock', 'preparing', 'ready', 'preparing_more', 'ready_more', 'chime']);
        const seen = `${await page.locator('body').innerText()}\n${JSON.stringify(answer)}`;
        for (const hidden of [sale.invoice, sale.flagged[0], 'Bayar belakangan e2e', 'E2E Cashier', 'Rp', 'unpaid']) {
            expect(seen).not.toContain(hidden);
        }
    });
});
