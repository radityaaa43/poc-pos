import { describe, expect, it } from "vitest";
import { render, screen } from "@testing-library/react";
import Checkbox from "./Checkbox";

describe("Checkbox", () => {
    it("is named by its label", () => {
        render(<Checkbox label="Kirim struk" />);

        expect(screen.getByRole("checkbox", { name: "Kirim struk" })).toBeInTheDocument();
    });

    // Pages wrap it in their own <label>: an empty inner label would be invalid and name nothing.
    it("adds no label of its own without one", () => {
        const { container } = render(<label><Checkbox /> Kasir</label>);

        expect(container.querySelectorAll("label")).toHaveLength(1);
        expect(screen.getByRole("checkbox", { name: "Kasir" })).toBeInTheDocument();
    });
});
