import React, { useEffect, useMemo, useState } from "react";
import { Link, usePage } from "@inertiajs/react";
import {
    IconChevronDown,
    IconChevronUp,
    IconCornerDownRight,
} from "@tabler/icons-react";
import { isSuperAdmin } from "@/Utils/authorization";

export default function LinkItemDropdown({ icon, title, data, access, sidebarOpen, ...props }) {
    const { auth } = usePage().props;
    const superAdmin = isSuperAdmin(auth);

    const visibleItems = useMemo(
        () => data.filter((item) => superAdmin || item.permissions === true),
        [data, superAdmin]
    );

    // Open while the current page is inside this submenu, also when a later visit lands there
    const hasCurrent = visibleItems.some((item) => item.active);
    const [isOpen, setIsOpen] = useState(hasCurrent);
    useEffect(() => {
        if (hasCurrent) setIsOpen(true);
    }, [hasCurrent]);

    const canRenderParent = superAdmin || access === true || visibleItems.length > 0;

    if (!canRenderParent || visibleItems.length === 0) {
        return null;
    }

    const buttonClass = sidebarOpen
        ? "min-w-full flex items-center font-medium gap-x-3.5 px-4 py-3 hover:border-r-2 capitalize hover:cursor-pointer text-sm justify-between text-slate-600 hover:border-r-slate-700 hover:text-slate-900 dark:text-slate-400 dark:hover:border-r-slate-50 dark:hover:text-slate-100"
        : "min-w-full flex justify-center py-3 hover:border-r-2 hover:cursor-pointer text-slate-600 hover:border-r-slate-700 hover:text-slate-900 dark:text-slate-400 dark:hover:border-r-slate-50 dark:hover:text-slate-100";

    return (
        <>
            <button
                type="button"
                className={buttonClass}
                onClick={() => setIsOpen(!isOpen)}
                aria-expanded={isOpen}
                aria-label={sidebarOpen ? undefined : title}
                title={sidebarOpen ? undefined : title}
            >
                {sidebarOpen ? (
                    <>
                        <div className="flex items-center gap-x-3.5">
                            {icon}
                            {title}
                        </div>
                        {isOpen ? (
                            <IconChevronUp size={18} strokeWidth={1.5} />
                        ) : (
                            <IconChevronDown size={18} strokeWidth={1.5} />
                        )}
                    </>
                ) : !isOpen ? (
                    icon
                ) : (
                    <IconChevronDown size={20} strokeWidth={1.5} />
                )}
            </button>

            {isOpen &&
                visibleItems.map((item, index) => (
                    <Link
                        key={index}
                        href={item.href}
                        onClick={() => {
                            // Collapse submenu after navigating on mobile
                            if (window.innerWidth < 768) {
                                setIsOpen(false);
                            }
                        }}
                        aria-current={item.active ? "page" : undefined}
                        aria-label={sidebarOpen ? undefined : item.title}
                        title={sidebarOpen ? undefined : item.title}
                        className={`${
                            item.active
                                ? "border-r-2 border-r-primary-500 bg-primary-50 !text-primary-700 dark:bg-primary-950/50 dark:!text-primary-400"
                                : ""
                        } ${
                            sidebarOpen
                                ? "min-w-full flex items-center font-medium gap-x-3.5 px-5 py-3 hover:border-r-2 capitalize hover:cursor-pointer text-sm line-clamp-1 text-slate-600 hover:border-r-slate-700 hover:text-slate-900 dark:text-slate-400 dark:hover:border-r-slate-50 dark:hover:text-slate-100"
                                : "min-w-full flex justify-center py-3 hover:border-r-2 hover:cursor-pointer text-slate-600 hover:border-r-slate-700 hover:text-slate-900 dark:text-slate-400 dark:hover:border-r-slate-50 dark:hover:text-slate-100"
                        }`}
                        {...props}
                    >
                        {sidebarOpen ? (
                            <>
                                <IconCornerDownRight
                                    size={18}
                                    strokeWidth={1.5}
                                />{" "}
                                {item.title}
                            </>
                        ) : (
                            item.icon
                        )}
                    </Link>
                ))}
        </>
    );
}
