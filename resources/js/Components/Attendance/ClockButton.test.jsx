import { describe, it, expect, vi, beforeAll, beforeEach, afterEach } from "vitest";
import { act, render, screen } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import toast from "react-hot-toast";
import { router, usePage } from "@inertiajs/react";
import i18n from "@/i18n";
import ClockButton from "./ClockButton";

vi.mock("@inertiajs/react", () => ({ router: { post: vi.fn() }, usePage: vi.fn() }));
vi.mock("react-hot-toast", () => ({ default: { success: vi.fn(), error: vi.fn() } }));

const outlet = { id: 1, code: "PST", name: "Pusat" };
const as = (auth) => usePage.mockReturnValue({ props: { auth } });
const online = (value) => vi.spyOn(navigator, "onLine", "get").mockReturnValue(value);

beforeAll(() => i18n.changeLanguage("id"));
beforeEach(() => {
    vi.clearAllMocks();
    window.route = (name) => `/${name}`;
    online(true);
});
afterEach(() => vi.restoreAllMocks());

describe("ClockButton", () => {
    it("renders nothing without the attendance prop", () => {
        as({ attendance: null, currentOutlet: outlet });
        render(<ClockButton />);
        expect(screen.queryByTestId("attendance-clock")).toBeNull();
    });

    it("renders nothing without a current outlet", () => {
        as({ attendance: { open: null }, currentOutlet: null });
        render(<ClockButton />);
        expect(screen.queryByTestId("attendance-clock")).toBeNull();
    });

    it("offers only Absen masuk when no entry is open", () => {
        as({ attendance: { open: null }, currentOutlet: outlet });
        render(<ClockButton />);
        expect(screen.getByRole("button", { name: "Absen masuk" })).toBeTruthy();
        expect(screen.queryByRole("button", { name: "Absen pulang" })).toBeNull();
    });

    it("shows the open time and Absen pulang when an entry is open", () => {
        as({ attendance: { open: { outlet: "Pusat", since: "08:02" } }, currentOutlet: outlet });
        render(<ClockButton />);
        expect(screen.getByText("Masuk sejak 08:02")).toBeTruthy();
        expect(screen.getByRole("button", { name: "Absen pulang" })).toBeTruthy();
        expect(screen.queryByRole("button", { name: "Absen masuk" })).toBeNull();
    });

    it("makes buttons at least 44px tall", () => {
        as({ attendance: { open: null }, currentOutlet: outlet });
        render(<ClockButton />);
        expect(screen.getByRole("button", { name: "Absen masuk" }).className).toContain("min-h-[44px]");
    });

    it("refuses offline with a toast and sends no request", async () => {
        online(false);
        as({ attendance: { open: null }, currentOutlet: outlet });
        render(<ClockButton />);
        await userEvent.click(screen.getByRole("button", { name: "Absen masuk" }));
        expect(toast.error).toHaveBeenCalledWith("Absen butuh koneksi internet.");
        expect(router.post).not.toHaveBeenCalled();
    });

    it("posts to clock-in online and disables the button until the request finishes", async () => {
        let finish;
        router.post.mockImplementation((url, data, options) => {
            finish = options.onFinish;
        });
        as({ attendance: { open: null }, currentOutlet: outlet });
        render(<ClockButton />);
        await userEvent.click(screen.getByRole("button", { name: "Absen masuk" }));
        expect(router.post).toHaveBeenCalledWith("/attendance.clock-in", {}, expect.objectContaining({ preserveScroll: true }));
        expect(screen.getByRole("button", { name: "Absen masuk" }).disabled).toBe(true);
        act(() => finish());
        expect(screen.getByRole("button", { name: "Absen masuk" }).disabled).toBe(false);
    });

    it("posts to clock-out when open and toasts the server message", async () => {
        router.post.mockImplementation((url, data, options) => options.onSuccess({ props: { flash: { attendance: { type: "success", message: "Sampai jumpa." } } } }));
        as({ attendance: { open: { outlet: "Pusat", since: "08:02" } }, currentOutlet: outlet });
        render(<ClockButton />);
        await userEvent.click(screen.getByRole("button", { name: "Absen pulang" }));
        expect(router.post).toHaveBeenCalledWith("/attendance.clock-out", {}, expect.any(Object));
        expect(toast.success).toHaveBeenCalledWith("Sampai jumpa.");
    });

    it("toasts a refusal as an error", async () => {
        router.post.mockImplementation((url, data, options) => options.onSuccess({ props: { flash: { attendance: { type: "error", message: "Anda belum absen masuk." } } } }));
        as({ attendance: { open: { outlet: "Pusat", since: "08:02" } }, currentOutlet: outlet });
        render(<ClockButton />);
        await userEvent.click(screen.getByRole("button", { name: "Absen pulang" }));
        expect(toast.error).toHaveBeenCalledWith("Anda belum absen masuk.");
        expect(toast.success).not.toHaveBeenCalled();
    });
});
