import { describe, expect, it } from "vitest";
import { render, screen } from "@testing-library/react";
import InputError from "./InputError";

describe("InputError", () => {
    it("renders the message", () => {
        render(<InputError message="The name is required." />);

        expect(screen.getByText("The name is required.")).toBeInTheDocument();
    });

    it("renders nothing when the message is empty", () => {
        const { container } = render(<InputError message="" />);

        expect(container).toBeEmptyDOMElement();
    });
});
