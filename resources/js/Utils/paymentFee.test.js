import { describe, expect, it } from "vitest";
import { computeFee } from "./paymentFee";

describe("computeFee", () => {
    // The same vectors as tests/Unit/PaymentFeeTest.php.
    it.each([
        [100000, "0.70", 0, 700],
        [50, "1.00", 0, 1],
        [49, "1.00", 0, 0],
        [150, "0.70", 0, 1],
        [10000, "0.29", 0, 29],
        [10000, "2.90", 2000, 2290],
        [75000, "0.00", 4000, 4000],
        [12345, "100.00", 0, 12345],
    ])("%i at %s %% + %i is %i", (amount, percent, fixed, fee) => {
        expect(computeFee(amount, percent, fixed)).toBe(fee);
    });
});
