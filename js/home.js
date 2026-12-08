/*
 * Homepage motion for Beautified by Lelo.
 *
 *  1. Intro loader (first visit per browser session): the logo fills in from
 *     left to right while the counter runs 000 → 100, then the panel slides up.
 *  2. Scroll reveals: fade/slide, line-by-line headings, word-by-word text, staggered grids.
 *  3. Hero service card carousel.
 *
 * Everything is skipped when the visitor prefers reduced motion, and the page
 * is fully readable without this file (see the inline script in index.php).
 */
(function () {
    "use strict";

    var root = document.documentElement;
    var reduce = window.matchMedia("(prefers-reduced-motion: reduce)").matches;
    window.__homeReady = true;

    var ready = false;          // true once the intro loader has gone
    var readyCallbacks = [];
    function onReady(fn) { if (ready) { fn(); } else { readyCallbacks.push(fn); } }
    function setReady() {
        if (ready) { return; }
        ready = true;
        readyCallbacks.splice(0).forEach(function (fn) { fn(); });
    }

    /* ---------------- 1. Intro loader ---------------- */
    var loader = document.getElementById("home-loader");
    if (loader && !loader.hidden && !reduce) {
        var fill = document.getElementById("home-loader-fill");
        var count = document.getElementById("home-loader-count");
        var ink = document.getElementById("home-loader-ink");
        var FILL_MS = 1200;
        var start = performance.now();
        var ease = function (t) { return t < .5 ? 4 * t * t * t : 1 - Math.pow(-2 * t + 2, 3) / 2; };
        root.style.overflow = "hidden";
        (function tick(now) {
            var t = Math.max(0, Math.min(1, (now - start) / FILL_MS));
            var p = Math.round(ease(t) * 100);
            fill.style.width = p + "%";
            if (ink) { ink.style.clipPath = "inset(0 " + (100 - p) + "% 0 0)"; }
            count.textContent = ("00" + p).slice(-3);
            if (t < 1) { requestAnimationFrame(tick); return; }
            setTimeout(function () {
                loader.classList.add("is-out");
                setTimeout(function () {
                    root.style.overflow = "";
                    loader.remove();
                    setReady();
                }, 650);
            }, 200);
        })(start);
        try { sessionStorage.setItem("bbl_intro", "1"); } catch (e) { /* private mode */ }
    } else {
        if (loader) { loader.remove(); }
        setReady();
    }

    if (reduce) { root.classList.remove("home-anim"); }

    /* ---------------- 2. Reveals ---------------- */
    document.querySelectorAll("[data-words]").forEach(function (el) {
        var words = el.textContent.trim().split(/\s+/);
        el.textContent = "";
        words.forEach(function (w, i) {
            var s = document.createElement("span");
            s.className = "w";
            s.textContent = w;
            s.style.transitionDelay = (i * 35) + "ms";
            el.appendChild(s);
            if (i < words.length - 1) { el.appendChild(document.createTextNode(" ")); }
        });
    });

    document.querySelectorAll("[data-delay]").forEach(function (el) {
        el.style.setProperty("--d", (parseInt(el.getAttribute("data-delay"), 10) || 0) + "ms");
    });
    document.querySelectorAll("[data-stagger]").forEach(function (el) {
        Array.prototype.forEach.call(el.children, function (c, i) { c.style.setProperty("--d", (i * 90) + "ms"); });
    });
    document.querySelectorAll("[data-lines]").forEach(function (el) {
        var base = parseInt(el.getAttribute("data-delay"), 10) || 0;
        el.querySelectorAll(".lux-line > span").forEach(function (s, i) { s.style.transitionDelay = (base + i * 120) + "ms"; });
    });

    var targets = document.querySelectorAll("[data-reveal], [data-stagger], [data-lines], [data-words]");
    function show(el) {
        if (el.closest(".lux-hero")) { onReady(function () { el.classList.add("is-in"); }); }
        else { el.classList.add("is-in"); }
    }
    if (!("IntersectionObserver" in window) || reduce) {
        targets.forEach(function (el) { el.classList.add("is-in"); });
    } else {
        var io = new IntersectionObserver(function (entries) {
            entries.forEach(function (en) {
                if (en.isIntersecting) { show(en.target); io.unobserve(en.target); }
            });
        }, { rootMargin: "0px 0px -8% 0px", threshold: 0.12 });
        targets.forEach(function (el) { io.observe(el); });
    }

    /* ---------------- 3. Hero card carousel ---------------- */
    var card = document.querySelector(".lux-card");
    if (card) {
        var items = card.querySelectorAll(".lux-card-item");
        var dots = card.querySelectorAll(".lux-dots i");
        var cur = 0, timer = null;
        var go = function (stepBy) {
            var n = items.length, next = (cur + stepBy + n) % n;
            items[cur].classList.remove("is-active");
            items[cur].classList.toggle("is-up", stepBy > 0);
            items[next].classList.remove("is-up");
            items[next].classList.add("is-active");
            dots[cur].classList.remove("is-active");
            dots[next].classList.add("is-active");
            cur = next;
        };
        var restart = function () {
            clearInterval(timer);
            if (!reduce) { timer = setInterval(function () { go(1); }, 4500); }
        };
        card.querySelectorAll("button[data-step]").forEach(function (b) {
            b.addEventListener("click", function () { go(parseInt(b.getAttribute("data-step"), 10)); restart(); });
        });
        card.addEventListener("mouseenter", function () { clearInterval(timer); });
        card.addEventListener("mouseleave", restart);
        onReady(restart);
    }
})();
