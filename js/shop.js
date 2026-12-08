/*
 * Beautified by Lelo
 * Shop JavaScript
 *
 * 1. Shop page: the filters submit themselves when one changes.
 * 2. Product page: the price, quantity limit and stock message
 *    update when the customer picks a different length.
 *
 * Both features still work without JavaScript (the shop has an
 * "Apply filters" button and the server checks stock again).
 */

// ---------- 1. Auto-submit the shop filters ----------
const filterForm = document.getElementById("filter-form");

if (filterForm) {
    filterForm.querySelectorAll("select, input[type=checkbox]").forEach(function (select) {
        select.addEventListener("change", function () {
            filterForm.submit();
        });
    });
}


// ---------- 1b. Filters: always open on desktop, folded on phones ----------
const filterDetails = document.getElementById("filter-details");

if (filterDetails) {

    const wide = window.matchMedia("(min-width: 1001px)");

    function syncFilters() {
        if (wide.matches) {
            filterDetails.open = true;
        }
    }

    syncFilters();
    wide.addEventListener("change", syncFilters);
}


// ---------- 2. Product page: length, price and stock ----------
const lengthSelect = document.getElementById("product-length");
const priceText = document.getElementById("product-price");
const qtyInput = document.getElementById("product-qty");
const stockNote = document.getElementById("stock-note");

if (lengthSelect && priceText && qtyInput) {

    const basePrice = parseFloat(priceText.dataset.base);

    function formatMoney(amount) {
        return "R " + Math.round(amount).toLocaleString("en-ZA").replace(/\s/g, ",");
    }

    function refreshVariant() {

        const option = lengthSelect.options[lengthSelect.selectedIndex];
        const extra = parseFloat(option.dataset.add) || 0;
        const stock = parseInt(option.dataset.stock, 10) || 0;

        // New price for this length (with the promotion, if there is one).
        const regular = basePrice + extra;
        let final = regular;
        const type = priceText.dataset.promoType;
        const value = parseFloat(priceText.dataset.promoValue);

        if (type && !isNaN(value)) {
            final = type === "Percentage" ? regular * (1 - value / 100) : regular - value;
            final = Math.max(1, Math.round(final));
        }

        const oldPrice = document.getElementById("product-old-price");
        const badge = priceText.querySelector(".sale-badge");

        priceText.firstChild.textContent = formatMoney(final) + " ";
        if (oldPrice) { oldPrice.textContent = formatMoney(regular); }
        const saveNote = document.getElementById("product-save");
        if (saveNote) { saveNote.textContent = "You save " + formatMoney(regular - final); }

        // Customer cannot ask for more than we have.
        qtyInput.max = stock;

        if (parseInt(qtyInput.value, 10) > stock) {
            qtyInput.value = stock;
        }

        // Stock message.
        if (stockNote) {
            stockNote.textContent = stock <= 2
                ? "Only " + stock + " left in this length."
                : "In stock";

            stockNote.className = "stock-note " + (stock <= 2 ? "stock-low" : "stock-ok");
        }
    }

    lengthSelect.addEventListener("change", refreshVariant);
    refreshVariant();
}
