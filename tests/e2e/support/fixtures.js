import { test as base, expect } from '@playwright/test';
import { arrange } from './arrange.js';
import { authFile } from './roles.js';

export { expect };

export const test = base.extend({
    // A page already logged in as the given role (role object from roles.js).
    asRole: async ({ browser }, use) => {
        const contexts = [];
        await use(async (role) => {
            const context = await browser.newContext({ storageState: authFile(role), locale: 'id-ID', serviceWorkers: 'block' });
            contexts.push(context);

            return context.newPage();
        });
        await Promise.all(contexts.map((context) => context.close()));
    },

    arrange: async ({}, use) => use(arrange),

    // The UI speaks the signed-in user's saved language (#761), not the browser's. Switch a shared role
    // account to `locale` for one step; the account goes back to id (the column default) after the step.
    setLocale: async ({}, use) => {
        const switched = new Set();
        await use((role, locale) => {
            arrange('platform.locale', { email: role.email, locale });
            switched.add(role.email);
        });
        switched.forEach((email) => arrange('platform.locale', { email }));
    },

    // Unique, readable value for data a step creates, so reruns and shards never collide.
    uniq: async ({}, use) => use((prefix) => `${prefix}-${Date.now().toString(36)}${Math.random().toString(36).slice(2, 6)}`),
});
