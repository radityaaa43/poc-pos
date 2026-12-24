import React, { useEffect, useMemo } from "react";
import { Head, Link, router, useForm } from "@inertiajs/react";
import DashboardLayout from "@/Layouts/DashboardLayout";
import Button from "@/Components/Dashboard/Button";
import Table from "@/Components/Dashboard/Table";
import { IconArrowLeft, IconCheck, IconDeviceFloppy } from "@tabler/icons-react";
import toast from "react-hot-toast";
import { useTranslation } from "react-i18next";
import LineModifiers from "@/Components/Modifiers/LineModifiers";

// Matches the server's restock_default: items already being made are not restocked by default.
const inKitchen = (item) => ["preparing", "ready"].includes(item.kitchen_status);

const formatCurrency = (value = 0) =>
    new Intl.NumberFormat("id-ID", {
        style: "currency",
        currency: "IDR",
        minimumFractionDigits: 0,
    }).format(value);

const formatDateTime = (value) =>
    value
        ? new Intl.DateTimeFormat("id-ID", {
              dateStyle: "medium",
              timeStyle: "short",
          }).format(new Date(value))
        : "-";

export default function SalesReturnForm({
    title,
    transaction,
    salesReturn = null,
    submitRoute,
    submitMethod = "post",
    canEdit = true,
    canComplete = false,
    completeRoute = null,
}) {
    const { t } = useTranslation();
    const itemDefaults = useMemo(
        () =>
            transaction.details.map((detail) => ({
                transaction_detail_id: detail.id,
                qty_return: detail.draft_item?.qty_return ?? 0,
                return_reason: detail.draft_item?.return_reason ?? "",
                restock_to_inventory:
                    detail.draft_item?.restock_to_inventory ??
                    detail.restock_default ??
                    true,
            })),
        [transaction.details]
    );

    const form = useForm({
        return_type:
            salesReturn?.return_type && transaction.customer
                ? salesReturn.return_type
                : "refund_cash",
        notes: salesReturn?.notes ?? "",
        items: itemDefaults,
    });

    useEffect(() => {
        form.setData({
            return_type:
                salesReturn?.return_type && transaction.customer
                    ? salesReturn.return_type
                    : "refund_cash",
            notes: salesReturn?.notes ?? "",
            items: itemDefaults,
        });
    }, [salesReturn, itemDefaults]);

    const itemStates = useMemo(() => {
        const itemMap = new Map(
            form.data.items.map((item) => [item.transaction_detail_id, item])
        );
        const storedItems = new Map(
            (salesReturn?.items ?? []).map((item) => [
                item.transaction_detail_id,
                item,
            ])
        );
        const completed = salesReturn?.status === "completed";

        return transaction.details.map((detail) => {
            const current = itemMap.get(detail.id) ?? {
                qty_return: 0,
                return_reason: "",
                restock_to_inventory: detail.restock_default ?? true,
            };
            const qtyReturn = Number(current.qty_return || 0);
            // detail.price is the line total; mirrors TransactionDetail::returnAmount().
            const share = (units) =>
                Math.round((Number(detail.price || 0) * units) / Math.max(1, detail.qty));
            const returnedBefore = Number(detail.returned_completed_qty || 0);
            const storedItem = storedItems.get(detail.id);
            // A completed return shows the items and shares stored at completion, not a live recomputation.
            const subtotal =
                completed && storedItem
                    ? Number(storedItem.subtotal || 0)
                    : share(returnedBefore + qtyReturn) - share(returnedBefore);

            return {
                ...detail,
                qty_return: qtyReturn,
                return_reason: current.return_reason || "",
                restock_to_inventory: Boolean(current.restock_to_inventory),
                subtotal,
            };
        });
    }, [form.data.items, transaction.details, salesReturn]);

    const summary = useMemo(() => {
        const selectedItems = itemStates.filter((item) => item.qty_return > 0);
        const totalItems = selectedItems.reduce(
            (carry, item) => carry + item.qty_return,
            0
        );
        const computedAmount = selectedItems.reduce(
            (carry, item) => carry + item.subtotal,
            0
        );
        const restockQty = selectedItems.reduce(
            (carry, item) =>
                carry + (item.restock_to_inventory ? item.qty_return : 0),
            0
        );

        // A completed return shows the amounts stored at completion, not a share recomputed from the sale today.
        const isCompleted = salesReturn?.status === "completed";
        const totalAmount = isCompleted
            ? Number(salesReturn.total_return_amount || 0) -
              Number(salesReturn.service_refunded || 0) -
              Number(salesReturn.tax_refunded || 0)
            : computedAmount;

        // Shares the sale's discount, service charge and tax like ReturnBillShareService: cumulative round-half-up,
        // so the returns of one sale add up to what it charged. Null bill_share (an older server payload) shows no rows.
        const billShare = transaction.bill_share ?? null;
        const base = Number(billShare?.base || 0);
        const returnedValue = Number(billShare?.returned_value || 0);

        let serviceShare = 0;
        let taxShare = 0;
        let discountShare = 0;
        let pointsRestored = 0;
        let pointsReversed = 0;
        if (isCompleted) {
            serviceShare = Number(salesReturn.service_refunded || 0);
            taxShare = Number(salesReturn.tax_refunded || 0);
            discountShare = Number(salesReturn.discount_deducted || 0);
            pointsRestored = Number(salesReturn.points_restored || 0);
            pointsReversed = Number(salesReturn.points_reversed || 0);
        } else if (billShare) {
            const returnedBefore = Math.min(base, returnedValue);
            const cumulative = Math.min(base, returnedBefore + totalAmount);
            const shareOf = (total, at, of = base) =>
                of > 0 ? Math.floor((2 * total * at + of) / (2 * of)) : 0;
            // Items refund their net share: the gross price less the discount that share carries (#545).
            const netShare =
                shareOf(Number(billShare.net_base || 0), cumulative) -
                shareOf(Number(billShare.net_base || 0), returnedBefore);
            discountShare = Math.max(0, totalAmount - netShare);
            serviceShare =
                shareOf(Number(billShare.service_charge || 0), cumulative) -
                shareOf(Number(billShare.service_charge || 0), returnedBefore);
            // PPN on the exclusive lines follows their value; PPN on the service charge follows the service share
            // (#576), never spread over an inclusive line's price.
            const exclusiveSelected = selectedItems.reduce(
                (carry, item) => carry + (item.exclusive ? item.subtotal : 0),
                0
            );
            const exclusiveBase = Number(billShare.exclusive_base || 0);
            const exclusiveBefore = Math.min(
                exclusiveBase,
                Number(billShare.returned_exclusive_value || 0)
            );
            const exclusiveCumulative = Math.min(
                exclusiveBase,
                exclusiveBefore + exclusiveSelected
            );
            const lineTax =
                shareOf(
                    Number(billShare.refundable_line_tax || 0),
                    exclusiveCumulative,
                    exclusiveBase
                ) -
                shareOf(
                    Number(billShare.refundable_line_tax || 0),
                    exclusiveBefore,
                    exclusiveBase
                );
            const serviceTax =
                shareOf(Number(billShare.service_tax || 0), cumulative) -
                shareOf(Number(billShare.service_tax || 0), returnedBefore);
            taxShare = lineTax + serviceTax;
            pointsRestored =
                shareOf(Number(billShare.points_redeemed || 0), cumulative) -
                shareOf(Number(billShare.points_redeemed || 0), returnedBefore);
            pointsReversed =
                shareOf(Number(billShare.points_earned || 0), cumulative) -
                shareOf(Number(billShare.points_earned || 0), returnedBefore);
        }
        // A completed return shows its stored total; a draft, the net share plus service and tax.
        const grossAmount = isCompleted
            ? Number(salesReturn.total_return_amount || 0)
            : totalAmount - discountShare + serviceShare + taxShare;

        let receivableAfter = null;
        let settlementAmount = 0;

        if (isCompleted) {
            // The stored return already lowered the receivable; show its current total, do not subtract again.
            receivableAfter = transaction.receivable
                ? Number(transaction.receivable.total || 0)
                : null;
        } else if (
            transaction.payment_method === "pay_later" &&
            transaction.receivable
        ) {
            receivableAfter = Math.max(
                0,
                Number(transaction.receivable.total || 0) - grossAmount
            );
            settlementAmount = Math.max(
                0,
                Number(transaction.receivable.paid || 0) - receivableAfter
            );
        } else if (transaction.payment_status === "paid") {
            settlementAmount = grossAmount;
        }

        const effectiveReturnType =
            !transaction.customer && form.data.return_type === "store_credit"
                ? "refund_cash"
                : form.data.return_type;

        return {
            selectedItemsCount: selectedItems.length,
            totalItems,
            totalAmount,
            serviceShare,
            taxShare,
            discountShare,
            pointsRestored,
            pointsReversed,
            grossAmount,
            hasDiscount: discountShare > 0,
            hasPoints: pointsRestored > 0 || pointsReversed > 0,
            hasBillShare: isCompleted
                ? serviceShare !== 0 || taxShare !== 0
                : Boolean(billShare) && (serviceShare !== 0 || taxShare !== 0),
            restockQty,
            receivableAfter,
            refundAmount: isCompleted
                ? Number(salesReturn.refund_amount || 0)
                : effectiveReturnType === "refund_cash"
                  ? settlementAmount
                  : 0,
            creditedAmount: isCompleted
                ? Number(salesReturn.credited_amount || 0)
                : effectiveReturnType === "store_credit"
                  ? settlementAmount
                  : 0,
            hasSelectedItems: selectedItems.length > 0,
        };
    }, [
        itemStates,
        form.data.return_type,
        transaction.customer,
        transaction.payment_method,
        transaction.payment_status,
        transaction.receivable,
        transaction.bill_share,
        salesReturn,
    ]);

    const updateItem = (transactionDetailId, key, value) => {
        form.setData(
            "items",
            form.data.items.map((item) =>
                item.transaction_detail_id === transactionDetailId
                    ? { ...item, [key]: value }
                    : item
            )
        );
    };

    const submit = (event) => {
        event.preventDefault();

        form[submitMethod](submitRoute, {
            preserveScroll: true,
            onSuccess: () =>
                toast.success(
                    salesReturn ? "Draft retur diperbarui" : "Draft retur dibuat"
                ),
            onError: () => toast.error("Gagal menyimpan draft retur"),
        });
    };

    const complete = () => {
        router.post(
            completeRoute,
            {},
            {
                preserveScroll: true,
                onSuccess: () => toast.success("Retur penjualan diselesaikan"),
                onError: () => toast.error("Gagal menyelesaikan retur"),
            }
        );
    };

    return (
        <>
            <Head title={title} />

            <div className="space-y-6 tabular-nums">
                <div className="flex flex-col gap-4 lg:flex-row lg:items-start lg:justify-between">
                    <div>
                        <Link
                            href={
                                salesReturn
                                    ? route("sales-returns.index")
                                    : route("transactions.history")
                            }
                            className="mb-3 inline-flex items-center gap-2 text-sm text-slate-500 dark:text-slate-400 hover:text-primary-600 dark:hover:text-primary-400"
                        >
                            <IconArrowLeft size={16} />
                            {salesReturn
                                ? "Kembali ke daftar retur"
                                : "Kembali ke riwayat transaksi"}
                        </Link>
                        <h1 className="text-2xl font-bold text-slate-900 dark:text-white">
                            {title}
                        </h1>
                        <p className="mt-1 text-sm text-slate-500 dark:text-slate-400">
                            Invoice {transaction.invoice} •{" "}
                            {formatDateTime(transaction.created_at)}
                        </p>
                    </div>

                    {salesReturn && (
                        <div className="flex items-center gap-2">
                            <span
                                className={`inline-flex rounded-full px-3 py-1 text-xs font-semibold ${
                                    salesReturn.status === "completed"
                                        ? "bg-success-100 text-success-700 dark:bg-success-950/30 dark:text-success-400"
                                        : "bg-warning-100 text-warning-700 dark:bg-warning-950/30 dark:text-warning-400"
                                }`}
                            >
                                {salesReturn.status === "completed"
                                    ? "Completed"
                                    : "Draft"}
                            </span>
                            {salesReturn.completed_at && (
                                <span className="text-xs text-slate-500 dark:text-slate-400">
                                    {formatDateTime(salesReturn.completed_at)}
                                </span>
                            )}
                        </div>
                    )}
                </div>

                <div className="grid gap-4 md:grid-cols-2 xl:grid-cols-4">
                    <InfoCard
                        label="Pelanggan"
                        value={transaction.customer?.name || "Umum"}
                    />
                    <InfoCard
                        label="Metode Bayar"
                        value={transaction.payment_method
                            ?.replaceAll("_", " ")
                            .toUpperCase()}
                    />
                    <InfoCard
                        label="Total Transaksi"
                        value={formatCurrency(transaction.grand_total)}
                    />
                    <InfoCard
                        label="Nominal Retur"
                        value={formatCurrency(summary.grossAmount)}
                    />
                </div>

                <form
                    onSubmit={submit}
                    className="grid grid-cols-1 gap-6 xl:grid-cols-[minmax(0,1.7fr)_minmax(0,1fr)]"
                >
                    <div className="rounded-2xl border border-slate-200 bg-white p-5 dark:border-slate-800 dark:bg-slate-900">
                        <div className="mb-4 flex items-center justify-between">
                            <h2 className="text-lg font-semibold text-slate-900 dark:text-white">
                                Item Retur
                            </h2>
                            {canEdit && (
                                <Button
                                    type="submit"
                                    icon={<IconDeviceFloppy size={18} />}
                                    className="bg-primary-500 text-white hover:bg-primary-600"
                                    label={salesReturn ? "Simpan Draft" : "Buat Draft"}
                                    disabled={form.processing}
                                />
                            )}
                        </div>

                        <Table>
                            <Table.Thead>
                                <tr>
                                    <Table.Th>Produk</Table.Th>
                                    <Table.Th>Qty Beli</Table.Th>
                                    <Table.Th>Sudah Retur</Table.Th>
                                    <Table.Th>Sisa</Table.Th>
                                    <Table.Th>Qty Retur</Table.Th>
                                    <Table.Th>Alasan</Table.Th>
                                    <Table.Th>Restock</Table.Th>
                                    <Table.Th>Subtotal</Table.Th>
                                </tr>
                            </Table.Thead>
                            <Table.Tbody>
                                {itemStates.map((item) => (
                                    <tr key={item.id}>
                                        <Table.Td>
                                            {/* The cell never wraps, so a long note would push the settlement panel off screen. */}
                                            <div className="min-w-36 max-w-xs whitespace-normal [overflow-wrap:anywhere]">
                                                <p className="font-medium text-slate-800 dark:text-slate-100">
                                                    {item.product?.title || "-"}
                                                </p>
                                                <LineModifiers item={item} />
                                                <p className="text-xs text-slate-500 dark:text-slate-400">
                                                    {item.product?.barcode ||
                                                        item.product?.sku ||
                                                        "-"}
                                                </p>
                                            </div>
                                        </Table.Td>
                                        <Table.Td>{item.qty}</Table.Td>
                                        <Table.Td>
                                            {item.returned_completed_qty}
                                        </Table.Td>
                                        <Table.Td>{item.remaining_returnable_qty}</Table.Td>
                                        <Table.Td>
                                            <input
                                                type="number"
                                                min="0"
                                                max={item.remaining_returnable_qty}
                                                value={item.qty_return}
                                                disabled={!canEdit}
                                                onChange={(event) =>
                                                    updateItem(
                                                        item.id,
                                                        "qty_return",
                                                        event.target.value
                                                    )
                                                }
                                                className="h-10 w-24 tabular-nums rounded-lg border border-slate-200 bg-slate-50 px-3 text-sm text-slate-800 outline-none transition focus:border-primary-500 focus:ring-2 focus:ring-primary-500/20 disabled:cursor-not-allowed disabled:opacity-60 dark:border-slate-700 dark:bg-slate-800 dark:text-slate-200"
                                            />
                                        </Table.Td>
                                        <Table.Td>
                                            <input
                                                type="text"
                                                value={item.return_reason}
                                                disabled={!canEdit}
                                                onChange={(event) =>
                                                    updateItem(
                                                        item.id,
                                                        "return_reason",
                                                        event.target.value
                                                    )
                                                }
                                                placeholder="Alasan retur"
                                                className="h-10 min-w-48 rounded-lg border border-slate-200 bg-slate-50 px-3 text-sm text-slate-800 outline-none transition focus:border-primary-500 focus:ring-2 focus:ring-primary-500/20 disabled:cursor-not-allowed disabled:opacity-60 dark:border-slate-700 dark:bg-slate-800 dark:text-slate-200"
                                            />
                                        </Table.Td>
                                        <Table.Td>
                                            <input
                                                type="checkbox"
                                                checked={item.restock_to_inventory}
                                                disabled={!canEdit}
                                                onChange={(event) =>
                                                    updateItem(
                                                        item.id,
                                                        "restock_to_inventory",
                                                        event.target.checked
                                                    )
                                                }
                                                aria-describedby={canEdit && inKitchen(item) ? `restock-hint-${item.id}` : undefined}
                                                className="h-4 w-4 rounded border-slate-300 text-primary-600 focus:ring-primary-500"
                                            />
                                            {canEdit && inKitchen(item) && (
                                                <p
                                                    id={`restock-hint-${item.id}`}
                                                    className="mt-1 w-48 whitespace-normal text-xs text-slate-500 dark:text-slate-400"
                                                >
                                                    {t("salesReturns.restockKitchenHint")}
                                                </p>
                                            )}
                                        </Table.Td>
                                        <Table.Td>
                                            {formatCurrency(item.subtotal)}
                                        </Table.Td>
                                    </tr>
                                ))}
                            </Table.Tbody>
                        </Table>

                        {form.errors.items && (
                            <p className="mt-3 text-sm text-danger-600">
                                {form.errors.items}
                            </p>
                        )}
                    </div>

                    <div className="space-y-6">
                        <div className="rounded-2xl border border-slate-200 bg-white p-5 dark:border-slate-800 dark:bg-slate-900">
                            <h2 className="mb-4 text-lg font-semibold text-slate-900 dark:text-white">
                                Penyelesaian Retur
                            </h2>

                            <div className="space-y-4">
                                <div>
                                    <label className="mb-2 block text-sm font-medium text-slate-700 dark:text-slate-300">
                                        Metode Penyelesaian
                                    </label>
                                    <select
                                        value={form.data.return_type}
                                        disabled={!canEdit || !transaction.customer}
                                        onChange={(event) =>
                                            form.setData(
                                                "return_type",
                                                event.target.value
                                            )
                                        }
                                        className="h-11 w-full rounded-xl border border-slate-200 bg-slate-50 px-4 text-sm text-slate-800 outline-none transition focus:border-primary-500 focus:ring-2 focus:ring-primary-500/20 disabled:cursor-not-allowed disabled:opacity-60 dark:border-slate-700 dark:bg-slate-800 dark:text-slate-200"
                                    >
                                        <option value="refund_cash">
                                            Refund Tunai
                                        </option>
                                        {transaction.customer && (
                                            <option value="store_credit">
                                                Saldo Toko / Credit
                                            </option>
                                        )}
                                    </select>
                                    {!transaction.customer && (
                                        <p className="mt-2 text-xs text-slate-500 dark:text-slate-400">
                                            Transaksi tanpa pelanggan hanya
                                            dapat memakai refund tunai.
                                        </p>
                                    )}
                                    {transaction.payment_method === "split" && (
                                        <p className="mt-2 text-xs text-amber-600 dark:text-amber-400">
                                            Transaksi split hanya dapat direfund
                                            sebagai refund tunai pada versi ini.
                                        </p>
                                    )}
                                </div>

                                <div>
                                    <label className="mb-2 block text-sm font-medium text-slate-700 dark:text-slate-300">
                                        Catatan
                                    </label>
                                    <textarea
                                        rows={4}
                                        value={form.data.notes}
                                        disabled={!canEdit}
                                        onChange={(event) =>
                                            form.setData(
                                                "notes",
                                                event.target.value
                                            )
                                        }
                                        className="w-full rounded-xl border border-slate-200 bg-slate-50 px-4 py-3 text-sm text-slate-800 outline-none transition focus:border-primary-500 focus:ring-2 focus:ring-primary-500/20 disabled:cursor-not-allowed disabled:opacity-60 dark:border-slate-700 dark:bg-slate-800 dark:text-slate-200"
                                        placeholder="Catatan retur"
                                    />
                                </div>
                            </div>
                        </div>

                        <div className="rounded-2xl border border-slate-200 bg-white p-5 dark:border-slate-800 dark:bg-slate-900">
                            <h2 className="mb-4 text-lg font-semibold text-slate-900 dark:text-white">
                                Preview Dampak
                            </h2>

                            <div className="space-y-3 text-sm text-slate-600 dark:text-slate-300">
                                <PreviewRow
                                    label="Item dipilih"
                                    value={`${summary.selectedItemsCount} produk`}
                                />
                                <PreviewRow
                                    label="Total qty retur"
                                    value={`${summary.totalItems} item`}
                                />
                                <PreviewRow
                                    label="Stok kembali"
                                    value={`${summary.restockQty} item`}
                                />
                                {summary.hasDiscount && (
                                    <PreviewRow
                                        label={t("salesReturns.discountDeduction")}
                                        value={formatCurrency(-summary.discountShare)}
                                    />
                                )}
                                {summary.hasPoints && (
                                    <>
                                        {summary.pointsRestored > 0 && (
                                            <PreviewRow
                                                label={t("salesReturns.pointsRestored")}
                                                value={`${summary.pointsRestored} ${t("salesReturns.pointsUnit")}`}
                                            />
                                        )}
                                        {summary.pointsReversed > 0 && (
                                            <PreviewRow
                                                label={t("salesReturns.pointsReversed")}
                                                value={`${summary.pointsReversed} ${t("salesReturns.pointsUnit")}`}
                                            />
                                        )}
                                        <p className="text-xs text-slate-500 dark:text-slate-400">
                                            {t("salesReturns.pointsNote")}
                                        </p>
                                    </>
                                )}
                                {summary.hasBillShare && (
                                    <>
                                        <PreviewRow
                                            label={t("salesReturns.serviceRefund")}
                                            value={formatCurrency(
                                                summary.serviceShare
                                            )}
                                        />
                                        <PreviewRow
                                            label={t("salesReturns.taxRefund")}
                                            value={formatCurrency(
                                                summary.taxShare
                                            )}
                                        />
                                    </>
                                )}
                                <PreviewRow
                                    label="Refund"
                                    value={formatCurrency(summary.refundAmount)}
                                />
                                <PreviewRow
                                    label="Saldo toko"
                                    value={formatCurrency(
                                        summary.creditedAmount
                                    )}
                                />
                                {transaction.receivable && (
                                    <>
                                        <PreviewRow
                                            label="Piutang saat ini"
                                            value={formatCurrency(
                                                transaction.receivable.total
                                            )}
                                        />
                                        <PreviewRow
                                            label="Piutang setelah retur"
                                            value={formatCurrency(
                                                summary.receivableAfter ?? 0
                                            )}
                                        />
                                    </>
                                )}
                                <PreviewRow
                                    label="Nominal retur"
                                    value={formatCurrency(summary.grossAmount)}
                                    strong
                                />
                                {summary.hasBillShare && (
                                    <p className="text-xs text-slate-500 dark:text-slate-400">
                                        {t("salesReturns.roundingNotRefunded")}
                                    </p>
                                )}
                            </div>

                            {canComplete && (
                                <div className="mt-5">
                                    <Button
                                        type="button"
                                        icon={<IconCheck size={18} />}
                                        className="w-full bg-success-500 text-white hover:bg-success-600 disabled:opacity-50"
                                        label="Selesaikan Retur"
                                        onClick={complete}
                                        disabled={
                                            !summary.hasSelectedItems ||
                                            form.processing ||
                                            form.isDirty
                                        }
                                    />
                                    {form.isDirty && (
                                        <p className="mt-2 text-xs text-warning-600">
                                            Simpan draft terlebih dulu sebelum
                                            menyelesaikan retur.
                                        </p>
                                    )}
                                </div>
                            )}
                        </div>
                    </div>
                </form>
            </div>
        </>
    );
}

function InfoCard({ label, value }) {
    return (
        <div className="rounded-2xl border border-slate-200 bg-white p-4 dark:border-slate-800 dark:bg-slate-900">
            <p className="text-xs font-medium uppercase tracking-wide text-slate-500 dark:text-slate-400">
                {label}
            </p>
            <p className="mt-2 text-lg font-semibold text-slate-900 dark:text-white">
                {value}
            </p>
        </div>
    );
}

function PreviewRow({ label, value, strong = false }) {
    return (
        <div className="flex items-center justify-between gap-3">
            <span className="text-slate-500 dark:text-slate-400">{label}</span>
            <span
                className={
                    strong
                        ? "font-semibold text-slate-900 dark:text-white"
                        : "font-medium text-slate-800 dark:text-slate-200"
                }
            >
                {value}
            </span>
        </div>
    );
}

SalesReturnForm.layout = (page) => <DashboardLayout children={page} />;
