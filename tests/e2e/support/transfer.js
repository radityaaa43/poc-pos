import { expect } from '@playwright/test';

// Confirms a pending transfer from its receipt (#507): one wording for the step-up, which answers by GET (a redirect
// to the referer) and closes the dialog, so the loop reopens the receipt and submits again.
export async function confirmTransfer(boss, { url, prefill, amount } = {}) {
    for (let attempt = 0; attempt < 3; attempt += 1) {
        await boss.goto(url);
        await boss.getByRole('button', { name: 'Konfirmasi Bayar' }).click();
        const received = boss.getByLabel('Jumlah diterima');
        await expect(received).toBeVisible();
        if (prefill) await expect(received).toHaveValue(prefill);
        if (amount !== undefined) await received.fill(String(amount));
        await boss.getByRole('button', { name: 'Konfirmasi Lunas' }).click();

        // The submit is answered exactly once: a refusal keeps the dialog open with its alert, while a success or the
        // password step-up leaves the page and the dialog goes with it. The receipt page shows no flash for the
        // server's success message, so the dialog's own outcome is the signal.
        const stepUp = boss.getByRole('heading', { name: 'Konfirmasi Password' });
        const dialog = boss.getByRole('dialog', { name: 'Konfirmasi Pembayaran' });
        await Promise.race([
            dialog.getByRole('alert').waitFor({ state: 'visible', timeout: 20_000 }),
            dialog.waitFor({ state: 'detached', timeout: 20_000 }),
        ]);

        // Inertia's follow-up GET (the receipt or the step-up page) has landed before we decide which one it is.
        await boss.waitForLoadState('networkidle');

        if (!(await stepUp.isVisible())) return received;

        await boss.getByPlaceholder('Masukkan password Anda').fill('password');
        await boss.getByRole('button', { name: 'Lanjutkan' }).click();
        await expect(stepUp).toHaveCount(0);
    }

    throw new Error('the transfer confirm never settled');
}
