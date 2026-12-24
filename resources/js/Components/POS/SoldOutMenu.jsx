import React from "react";
import { router } from "@inertiajs/react";
import { Menu } from "@headlessui/react";
import { IconDotsVertical } from "@tabler/icons-react";
import { useTranslation } from "react-i18next";
import toast from "react-hot-toast";
import hasAnyPermission from "@/Utils/Permission";

/** REQ-014: marks a menu sold out for today at the open shift's outlet, or makes it available again. */
export default function SoldOutMenu({ product, describedBy }) {
    const { t } = useTranslation();

    if (!hasAnyPermission(["menu-sold-out-manage"])) return null;

    const marked = Boolean(product.sold_out_today);
    const toggle = () => {
        const options = {
            preserveScroll: true,
            only: ["products"],
            onSuccess: () => toast.success(t(`pos.soldOutToday.${marked ? "cleared" : "marked"}`, { menu: product.title })),
            onError: (errors) => toast.error(Object.values(errors)[0] ?? t("pos.soldOutToday.failed")),
        };

        if (marked) {
            router.delete(route("transactions.menu-sold-out.destroy", product.id), options);
        } else {
            router.post(route("transactions.menu-sold-out.store"), { product_id: product.id }, options);
        }
    };

    // Margins: the 44px target reaches into the card padding and row gap, so the name keeps its width.
    return (
        <Menu as="div" className="-ml-1 -mr-3 -mt-3 shrink-0">
            <Menu.Button
                // The menu title is the description, not the name: a lookup by title must find only the card button.
                aria-label={t("pos.soldOutToday.actions")}
                aria-describedby={describedBy}
                className="flex min-h-11 min-w-11 items-center justify-center rounded-md text-slate-500 hover:bg-slate-100 dark:text-slate-400 dark:hover:bg-slate-800"
            >
                <IconDotsVertical size={16} aria-hidden="true" />
            </Menu.Button>
            {/* anchor: drawn outside the card, which clips its content */}
            <Menu.Items
                anchor="bottom end"
                className="z-50 rounded-lg border border-slate-200 bg-white py-1 shadow-lg dark:border-slate-700 dark:bg-slate-900"
            >
                <Menu.Item>
                    <button
                        type="button"
                        onClick={toggle}
                        className="block min-h-11 w-full px-4 py-2 text-left text-sm text-slate-700 data-[focus]:bg-slate-100 dark:text-slate-200 dark:data-[focus]:bg-slate-800"
                    >
                        {t(`pos.soldOutToday.${marked ? "clear" : "mark"}`)}
                    </button>
                </Menu.Item>
            </Menu.Items>
        </Menu>
    );
}
