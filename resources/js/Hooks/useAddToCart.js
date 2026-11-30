import { useEffect, useState } from "react";
import { router } from "@inertiajs/react";
import toast from "react-hot-toast";
import { useTranslation } from "react-i18next";
import { withAddOn } from "@/Components/POS/AddOnBanner";
import { cacheModifierGroups, getCachedModifierGroups } from "@/Utils/offlineDb";

const defaultOptionIds = (groups) =>
    groups.flatMap((group) => group.options.filter((option) => option.is_default && option.available).map((option) => option.id));

// The prop is {productId: groups}; the cache keeps one record per group with its product so the offline panel can
// find them again (#418). Each option's `available` rides along as the last online load saw it (BR-2).
const cacheGroups = (modifierGroups) =>
    cacheModifierGroups(
        Object.entries(modifierGroups).flatMap(([productId, list]) => list.map((group) => ({ ...group, product_id: Number(productId) })))
    );

const groupByProduct = (cached) =>
    cached.reduce((groups, group) => {
        (groups[group.product_id] ??= []).push(group);
        return groups;
    }, {});

export default function useAddToCart(modifierGroups = {}) {
    const { t } = useTranslation();
    const [addingProductId, setAddingProductId] = useState(null);
    const [picking, setPicking] = useState(null);
    const [groups, setGroups] = useState(modifierGroups);

    useEffect(() => {
        if (navigator.onLine) {
            // The props are the live truth while online: a sold-out or switched-off option must show at once, not at
            // the next reload. The compare stops a loop from a parent that recreates the default object each render.
            setGroups((current) => (JSON.stringify(current) === JSON.stringify(modifierGroups) ? current : modifierGroups));
            cacheGroups(modifierGroups).catch(() => {});
        } else {
            getCachedModifierGroups()
                .then((cached) => setGroups(groupByProduct(cached)))
                .catch(() => {});
        }
    }, [modifierGroups]);

    const post = (product, unit, choice = {}) => {
        setAddingProductId(product.id);

        router.post(
            route("transactions.addToCart"),
            withAddOn({ product_id: product.id, qty: 1, unit_id: unit ? unit.unit_id : undefined, ...choice }),
            {
                preserveScroll: true,
                onSuccess: () => {
                    toast.success(`${product.title}${unit ? ` (${unit.code})` : ""} ditambahkan`);
                    if (choice.modifier_option_ids) setPicking(null);
                    setAddingProductId(null);
                },
                onError: (errors) => {
                    toast.error(errors?.message || errors?.modifiers || errors?.note || "Gagal menambahkan produk");
                    setAddingProductId(null);
                },
            }
        );
    };

    const addToCart = (product, unit = null) => {
        if (!product?.id) return false;

        if (product.modifiers_sold_out) {
            toast.error(`${product.title}: ${t("pos.modifiers.soldOut")}`);
            return false;
        }

        if (groups[product.id]?.length) {
            // A scan while the panel is open does not swap the menu under the cashier.
            setPicking((current) => current ?? { product, unit });
            return false;
        }

        post(product, unit);
        return true;
    };

    let panel = null;

    if (picking) {
        const menuGroups = groups[picking.product.id] ?? [];

        panel = {
            title: picking.product.title,
            basePrice: picking.unit?.sell_price ?? picking.product.menu_price,
            groups: menuGroups,
            selected: defaultOptionIds(menuGroups),
            labels: {
                required: t("pos.modifiers.required"),
                optional: t("pos.modifiers.optional"),
                range: (group) => t("pos.modifiers.range", { min: group.min_select, max: group.max_select }),
                soldOut: t("pos.modifiers.soldOut"),
                note: t("pos.modifiers.note"),
                noteCount: (count) => t("pos.modifiers.noteCount", { count }),
                portionPrice: t("pos.modifiers.portionPrice"),
                incomplete: (group) => t("pos.modifiers.incomplete", { group }),
                add: t("pos.modifiers.add"),
                cancel: t("pos.modifiers.cancel"),
            },
            processing: addingProductId !== null,
            onClose: () => setPicking(null),
            onAdd: ({ optionIds, note }) => post(picking.product, picking.unit, { modifier_option_ids: optionIds, note }),
        };
    }

    return { addToCart, addingProductId, panel };
}
