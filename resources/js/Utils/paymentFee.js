// A payment's fee, for the example on the rate screen. Mirrors App\Support\PaymentFee.
export function computeFee(amount, ratePercent, fixedAmount) {
    // Hundredths of a percent keep the money math in integers.
    const basisPoints = Math.round(Number(ratePercent) * 100);

    return Math.floor((amount * basisPoints + 5000) / 10000) + Number(fixedAmount);
}
