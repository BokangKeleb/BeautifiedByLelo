/*
 * Promotions: live countdowns, the dismissible announcement bar, and the
 * "before you go" offer (desktop only, at most once per browser session).
 */
(function () {
    "use strict";

    function store(key, val) {
        try {
            if (val === undefined) { return sessionStorage.getItem(key); }
            sessionStorage.setItem(key, val);
        } catch (e) { return null; }
        return null;
    }

    /* ---------- countdowns ---------- */
    var counters = document.querySelectorAll("[data-promo-end]");
    function pad(n) { return (n < 10 ? "0" : "") + n; }
    function tick() {
        var now = Date.now();
        counters.forEach(function (el) {
            var left = Math.max(0, Math.floor((new Date(el.getAttribute("data-promo-end")).getTime() - now) / 1000));
            var d = Math.floor(left / 86400), h = Math.floor(left % 86400 / 3600), m = Math.floor(left % 3600 / 60), s = left % 60;
            if (el.classList.contains("promo-countdown-boxes")) {
                var set = function (k, v) { var b = el.querySelector('[data-part="' + k + '"]'); if (b) { b.textContent = pad(v); } };
                set("d", d); set("h", h); set("m", m); set("s", s);
            } else if (left === 0) {
                el.textContent = "ends today";
            } else {
                el.textContent = "ends in " + (d > 0 ? d + "d " : "") + h + "h " + pad(m) + "m" + (d === 0 ? " " + pad(s) + "s" : "");
            }
        });
    }
    if (counters.length) { tick(); setInterval(tick, 1000); }

    /* ---------- announcement bar ---------- */
    var bar = document.querySelector(".promo-bar");
    if (bar) {
        var barKey = "bbl_promo_bar_" + bar.getAttribute("data-promo-id");
        if (store(barKey) === "hidden") { bar.remove(); }
        else {
            bar.querySelector(".promo-bar-close").addEventListener("click", function () {
                bar.classList.add("is-closing");
                store(barKey, "hidden");
                setTimeout(function () { bar.remove(); }, 250);
            });
        }
    }

    /* ---------- "before you go" offer ---------- */
    var exit = document.getElementById("promo-exit");
    var canHover = window.matchMedia("(hover: hover) and (pointer: fine)").matches;
    if (exit && canHover) {
        var key = "bbl_promo_exit_" + exit.getAttribute("data-promo-id");
        var armed = false, lastFocus = null;
        setTimeout(function () { armed = store(key) !== "shown"; }, 6000); // never in the first seconds of a visit
        function close() {
            exit.classList.remove("is-open");
            setTimeout(function () { exit.hidden = true; }, 250);
            document.removeEventListener("keydown", onKey);
            if (lastFocus) { lastFocus.focus(); }
        }
        function onKey(e) {
            if (e.key === "Escape") { close(); }
            if (e.key === "Tab") { // keep focus inside the dialog
                var f = exit.querySelectorAll("a, button");
                if (e.shiftKey && document.activeElement === f[0]) { e.preventDefault(); f[f.length - 1].focus(); }
                else if (!e.shiftKey && document.activeElement === f[f.length - 1]) { e.preventDefault(); f[0].focus(); }
            }
        }
        document.addEventListener("mouseout", function (e) {
            if (!armed || e.relatedTarget || e.clientY > 10) { return; } // only when the pointer leaves through the top
            armed = false;
            store(key, "shown");
            lastFocus = document.activeElement;
            exit.hidden = false;
            requestAnimationFrame(function () { exit.classList.add("is-open"); });
            exit.querySelector(".promo-hero-cta").focus();
            document.addEventListener("keydown", onKey);
        });
        exit.querySelectorAll("[data-close]").forEach(function (b) { b.addEventListener("click", close); });
    }
})();
