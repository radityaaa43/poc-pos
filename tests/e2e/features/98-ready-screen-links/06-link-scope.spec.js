import { test, expect } from '../../support/fixtures.js';

// REQ-012 AC-30, AC-26: a screen link reads its own outlet and opens nothing else in the app.
test.describe('order-ready screens: what a link opens', () => {
    test.setTimeout(240_000);

    const outlets = [{ code: 'SCRA' }, { code: 'SCRB' }];
    test.beforeEach(({ arrange }) => {
        for (const own of outlets) {
            arrange('screen.outlet', own);
            arrange('screen.reset', own);
            arrange('screen.setting', { ...own, enabled: 1 });
        }
    });
    test.afterEach(({ arrange }) => {
        for (const own of outlets) {
            arrange('screen.reset', own);
            arrange('screen.setting', { ...own, enabled: 0 });
            arrange('screen.outlet', { ...own, is_active: 0, is_sales_enabled: 0 });
        }
    });

    test('a link shows its own outlet and gives no way into the app', { tag: ['@REQ-012-AC-30', '@REQ-012-AC-26'] }, async ({ page, arrange }) => {
        const [first, second] = outlets.map((own) => arrange('screen.create', own).tokens[0]);

        await page.goto(`/layar/${first}`);
        await expect(page.getByRole('heading', { name: 'Outlet SCRA', exact: true, level: 1 })).toBeVisible();
        await expect(page.getByText('Outlet SCRB')).toHaveCount(0);
        expect((await (await page.request.get(`/layar/${first}/state`)).json()).outlet).toBe('Outlet SCRA');
        expect((await (await page.request.get(`/layar/${second}/state`)).json()).outlet).toBe('Outlet SCRB');

        const headers = { Authorization: `Bearer ${first}`, Cookie: `token=${first}` };
        for (const path of ['/dashboard', '/dashboard/kitchen']) {
            const response = await page.request.get(`${path}?token=${first}`, { headers, maxRedirects: 0 });
            expect(response.status()).toBe(302);
            expect(response.headers().location).toContain('/login');
        }
        const api = await page.request.get(`/api/v1/settings/outlets?token=${first}`, {
            headers: { ...headers, Accept: 'application/json' }, maxRedirects: 0,
        });
        expect(api.status()).toBe(401);
    });
});
