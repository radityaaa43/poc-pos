import { describe, expect, it, vi } from "vitest";
import { render, screen } from "@testing-library/react";
import i18n from "@/i18n";
import ResetPassword from "./ResetPassword";

vi.mock("@inertiajs/react", () => ({
    Head: () => null,
    Link: ({ href, children, ...props }) => <a href={href} {...props}>{children}</a>,
    useForm: (data) => ({ data, setData: vi.fn(), post: vi.fn(), processing: false, errors: {}, reset: vi.fn() }),
}));

describe("ResetPassword", () => {
    it("is worded in Indonesian", async () => {
        await i18n.changeLanguage("id");
        render(<ResetPassword token="t" email="ani@example.test" />);

        expect(screen.getByRole("heading", { level: 1, name: "Atur ulang kata sandi" })).toBeInTheDocument();
        expect(screen.getByLabelText("Email")).toHaveValue("ani@example.test");
        expect(screen.getByLabelText("Kata sandi baru")).toBeInTheDocument();
        expect(screen.getByLabelText("Ulangi kata sandi baru")).toBeInTheDocument();
        expect(screen.getByRole("button", { name: "Simpan kata sandi" })).toBeInTheDocument();
    });
});
