import { describe, expect, it } from "vitest";
import { cashAdjustment, quickCashAmounts } from "./cashRounding";

// The same table as the PHP unit test (tests/Unit/CashRoundingTest).
describe("cashAdjustment", () => {
    it.each([
        [150, 100, 50],
        [149, 100, -49],
        [250, 500, 250],
        [249, 500, 251],
        [47250, 500, 250],
        [47240, 500, -240],
        [49, 100, 51],
        [100, 100, 0],
    ])("%i at unit %i gives %i", (amount, unit, expected) => {
        expect(cashAdjustment(amount, unit)).toBe(expected);
    });

    it("is off for unit 0 and for a non-positive amount", () => {
        expect(cashAdjustment(150, 0)).toBe(0);
        expect(cashAdjustment(0, 100)).toBe(0);
    });
});

describe("quickCashAmounts", () => {
    it("leads with the due and only offers amounts at or above it", () => {
        const amounts = quickCashAmounts(47250);

        expect(amounts[0]).toBe(47250);
        expect(amounts.every((amount) => amount >= 47250)).toBe(true);
    });

    it("has nothing to offer for a zero amount", () => {
        expect(quickCashAmounts(0)).toEqual([]);
    });
});
