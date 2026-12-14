import { test, expect } from '../../support/fixtures.js';
import { closeBoard, openBoard } from '../../support/ready-screen.js';

// REQ-012 AC-25: the screen speaks the language picked when it was made, whatever the browser prefers.
test.describe('69-ready-screen-board', () => {
    test.describe.configure({ timeout: 120_000 });
    test.afterEach(({ arrange }) => closeBoard(arrange));

    test('an English screen is English on an Indonesian browser', { tag: ['@REQ-012-AC-25', '@BR-1'] }, async ({ page, arrange }) => {
        await page.addInitScript(() => localStorage.setItem('i18nextLng', 'id'));
        const [token] = openBoard(arrange, 1, 'en');
        await page.clock.install();
        await page.goto(`/layar/${token}`);

        await expect(page.getByRole('heading', { level: 2 })).toHaveText(['Preparing', 'Ready for pickup']);
        await expect(page.getByRole('button', { name: 'Turn on sound', exact: true })).toBeVisible();

        await page.route('**/layar/*/state', (route) => route.abort());
        await page.clock.runFor(25_000);
        await expect(page.getByRole('alert')).toHaveText('Connection lost, data may be out of date');
    });
});
