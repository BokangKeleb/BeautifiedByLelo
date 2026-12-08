/*
 * Cart page: "Get a delivery quote". Asks the server (which asks The Courier Guy) what
 * delivery to the typed address would cost for the current cart. Information only: the
 * customer chooses and confirms the price at checkout.
 */
(function () {
    var box = document.getElementById("quote-box");
    if (!box) { return; }

    var go = document.getElementById("quote-go");
    var out = document.getElementById("quote-result");
    var ids = { street_address: "q_street", local_area: "q_area", city: "q_city", zone: "q_zone", code: "q_code" };

    function rand(n) { return "R " + Number(n).toLocaleString("en-US", { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }

    function say(text, isError) {
        out.innerHTML = "";
        var p = document.createElement("p");
        p.className = isError ? "form-alert form-alert-error" : "muted";
        p.textContent = text;
        out.appendChild(p);
    }

    go.addEventListener("click", function () {
        var body = {};
        Object.keys(ids).forEach(function (k) { body[k] = document.getElementById(ids[k]).value.trim(); });

        if (body.street_address.length < 2 || body.local_area.length < 2 || body.city.length < 2 || body.zone === "" || !/^\d{4}$/.test(body.code)) {
            say("Please fill in the street, suburb, city, province and a 4-digit postal code.", true);
            return;
        }

        go.disabled = true;
        say("Getting prices…", false);

        fetch(box.getAttribute("data-endpoint"), {
            method: "POST",
            credentials: "same-origin",
            headers: { "Content-Type": "application/json", "X-CSRF-Token": box.getAttribute("data-csrf") },
            body: JSON.stringify(body)
        }).then(function (res) {
            return res.json().then(function (data) {
                return res.ok === false && data && data.ok === true ? { ok: false } : data;
            }).catch(function () { return { ok: false }; });
        })
          .then(function (data) {
              go.disabled = false;
              if (!data || typeof data !== "object") { data = { ok: false }; }
              if (data.ok === true && Array.isArray(data.rates) && data.rates.length) {
                  out.innerHTML = "";
                  var list = document.createElement("ul");
                  list.className = "quote-list";
                  data.rates.forEach(function (r) {
                      var li = document.createElement("li");
                      var strong = document.createElement("strong");
                      strong.textContent = r.name;
                      li.appendChild(strong);
                      li.appendChild(document.createTextNode(" – " + rand(r.charge) + (r.eta ? " · " + r.eta : "")));
                      list.appendChild(li);
                  });
                  out.appendChild(list);
                  var note = document.createElement("p");
                  note.className = "muted";
                  note.textContent = "Choose your option at checkout.";
                  out.appendChild(note);
              } else if (data.reason === "invalid_address") {
                  say(data.message || "Please check your address.", true);
              } else if (data.ok === false && data.flat_allowed === true && typeof data.flat_fee === "number" && Number.isFinite(data.flat_fee) && data.flat_fee >= 0) {
                  say("Courier prices are not available right now. Standard delivery of " + rand(data.flat_fee) + " applies.", false);
              } else {
                  say(data.message || "We couldn't confirm delivery. Please try again or choose collection.", true);
              }
          })
          .catch(function () { go.disabled = false; say("Could not get a quote right now. Please try again.", true); });
    });
})();
