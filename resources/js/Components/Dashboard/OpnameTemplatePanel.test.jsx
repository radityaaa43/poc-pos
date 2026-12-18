import { beforeEach, describe, expect, it, vi } from "vitest";
import { render, screen, waitFor } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import i18n from "@/i18n";
import OpnameTemplatePanel from "./OpnameTemplatePanel";

const post = vi.fn();
vi.mock("@inertiajs/react", () => ({ router: { post: (...args) => post(...args) } }));

const categories = [{ id: 3, name: "Bahan baku" }];
const sheet = new File(["x"], "hasil.xlsx");

beforeEach(async () => {
    vi.clearAllMocks();
    await i18n.changeLanguage("id");
    globalThis.route = (name, params) =>
        typeof params === "object" ? `/${name}?${new URLSearchParams(params)}` : `/${name}/${params}`;
});

describe("OpnameTemplatePanel", () => {
    it("links the download to the chosen category", async () => {
        render(<OpnameTemplatePanel stockOpnameId={9} categories={categories} />);

        expect(screen.getByRole("link", { name: "Unduh template" })).toHaveAttribute("href", "/stock-opnames.template.download?stockOpname=9");

        await userEvent.selectOptions(screen.getByLabelText("Kategori"), "3");

        expect(screen.getByRole("link", { name: "Unduh template" })).toHaveAttribute("href", expect.stringContaining("category_id=3"));
        expect(screen.getByText(/tulis 0/)).toBeInTheDocument();
    });

    it("sends the chosen file and shows the summary the server flashed", async () => {
        post.mockImplementation((url, data, options) =>
            options.onSuccess({ props: { flash: { success: "2 item diisi, 1 item baru ditambahkan, 1 item selisih belum punya alasan" } } })
        );
        render(<OpnameTemplatePanel stockOpnameId={9} categories={categories} />);

        await userEvent.upload(screen.getByLabelText("Unggah hasil hitung"), sheet);

        expect(post).toHaveBeenCalledWith("/stock-opnames.template.upload/9", { file: sheet }, expect.objectContaining({ forceFormData: true }));
        expect(await screen.findByRole("status")).toHaveTextContent("2 item diisi, 1 item baru ditambahkan, 1 item selisih belum punya alasan");
    });

    it("announces the rejected rows as an error, one line per row", async () => {
        post.mockImplementation((url, data, options) =>
            options.onError({ "rows.3": "Baris 3: ID produk tidak dikenal", "rows.8": "Baris 8: Stok fisik harus bilangan bulat 0 atau lebih" })
        );
        render(<OpnameTemplatePanel stockOpnameId={9} categories={categories} />);

        await userEvent.upload(screen.getByLabelText("Unggah hasil hitung"), sheet);

        const alert = await screen.findByRole("alert");
        expect(alert).toHaveTextContent("Unggahan ditolak. Draft tidak berubah.");
        expect(screen.getAllByRole("listitem").map((item) => item.textContent)).toEqual([
            "Baris 3: ID produk tidak dikenal",
            "Baris 8: Stok fisik harus bilangan bulat 0 atau lebih",
        ]);
        await waitFor(() => expect(screen.queryByRole("status")).toBeNull());
    });

    it("speaks English when the user does", async () => {
        await i18n.changeLanguage("en");
        render(<OpnameTemplatePanel stockOpnameId={9} categories={categories} />);

        expect(screen.getByRole("link", { name: "Download template" })).toBeInTheDocument();
        expect(screen.getByLabelText("Upload count")).toBeInTheDocument();
        expect(screen.getByRole("option", { name: "All categories" })).toBeInTheDocument();
    });
});
