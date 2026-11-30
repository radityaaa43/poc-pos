import { expect } from '@playwright/test';

/**
 * Runs one step-up-protected submit (#427 A6). `open` brings the form or dialog back, `submit` sends it, and
 * `settled` returns a locator that proves the request answered (a status line, an alert, a flash). The password
 * page answers by GET — a redirect to the referer — so an attempt that lands there closes the dialog; the loop
 * reopens and submits again, at most three times.
 */
export async function submitWithStepUp(page, { open, submit, settled }) {
    const stepUp = page.getByRole('heading', { name: 'Konfirmasi Password' });

    for (let attempt = 0; attempt < 3; attempt += 1) {
        await open();
        await submit();
        await expect(stepUp.or(settled())).toBeVisible();

        if (!(await stepUp.isVisible())) return;

        await page.getByPlaceholder('Masukkan password Anda').fill('password');
        await page.getByRole('button', { name: 'Lanjutkan' }).click();
        await expect(stepUp).toHaveCount(0);
    }

    throw new Error('the step-up submit never settled');
}
