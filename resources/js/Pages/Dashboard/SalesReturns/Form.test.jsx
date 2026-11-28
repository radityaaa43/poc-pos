import { describe, it, expect, vi, beforeEach } from "vitest";
import { render, screen, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import i18n from "@/i18n";
import Form from "./Form";

// A stateful useForm so ticking the box re-renders the page like the real one.
vi.mock("@inertiajs/react", async () => {
    const { useState } = await import("react");
    return {
        Head: () => null,
        Link: ({ children, href }) => <a href={href}>{children}</a>,
        router: { post: vi.fn() },
        useForm: (initial) => {
            const [data, setData] = useState(initial);
            return {
                data,
                setData: (key, value) => setData(typeof key === "string" ? { ...data, [key]: value } : key),
                post: vi.fn(),
                put: vi.fn(),
                processing: false,
                errors: {},
            };
        },
    };
});
vi.mock("@/Layouts/DashboardLayout", () => ({ default: ({ children }) => children }));

const HINT = "Sudah dibuat di dapur: default tidak dikembalikan ke stok";

const detail = (id, title, kitchen_status, restock_default, draft_item = null) => ({
    id,
    qty: 2,
    price: 20000,
    returned_completed_qty: 0,
    remaining_returnable_qty: 2,
    product: { title, barcode: `B${id}` },
    kitchen_status,
    restock_default,
    draft_item,
    exclusive: true,
});

const transaction = (details) => ({
    invoice: "INV-1",
    created_at: "2026-11-25T10:00:00Z",
    grand_total: 20000,
    payment_status: "paid",
    payment_method: "cash",
    customer: null,
    receivable: null,
    details,
});

const renderForm = (details) =>
    render(<Form title="Retur" transaction={transaction(details)} submitRoute="/x" />);

const restockBox = (title) =>
    within(screen.getByText(title).closest("tr")).getByRole("checkbox");

it("lists each line's sold options and note, so two lines of one menu can be told apart", () => {
    renderForm([
        {
            ...detail(1, "Kopi Susu", null, true),
            modifiers: [{ option_name: "Large", price_delta: 5000 }],
            note: "es sedikit",
        },
        { ...detail(2, "Kopi Susu", null, true), modifiers: [], note: null },
    ]);
    const [large, plain] = screen.getAllByText("Kopi Susu").map((title) => within(title.closest("tr")));

    expect(large.getByText("+ Large 5.000")).toBeInTheDocument();
    expect(large.getByText("Catatan: es sedikit")).toBeInTheDocument();
    expect(plain.queryByText(/Large|Catatan/)).not.toBeInTheDocument();
});

beforeEach(async () => {
    globalThis.route = (name) => `/${name}`;
    await i18n.changeLanguage("id");
});

describe("SalesReturns/Form restock default", () => {
    it("follows restock_default per kitchen status", () => {
        renderForm([
            detail(1, "Nasi Goreng", "accepted", true),
            detail(2, "Es Teh", "preparing", false),
            detail(3, "Kopi", "ready", false),
            detail(4, "Roti", "served", true),
            detail(5, "Air Mineral", null, true),
        ]);

        expect(restockBox("Nasi Goreng")).toBeChecked();
        expect(restockBox("Es Teh")).not.toBeChecked();
        expect(restockBox("Kopi")).not.toBeChecked();
        expect(restockBox("Roti")).toBeChecked();
        expect(restockBox("Air Mineral")).toBeChecked();
    });

    it("shows the hint only on preparing and ready items, tied to the checkbox", () => {
        renderForm([
            detail(1, "Nasi Goreng", "accepted", true),
            detail(2, "Es Teh", "preparing", false),
            detail(3, "Kopi", "ready", false),
            detail(4, "Roti", "served", true),
        ]);

        expect(screen.getAllByText(HINT)).toHaveLength(2);
        expect(restockBox("Es Teh")).toHaveAccessibleDescription(HINT);
        expect(restockBox("Kopi")).toHaveAccessibleDescription(HINT);
        expect(restockBox("Nasi Goreng")).not.toHaveAccessibleDescription();
        expect(restockBox("Roti")).not.toHaveAccessibleDescription();
    });

    it("shows no hint on a form that can no longer be edited (a completed return)", () => {
        render(
            <Form
                title="Retur"
                transaction={transaction([detail(2, "Es Teh", "preparing", false)])}
                submitRoute="/x"
                canEdit={false}
            />
        );

        expect(screen.queryByText(HINT)).not.toBeInTheDocument();
    });

    it("lets the person tick the box on a preparing item", async () => {
        renderForm([detail(2, "Es Teh", "preparing", false)]);

        await userEvent.click(restockBox("Es Teh"));

        expect(restockBox("Es Teh")).toBeChecked();
    });

    it("keeps the saved draft choice over the default", () => {
        renderForm([
            detail(1, "Es Teh", "preparing", false, { qty_return: 1, return_reason: "", restock_to_inventory: true }),
            detail(2, "Nasi Goreng", "accepted", true, { qty_return: 1, return_reason: "", restock_to_inventory: false }),
        ]);

        expect(restockBox("Es Teh")).toBeChecked();
        expect(restockBox("Nasi Goreng")).not.toBeChecked();
    });

    it("uses the English hint", async () => {
        await i18n.changeLanguage("en");
        renderForm([detail(2, "Es Teh", "preparing", false)]);

        expect(screen.getByText("Already being made in the kitchen: not restocked by default")).toBeInTheDocument();
    });
});

describe("SalesReturns/Form service and tax share", () => {
    const shareTransaction = (details, billShare) => ({
        ...transaction(details),
        bill_share: billShare,
    });

    const renderShare = (billShare) =>
        render(
            <Form
                title="Retur"
                transaction={shareTransaction([detail(1, "Nasi Goreng", "served", true)], billShare)}
                submitRoute="/x"
            />
        );

    const row = (label) => screen.getByText(label, { exact: true }).closest("div");

    // 5 % service and 10 % PB1 on Rp 20.000: returning 1 of 2 units refunds 10.000 + 500 + 1.050.
    const billShare = {
        base: 20000, service_charge: 1000, service_tax: 0, refundable_line_tax: 2100, refundable_tax: 2100,
        exclusive_base: 20000, returned_exclusive_value: 0, returned_value: 0, returned_total: 0, paid: 23100,
    };

    it("shows the proportional service and tax rows and folds them into the refund", async () => {
        await i18n.changeLanguage("id");
        renderShare(billShare);

        await userEvent.clear(screen.getByRole("spinbutton"));
        await userEvent.type(screen.getByRole("spinbutton"), "1");

        expect(row("Service charge dikembalikan")).toHaveTextContent(/500/);
        expect(row("Pajak dikembalikan")).toHaveTextContent(/1\.050/);
        expect(row("Refund")).toHaveTextContent(/11\.550/);
        expect(row("Nominal retur")).toHaveTextContent(/11\.550/);
        expect(screen.getByText("Pembulatan tunai tidak dikembalikan.")).toBeInTheDocument();
    });

    it("shows the stored amounts of a completed return instead of recomputing the share", async () => {
        await i18n.changeLanguage("id");
        render(
            <Form
                title="Retur"
                transaction={transaction([detail(1, "Nasi Goreng", "served", true)])}
                salesReturn={{
                    status: "completed",
                    return_type: "refund_cash",
                    refund_amount: 23100,
                    credited_amount: 0,
                    service_refunded: 1000,
                    tax_refunded: 2100,
                    total_return_amount: 23100,
                    notes: "",
                }}
                submitRoute="/x"
                canEdit={false}
            />
        );

        expect(row("Service charge dikembalikan")).toHaveTextContent(/1\.000/);
        expect(row("Pajak dikembalikan")).toHaveTextContent(/2\.100/);
        expect(row("Nominal retur")).toHaveTextContent(/23\.100/);
        expect(screen.getByText("Nominal Retur").closest("div")).toHaveTextContent(/23\.100/);
    });

    it("caps the share so a discounted full return never refunds above paid", async () => {
        await i18n.changeLanguage("id");
        render(
            <Form
                title="Retur"
                transaction={{
                    ...transaction([
                        { ...detail(1, "Nasi Goreng", "served", true), qty: 1, price: 100000 },
                    ]),
                    bill_share: {
                        base: 100000,
                        service_charge: 4500,
                        service_tax: 0,
                        refundable_line_tax: 9450,
                        refundable_tax: 9450,
                        exclusive_base: 100000,
                        returned_exclusive_value: 0,
                        returned_value: 0,
                        returned_total: 0,
                        paid: 103950,
                    },
                }}
                submitRoute="/x"
            />
        );

        await userEvent.clear(screen.getByRole("spinbutton"));
        await userEvent.type(screen.getByRole("spinbutton"), "1");

        expect(row("Refund")).toHaveTextContent(/103\.950/);
        expect(row("Nominal retur")).toHaveTextContent(/103\.950/);
    });

    it("weights the line PPN by the exclusive item only, in the preview too (#576)", async () => {
        await i18n.changeLanguage("id");
        const mixed = (details) => ({
            ...transaction(details),
            grand_total: 222000,
            bill_share: {
                base: 211000,
                exclusive_base: 100000,
                service_charge: 0,
                service_tax: 0,
                refundable_line_tax: 11000,
                refundable_tax: 11000,
                returned_exclusive_value: 0,
                returned_value: 0,
                returned_total: 0,
                paid: 222000,
            },
        });
        const inclusive = { ...detail(1, "Inklusif", "served", true), qty: 1, price: 111000, exclusive: false };
        const exclusive = { ...detail(2, "Eksklusif", "served", true), qty: 1, price: 100000, exclusive: true };

        const { rerender } = render(
            <Form title="Retur" transaction={mixed([inclusive, exclusive])} submitRoute="/x" />
        );
        const qtyOf = (title) => within(screen.getByText(title).closest("tr")).getByRole("spinbutton");
        await userEvent.clear(qtyOf("Inklusif"));
        await userEvent.type(qtyOf("Inklusif"), "1");

        // The inclusive price already holds its PPN: no tax row and nothing added on top.
        expect(screen.queryByText("Pajak dikembalikan")).not.toBeInTheDocument();
        expect(row("Refund")).toHaveTextContent(/111\.000/);

        rerender(<Form title="Retur" transaction={mixed([inclusive, exclusive])} submitRoute="/x" />);
        await userEvent.clear(qtyOf("Eksklusif"));
        await userEvent.type(qtyOf("Eksklusif"), "1");

        // The exclusive price carries PPN on top: the whole 11.000 comes back.
        expect(row("Pajak dikembalikan")).toHaveTextContent(/11\.000/);
        expect(row("Refund")).toHaveTextContent(/111\.000/);
    });

    it("shows no service or tax rows when the sale has no bill share", async () => {
        await i18n.changeLanguage("id");
        renderForm([detail(1, "Nasi Goreng", "served", true)]);

        await userEvent.clear(screen.getByRole("spinbutton"));
        await userEvent.type(screen.getByRole("spinbutton"), "1");

        expect(screen.queryByText("Service charge dikembalikan")).not.toBeInTheDocument();
        expect(screen.queryByText("Pajak dikembalikan")).not.toBeInTheDocument();
        expect(screen.queryByText("Pembulatan tunai tidak dikembalikan.")).not.toBeInTheDocument();
        expect(row("Refund")).toHaveTextContent(/10\.000/);
    });

    it("uses the English labels", async () => {
        await i18n.changeLanguage("en");
        renderShare(billShare);

        await userEvent.clear(screen.getByRole("spinbutton"));
        await userEvent.type(screen.getByRole("spinbutton"), "1");

        expect(screen.getByText("Service charge refunded")).toBeInTheDocument();
        expect(screen.getByText("Tax refunded")).toBeInTheDocument();
        expect(screen.getByText("Cash rounding is not refunded.")).toBeInTheDocument();
    });
});
