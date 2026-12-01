import { afterEach, beforeEach, describe, expect, it } from "vitest";
import { render, screen } from "@testing-library/react";
import i18n from "@/i18n";
import CashRoundingMetric from "./CashRoundingMetric";

const metric = {
    state: "on",
    started_on: "2026-11-05",
    after_days: 11,
    before: { shifts: 2, average_difference: 2000, with_difference: 1 },
    after: { shifts: 0, average_difference: null, with_difference: null },
};

// Cells of a table row, with the currency's non-breaking space read as a plain one.
const cells = (name) =>
    Array.from(screen.getByRole("rowheader", { name }).parentElement.querySelectorAll("td"), (cell) =>
        cell.textContent.replace(/\s/g, " ")
    );

beforeEach(() => i18n.changeLanguage("id"));
afterEach(() => i18n.changeLanguage("id"));

describe("CashRoundingMetric", () => {
    it("shows the two periods, a dash for an empty one, the short after period and the outlet count", () => {
        render(<CashRoundingMetric cashRoundingMetric={metric} billRuleOutlets={{ using: 1, total: 2 }} />);

        expect(screen.getByRole("region", { name: "Selisih kas sebelum dan sesudah pembulatan" })).toBeInTheDocument();
        expect(screen.getByText("Pembulatan dimulai 5 November 2026")).toBeInTheDocument();
        expect(screen.getByRole("columnheader", { name: "Sebelum" })).toBeInTheDocument();
        expect(screen.getByRole("columnheader", { name: "Sesudah" })).toBeInTheDocument();
        expect(cells("Shift dihitung")).toEqual(["2", "0"]);
        expect(cells("Rata-rata selisih kas (mutlak)")).toEqual(["Rp 2.000", "-"]);
        expect(cells("Shift dengan selisih")).toEqual(["1", "-"]);
        expect(screen.getByText("Periode sesudah baru 11 hari.")).toBeInTheDocument();
        expect(screen.getByText("Outlet dengan service charge atau PB1 aktif: 1 dari 2")).toBeInTheDocument();
    });

    it("drops the after-period line at 30 days and the outlet line without the figure", () => {
        render(<CashRoundingMetric cashRoundingMetric={{ ...metric, after_days: 30 }} />);

        expect(screen.queryByText(/Periode sesudah baru/)).not.toBeInTheDocument();
        expect(screen.queryByText(/Outlet dengan service charge atau PB1 aktif/)).not.toBeInTheDocument();
    });

    it.each([
        ["off", "Pembulatan tunai tidak aktif di outlet ini."],
        ["unknown", "Tanggal mulai pembulatan tidak diketahui."],
    ])("shows only the sentence when the state is %s", (state, sentence) => {
        const { container } = render(<CashRoundingMetric cashRoundingMetric={{ state }} />);

        expect(container).toHaveTextContent(sentence);
        expect(container.textContent).toBe(sentence);
    });

    it("renders nothing without an outlet", () => {
        const { container } = render(<CashRoundingMetric />);

        expect(container).toBeEmptyDOMElement();
    });

    it("reads in English", async () => {
        await i18n.changeLanguage("en");
        const { rerender, container } = render(
            <CashRoundingMetric cashRoundingMetric={metric} billRuleOutlets={{ using: 1, total: 2 }} />
        );

        for (const text of [
            "Cash difference before and after rounding",
            "Rounding started 5 November 2026",
            "Before",
            "After",
            "Shifts counted",
            "Average cash difference (absolute)",
            "Shifts with a difference",
            "The after period has only 11 days so far.",
            "Outlets with a service charge or PB1 on: 1 of 2",
        ]) {
            expect(screen.getByText(text)).toBeInTheDocument();
        }

        rerender(<CashRoundingMetric cashRoundingMetric={{ state: "off" }} />);
        expect(container).toHaveTextContent("Cash rounding is off at this outlet.");
        rerender(<CashRoundingMetric cashRoundingMetric={{ state: "unknown" }} />);
        expect(container).toHaveTextContent("The cash rounding start date is unknown.");
    });
});
