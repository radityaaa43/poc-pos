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

        // Only these three mean the submit was answered: the password step-up, the dialog's refusal alert, or the
        // server's success flash. The sale's own "Belum Lunas" shows before the confirm and settles nothing.
        const stepUp = boss.getByRole('heading', { name: 'Konfirmasi Password' });
        const settled = stepUp
            .or(boss.getByRole('dialog', { name: 'Konfirmasi Pembayaran' }).getByRole('alert'))
            .or(boss.getByText(/berhasil dikonfirmasi/));
        await expect(settled).toBeVisible();

        if (!(await stepUp.isVisible())) return received;

        await boss.getByPlaceholder('Masukkan password Anda').fill('password');
        await boss.getByRole('button', { name: 'Lanjutkan' }).click();
        await expect(stepUp).toHaveCount(0);
    }

    throw new Error('the transfer confirm never settled');
}
