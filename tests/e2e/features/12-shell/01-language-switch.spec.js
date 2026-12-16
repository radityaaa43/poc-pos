import { test, expect as baseExpect } from '../../support/fixtures.js';
import { signIn } from '../../support/platform.js';

// Pages here are slow to answer on a shared machine: wait longer than the 15 s default.
const expect = baseExpect.configure({ timeout: 45_000 });
test.use({ actionTimeout: 60_000, navigationTimeout: 60_000 });

test.describe('language switch', () => {
    test.setTimeout(240_000);

    test('the header offers Indonesian and English', async ({ page, arrange }) => {
        const { email } = arrange('platform.user');
        await signIn(page, email);
        await page.goto('/dashboard');

        const switcher = page.getByTitle('Change Language');
        await expect(switcher).toContainText('ID');
        await switcher.click();
        await expect(page.getByRole('menuitem', { name: /Indonesia/ })).toBeVisible();
        await expect(page.getByRole('menuitem', { name: /English/ })).toBeVisible();
    });

    test('choosing English switches the page and is remembered for the user', async ({ page, arrange }) => {
        const { email } = arrange('platform.user');
        await signIn(page, email);
        await page.goto('/dashboard');

        await page.getByTitle('Change Language').click();
        await page.getByRole('menuitem', { name: /English/ }).click();
        await expect(page.getByTitle('Change Language')).toContainText('EN');
        await expect(page.getByRole('button', { name: 'Guided Tour' })).toBeVisible();

        // Signing in again keeps English. A guest has no saved language, so the login form is Indonesian; after
        // the sign-in the app reloads itself into the user's saved English (#761). Wait for that reload.
        await page.context().clearCookies();
        await signIn(page, email);
        await expect(page.locator('html')).toHaveAttribute('lang', 'en');
        await page.goto('/dashboard');
        await expect(page.getByTitle('Change Language')).toContainText('EN');
        await expect(page.getByRole('button', { name: 'Guided Tour' })).toBeVisible();
    });
});
