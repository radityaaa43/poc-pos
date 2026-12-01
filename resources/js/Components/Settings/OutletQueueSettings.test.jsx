import { afterAll, beforeEach, describe, expect, it } from "vitest";
import { useState } from "react";
import { render, screen } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import i18n from "@/i18n";
import OutletQueueSettings from "./OutletQueueSettings";

const defaults = { queue_enabled: false, queue_prefix: "", queue_digits: 3, queue_reset_time: "00:00", queue_ready_minutes: 15, queue_chime: true };
let latest;

function Form({ errors }) {
    const [value, setValue] = useState(defaults);
    latest = value;
    return <OutletQueueSettings value={value} errors={errors} onChange={(key, next) => setValue((current) => ({ ...current, [key]: next }))} />;
}

const box = (name) => screen.getByRole("checkbox", { name });

describe("OutletQueueSettings", () => {
    beforeEach(() => i18n.changeLanguage("id"));
    afterAll(() => i18n.changeLanguage("id"));

    it("shows the defaults: off, no prefix, 3 digits, reset 00:00, 15 minutes, chime on", () => {
        render(<Form />);

        expect(screen.getByRole("heading", { name: "Layar Pesanan Siap" })).toBeInTheDocument();
        expect(box("Beri nomor antrean untuk pesanan di kasir")).not.toBeChecked();
        expect(screen.getByLabelText("Awalan")).toHaveValue("");
        expect(screen.getByLabelText("Awalan")).toHaveAccessibleDescription("0 sampai 2 huruf");
        expect(screen.getByRole("combobox", { name: "Jumlah digit" })).toHaveDisplayValue("3");
        expect(screen.getByLabelText("Jam reset harian")).toHaveValue("00:00");
        expect(screen.getByRole("spinbutton", { name: "Batas waktu Siap diambil (menit)" })).toHaveValue(15);
        expect(box("Bunyi saat pesanan siap")).toBeChecked();
        expect(screen.getByText("Contoh nomor: 001")).toHaveAttribute("aria-live", "polite");
    });

    it("previews the number as the format changes and reports real booleans", async () => {
        render(<Form />);

        await userEvent.type(screen.getByLabelText("Awalan"), "ab");
        await userEvent.selectOptions(screen.getByRole("combobox", { name: "Jumlah digit" }), "4");
        await userEvent.click(box("Beri nomor antrean untuk pesanan di kasir"));
        await userEvent.click(box("Bunyi saat pesanan siap"));

        expect(screen.getByText("Contoh nomor: AB0001")).toBeInTheDocument();
        expect(latest).toMatchObject({ queue_prefix: "AB", queue_digits: "4", queue_enabled: true, queue_chime: false });
    });

    it("shows the server's message under the field", () => {
        const message = "Awalan nomor antrean harus 0 sampai 2 huruf.";
        render(<Form errors={{ queue_prefix: message, queue_digits: "Jumlah digit harus 2 sampai 4." }} />);

        expect(screen.getByText(message)).toBeInTheDocument();
        expect(screen.getByRole("combobox", { name: "Jumlah digit" })).toHaveAccessibleDescription("Jumlah digit harus 2 sampai 4.");
    });

    it("reads in English too", async () => {
        await i18n.changeLanguage("en");
        render(<Form />);

        expect(screen.getByRole("heading", { name: "Order-ready display" })).toBeInTheDocument();
        expect(screen.getByText("Example number: 001")).toBeInTheDocument();
    });
});
