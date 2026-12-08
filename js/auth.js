/* Login / register / reset pages: show-hide password and live "passwords match" hint. */
(function () {
    document.querySelectorAll('input[type="password"]').forEach(function (input) {
        var btn = document.createElement("button");
        btn.type = "button";
        btn.className = "pw-toggle";
        btn.textContent = "Show";
        btn.setAttribute("aria-label", "Show password");
        input.parentNode.style.position = "relative";
        input.parentNode.insertBefore(btn, input.nextSibling);
        input.style.paddingRight = "64px";

        btn.addEventListener("click", function () {
            var show = input.type === "password";
            input.type = show ? "text" : "password";
            btn.textContent = show ? "Hide" : "Show";
            btn.setAttribute("aria-label", (show ? "Hide" : "Show") + " password");
        });
    });

    var pw = document.getElementById("password");
    var confirm = document.getElementById("confirm_password");
    var hint = document.getElementById("match-hint");

    if (pw && confirm && hint) {
        function check() {
            if (confirm.value === "") { hint.textContent = ""; return; }
            var same = pw.value === confirm.value;
            hint.textContent = same ? "Passwords match" : "Passwords do not match yet";
            hint.style.color = same ? "#2d5a37" : "#8a1f17";
        }
        pw.addEventListener("input", check);
        confirm.addEventListener("input", check);
    }
})();
