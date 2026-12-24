import { describe, expect, it } from "vitest";
import { render, screen } from "@testing-library/react";
import PeriodLine from "./PeriodLine";
import i18n from "@/i18n";

describe("PeriodLine", () => {
    it.each([
        [{}, "Periode: semua waktu"],
        [{ start_date: "2026-12-01", end_date: "2026-12-24" }, "Periode: 1 Des 2026 – 24 Des 2026"],
        [{ start_date: "2026-12-01" }, "Periode: sejak 1 Des 2026"],
        [{ end_date: "2026-12-24" }, "Periode: sampai 24 Des 2026"],
        // A hand-edited URL must not crash the page.
        [{ start_date: "abc" }, "Periode: sejak abc"],
    ])("states %o", (filters, text) => {
        render(<PeriodLine filters={filters} />);

        expect(screen.getByText(text)).toBeInTheDocument();
    });

    it("follows the page language", async () => {
        await i18n.changeLanguage("en");
        render(<PeriodLine filters={{}} />);

        expect(screen.getByText("Period: all time")).toBeInTheDocument();
        await i18n.changeLanguage("id");
    });
});
