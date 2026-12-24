import React, { useEffect, useState } from "react";
import { usePage } from "@inertiajs/react";
import {
    IconMenu2,
    IconMoon,
    IconSun,
    IconSearch,
    IconQuestionMark,
} from "@tabler/icons-react";
import AuthDropdown from "@/Components/Dashboard/AuthDropdown";
import LanguageSwitcher from "@/Components/Dashboard/LanguageSwitcher";
import OutletSwitcher from "@/Components/Dashboard/OutletSwitcher";
import Menu from "@/Utils/Menu";
import Notification from "@/Components/Dashboard/Notification";
import ClockButton from "@/Components/Attendance/ClockButton";
import { useTour } from "@/Hooks/useTour";
import i18n from "@/i18n";

export default function Navbar({ toggleSidebar, themeSwitcher, darkMode }) {
    const { auth, storeProfile } = usePage().props;
    const { start: startTour, isActive: tourActive } = useTour("dashboard");
    const menuNavigation = Menu();

    const storeName = storeProfile?.name || "KASIR";
    const storeInitial = storeName?.charAt(0)?.toUpperCase() || "K";

    // Current page title; none outside the menu
    const title = menuNavigation
        .flatMap((section) => section.details)
        .flatMap((item) => item.subdetails ?? [item])
        .find((item) => item.active)?.title;

    const [isMobile, setIsMobile] = useState(false);

    useEffect(() => {
        const handleResize = () => setIsMobile(window.innerWidth <= 768);
        window.addEventListener("resize", handleResize);
        handleResize();
        return () => window.removeEventListener("resize", handleResize);
    }, []);

    return (
        <header
            className="sticky top-0 z-30 flex min-h-[4rem] flex-wrap items-center gap-2 px-4 py-2 md:h-16 md:flex-nowrap md:px-6 md:py-0
            bg-white dark:bg-slate-900
            border-b border-slate-200 dark:border-slate-800
            transition-colors duration-200"
        >
            {/* Left Section */}
            <div className="flex min-w-0 flex-1 items-center gap-2 md:gap-4">
                {/* Sidebar Toggle */}
                <button
                    onClick={toggleSidebar}
                    className="flex p-2 rounded-lg text-slate-500 hover:text-slate-700 hover:bg-slate-100 dark:text-slate-400 dark:hover:text-slate-200 dark:hover:bg-slate-800 transition-colors"
                    title="Toggle Sidebar"
                >
                    <IconMenu2 size={20} strokeWidth={1.5} />
                </button>

                {/* Mobile Logo */}
                <div className="md:hidden flex min-w-0 items-center gap-2">
                    <div className="w-7 h-7 shrink-0 rounded-lg bg-gradient-to-br from-primary-500 to-primary-700 flex items-center justify-center">
                        <span className="text-white font-bold text-xs">{storeInitial}</span>
                    </div>
                    <span className="truncate text-lg font-bold text-slate-800 dark:text-white">
                        {storeName}
                    </span>
                </div>

                {/* Current Page Title */}
                {title && (
                    <div className="hidden md:flex min-w-0 items-center">
                        <div className="w-px h-6 bg-slate-200 dark:bg-slate-700 mr-4" />
                        <h1 className="truncate text-base font-semibold text-slate-800 dark:text-slate-200">
                            {title}
                        </h1>
                    </div>
                )}
            </div>

            {/* Right Section. On a phone these get a second row, so the outlet, bell and avatar stay on screen. */}
            <div className="order-last flex w-full flex-wrap items-center justify-end gap-2 md:order-none md:w-auto md:flex-nowrap">
                <ClockButton />
                <OutletSwitcher outlet={auth?.currentOutlet} outlets={auth?.outlets} locked={auth?.outletLocked} />
                {/* Tour Guide */}
                <button
                    onClick={startTour}
                    disabled={tourActive}
                    className="p-2.5 rounded-xl text-slate-500 hover:text-slate-700 hover:bg-slate-100 dark:text-slate-400 dark:hover:text-slate-200 dark:hover:bg-slate-800 transition-colors disabled:opacity-50"
                    title={i18n.t("tour.button")}
                >
                    <IconQuestionMark size={20} strokeWidth={1.5} />
                </button>

                {/* Language Switcher */}
                <LanguageSwitcher />

                {/* Theme Toggle */}
                <button
                    onClick={themeSwitcher}
                    className="p-2.5 rounded-xl text-slate-500 hover:text-slate-700 hover:bg-slate-100 dark:text-slate-400 dark:hover:text-slate-200 dark:hover:bg-slate-800 transition-colors"
                    title={darkMode ? "Light Mode" : "Dark Mode"}
                >
                    {darkMode ? (
                        <IconSun
                            size={20}
                            strokeWidth={1.5}
                            className="text-amber-500"
                        />
                    ) : (
                        <IconMoon size={20} strokeWidth={1.5} />
                    )}
                </button>
            </div>

            <div className="flex shrink-0 items-center gap-2">
                {/* Notifications */}
                <Notification />

                {/* Divider */}
                <div className="hidden md:block w-px h-8 bg-slate-200 dark:bg-slate-700 mx-1" />

                {/* User Dropdown */}
                <AuthDropdown auth={auth} isMobile={isMobile} />
            </div>
        </header>
    );
}
