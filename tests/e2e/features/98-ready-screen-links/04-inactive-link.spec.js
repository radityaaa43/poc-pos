import { randomBytes } from 'node:crypto';
import { test, expect } from '../../support/fixtures.js';

// REQ-012 AC-26: a wrong or revoked link shows one line and no data, is not cached or indexed, and guessing is limited.
test.describe('order-ready screens: a dead link', () => {
    test.setTimeout(240_000);

    const clean = ({ arrange }) => {
        arrange('screen.reset', {});
        arrange('queue.reset', {});
    };
    test.beforeEach(clean);
    test.afterEach(clean);

    test('a wrong or revoked link shows only that the screen is not active', { tag: ['@REQ-012-AC-26'] }, async ({ page, arrange }) => {
        arrange('screen.setting', { enabled: 1 });
        const revoked = arrange('screen.create', { revoked: 1 }).tokens[0];
        const token = arrange('screen.create', {}).tokens[0];
        const wrong = (token[0] === '0' ? '1' : '0') + token.slice(1);
        const guarded = (response) => {
            expect(response.headers()['cache-control']).toContain('no-store');
            expect(response.headers()['x-robots-tag']).toContain('noindex');
        };

        for (const dead of [wrong, revoked]) {
            const shown = await page.goto(`/layar/${dead}`);
            expect(shown.status()).toBe(404);
            guarded(shown);
            await expect(page.getByRole('main')).toHaveText('Layar ini sudah tidak aktif / This screen is no longer active');

            const state = await page.request.get(`/layar/${dead}/state`);
            expect(state.status()).toBe(404);
            expect(await state.json()).toEqual({ state: 'inactive' });
            guarded(state);
        }

        const guess = randomBytes(32).toString('hex');
        const statuses = [];
        for (let attempt = 0; attempt < 11; attempt += 1) {
            const response = await page.request.get(`/layar/${guess}/state`);
            guarded(response);
            statuses.push(response.status());
        }
        expect(statuses).toEqual([...Array(10).fill(404), 429]);

        const live = await page.request.get(`/layar/${token}/state`);
        expect(live.status()).toBe(200);
        guarded(live);
        expect(Object.keys(await live.json()).sort()).toEqual(['chime', 'clock', 'outlet', 'preparing', 'preparing_more', 'ready', 'ready_more', 'state']);
    });
});
