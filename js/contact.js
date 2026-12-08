/*
 * Contact form: checks the fields in the browser before sending, with a message under
 * each box. The server checks everything again, so this is only for convenience.
 */
(function () {
    var form = document.getElementById("contact-form");
    if (!form) { return; }

    var count = document.getElementById("message-count");
    var message = form.elements["message"];

    function showCount() {
        if (count) { count.textContent = message.value.length + " / 2000"; }
    }
    message.addEventListener("input", showCount);
    showCount();

    function setError(field, text) {
        var wrap = field.closest(".form-field");
        var box = wrap.querySelector(".field-error");
        if (!text) {
            if (box) { box.remove(); }
            field.removeAttribute("aria-invalid");
            return true;
        }
        if (!box) {
            box = document.createElement("small");
            box.className = "field-error";
            box.style.cssText = "display:block;color:#8a1f17;margin-top:4px";
            box.setAttribute("role", "alert");
            wrap.appendChild(box);
        }
        box.textContent = text;
        field.setAttribute("aria-invalid", "true");
        return false;
    }

    var rules = {
        name: function (v) { return /^[A-Za-zÀ-ɏ][A-Za-zÀ-ɏ '\-.]{1,99}$/.test(v) ? "" : "Please enter your name (letters only, at least 2 characters)."; },
        email: function (v) { return /^[^\s@]+@[^\s@]+\.[A-Za-z]{2,}$/.test(v) && v.length <= 150 ? "" : "Please enter a valid email address so we can reply."; },
        phone: function (v) { return v === "" || /^(?:\+27|0027|27|0)[1-8][0-9]{8}$/.test(v.replace(/[\s\-().]/g, "")) ? "" : "Enter a South African number like 072 123 4567, or leave it blank."; },
        subject: function (v) { return v !== "" ? "" : "Please choose what your message is about."; },
        message: function (v) {
            v = v.trim();
            if (v.length < 10) { return "Please write at least 10 characters."; }
            if (v.length > 2000) { return "Please keep your message under 2000 characters."; }
            return "";
        }
    };

    Object.keys(rules).forEach(function (name) {
        var field = form.elements[name];
        field.addEventListener("blur", function () { setError(field, rules[name](field.value.trim())); });
    });

    form.addEventListener("submit", function (ev) {
        var firstBad = null;
        Object.keys(rules).forEach(function (name) {
            var field = form.elements[name];
            if (!setError(field, rules[name](field.value.trim())) && !firstBad) { firstBad = field; }
        });
        if (firstBad) {
            ev.preventDefault();
            firstBad.focus();
        }
    });
})();
