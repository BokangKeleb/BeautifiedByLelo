/*
 * Help assistant (chat-style FAQ). Everything happens in the browser:
 * the visitor's typing is only used to filter the questions on this page
 * and is never sent anywhere.
 */
(function () {
    "use strict";

    var root = document.getElementById("faq-bot");
    if (!root) { return; }

    var launcher = document.getElementById("faq-bot-launcher");
    var panel = document.getElementById("faq-bot-panel");
    var closeBtn = document.getElementById("faq-bot-close");
    var log = document.getElementById("faq-bot-log");
    var chips = document.getElementById("faq-bot-chips");
    var form = document.getElementById("faq-bot-search");
    var input = document.getElementById("faq-bot-q");
    var data;
    try { data = JSON.parse(document.getElementById("faq-bot-data").textContent); } catch (e) { return; }

    var reduce = window.matchMedia("(prefers-reduced-motion: reduce)").matches;
    var started = false;
    var contactUrl = root.querySelector(".faq-bot-foot a").getAttribute("href");

    /* ---------- chat bubbles ---------- */
    function scrollDown() { log.scrollTop = log.scrollHeight; }

    function userSays(text) {
        var b = document.createElement("div");
        b.className = "faq-msg faq-msg-user";
        b.textContent = text;              // visitor text is never treated as HTML
        log.appendChild(b);
        scrollDown();
    }

    function botSays(html, then) {
        var typing = document.createElement("div");
        typing.className = "faq-msg faq-msg-bot faq-typing";
        typing.setAttribute("aria-label", "Typing");
        typing.innerHTML = "<span></span><span></span><span></span>";
        log.appendChild(typing);
        scrollDown();
        setTimeout(function () {
            typing.remove();
            var b = document.createElement("div");
            b.className = "faq-msg faq-msg-bot";
            b.innerHTML = html;            // answers are fixed text written by the website
            log.appendChild(b);
            scrollDown();
            if (then) { then(); }
        }, reduce ? 0 : 450);
    }

    /* ---------- chips (topics, questions, follow-ups) ---------- */
    function setChips(list) {
        chips.innerHTML = "";
        list.forEach(function (c) {
            var btn = document.createElement("button");
            btn.type = "button";
            btn.className = "faq-chip" + (c.kind ? " faq-chip-" + c.kind : "");
            btn.textContent = c.label;
            btn.addEventListener("click", c.run);
            chips.appendChild(btn);
        });
        scrollDown();
    }

    function showTopics() {
        setChips(data.topics.map(function (t) {
            return { label: t, run: function () { pickTopic(t); } };
        }).concat([{ label: "Message Lelo", kind: "contact", run: messageLelo }]));
    }

    function pickTopic(topic) {
        userSays(topic);
        var qs = data.items.filter(function (i) { return i.topic === topic; });
        botSays("Here are common questions about <strong>" + escapeHtml(topic.toLowerCase()) + "</strong>:", function () {
            setChips(qs.map(function (i) { return { label: i.q, run: function () { answer(i); } }; })
                .concat([{ label: "← All topics", kind: "back", run: backToTopics }]));
        });
    }

    function answer(item) {
        userSays(item.q);
        botSays(item.a, function () {
            setChips([
                { label: "Ask something else", kind: "back", run: backToTopics },
                { label: "Message Lelo", kind: "contact", run: messageLelo }
            ]);
        });
    }

    function backToTopics() {
        botSays("What else can I help with?", showTopics);
    }

    function messageLelo() {
        userSays("Message Lelo");
        botSays("Lelo answers personally. Send her a message and you'll get a reply on the website and by email.<br><a class=\"faq-cta\" href=\"" + escapeHtml(contactUrl) + "\">Send a message →</a>", function () {
            setChips([{ label: "← All topics", kind: "back", run: backToTopics }]);
        });
    }

    /* ---------- search (filters the questions above, nothing is sent) ---------- */
    // Common words that say nothing about the topic are ignored.
    var STOP = " can cant could the and for you your yours my mine are was were with what when where which who how does did doe have has get got want need please thanks thank hello hi hey this that there here wig wigs about from into will would should just any some one ".split(" ");

    function score(item, words) {
        var hay = (item.q + " " + item.k + " " + item.topic).toLowerCase();
        return words.reduce(function (s, w) {
            if (w.length < 3 || STOP.indexOf(w) > -1) { return s; }
            var stem = w.length > 4 ? w.replace(/(ing|ed|es|s)$/, "") : w;   // "returning" -> "return"
            return s + (hay.indexOf(stem) > -1 ? 1 : 0);
        }, 0);
    }

    form.addEventListener("submit", function (e) {
        e.preventDefault();
        var text = input.value.trim().slice(0, 80);
        if (!text) { return; }
        input.value = "";
        userSays(text);
        var words = text.toLowerCase().replace(/[^a-z0-9 ]/g, " ").split(/\s+/);
        var matches = data.items
            .map(function (i) { return { item: i, s: score(i, words) }; })
            .filter(function (m) { return m.s > 0; })
            .sort(function (a, b) { return b.s - a.s; });
        // Only keep answers nearly as good as the best one.
        if (matches.length) {
            var best = matches[0].s;
            matches = matches.filter(function (m) { return m.s >= Math.max(1, best - 1) && (best < 2 || m.s >= 2); }).slice(0, 4);
        }
        if (!matches.length) {
            botSays("Sorry, I don't have an answer for that. You can pick a topic below, or message Lelo and she'll reply personally.", function () {
                setChips([{ label: "Message Lelo", kind: "contact", run: messageLelo }, { label: "← All topics", kind: "back", run: backToTopics }]);
            });
            return;
        }
        botSays(matches.length === 1 ? "I found this:" : "These might help:", function () {
            setChips(matches.map(function (m) { return { label: m.item.q, run: function () { answer(m.item); } }; })
                .concat([{ label: "← All topics", kind: "back", run: backToTopics }]));
        });
    });

    function escapeHtml(s) {
        return String(s).replace(/[&<>"']/g, function (c) { return { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[c]; });
    }

    /* ---------- open / close ---------- */
    function open() {
        panel.hidden = false;
        requestAnimationFrame(function () { root.classList.add("is-open"); });
        launcher.setAttribute("aria-expanded", "true");
        if (!started) {
            started = true;
            botSays("Hi! I'm the Beautified by Lelo help assistant. Pick a topic or type a question.", showTopics);
        }
        setTimeout(function () { (chips.querySelector("button") || input).focus(); }, reduce ? 0 : 500);
    }

    function close() {
        root.classList.remove("is-open");
        launcher.setAttribute("aria-expanded", "false");
        setTimeout(function () { panel.hidden = true; }, reduce ? 0 : 250);
        launcher.focus();
    }

    launcher.addEventListener("click", function () { root.classList.contains("is-open") ? close() : open(); });
    closeBtn.addEventListener("click", close);
    document.addEventListener("keydown", function (e) {
        if (e.key === "Escape" && root.classList.contains("is-open")) { close(); }
    });
})();
