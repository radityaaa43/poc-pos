import { afterAll, beforeEach, describe, expect, it, vi } from "vitest";
import { render, screen } from "@testing-library/react";
import i18n from "@/i18n";
import QueueNumberBadge from "./QueueNumber";

const { pageProps } = vi.hoisted(() => ({ pageProps: { flash: {} } }));
vi.mock("@inertiajs/react", () => ({ usePage: () => ({ props: pageProps }) }));

const warning = "Nomor antrean habis, pilih format dengan lebih banyak digit";

describe("QueueNumberBadge", () => {
    beforeEach(() => {
        pageProps.flash = {};
        return i18n.changeLanguage("id");
    });
    afterAll(() => i18n.changeLanguage("id"));

    it("shows the number large, on screen only", () => {
        const { container } = render(<QueueNumberBadge transaction={{ queue_number: "A012" }} />);

        expect(screen.getByText("Nomor antrean")).toBeInTheDocument();
        expect(screen.getByText("A012")).toHaveClass("text-4xl");
        expect(container.firstChild).toHaveClass("print:hidden");
    });

    it("labels it in English too", async () => {
        await i18n.changeLanguage("en");
        render(<QueueNumberBadge transaction={{ queue_number: "A012" }} />);

        expect(screen.getByText("Queue number")).toBeInTheDocument();
    });

    it("shows nothing for a sale without a number", () => {
        const { container } = render(<QueueNumberBadge transaction={{ queue_number: null }} />);

        expect(container).toBeEmptyDOMElement();
    });

    it("tells the cashier when no number was left", () => {
        pageProps.flash = { queueWarning: warning };
        render(<QueueNumberBadge transaction={{ queue_number: null }} />);

        expect(screen.getByRole("status")).toHaveTextContent(warning);
    });
});
