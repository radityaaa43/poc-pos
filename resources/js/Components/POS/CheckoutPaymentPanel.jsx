import React from "react";
import {
    IconCash,
    IconCreditCard,
    IconBuildingBank,
} from "@tabler/icons-react";
import TableOrderModal from "@/Components/POS/TableOrderModal";
import PayLaterOption from "@/Components/POS/PayLaterOption";
import OrderDetails from "@/Components/POS/OrderDetails";

/** The POS checkout payment panel: order details, payment method, split tenders, cash, discounts and loyalty. */
export default function CheckoutPaymentPanel({
    carts,
    payLaterEnabled,
    payLater,
    setPayLater,
    setSelectedBankAccount,
    setPaymentMethod,
    selectedCustomer,
    dueDate,
    setDueDate,
    orderNote,
    setOrderNote,
    orderType,
    handleOrderTypeChange,
    orderName,
    setOrderName,
    isDelivery,
    shippingInput,
    setShippingInput,
    formatPrice,
    discountInput,
    setDiscountInput,
    paymentOptions,
    paymentMethod,
    splitMode,
    setSplitMode,
    setSplitTenders,
    emptyTender,
    resetSplitTenders,
    splitRemaining,
    splitTenders,
    updateSplitTender,
    bankAccounts,
    selectedBankAccount,
    isCashPayment,
    payable,
    cash,
    cashDue,
    t,
    cashRounding,
    cashInput,
    setCashInput,
    quickCashAmounts,
    showsChange,
    change,
    promoDiscount,
    pricingPreview,
    redeemPointsInput,
    setRedeemPointsInput,
    selectedVoucherId,
    setSelectedVoucherId,
}) {
    return (
        <>
                        {/* Payment Details - Scrollable */}
                        <div data-tour="pos-payment" className="p-3 space-y-4">
                            <TableOrderModal carts={carts} />
                            <PayLaterOption
                                enabled={payLaterEnabled}
                                payLater={payLater}
                                onPayLaterChange={(on) => {
                                    setPayLater(on);
                                    if (on) {
                                        setSelectedBankAccount(null);
                                        setPaymentMethod("cash");
                                    }
                                }}
                                customer={selectedCustomer}
                                dueDate={dueDate}
                                onDueDateChange={setDueDate}
                                note={orderNote}
                                onNoteChange={setOrderNote}
                            />

                            {/* Order details */}
                            <div className="space-y-3 rounded-2xl border border-slate-200 bg-slate-50/70 p-3 dark:border-slate-700 dark:bg-slate-800/40">
                                <p className="text-sm font-semibold text-slate-800 dark:text-white">
                                    Detail Pesanan
                                </p>

                                <OrderDetails
                                    orderType={orderType}
                                    onOrderTypeChange={handleOrderTypeChange}
                                    orderName={orderName}
                                    onOrderNameChange={setOrderName}
                                />

                                {isDelivery && (
                                    <div>
                                        <label className="mb-2 block text-xs font-medium text-slate-600 dark:text-slate-400">
                                            Ongkos Kirim
                                        </label>
                                        <div className="relative">
                                            <span className="absolute left-3 top-1/2 -translate-y-1/2 text-sm text-slate-500 dark:text-slate-400">
                                                Rp
                                            </span>
                                            <input
                                                type="text"
                                                inputMode="numeric"
                                                value={shippingInput}
                                                onChange={(e) =>
                                                    setShippingInput(e.target.value.replace(/[^\d]/g, ""))
                                                }
                                                placeholder="0"
                                                className="h-10 w-full rounded-xl border border-slate-200 bg-white pl-10 pr-4 text-sm text-slate-800 focus:border-primary-500 focus:ring-2 focus:ring-primary-500/20 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-200"
                                            />
                                        </div>
                                        <div className="mt-2 grid grid-cols-4 gap-2">
                                            {[10000, 15000, 20000, 25000].map((amt) => (
                                                <button
                                                    key={amt}
                                                    type="button"
                                                    onClick={() => setShippingInput(String(amt))}
                                                    className={`min-h-9 rounded-lg px-1 py-1.5 text-[11px] font-medium transition-all ${
                                                        Number(shippingInput) === amt
                                                            ? "bg-primary-500 text-white"
                                                            : "bg-white text-slate-600 hover:bg-slate-100 dark:bg-slate-800 dark:text-slate-400 dark:hover:bg-slate-700"
                                                    }`}
                                                >
                                                    {formatPrice(amt)}
                                                </button>
                                            ))}
                                        </div>
                                    </div>
                                )}

                                <div>
                                    <label className="mb-2 block text-xs font-medium text-slate-600 dark:text-slate-400">
                                        Diskon Manual (Rp)
                                    </label>
                                    <div className="relative">
                                        <span className="absolute left-3 top-1/2 -translate-y-1/2 text-sm text-slate-500 dark:text-slate-400">
                                            Rp
                                        </span>
                                        <input
                                            type="text"
                                            inputMode="numeric"
                                            value={discountInput}
                                            onChange={(e) =>
                                                setDiscountInput(e.target.value.replace(/[^\d]/g, ""))
                                            }
                                            placeholder="0"
                                            className="h-10 w-full rounded-xl border border-slate-200 bg-white pl-10 pr-4 text-sm text-slate-800 focus:border-primary-500 focus:ring-2 focus:ring-primary-500/20 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-200"
                                        />
                                    </div>
                                </div>

                                <div>
                                    <label className="mb-2 block text-xs font-medium text-slate-600 dark:text-slate-400">
                                        Catatan
                                    </label>
                                    <textarea
                                        value={orderNote}
                                        onChange={(e) => setOrderNote(e.target.value)}
                                        rows={2}
                                        maxLength={1000}
                                        placeholder="Catatan pesanan (opsional)"
                                        className="w-full rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm text-slate-800 focus:border-primary-500 focus:ring-2 focus:ring-primary-500/20 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-200"
                                    />
                                </div>
                            </div>

                            {/* Payment Method Selection */}
                            <div>
                                <label className="block text-xs font-medium text-slate-600 dark:text-slate-400 mb-2">
                                    Metode Pembayaran
                                </label>
                                <div className="grid grid-cols-2 gap-2">
                                    {paymentOptions.map((method) => (
                                        <button
                                            key={method.value}
                                            onClick={() =>
                                                !payLater &&
                                                setPaymentMethod(method.value)
                                            }
                                            disabled={payLater}
                                            className={`p-3 rounded-xl border-2 transition-all flex items-center gap-2 ${
                                                paymentMethod === method.value && !payLater
                                                    ? "border-primary-500 bg-primary-50 dark:bg-primary-950/30"
                                                    : "border-slate-200 dark:border-slate-700 hover:border-slate-300 dark:hover:border-slate-600"
                                            } ${payLater ? "opacity-50 cursor-not-allowed" : ""}`}
                                        >
                                            <div
                                                className={`w-8 h-8 rounded-lg flex items-center justify-center ${
                                                    paymentMethod ===
                                                        method.value &&
                                                    !payLater
                                                        ? "bg-primary-500 text-white"
                                                        : "bg-slate-100 dark:bg-slate-800 text-slate-500"
                                                }`}
                                            >
                                                {method.value === "cash" ? (
                                                    <IconCash size={16} />
                                                ) : method.value ===
                                                  "bank_transfer" ? (
                                                    <IconBuildingBank
                                                        size={16}
                                                    />
                                                ) : (
                                                    <IconCreditCard size={16} />
                                                )}
                                            </div>
                                            <div className="text-left">
                                                <p
                                                    className={`text-sm font-semibold ${
                                                        paymentMethod ===
                                                        method.value
                                                            ? "text-primary-700 dark:text-primary-300"
                                                            : "text-slate-700 dark:text-slate-300"
                                                    }`}
                                                >
                                                    {method.label}
                                                </p>
                                            </div>
                                        </button>
                                    ))}
                                </div>
                                {!payLater && (
                                    <button
                                        type="button"
                                        onClick={() => {
                                            if (splitMode) {
                                                resetSplitTenders();
                                            } else {
                                                setSplitMode(true);
                                                setSplitTenders([
                                                    { ...emptyTender, method: "cash" },
                                                    { ...emptyTender },
                                                ]);
                                            }
                                        }}
                                        className={`mt-2 w-full rounded-xl border-2 border-dashed p-2 text-xs font-semibold transition-colors ${
                                            splitMode
                                                ? "border-primary-400 bg-primary-50 text-primary-700 dark:border-primary-700 dark:bg-primary-950/30 dark:text-primary-300"
                                                : "border-slate-300 text-slate-500 hover:border-primary-300 hover:text-primary-600 dark:border-slate-700 dark:text-slate-400"
                                        }`}
                                    >
                                        {splitMode
                                            ? "Batalkan Split Pembayaran"
                                            : "Split Pembayaran (2 metode)"}
                                    </button>
                                )}
                            </div>

                            {/* Split tender rows */}
                            {splitMode && !payLater && (
                                <div className="space-y-3 rounded-2xl border border-primary-100 bg-primary-50/50 p-3 dark:border-primary-900/50 dark:bg-primary-950/20">
                                    <div className="flex items-center justify-between">
                                        <p className="text-sm font-semibold text-slate-800 dark:text-white">
                                            Split Pembayaran
                                        </p>
                                        <span
                                            className={`text-xs font-semibold ${
                                                splitRemaining === 0
                                                    ? "text-success-600 dark:text-success-400"
                                                    : "text-amber-600 dark:text-amber-400"
                                            }`}
                                        >
                                            {splitRemaining === 0
                                                ? "Lengkap"
                                                : `Sisa ${formatPrice(splitRemaining)}`}
                                        </span>
                                    </div>
                                    {splitTenders.map((tender, index) => (
                                        <div
                                            key={index}
                                            className="space-y-2 rounded-xl bg-white p-3 dark:bg-slate-900"
                                        >
                                            <select
                                                value={tender.method}
                                                onChange={(e) =>
                                                    updateSplitTender(index, {
                                                        method: e.target.value,
                                                        bank_account_id: null,
                                                    })
                                                }
                                                className="h-9 w-full rounded-lg border border-slate-200 bg-white px-2 text-sm text-slate-800 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-200"
                                            >
                                                <option value="">
                                                    Pilih metode...
                                                </option>
                                                {paymentOptions.map((option) => (
                                                    <option
                                                        key={option.value}
                                                        value={option.value}
                                                    >
                                                        {option.label}
                                                    </option>
                                                ))}
                                            </select>
                                            {tender.method && (
                                                <div className="relative">
                                                    <span className="absolute left-3 top-1/2 -translate-y-1/2 text-xs text-slate-500 dark:text-slate-400">
                                                        Rp
                                                    </span>
                                                    <input
                                                        type="text"
                                                        inputMode="numeric"
                                                        value={tender.amount}
                                                        onChange={(e) =>
                                                            updateSplitTender(
                                                                index,
                                                                {
                                                                    amount:
                                                                        e.target.value.replace(
                                                                            /[^\d]/g,
                                                                            ""
                                                                        ) || "",
                                                                }
                                                            )
                                                        }
                                                        placeholder="Nominal"
                                                        className="h-9 w-full rounded-lg border border-slate-200 bg-white pl-8 pr-3 text-sm font-semibold text-slate-800 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-200"
                                                    />
                                                </div>
                                            )}
                                            {tender.method === "cash" && (
                                                <input
                                                    type="text"
                                                    inputMode="numeric"
                                                    value={tender.cash_received}
                                                    onChange={(e) =>
                                                        updateSplitTender(index, {
                                                            cash_received:
                                                                e.target.value.replace(
                                                                    /[^\d]/g,
                                                                    ""
                                                                ) || "",
                                                        })
                                                    }
                                                    placeholder="Uang diterima (opsional)"
                                                    className="h-9 w-full rounded-lg border border-slate-200 bg-white px-3 text-sm text-slate-800 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-200"
                                                />
                                            )}
                                            {tender.method === "bank_transfer" &&
                                                bankAccounts.length > 0 && (
                                                    <select
                                                        value={
                                                            tender.bank_account_id ?? ""
                                                        }
                                                        onChange={(e) =>
                                                            updateSplitTender(index, {
                                                                bank_account_id:
                                                                    Number(
                                                                        e.target.value
                                                                    ) || null,
                                                            })
                                                        }
                                                        className="h-9 w-full rounded-lg border border-slate-200 bg-white px-2 text-sm text-slate-800 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-200"
                                                    >
                                                        <option value="">
                                                            Pilih rekening...
                                                        </option>
                                                        {bankAccounts.map(
                                                            (bank) => (
                                                                <option
                                                                    key={bank.id}
                                                                    value={bank.id}
                                                                >
                                                                    {
                                                                        bank.bank_name
                                                                    }{" "}
                                                                    -{" "}
                                                                    {
                                                                        bank.account_number
                                                                    }
                                                                </option>
                                                            )
                                                        )}
                                                    </select>
                                                )}
                                        </div>
                                    ))}
                                </div>
                            )}

                            {/* Bank Selector - Only for bank_transfer */}
                            {paymentMethod === "bank_transfer" &&
                                bankAccounts.length > 0 &&
                                !payLater && (
                                    <div>
                                        <label className="block text-xs font-medium text-slate-600 dark:text-slate-400 mb-2">
                                            Rekening Tujuan
                                        </label>
                                        <div className="grid grid-cols-1 sm:grid-cols-2 gap-2">
                                            {bankAccounts.map((bank) => {
                                                const isActive =
                                                    selectedBankAccount?.id ===
                                                    bank.id;
                                                return (
                                                    <button
                                                        key={bank.id}
                                                        onClick={() =>
                                                            setSelectedBankAccount(
                                                                bank
                                                            )
                                                        }
                                                        className={`p-3 rounded-xl border-2 transition-colors flex items-center gap-3 text-left ${
                                                            isActive
                                                                ? "border-primary-500 bg-primary-50 dark:bg-primary-950/30"
                                                                : "border-slate-200 dark:border-slate-700 hover:border-primary-200 dark:hover:border-primary-800"
                                                        }`}
                                                    >
                                                        <div className="w-10 h-10 rounded-lg bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-700 flex items-center justify-center overflow-hidden">
                                                            {bank.logo_url ? (
                                                                <img
                                                                    src={
                                                                        bank.logo_url
                                                                    }
                                                                    alt={
                                                                        bank.bank_name
                                                                    }
                                                                    className="max-w-full max-h-full object-contain"
                                                                />
                                                            ) : (
                                                                <IconBuildingBank
                                                                    size={18}
                                                                    className="text-slate-500"
                                                                />
                                                            )}
                                                        </div>
                                                        <div className="flex-1">
                                                            <p className="text-xs font-semibold text-slate-800 dark:text-slate-200">
                                                                {
                                                                    bank.bank_name
                                                                }
                                                            </p>
                                                            <p className="text-xs text-slate-600 dark:text-slate-400">
                                                                {
                                                                    bank.account_number
                                                                }
                                                            </p>
                                                            <p className="text-[11px] text-slate-500 dark:text-slate-500">
                                                                a.n.{" "}
                                                                {
                                                                    bank.account_name
                                                                }
                                                            </p>
                                                        </div>
                                                        {isActive && (
                                                            <span className="text-[11px] font-semibold text-primary-600">
                                                                Dipilih
                                                            </span>
                                                        )}
                                                    </button>
                                                );
                                            })}
                                        </div>
                                    </div>
                                )}

                            {/* Cash payment stays next to its quick amount actions. */}
                            {isCashPayment && (
                                <div className="space-y-3 rounded-2xl border border-primary-100 bg-primary-50/50 p-3 dark:border-primary-900/50 dark:bg-primary-950/20">
                                    <div className="flex items-center justify-between gap-3">
                                        <div>
                                            <p className="text-sm font-semibold text-slate-800 dark:text-white">
                                                Pembayaran Tunai
                                            </p>
                                            <p className="text-xs text-slate-600 dark:text-slate-400">
                                                Total tagihan {formatPrice(payable)}
                                            </p>
                                        </div>
                                        {cash < cashDue && payable > 0 && (
                                            <span className="text-right text-xs font-semibold text-amber-600 dark:text-amber-400">
                                                Kurang {formatPrice(cashDue - cash)}
                                            </span>
                                        )}
                                    </div>
                                    {cashRounding !== 0 && (
                                        <div className="space-y-1 rounded-xl bg-white/70 p-3 text-sm dark:bg-slate-900/50">
                                            <div className="flex justify-between"><span className="text-slate-600 dark:text-slate-400">{t("pos.cashRounding.rounding")}</span><span className="font-semibold text-slate-800 dark:text-white">{cashRounding > 0 ? "+" : ""}{formatPrice(cashRounding)}</span></div>
                                            <div role="status" className="flex justify-between"><span className="text-slate-600 dark:text-slate-400">{t("pos.cashRounding.cashDue")}</span><span className="font-bold text-slate-900 dark:text-white">{formatPrice(cashDue)}</span></div>
                                        </div>
                                    )}

                                    <div>
                                        <label className="mb-2 block text-xs font-medium text-slate-600 dark:text-slate-400">
                                            Jumlah Bayar
                                        </label>
                                        <div className="relative">
                                            <span className="absolute left-3 top-1/2 -translate-y-1/2 text-sm text-slate-500 dark:text-slate-400">
                                                Rp
                                            </span>
                                            <input
                                                type="text"
                                                inputMode="numeric"
                                                value={cashInput}
                                                onChange={(e) =>
                                                    setCashInput(e.target.value.replace(/[^\d]/g, ""))
                                                }
                                                placeholder="0"
                                                className="h-12 w-full rounded-xl border border-primary-200 bg-white pl-10 pr-4 text-lg font-semibold text-slate-800 focus:border-primary-500 focus:ring-2 focus:ring-primary-500/20 dark:border-primary-800 dark:bg-slate-900 dark:text-slate-200"
                                            />
                                        </div>
                                    </div>

                                    <div>
                                        <div className="mb-2 flex items-center justify-between">
                                            <label className="text-xs font-medium text-slate-600 dark:text-slate-400">
                                                Nominal Cepat
                                            </label>
                                            <button
                                                type="button"
                                                onClick={() => setCashInput(String(cashDue))}
                                                className="text-xs font-semibold text-primary-600 hover:text-primary-700 dark:text-primary-400"
                                            >
                                                Uang pas
                                            </button>
                                        </div>
                                        <div className="grid grid-cols-2 gap-2 sm:grid-cols-4">
                                            {quickCashAmounts.map((amount) => (
                                                <button
                                                    key={amount}
                                                    type="button"
                                                    onClick={() => setCashInput(String(amount))}
                                                    className={`min-h-10 rounded-lg px-1 py-2 text-xs font-semibold transition-all ${
                                                        Number(cashInput) === amount
                                                            ? "bg-primary-500 text-white"
                                                            : "bg-white text-slate-600 hover:bg-slate-100 dark:bg-slate-800 dark:text-slate-400 dark:hover:bg-slate-700"
                                                    }`}
                                                >
                                                    {formatPrice(amount)}
                                                </button>
                                            ))}
                                        </div>
                                    </div>

                                    <div className={`flex items-center justify-between rounded-xl p-3 ${
                                        showsChange
                                            ? "bg-success-100/70 dark:bg-success-950/30"
                                            : "bg-white/70 dark:bg-slate-900/50"
                                    }`}>
                                        <span className="text-sm text-slate-600 dark:text-slate-400">
                                            Kembalian
                                        </span>
                                        <span className={`text-lg font-bold ${
                                            showsChange
                                                ? "text-success-600 dark:text-success-400"
                                                : "text-slate-500 dark:text-slate-400"
                                        }`}>
                                            {formatPrice(change)}
                                        </span>
                                    </div>
                                </div>
                            )}

                            {/* Discount Input */}
                            {promoDiscount > 0 && (
                                <div className="rounded-xl border border-emerald-200 bg-emerald-50 p-3 dark:border-emerald-900/40 dark:bg-emerald-950/20">
                                    <div className="flex items-start justify-between gap-3">
                                        <div>
                                            <p className="text-sm font-semibold text-emerald-700 dark:text-emerald-300">
                                                Promo otomatis aktif
                                            </p>
                                            <p className="text-xs text-emerald-600/80 dark:text-emerald-400/80">
                                                Harga item sudah disesuaikan berdasarkan rule promo yang berlaku.
                                            </p>
                                        </div>
                                        <span className="text-sm font-bold text-emerald-700 dark:text-emerald-300">
                                            -{formatPrice(promoDiscount)}
                                        </span>
                                    </div>
                                </div>
                            )}

                            {selectedCustomer?.is_loyalty_member && (
                                <div className="rounded-xl border border-primary-200 bg-primary-50 p-3 dark:border-primary-900/40 dark:bg-primary-950/20">
                                    <div className="flex items-start justify-between gap-3">
                                        <div>
                                            <p className="text-sm font-semibold text-primary-700 dark:text-primary-300">
                                                Loyalty Member
                                            </p>
                                            <p className="text-xs text-primary-600/80 dark:text-primary-400/80">
                                                Tier {selectedCustomer.loyalty_tier} | saldo{" "}
                                                {pricingPreview?.summary
                                                    ?.available_loyalty_points ??
                                                    0}{" "}
                                                poin
                                            </p>
                                        </div>
                                    </div>
                                </div>
                            )}

                            {selectedCustomer?.is_loyalty_member && (
                                <div>
                                    <label className="block text-xs font-medium text-slate-600 dark:text-slate-400 mb-2">
                                        Redeem Poin
                                    </label>
                                    <input
                                        type="text"
                                        inputMode="numeric"
                                        value={redeemPointsInput}
                                        onChange={(e) =>
                                            setRedeemPointsInput(
                                                e.target.value.replace(
                                                    /[^\d]/g,
                                                    ""
                                                )
                                            )
                                        }
                                        placeholder={`Maks ${
                                            pricingPreview?.summary
                                                ?.available_loyalty_points ?? 0
                                        } poin`}
                                        className="w-full h-10 px-4 rounded-xl border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-900 text-sm focus:ring-2 focus:ring-primary-500/20 focus:border-primary-500"
                                    />
                                </div>
                            )}

                            {selectedCustomer?.is_loyalty_member &&
                                (pricingPreview?.eligible_vouchers || [])
                                    .length > 0 && (
                                    <div>
                                        <label className="block text-xs font-medium text-slate-600 dark:text-slate-400 mb-2">
                                            Voucher Customer
                                        </label>
                                        <select
                                            value={selectedVoucherId}
                                            onChange={(e) =>
                                                setSelectedVoucherId(
                                                    e.target.value
                                                )
                                            }
                                            className="w-full h-10 px-4 rounded-xl border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-900 text-sm focus:ring-2 focus:ring-primary-500/20 focus:border-primary-500"
                                        >
                                            <option value="">
                                                Tanpa voucher
                                            </option>
                                            {(
                                                pricingPreview?.eligible_vouchers ||
                                                []
                                            ).map((voucher) => (
                                                <option
                                                    key={voucher.id}
                                                    value={voucher.id}
                                                >
                                                    {voucher.code} -{" "}
                                                    {voucher.name}
                                                </option>
                                            ))}
                                        </select>
                                    </div>
                                )}

                        </div>
        </>
    );
}
