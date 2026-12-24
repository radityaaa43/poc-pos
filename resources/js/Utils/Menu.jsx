import { usePage } from "@inertiajs/react";
import { useTranslation } from "react-i18next";
import {
    IconBooks,
    IconBox,
    IconCalendarDollar,
    IconCategory,
    IconChartArrowsVertical,
    IconChartBar,
    IconChartBarPopular,
    IconQrcode,
    IconReceipt2,
    IconReceiptTax,
    IconChartInfographic,
    IconCirclePlus,
    IconClockHour6,
    IconClipboardCheck,
    IconCreditCard,
    IconCrown,
    IconFileCertificate,
    IconFileDescription,
    IconFolder,
    IconGift,
    IconLayout2,
    IconBuildingStore,
    IconSchool,
    IconShoppingCart,
    IconTable,
    IconUserBolt,
    IconUserShield,
    IconUserSquare,
    IconUsers,
    IconUsersPlus,
    IconFileInvoice,
    IconBuildingWarehouse,
IconRulerMeasure,
    IconCurrencyDollar,
    IconWallet,
    IconFileSearch,
    IconTruckDelivery,
    IconTruckReturn,
    IconSpeakerphone,
    IconArrowsLeftRight,
    IconTrash,
    IconAlertCircle,
    IconListDetails,
    IconBrandWhatsapp,
    IconPercentage,
    IconToolsKitchen2,
    IconWheat,
    IconStopwatch,
    IconChefHat,
    IconAdjustments,
    IconCalendarEvent,
    IconCalendarWeek,
    IconClockCheck,
    IconClockEdit,
} from "@tabler/icons-react";
import hasAnyPermission from "./Permission";
import React from "react";

const pathOf = (href) => new URL(href, "http://menu").pathname.replace(/\/+$/, "");

// The one rule for the current page: the longest entry that holds the url on whole path segments, query and
// hash ignored. Every admin page lives under /dashboard, so the home entry matches only itself. `also` holds
// the paths of pages an entry opens outside its own.
export function currentEntry(url, entries) {
    const path = pathOf(url);

    return entries
        .flatMap((entry) => [entry.href, ...(entry.also ?? [])].map((href) => ({ entry, base: pathOf(href) })))
        .filter(({ base }) => path === base || (base !== "/dashboard" && path.startsWith(`${base}/`)))
        .sort((a, b) => b.base.length - a.base.length)[0]?.entry;
}

export const menuEntries = (navigation) =>
    navigation.flatMap((section) => section.details).flatMap((item) => item.subdetails ?? [item]);

export default function Menu() {
    const { t } = useTranslation();
    const { url } = usePage();

    // define menu navigations
    const menuNavigation = [
        {
            title: t("sidebar.sections.overview"),
            details: [
                {
                    title: t("sidebar.items.dashboard"),
                    href: route("dashboard"),
                    icon: <IconLayout2 size={20} strokeWidth={1.5} />,
                    permissions: hasAnyPermission(["dashboard-access"]),
                },
            ],
        },
        {
            title: t("sidebar.sections.masterData"),
            details: [
                {
                    title: t("sidebar.items.categories"),
                    href: route("categories.index"),
                    icon: <IconFolder size={20} strokeWidth={1.5} />,
                    permissions: hasAnyPermission(["categories-access"]),
                },
                {
                    title: t("sidebar.items.products"),
                    href: route("products.index"),
                    icon: <IconBox size={20} strokeWidth={1.5} />,
                    permissions: hasAnyPermission(["products-access"]),
                },
                {
                    title: t("sidebar.items.rawMaterials"),
                    href: route("raw-materials.index"),
                    icon: <IconWheat size={20} strokeWidth={1.5} />,
                    permissions: hasAnyPermission(["products-access"]),
                },
                {
                    title: t("sidebar.items.customers"),
                    href: route("customers.index"),
                    icon: <IconUsersPlus size={20} strokeWidth={1.5} />,
                    permissions: hasAnyPermission(["customers-access"]),
                },
                {
                    title: t("sidebar.items.suppliers"),
                    href: route("suppliers.index"),
                    icon: <IconBuildingWarehouse size={20} strokeWidth={1.5} />,
                    permissions: hasAnyPermission(["suppliers-access"]),
                },
            ],
        },
        {
            title: t("sidebar.sections.sales"),
            details: [
                {
                    title: t("sidebar.items.transactions"),
                    href: route("transactions.index"),
                    icon: <IconShoppingCart size={20} strokeWidth={1.5} />,
                    permissions: hasAnyPermission(["transactions-access"]),
                },
                {
                    title: t("sidebar.items.transactionHistory"),
                    href: route("transactions.history"),
                    icon: <IconClockHour6 size={20} strokeWidth={1.5} />,
                    permissions: hasAnyPermission(["transactions-access"]),
                },
                {
                    title: t("sidebar.items.salesReturns"),
                    href: route("sales-returns.index"),
                    icon: <IconFileCertificate size={20} strokeWidth={1.5} />,
                    permissions: hasAnyPermission(["sales-returns-access"]),
                },
                {
                    title: t("sidebar.items.receivables"),
                    href: route("receivables.index"),
                    icon: <IconFileInvoice size={20} strokeWidth={1.5} />,
                    permissions: hasAnyPermission(["receivables-access"]),
                },
                {
                    title: t("sidebar.items.agingReminders"),
                    href: route("aging.index"),
                    icon: <IconChartBar size={20} strokeWidth={1.5} />,
                    permissions: hasAnyPermission(["receivables-access"]),
                },
                {
                    title: t("sidebar.items.creditExceptions"),
                    href: route("credit-exceptions.index"),
                    icon: <IconFileSearch size={20} strokeWidth={1.5} />,
                    permissions: hasAnyPermission(["receivables-access"]),
                },
            ],
        },
        {
            title: t("sidebar.sections.approval"),
            details: [
                {
                    title: t("sidebar.items.discountApproval"),
                    href: route("discount-approvals.pending"),
                    icon: <IconAlertCircle size={20} strokeWidth={1.5} />,
                    permissions: hasAnyPermission(["discounts-approve", "customers-credit-approve"]),
                },
            ],
        },
        {
            title: t("sidebar.sections.inventory"),
            details: [
                {
                    title: t("sidebar.items.stockOpname"),
                    href: route("stock-opnames.index"),
                    icon: <IconFileDescription size={20} strokeWidth={1.5} />,
                    permissions: hasAnyPermission(["stock-opnames-access"]),
                },
                {
                    title: t("sidebar.items.stockMutations"),
                    href: route("stock-mutations.index"),
                    icon: <IconChartArrowsVertical size={20} strokeWidth={1.5} />,
                    permissions: hasAnyPermission(["stock-mutations-access"]),
                },
                {
                    title: t("sidebar.items.stockTransfers"),
                    href: route("stock-transfers.index"),
                    icon: <IconArrowsLeftRight size={20} strokeWidth={1.5} />,
                    permissions: hasAnyPermission(["stock-transfers-access"]),
                },
                {
                    title: t("sidebar.items.stockWaste"),
                    href: route("stock-waste.index"),
                    icon: <IconTrash size={20} strokeWidth={1.5} />,
                    permissions: hasAnyPermission(["stock-waste-create", "stock-waste-approve"]),
                },
            ],
        },
        {
            title: t("sidebar.sections.procurement"),
            details: [
                {
                    title: t("sidebar.items.purchaseOrders"),
                    href: route("purchase-orders.index"),
                    icon: <IconClipboardCheck size={20} strokeWidth={1.5} />,
                    permissions: hasAnyPermission(["purchase-orders-access"]),
                },
                {
                    title: t("sidebar.items.goodsReceiving"),
                    href: route("goods-receivings.index"),
                    icon: <IconTruckDelivery size={20} strokeWidth={1.5} />,
                    permissions: hasAnyPermission(["goods-receivings-access"]),
                },
                {
                    title: t("sidebar.items.supplierReturns"),
                    href: route("supplier-returns.index"),
                    icon: <IconTruckReturn size={20} strokeWidth={1.5} />,
                    permissions: hasAnyPermission(["supplier-returns-access"]),
                },
                {
                    title: t("sidebar.items.supplierPayables"),
                    href: route("payables.index"),
                    icon: <IconCurrencyDollar size={20} strokeWidth={1.5} />,
                    permissions: hasAnyPermission(["payables-access"]),
                },
            ],
        },
        {
            title: t("sidebar.sections.crmPricing"),
            details: [
                {
                    title: t("sidebar.items.members"),
                    href: route("members.index"),
                    icon: <IconCrown size={20} strokeWidth={1.5} />,
                    permissions: hasAnyPermission(["customers-access"]),
                },
                {
                    title: t("sidebar.items.pricePromos"),
                    href: route("pricing-rules.index"),
                    icon: <IconChartInfographic size={20} strokeWidth={1.5} />,
                    permissions: hasAnyPermission(["pricing-rules-access"]),
                },
                {
                    title: t("sidebar.items.customerVouchers"),
                    href: route("customer-vouchers.index"),
                    icon: <IconCreditCard size={20} strokeWidth={1.5} />,
                    permissions: hasAnyPermission(["customer-vouchers-access"]),
                },
                {
                    title: t("sidebar.items.customerSegments"),
                    href: route("customer-segments.index"),
                    icon: <IconUsers size={20} strokeWidth={1.5} />,
                    permissions: hasAnyPermission(["customer-segments-access"]),
                },
                {
                    title: t("sidebar.items.crmCampaigns"),
                    href: route("crm-campaigns.index"),
                    icon: <IconSpeakerphone size={20} strokeWidth={1.5} />,
                    permissions: hasAnyPermission(["crm-campaigns-access"]),
                },
                {
                    title: t("sidebar.items.crmReminders"),
                    href: route("crm-reminders.index"),
                    icon: <IconClockHour6 size={20} strokeWidth={1.5} />,
                    permissions: hasAnyPermission(["crm-reminders-access"]),
                },
            ],
        },
        {
            title: t("sidebar.sections.dineIn"),
            details: [
                {
                    title: t("sidebar.items.dineAreas"),
                    href: route("dine-areas.index"),
                    icon: <IconFolder size={20} strokeWidth={1.5} />,
                    permissions: hasAnyPermission(["dine-tables-access"]),
                },
                {
                    title: t("sidebar.items.dineTables"),
                    href: route("dine-tables.index"),
                    icon: <IconTable size={20} strokeWidth={1.5} />,
                    permissions: hasAnyPermission(["dine-tables-access"]),
                },
                {
                    title: t("sidebar.items.dineOrders"),
                    href: route("dine-orders.index"),
                    also: ["/dashboard/dine/tables"],
                    icon: <IconToolsKitchen2 size={20} strokeWidth={1.5} />,
                    permissions: hasAnyPermission(["dine-orders-access"]),
                },
                {
                    title: t("sidebar.items.kitchenDisplay"),
                    href: route("kitchen.index"),
                    icon: <IconChefHat size={20} strokeWidth={1.5} />,
                    permissions: hasAnyPermission(["dine-orders-prepare", "dine-orders-handover"]),
                },
                {
                    title: t("sidebar.items.dineReservations"),
                    href: route("dine-reservations.index"),
                    icon: <IconCalendarEvent size={20} strokeWidth={1.5} />,
                    permissions: hasAnyPermission(["dine-reservations-manage"]),
                },
            ],
        },
        {
            title: t("sidebar.sections.reports"),
            details: [
                {
                    title: t("sidebar.items.salesReport"),
                    href: route("reports.sales.index"),
                    icon: <IconChartArrowsVertical size={20} strokeWidth={1.5} />,
                    permissions: hasAnyPermission(["reports-access"]),
                },
                {
                    title: t("sidebar.items.profitReport"),
                    href: route("reports.profits.index"),
                    icon: <IconChartBarPopular size={20} strokeWidth={1.5} />,
                    permissions: hasAnyPermission(["profits-access"]),
                },
                {
                    title: t("sidebar.items.advancedInsights"),
                    href: route("reports.insights.index"),
                    icon: <IconChartBar size={20} strokeWidth={1.5} />,
                    permissions: hasAnyPermission(["reports-access"]),
                },
                {
                    title: t("sidebar.items.kitchenSpeedReport"),
                    href: route("reports.kitchen-speed.index"),
                    icon: <IconStopwatch size={20} strokeWidth={1.5} />,
                    permissions: hasAnyPermission(["reports-access"]),
                },
                {
                    title: t("sidebar.items.kitchenUnprinted"),
                    href: route("reports.kitchen-unprinted.index"),
                    icon: <IconAlertCircle size={20} strokeWidth={1.5} />,
                    permissions: hasAnyPermission(["reports-access"]),
                },
                {
                    title: t("sidebar.items.wasteReport"),
                    href: route("reports.waste.index"),
                    icon: <IconTrash size={20} strokeWidth={1.5} />,
                    permissions: hasAnyPermission(["profits-access"]),
                },
                {
                    title: t("sidebar.items.splitBillReport"),
                    href: route("reports.split-bill.index"),
                    icon: <IconReceipt2 size={20} strokeWidth={1.5} />,
                    permissions: hasAnyPermission(["reports-access"]),
                },
                {
                    title: t("sidebar.items.qrPaymentReport"),
                    href: route("reports.qr-payment.index"),
                    icon: <IconQrcode size={20} strokeWidth={1.5} />,
                    permissions: hasAnyPermission(["reports-access"]),
                },
                {
                    title: t("sidebar.items.modifierSalesReport"),
                    href: route("reports.modifiers.index"),
                    icon: <IconAdjustments size={20} strokeWidth={1.5} />,
                    permissions: hasAnyPermission(["reports-access"]),
                },
                {
                    title: t("sidebar.items.doublePpnReport"),
                    href: route("reports.double-ppn.index"),
                    icon: <IconReceiptTax size={20} strokeWidth={1.5} />,
                    permissions: hasAnyPermission(["reports-access"]),
                },
                {
                    title: t("sidebar.items.taxReport"),
                    href: route("reports.tax.index"),
                    icon: <IconReceiptTax size={20} strokeWidth={1.5} />,
                    permissions: hasAnyPermission(["reports-access"]),
                },
                {
                    title: t("sidebar.items.menuSoldOutReport"),
                    href: route("reports.menu-sold-out.index"),
                    icon: <IconToolsKitchen2 size={20} strokeWidth={1.5} />,
                    permissions: hasAnyPermission(["reports-access"]),
                },
            ],
        },
        {
            title: t("sidebar.sections.operations"),
            details: [
                {
                    title: t("sidebar.items.cashierShifts"),
                    href: route("cashier-shifts.index"),
                    icon: <IconWallet size={20} strokeWidth={1.5} />,
                    permissions: hasAnyPermission(["cashier-shifts-access"]),
                },
                {
                    title: t("sidebar.items.dailyExpenses"),
                    href: route("expenses.index"),
                    icon: <IconReceipt2 size={20} strokeWidth={1.5} />,
                    permissions: hasAnyPermission(["expenses-record", "expenses-void"]),
                },
                {
                    title: t("sidebar.items.myAttendance"),
                    href: route("attendance.mine"),
                    icon: <IconClockCheck size={20} strokeWidth={1.5} />,
                    permissions: hasAnyPermission(["attendance-clock"]),
                },
                {
                    title: t("sidebar.items.auditLogs"),
                    href: route("audit-logs.index"),
                    icon: <IconFileSearch size={20} strokeWidth={1.5} />,
                    permissions: hasAnyPermission(["audit-logs-access"]),
                },
                {
                    title: t("sidebar.items.fixedCosts"),
                    href: route("fixed-costs.index"),
                    icon: <IconCalendarDollar size={20} strokeWidth={1.5} />,
                    permissions: hasAnyPermission(["fixed-costs-manage"]),
                },
                {
                    title: t("sidebar.items.workSchedule"),
                    href: route("attendance.roster.index"),
                    icon: <IconCalendarWeek size={20} strokeWidth={1.5} />,
                    permissions: hasAnyPermission(["attendance-roster-manage", "attendance-clock"]),
                },
                {
                    title: t("sidebar.items.attendanceEntries"),
                    href: route("attendance.entries.index"),
                    icon: <IconClockEdit size={20} strokeWidth={1.5} />,
                    permissions: hasAnyPermission(["attendance-manage"]),
                },
                {
                    title: t("sidebar.items.attendanceSummary"),
                    href: route("attendance.summary.index"),
                    icon: <IconChartBar size={20} strokeWidth={1.5} />,
                    permissions: hasAnyPermission(["attendance-manage"]),
                },
            ],
        },
        {
            title: t("sidebar.sections.userManagement"),
            details: [
                {
                    title: t("sidebar.items.permissions"),
                    href: route("permissions.index"),
                    icon: <IconUserBolt size={20} strokeWidth={1.5} />,
                    permissions: hasAnyPermission(["permissions-access"]),
                },
                {
                    title: t("sidebar.items.roles"),
                    href: route("roles.index"),
                    icon: <IconUserShield size={20} strokeWidth={1.5} />,
                    permissions: hasAnyPermission(["roles-access"]),
                },
                {
                    title: t("sidebar.items.users"),
                    icon: <IconUsers size={20} strokeWidth={1.5} />,
                    permissions: hasAnyPermission(["users-access"]),
                    subdetails: [
                        {
                            title: t("sidebar.items.usersList"),
                            href: route("users.index"),
                            icon: <IconTable size={20} strokeWidth={1.5} />,
                            permissions: hasAnyPermission(["users-access"]),
                        },
                        {
                            title: t("sidebar.items.usersCreate"),
                            href: route("users.create"),
                            icon: <IconCirclePlus size={20} strokeWidth={1.5} />,
                            permissions: hasAnyPermission(["users-create"]),
                        },
                    ],
                },
            ],
        },
        {
            title: t("sidebar.sections.settings"),
            details: [
                {
                    title: t("sidebar.items.paymentGateway"),
                    href: route("settings.payments.edit"),
                    icon: <IconCreditCard size={20} strokeWidth={1.5} />,
                    permissions: hasAnyPermission(["payment-settings-access"]),
                },
                {
                    title: t("sidebar.items.storeProfile"),
                    href: route("settings.store"),
                    icon: <IconBuildingStore size={20} strokeWidth={1.5} />,
                    permissions: hasAnyPermission(["dashboard-access"]),
                },
                {
                    title: t("sidebar.items.bankAccounts"),
                    href: route("settings.bank-accounts.index"),
                    icon: <IconCreditCard size={20} strokeWidth={1.5} />,
                    permissions: hasAnyPermission(["payment-settings-access"]),
                },
                {
                    title: t("sidebar.items.loyalty"),
                    href: route("settings.loyalty"),
                    icon: <IconGift size={20} strokeWidth={1.5} />,
                    permissions: hasAnyPermission(["dashboard-access"]),
                },
                {
                    title: t("sidebar.items.salesTarget"),
                    href: route("settings.target"),
                    icon: <IconChartInfographic size={20} strokeWidth={1.5} />,
                    permissions: hasAnyPermission(["dashboard-access"]),
                },
                {
                    title: t("sidebar.items.priceLists"),
                    href: route("price-lists.index"),
                    icon: <IconListDetails size={20} strokeWidth={1.5} />,
                    permissions: hasAnyPermission(["price-lists-access"]),
                },
                {
                    title: t("sidebar.items.warehouses"),
                    href: route("settings.warehouses.index"),
                    icon: <IconBuildingWarehouse size={20} strokeWidth={1.5} />,
                    permissions: hasAnyPermission(["warehouses-access"]),
                },
                {
                    title: t("sidebar.items.outlets"),
                    href: route("settings.outlets.index"),
                    icon: <IconBuildingStore size={20} strokeWidth={1.5} />,
                    permissions: hasAnyPermission(["outlets-access"]),
                },
                {
                    title: t("sidebar.items.units"),
                    href: route("settings.units.index"),
                    icon: <IconRulerMeasure size={20} strokeWidth={1.5} />,
                    permissions: hasAnyPermission(["units-access"]),
                },
                {
                    title: t("sidebar.items.kitchenStations"),
                    href: route("settings.kitchen-stations.index"),
                    icon: <IconToolsKitchen2 size={20} strokeWidth={1.5} />,
                    permissions: hasAnyPermission(["products-edit"]),
                },
                {
                    title: t("sidebar.items.modifiers"),
                    href: route("settings.modifiers.index"),
                    icon: <IconAdjustments size={20} strokeWidth={1.5} />,
                    permissions: hasAnyPermission(["modifiers-manage"]),
                },
                {
                    title: t("sidebar.items.whatsApp"),
                    href: route("settings.whatsapp"),
                    icon: <IconBrandWhatsapp size={20} strokeWidth={1.5} />,
                    permissions: hasAnyPermission(["whatsapp-settings-access"]),
                },
                {
                    title: t("sidebar.items.paymentFees"),
                    href: route("payment-fees.index"),
                    icon: <IconPercentage size={20} strokeWidth={1.5} />,
                    permissions: hasAnyPermission(["payment-fees-manage"]),
                },
            ],
        },
    ];

    const entries = menuEntries(menuNavigation);
    const current = currentEntry(url, entries.filter((item) => item.permissions === true));
    entries.forEach((item) => (item.active = item === current));

    return menuNavigation;
}
