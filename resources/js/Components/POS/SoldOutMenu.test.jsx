import { describe, it, expect, vi, beforeAll } from "vitest";
import { render, screen } from "@testing-library/react";
import i18n from "@/i18n";
import SoldOutMenu from "./SoldOutMenu";

vi.mock("@inertiajs/react", () => ({ router: {} }));
vi.mock("@/Utils/Permission", () => ({ default: () => true }));

beforeAll(() => i18n.changeLanguage("id"));

describe("SoldOutMenu", () => {
    it("is a named 44px button", () => {
        render(<SoldOutMenu product={{ id: 1, title: "Kopi" }} />);

        expect(screen.getByRole("button", { name: i18n.t("pos.soldOutToday.actions") })).toHaveClass("min-h-11", "min-w-11");
    });
});
