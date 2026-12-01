import { expect } from '@playwright/test';

// Confirms a pending transfer from its receipt (#507).
export async function confirmTransfer(boss, { url, prefill, amount } = {}) {
    return submitDialog(boss, url, async (dialog) => {
        const received = dialog.getByLabel('Jumlah diterima');
        await expect(received).toBeVisible();
        if (prefill) await expect(received).toHaveValue(prefill);
        if (amount !== undefined) await received.fill(String(amount));
        await dialog.getByRole('button', { name: 'Konfirmasi Lunas' }).click();

        return received;
    });
}

// Rejects a pending transfer from its receipt, with a reason (#599).
export async function rejectTransfer(boss, { url, reason }) {
    return submitDialog(boss, url, async (dialog) => {
        await dialog.getByRole('button', { name: 'Tolak transfer' }).click();
        await dialog.getByLabel('Alasan penolakan').fill(reason);
        await dialog.getByRole('button', { name: 'Konfirmasi Tolak' }).click();
    });
}

// One wording for the step-up, which answers by GET (a redirect to the referer) and closes the dialog, so the loop
// reopens the receipt and submits again.
async function submitDialog(boss, url, submit) {
    for (let attempt = 0; attempt < 3; attempt += 1) {
        await boss.goto(url);
        await boss.getByRole('button', { name: 'Konfirmasi Bayar' }).click();
        const dialog = boss.getByRole('dialog', { name: 'Konfirmasi Pembayaran' });
        const result = await submit(dialog);

        // The submit is answered exactly once: a refusal keeps the dialog open with its alert, while a success or the
        // password step-up leaves the page and the dialog goes with it.
        const stepUp = boss.getByRole('heading', { name: 'Konfirmasi Password' });
        await Promise.race([
            dialog.getByRole('alert').waitFor({ state: 'visible', timeout: 20_000 }),
            dialog.waitFor({ state: 'detached', timeout: 20_000 }),
        ]);

        // Inertia's follow-up GET (the receipt or the step-up page) has landed before we decide which one it is.
        await boss.waitForLoadState('networkidle');

        if (!(await stepUp.isVisible())) return result;

        await boss.getByPlaceholder('Masukkan password Anda').fill('password');
        await boss.getByRole('button', { name: 'Lanjutkan' }).click();
        await expect(stepUp).toHaveCount(0);
    }

    throw new Error('the transfer dialog never settled');
}
