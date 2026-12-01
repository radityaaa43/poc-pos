import { test, expect } from '../../support/fixtures.js';
import { signIn } from '../../support/platform.js';

const CATEGORIES = [
    'Electricity and water', 'Gas and fuel', 'Cleaning', 'Maintenance and repairs',
    'Transport', 'Packaging and supplies', 'Marketing', 'Other',
];

test.describe('100-daily-expenses', () => {
    test('the daily expenses page is also in English', { tag: ['@REQ-013-AC-32'] }, async ({ page, arrange, uniq }) => {
        const { email } = arrange('expenses.setup');
        // Sign in first: the login helper reads the Indonesian login page.
        await signIn(page, email);
        await page.addInitScript(() => localStorage.setItem('i18nextLng', 'en'));
        await page.goto('/dashboard/expenses');

        // The page's own heading: the top bar repeats the title as a second h1.
        await expect(page.getByRole('main').getByRole('heading', { name: 'Daily Expenses', exact: true })).toBeVisible();
        await expect(page.locator('nav.dashboard-scrollbar').getByRole('link', { name: 'Daily Expenses', exact: true })).toBeVisible();
        await expect(page.locator('label[for="outlet_id"]')).toHaveText('Outlet');
        await expect(page.getByLabel('Month', { exact: true })).toBeVisible();
        await expect(page.locator('label[for="category"]')).toHaveText('Category');
        await expect(page.locator('label[for="status"]')).toHaveText('Status');
        await expect(page.locator('#category option')).toHaveText(['All categories', ...CATEGORIES]);
        await expect(page.locator('#status option')).toHaveText(['All statuses', 'Recorded', 'Voided']);
        await expect(page.getByText('Month total', { exact: true })).toBeVisible();
        await expect(page.getByText('No daily expenses this month yet.')).toBeVisible();

        const form = page.locator('form', { has: page.getByRole('button', { name: 'Record expense', exact: true }) });
        await expect(form.getByRole('heading', { name: 'Record a new expense' })).toBeVisible();
        await expect(form.getByLabel('Date', { exact: true })).toBeVisible();
        await expect(form.locator('#expense_category option')).toHaveText(['Choose a category', ...CATEGORIES]);
        await expect(form.getByText('This expense does not change the cashier\'s cash drawer.')).toBeVisible();

        const note = uniq('english');
        await form.getByLabel('Amount (Rp)').fill('25000');
        await form.getByLabel('Category').selectOption({ label: 'Gas and fuel' });
        await form.getByLabel('Note (optional)').fill(note);
        await form.getByRole('button', { name: 'Record expense', exact: true }).click();

        const row = page.getByRole('listitem').filter({ hasText: note });
        await expect(row).toContainText('Gas and fuel');
        await expect(row.getByText('Recorded', { exact: true })).toBeVisible();
    });
});
