import React, { useState, useEffect } from "react";
import { Dialog } from "@headlessui/react";
import { usePage, Link } from "@inertiajs/react";
import { Toaster } from "react-hot-toast";
import { useTheme } from "@/Context/ThemeSwitcherContext";
import { useOnlineStatus } from "@/Context/OnlineStatusContext";
import {
    IconHome,
    IconHistory,
    IconSun,
    IconMoon,
    IconLogout,
    IconMenu2,
    IconX,
    IconUser,
    IconWallet,
    IconArrowsMaximize,
    IconArrowsMinimize,
    IconQuestionMark,
} from "@tabler/icons-react";
import LanguageSwitcher from "@/Components/Dashboard/LanguageSwitcher";
import Notification from "@/Components/Dashboard/Notification";
import ClockButton from "@/Components/Attendance/ClockButton";
import { useTour } from "@/Hooks/useTour";
import i18n from "@/i18n";
import { OfflineKitchenMarker } from "@/Components/POS/OfflineKitchenNotice";
import {
    getPendingCount,
    pruneExpiredPendingTransactions,
} from "@/Utils/offlineDb";

export default function POSLayout({ children }) {
    const { auth, storeProfile, activeCashierShift, appVersion } = usePage().props;
    const { darkMode, themeSwitcher } = useTheme();
    const { start: startTour, isActive: tourActive } = useTour("pos");
    const [pendingSyncCount, setPendingSyncCount] = useState(0);
    const isOnline = useOnlineStatus();
    const offlineScopeKey = `${auth?.user?.id ?? "guest"}:${activeCashierShift?.warehouse_id ?? "none"}`;
    const [currentTime, setCurrentTime] = useState(new Date());
    const [showMobileMenu, setShowMobileMenu] = useState(false);
    const [isFullscreen, setIsFullscreen] = useState(false);

    const toggleFullscreen = () => {
        if (!document.fullscreenElement) {
            document.documentElement.requestFullscreen().then(() => setIsFullscreen(true)).catch(() => {});
        } else {
            document.exitFullscreen().then(() => setIsFullscreen(false)).catch(() => {});
        }
    };

    useEffect(() => {
        const handler = () => setIsFullscreen(!!document.fullscreenElement);
        document.addEventListener('fullscreenchange', handler);
        return () => document.removeEventListener('fullscreenchange', handler);
    }, []);

    // Update time every minute
    useEffect(() => {
        const timer = setInterval(() => {
            setCurrentTime(new Date());
        }, 60000);
        return () => clearInterval(timer);
    }, []);

    // Pending offline transaction count (refresh on mount and on reconnect)
    useEffect(() => {
        const refresh = () =>
            pruneExpiredPendingTransactions()
                .then(() => getPendingCount(offlineScopeKey))
                .then(setPendingSyncCount)
                .catch(() => {});

        refresh();

        window.addEventListener("online", refresh);
        const timer = setInterval(refresh, 15000);
        return () => {
            window.removeEventListener("online", refresh);
            clearInterval(timer);
        };
    }, [offlineScopeKey]);

    const formatTime = (date) => {
        return date.toLocaleTimeString("id-ID", {
            hour: "2-digit",
            minute: "2-digit",
        });
    };

    const formatDate = (date) => {
        return date.toLocaleDateString("id-ID", {
            weekday: "long",
            day: "numeric",
            month: "short",
            year: "numeric",
        });
    };

    const shiftLabel = activeCashierShift && `Shift aktif • ${new Intl.NumberFormat("id-ID").format(activeCashierShift.expected_cash || 0)}`;

    // In the header on a wide screen, in the menu below it: there is no room for them there.
    const tools = (
        <>
            {/* Tour Guide */}
            <button
                onClick={() => {
                    setShowMobileMenu(false);
                    startTour();
                }}
                disabled={tourActive}
                className="p-2.5 rounded-lg hover:bg-slate-100 dark:hover:bg-slate-800 transition-colors min-w-touch min-h-touch flex items-center justify-center disabled:opacity-50"
                title={i18n.t("tour.button")}
            >
                <IconQuestionMark size={20} className="text-slate-500" />
            </button>

            <LanguageSwitcher />

            {/* Fullscreen Toggle */}
            <button
                onClick={toggleFullscreen}
                className="p-2.5 rounded-lg hover:bg-slate-100 dark:hover:bg-slate-800 transition-colors min-w-touch min-h-touch flex items-center justify-center"
                title={isFullscreen ? "Keluar Fullscreen" : "Fullscreen"}
            >
                {isFullscreen ? (
                    <IconArrowsMinimize size={20} className="text-slate-500" />
                ) : (
                    <IconArrowsMaximize size={20} className="text-slate-500" />
                )}
            </button>

            {/* Theme Toggle */}
            <button
                onClick={themeSwitcher}
                className="p-2.5 rounded-lg hover:bg-slate-100 dark:hover:bg-slate-800 transition-colors min-w-touch min-h-touch flex items-center justify-center"
                title={darkMode ? "Light Mode" : "Dark Mode"}
            >
                {darkMode ? (
                    <IconSun size={20} className="text-amber-500" />
                ) : (
                    <IconMoon size={20} className="text-slate-500" />
                )}
            </button>
        </>
    );

    return (
        <div className="min-h-screen flex flex-col bg-slate-50 dark:bg-slate-950">
            {/* Top Navigation Bar */}
            <header className="sticky top-0 z-50 h-16 flex items-center justify-between gap-2 px-2 sm:px-4 lg:px-6 bg-white dark:bg-slate-900 border-b border-slate-200 dark:border-slate-800 shadow-sm">
                {/* Left Section - Logo & Time */}
                {/* min-w keeps the menu button and logo; the store name takes what the actions leave */}
                <div className="flex min-w-[5.5rem] flex-1 items-center gap-2 sm:gap-4 lg:gap-6">
                    {/* Mobile Menu Toggle */}
                    <button
                        onClick={() => setShowMobileMenu(!showMobileMenu)}
                        aria-label={i18n.t("pos.openMenu")}
                        aria-expanded={showMobileMenu}
                        aria-controls={showMobileMenu ? "pos-menu" : undefined}
                        className="xl:hidden shrink-0 min-h-touch min-w-touch flex items-center justify-center rounded-lg hover:bg-slate-100 dark:hover:bg-slate-800 transition-colors"
                    >
                        {showMobileMenu ? (
                            <IconX
                                size={22}
                                className="text-slate-600 dark:text-slate-400"
                            />
                        ) : (
                            <IconMenu2
                                size={22}
                                className="text-slate-600 dark:text-slate-400"
                            />
                        )}
                    </button>

                    {/* Logo */}
                    <Link href={route("dashboard")} className="flex min-w-0 items-center gap-2">
                        <div className="w-9 h-9 shrink-0 flex items-center justify-center overflow-hidden">
                            {storeProfile?.logo ? (
                                <img
                                    src={storeProfile.logo}
                                    alt={storeProfile?.name || "Store"}
                                    className="w-full h-full object-contain"
                                />
                            ) : (
                                <div className="w-full h-full flex items-center justify-center bg-primary-600 text-white font-bold text-sm">
                                    {(storeProfile?.name || "K").charAt(0)}
                                </div>
                            )}
                        </div>
                        <span className="hidden sm:block truncate text-lg font-bold text-slate-800 dark:text-white">
                            {storeProfile?.name || "KASIR"}
                        </span>
                    </Link>

                    {/* Divider */}
                    <div className="hidden md:block w-px h-8 bg-slate-200 dark:bg-slate-700" />

                    {/* Time & Date */}
                    <div className="hidden md:flex shrink-0 items-center gap-3">
                        <div className="text-2xl font-semibold text-slate-800 dark:text-white tabular-nums">
                            {formatTime(currentTime)}
                        </div>
                        <div className="text-sm text-slate-500 xl:hidden 2xl:block dark:text-slate-400">
                            {formatDate(currentTime)}
                        </div>
                    </div>
                </div>

                {/* Right Section - Actions & User */}
                <div className="flex items-center gap-2 2xl:gap-3">
                    {/* Quick Actions */}
                    <nav className="hidden xl:flex items-center gap-1">
                        <Link
                            href={route("dashboard")}
                            className="flex items-center gap-2 px-3 py-2 rounded-lg text-sm font-medium text-slate-600 hover:text-slate-900 hover:bg-slate-100 dark:text-slate-400 dark:hover:text-white dark:hover:bg-slate-800 transition-colors"
                        >
                            <IconHome size={18} />
                            <span>Dashboard</span>
                        </Link>
                        <Link
                            href={route("transactions.history")}
                            className="flex items-center gap-2 px-3 py-2 rounded-lg text-sm font-medium text-slate-600 hover:text-slate-900 hover:bg-slate-100 dark:text-slate-400 dark:hover:text-white dark:hover:bg-slate-800 transition-colors"
                        >
                            <IconHistory size={18} />
                            <span>Riwayat</span>
                        </Link>
                    </nav>

                    {/* Divider */}
                    <div className="hidden xl:block w-px h-8 bg-slate-200 dark:bg-slate-700" />

                    {/* Clock in/out: one instance for every width, the button is already compact */}
                    <ClockButton />

                    {/* Notifications (desktop) */}
                    <div className="hidden md:flex shrink-0">
                        <Notification />
                    </div>

                    {/* Version */}
                    <span className="hidden xl:block text-[11px] text-slate-500 dark:text-slate-400 font-mono">
                        {appVersion}
                    </span>

                    <div className="hidden xl:flex items-center gap-1">{tools}</div>

                    {/* Notifications (mobile) */}
                    <div className="flex shrink-0 md:hidden">
                        <Notification />
                    </div>

                    {/* User Info - Simplified */}
                    <div className="hidden xl:flex items-center gap-2 pl-3 border-l border-slate-200 dark:border-slate-700">
                        {activeCashierShift && (
                            <Link
                                href={route("cashier-shifts.show", activeCashierShift.id)}
                                className="flex min-h-touch items-center gap-2 whitespace-nowrap rounded-lg bg-emerald-50 px-3 py-2 text-xs font-semibold text-emerald-700 transition hover:bg-emerald-100 dark:bg-emerald-950/40 dark:text-emerald-300 dark:hover:bg-emerald-950/60"
                            >
                                <IconWallet size={16} />
                                <span className="tabular-nums">{shiftLabel}</span>
                            </Link>
                        )}
                        <Link
                            href={route("profile.edit")}
                            className="flex min-h-touch max-w-[10rem] items-center text-sm font-medium text-slate-700 hover:underline dark:text-slate-200"
                        >
                            <span className="truncate">{auth.user.name}</span>
                        </Link>
                    </div>

                    {/* Logout */}
                    <Link
                        href={route("logout")}
                        method="post"
                        as="button"
                        className="hidden xl:flex p-2.5 rounded-lg text-slate-500 hover:text-danger-600 hover:bg-danger-50 dark:hover:bg-danger-950/50 transition-colors min-w-touch min-h-touch items-center justify-center"
                        title="Logout"
                    >
                        <IconLogout size={20} />
                    </Link>
                </div>
            </header>

            {!isOnline && (
                <div className="bg-amber-500 text-white text-center text-xs font-medium py-1 px-4">
                    Transaksi disimpan offline — akan dikirim saat online kembali
                </div>
            )}

            {isOnline && pendingSyncCount > 0 && (
                <div className="bg-amber-100 dark:bg-amber-900/40 text-amber-800 dark:text-amber-200 text-center text-xs font-medium py-1 px-4">
                    {pendingSyncCount} transaksi menunggu sinkronisasi
                </div>
            )}

            <OfflineKitchenMarker scopeKey={offlineScopeKey} />

            {/* Mobile Menu: a Dialog, so Escape closes it and focus goes in and back to the button */}
            <Dialog
                open={showMobileMenu}
                onClose={() => setShowMobileMenu(false)}
                aria-label={i18n.t("pos.openMenu")}
                className="xl:hidden fixed inset-0 z-40 bg-black/50"
            >
                <Dialog.Panel
                    id="pos-menu"
                    className="absolute top-16 left-0 right-0 max-h-[calc(100dvh-4rem)] overflow-y-auto bg-white dark:bg-slate-900 border-b border-slate-200 dark:border-slate-800 shadow-lg animate-slide-up"
                >
                    {/* first, so the language list drops over the links instead of past the panel */}
                    <div className="flex flex-wrap items-center justify-end gap-2 border-b border-slate-200 px-4 py-2 dark:border-slate-700">
                        {tools}
                    </div>
                    <nav className="p-4 space-y-2">
                        <Link
                            href={route("dashboard")}
                            className="flex items-center gap-3 px-4 py-3 rounded-xl text-slate-700 hover:bg-slate-100 dark:text-slate-300 dark:hover:bg-slate-800 transition-colors"
                        >
                            <IconHome size={20} />
                            <span className="font-medium">Dashboard</span>
                        </Link>
                        <Link
                            href={route("transactions.history")}
                            className="flex items-center gap-3 px-4 py-3 rounded-xl text-slate-700 hover:bg-slate-100 dark:text-slate-300 dark:hover:bg-slate-800 transition-colors"
                        >
                            <IconHistory size={20} />
                            <span className="font-medium">
                                Riwayat Transaksi
                            </span>
                        </Link>
                        <Link
                            href={route("profile.edit")}
                            className="flex items-center gap-3 px-4 py-3 rounded-xl text-slate-700 hover:bg-slate-100 dark:text-slate-300 dark:hover:bg-slate-800 transition-colors"
                        >
                            <IconUser size={20} />
                            <span className="font-medium">Profil</span>
                            <span className="ml-auto truncate text-sm text-slate-500 dark:text-slate-400">{auth.user.name}</span>
                        </Link>
                        {activeCashierShift && (
                            <Link
                                href={route("cashier-shifts.show", activeCashierShift.id)}
                                className="flex items-center gap-3 px-4 py-3 rounded-xl text-slate-700 hover:bg-slate-100 dark:text-slate-300 dark:hover:bg-slate-800 transition-colors"
                            >
                                <IconWallet size={20} />
                                <span className="font-medium tabular-nums">{shiftLabel}</span>
                            </Link>
                        )}
                        <hr className="border-slate-200 dark:border-slate-700" />
                        <Link
                            href={route("logout")}
                            method="post"
                            as="button"
                            className="flex items-center gap-3 px-4 py-3 rounded-xl text-danger-600 hover:bg-danger-50 dark:hover:bg-danger-950/50 transition-colors w-full"
                        >
                            <IconLogout size={20} />
                            <span className="font-medium">Keluar</span>
                        </Link>
                    </nav>
                </Dialog.Panel>
            </Dialog>
            
            {/* Main Content - Full Height */}
            <main className="flex-1 overflow-hidden">
                <Toaster
                    position="top-right"
                    toastOptions={{
                        className: "text-sm",
                        duration: 3000,
                        style: {
                            background: darkMode ? "#1e293b" : "#fff",
                            color: darkMode ? "#f1f5f9" : "#1e293b",
                            border: `1px solid ${
                                darkMode ? "#334155" : "#e2e8f0"
                            }`,
                        },
                    }}
                />
                {children}
            </main>
        </div>
    );
}
