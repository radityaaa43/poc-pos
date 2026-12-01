// Shared by the steps that read the payment fee on the profit report (REQ-013).
import { createHash } from 'node:crypto';
import { expect } from '../../support/fixtures.js';

export const feeTitle = 'Biaya transaksi pembayaran';
export const netTitle = 'Laba bersih (sebelum pajak penghasilan)';

// A fresh selling outlet with the super-admin's shift open in it. rates: "qris:0.7:0,bank_transfer:0:1000".
export const openShop = (arrange, rates = '', options = {}) => arrange('paymentfees.shop', { rates, ...options });

export const sell = (arrange, price, pay) => arrange('paymentfees.sale', { price: String(price), pay });

// The signed Midtrans notification for one charge; a split part is charged as `<invoice>-<method>`.
export async function notify({ arrange, request }, shop, sale, transactionStatus, { amount = sale.grand_total, orderId = sale.invoice } = {}) {
    // Public routes share one rate-limit bucket per IP.
    arrange('public.reset-throttle');
    const body = {
        order_id: orderId,
        status_code: '200',
        gross_amount: `${amount}.00`,
        transaction_status: transactionStatus,
        transaction_id: `mid-${orderId}`,
    };
    body.signature_key = createHash('sha512').update(body.order_id + body.status_code + body.gross_amount + shop.server_key).digest('hex');
    const response = await request.post('/api/webhooks/midtrans', { data: body });
    expect(response.status()).toBe(200);
}

// The breakdown row of one method: payments, money received, fee.
export const methodCells = (page, method) => page.getByRole('row').filter({ has: page.getByRole('rowheader', { name: method, exact: true }) }).getByRole('cell');

export async function expectMethod(page, method, payments, received, fee) {
    await expect(methodCells(page, method)).toHaveText([String(payments), received, fee]);
}

// The profit report of the outlet the super-admin's shift is open in.
export async function openReport(asRole, role) {
    const page = await asRole(role);
    await page.goto('/dashboard/reports/profits');

    return page;
}
