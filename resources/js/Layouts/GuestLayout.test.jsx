import { describe, expect, it, vi } from "vitest";
import { render, screen } from "@testing-library/react";
import GuestLayout from "./GuestLayout";

let storeProfile;

vi.mock("@inertiajs/react", () => ({ usePage: () => ({ props: { storeProfile } }) }));

describe("GuestLayout", () => {
    it("shows the store's logo and name", () => {
        storeProfile = { name: "Toko Maju", logo: "/storage/logo.png" };
        render(<GuestLayout>struk</GuestLayout>);

        expect(screen.getByText("Toko Maju")).toBeInTheDocument();
        expect(document.querySelector("img")).toHaveAttribute("src", "/storage/logo.png");
        expect(screen.getByRole("main")).toHaveTextContent("struk");
    });

    it("shows the store's initial when it has no logo", () => {
        storeProfile = { name: "Toko Maju", logo: null };
        render(<GuestLayout>struk</GuestLayout>);

        expect(screen.getByText("T")).toBeInTheDocument();
        expect(document.querySelector("img")).not.toBeInTheDocument();
    });
});
