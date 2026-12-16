import { readFileSync } from 'node:fs';
import { test, expect } from './fixtures.js';
import { roles } from './roles.js';

// Expected outcome per role and page, reviewed by hand: tests/e2e/role-matrix.expected.json.
const matrix = JSON.parse(readFileSync(new URL('../role-matrix.expected.json', import.meta.url), 'utf8'));

const outcome = (status) => ({ 200: 'allowed', [matrix.refused.status]: 'forbidden' })[status] ?? `HTTP ${status}`;

// Links the third step never requests: file downloads and PDFs (not pages), and the kitchen printer feed.
const skippedLinks = /\/(export|documents)\/|\/import\/template\/|\/kitchen\/print-devices\/[^/]+\/tickets/;

// Known 403s found by the third step: { '<path>': '<issue>' }, one line each with the reason. None today.
const knownForbidden = {};

// Fewest links the third step must find per role: about half of what the first by-hand run found (#766: 90, 57, 8, 1, 0).
// dine-orders opens 4 pages with no link in their content, so only the pages it opened are asserted for it.
const linkFloor = { 'super-admin': 45, manager: 28, cashier: 4, 'stock-opname': 1, 'dine-orders': 0 };

// One step per role: every listed page opens or is refused as the JSON says, and the sidebar shows exactly that menu;
// then every in-page link on a page the role may open opens for that role (#759, #760).
export function roleMatrix(key) {
    const role = roles.find((r) => r.key === key);
    const expected = matrix.roles[key];

    test.describe(`role matrix: ${key}`, () => {
        test('each dashboard page opens or is refused', async ({ asRole }) => {
            test.setTimeout(120_000);
            const page = await asRole(role);

            // Pages are slow on a shared machine: 6 at a time keeps the step well inside its timeout.
            const urls = Object.keys(expected.pages);
            const actual = {};
            for (let i = 0; i < urls.length; i += 6) {
                await Promise.all(urls.slice(i, i + 6).map(async (url) => {
                    // No redirects followed: a refusal must answer in place, not bounce to another page.
                    actual[url] = outcome((await page.request.get(url, { maxRedirects: 0 })).status());
                }));
            }
            expect(actual).toEqual(expected.pages);

            const refused = Object.keys(expected.pages).find((url) => expected.pages[url] === 'forbidden');
            if (refused) {
                const response = await page.goto(refused);
                expect(response.status()).toBe(matrix.refused.status);
                await expect(page).toHaveURL(new RegExp(`${refused}$`));
            }
        });

        test('the sidebar shows exactly the role\'s menu', async ({ asRole }) => {
            const page = await asRole(role);
            await page.goto('/dashboard/access');

            // Links and dropdown buttons, in menu order. The sidebar <nav> has no accessible name.
            const entries = page.locator('nav.dashboard-scrollbar').locator('a, button');
            await expect(entries).toHaveText(expected.sidebar);

            for (const [parent, children] of Object.entries(expected.submenu ?? {})) {
                await page.getByRole('button', { name: parent, exact: true }).click();
                for (const child of children) {
                    await expect(page.getByRole('link', { name: child, exact: true })).toBeVisible();
                }
            }
        });

        test('every in-page link opens for the role', async ({ asRole, arrange, uniq }) => {
            // Nightly and by-hand runs only: opening every page of a role takes minutes, and PRs have a 40-minute budget.
            test.skip(['push', 'pull_request'].includes(process.env.EVENT), 'nightly only (#766)');
            test.setTimeout(900_000);
            // A sent stock transfer, so its detail link is on the transfer list for the roles that may see it (#759).
            const { document } = arrange('inventory.transfer-receiver', { prefix: uniq('Lnk') });

            try {
                const page = await asRole(role);
                const links = new Set();

                const opened = Object.keys(expected.pages).filter((u) => expected.pages[u] === 'allowed');
                for (const url of opened) {
                    expect((await page.goto(url)).status(), url).toBe(200);
                    // Pages render client-side: wait for the layout, then for the page's own requests to settle.
                    await page.locator('main').first().waitFor({ timeout: 15_000 }).catch(() => {});
                    await page.waitForLoadState('networkidle', { timeout: 5_000 }).catch(() => {});

                    // <main> is the page content; the sidebar <nav> is the matrix's other step.
                    const hrefs = await page.locator('main a[href]:not([download])').evaluateAll((as) => as.map((a) => a.href));
                    for (const href of hrefs) {
                        const link = new URL(href);
                        const path = link.pathname + link.search;
                        if (link.origin === new URL(page.url()).origin && link.pathname.startsWith('/dashboard') && !skippedLinks.test(path)) {
                            links.add(path);
                        }
                    }
                }

                // Same as the first step: no redirects followed, 6 at a time.
                const all = [...links];
                const status = {};
                for (let i = 0; i < all.length; i += 6) {
                    await Promise.all(all.slice(i, i + 6).map(async (path) => {
                        status[path] = (await page.request.get(path, { maxRedirects: 0 })).status();
                    }));
                }

                const refused = all.filter((p) => status[p] === matrix.refused.status && !(p.split('?')[0] in knownForbidden));
                const broken = all.filter((p) => status[p] >= 500);
                const report = `${key}: ${opened.length} pages opened, ${all.length} in-page links checked, ${refused.length} refused, ${broken.length} failed`;
                console.log(report);
                test.info().annotations.push({ type: 'links checked', description: report });

                expect({ refused, broken }, report).toEqual({ refused: [], broken: [] });
                expect(all.length, report).toBeGreaterThanOrEqual(linkFloor[key]);
                if (expected.pages['/dashboard/stock-transfers'] === 'allowed') {
                    expect(all.some((p) => /^\/dashboard\/stock-transfers\/\d+$/.test(p)), `no detail link for ${document}`).toBe(true);
                }
            } finally {
                // The receiving warehouse must not outlive the step: other folders list every active warehouse.
                arrange('inventory.transfer-done');
            }
        });
    });
}
