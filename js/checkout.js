/*
 * Checkout page: show/hide the address box, fetch live Courier Guy prices
 * and keep the order total up to date.
 *
 * The prices shown here are only a preview. The server works out the real
 * delivery price again when the order is placed.
 */
(function () {
    var form = document.getElementById("checkout-form");
    if (!form) { return; }

    var flat = parseFloat(form.dataset.fee) || 0;
    var subtotal = parseFloat(form.dataset.subtotal) || 0;
    var courierOn = form.dataset.courier === "1";
    var endpoint = form.dataset.endpoint;
    var csrf = form.dataset.csrf;

    var addressField = document.getElementById("address-field");
    var collectionField = document.getElementById("collection-field");
    var sumFee = document.getElementById("sum-fee");
    var sumTotal = document.getElementById("sum-total");
    var box = document.getElementById("courier-box");
    var statusEl = document.getElementById("courier-status");
    var optionsEl = document.getElementById("courier-options");
    var serviceInput = document.getElementById("courier_service");

    var fields = ["street_address", "local_area", "city", "zone", "code"].map(function (n) { return form.elements[n]; });
    var current = null;   // { fee: number } once a price is chosen
    var timer = null;
    var requestId = 0;
    var deliveryError = "";

    function rand(n) {
        return "R " + Number(n).toLocaleString("en-US", { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    }

    function isDelivery() {
        return form.querySelector("input[name=delivery_method]:checked").value === "Delivery";
    }

    function render() {
        var delivery = isDelivery();
        addressField.style.display = delivery ? "" : "none";
        if (collectionField) { collectionField.hidden = delivery; }

        var fee = 0;
        var label = "Free";
        if (delivery) {
            if (!courierOn) { fee = flat; label = rand(flat); }
            else if (current) { fee = current.fee; label = rand(current.fee); }
            else { label = "Choose an option"; }
        }
        sumFee.textContent = label;
        sumTotal.textContent = rand(subtotal + fee);
    }

    function addressComplete() {
        var v = {};
        fields.forEach(function (f) { v[f.name] = f.value.trim(); });
        return v.street_address.length > 1 && v.local_area.length > 1 && v.city.length > 1 && v.zone !== "" && /^\d{4}$/.test(v.code) ? v : null;
    }

    var preview = document.getElementById("address-preview");
    var confirmBox = document.getElementById("address_confirm");

    function updatePreview() {
        if (!preview) { return; }
        var parts = fields.map(function (f) { return f.value.trim(); }).filter(function (v) { return v !== ""; });
        preview.textContent = parts.length ? parts.join(", ") : "Your address will appear here.";
    }

    function showMessage(text) {
        statusEl.textContent = text;
        statusEl.style.display = text ? "" : "none";
    }

    function showDeliveryError(message) {
        current = null;
        serviceInput.value = "";
        deliveryError = message;
        showMessage(message);
        render();
    }

    function choose(code, fee) {
        serviceInput.value = code;
        current = { fee: fee };
        render();
    }

    function showFlat(message, fee) {
        optionsEl.innerHTML = "";
        showMessage(message + " Standard delivery applies: " + rand(fee) + ".");
        choose("flat", fee);
    }

    function showRates(rates) {
        optionsEl.innerHTML = "";
        showMessage("Choose how you'd like it delivered:");
        var keep = serviceInput.value;

        rates.forEach(function (r, i) {
            var label = document.createElement("label");
            label.className = "choice";
            var radio = document.createElement("input");
            radio.type = "radio";
            radio.name = "courier_choice";
            radio.value = r.code;
            var text = document.createElement("span");
            var strong = document.createElement("strong");
            strong.textContent = r.name;
            text.appendChild(strong);
            text.appendChild(document.createTextNode(" – " + rand(r.charge) + (r.eta ? " · " + r.eta : "")));
            label.appendChild(radio);
            label.appendChild(text);
            radio.addEventListener("change", function () { choose(r.code, r.charge); });
            optionsEl.appendChild(label);
            if (r.code === keep) { radio.checked = true; choose(r.code, r.charge); }
        });

        // Nothing kept from before: no option is chosen until the customer picks one.
        if (!optionsEl.querySelector("input:checked")) {
            serviceInput.value = "";
            current = null;
            render();
        }
    }

    function fetchRates() {
        if (!courierOn || !isDelivery()) { return; }
        var v = addressComplete();
        serviceInput.value = "";
        current = null;
        deliveryError = "";
        optionsEl.innerHTML = "";
        render();
        if (!v) { showMessage("Enter your address to see delivery options."); return; }

        showMessage("Getting delivery prices…");
        var id = ++requestId;

        fetch(endpoint, {
            method: "POST",
            credentials: "same-origin",
            headers: { "Content-Type": "application/json", "X-CSRF-Token": csrf },
            body: JSON.stringify(v)
        }).then(function (res) {
            return res.json().then(function (data) {
                return res.ok === false && data && data.ok === true ? { ok: false } : data;
            }).catch(function () { return { ok: false }; });
        })
          .then(function (data) {
              if (id !== requestId) { return; }   // an older answer arrived late
              if (!data || typeof data !== "object") { data = { ok: false }; }
              if (data.ok === true && Array.isArray(data.rates) && data.rates.length) { showRates(data.rates); }
              else if (data.reason === "invalid_address") { showDeliveryError(data.message || "Please check your address."); }
              else if (data.ok === false && data.flat_allowed === true && typeof data.flat_fee === "number" && Number.isFinite(data.flat_fee) && data.flat_fee >= 0) {
                  showFlat(data.message || "Courier prices are not available right now.", data.flat_fee);
              } else { showDeliveryError(data.message || "We couldn't confirm delivery. Please try again or choose collection."); }
          })
          .catch(function () { if (id === requestId) { showDeliveryError("We couldn't confirm delivery. Please try again or choose collection."); } });
    }

    function scheduleFetch() {
        clearTimeout(timer);
        timer = setTimeout(fetchRates, 600);
    }

    form.addEventListener("change", function (e) {
        if (e.target.name === "delivery_method") { render(); if (isDelivery()) { fetchRates(); } }
    });
    fields.forEach(function (f) {
        f.addEventListener("input", scheduleFetch);
        f.addEventListener("change", scheduleFetch);
        f.addEventListener("input", updatePreview);
        f.addEventListener("change", updatePreview);
    });
    updatePreview();

    form.addEventListener("submit", function (e) {
        if (isDelivery() && confirmBox && !confirmBox.checked) {
            e.preventDefault();
            document.getElementById("address-confirm-box").classList.add("is-missing");
            document.getElementById("address-confirm-box").scrollIntoView({ behavior: "smooth", block: "center" });
            return;
        }
        if (courierOn && isDelivery() && !current) {
            e.preventDefault();
            showMessage(deliveryError || (addressComplete() ? "Please choose one of the delivery options." : "Please enter your full address to see delivery options."));
            box.scrollIntoView({ behavior: "smooth", block: "center" });
        }
    });

    if (confirmBox) {
        confirmBox.addEventListener("change", function () {
            document.getElementById("address-confirm-box").classList.remove("is-missing");
        });
    }

    render();
    if (courierOn && isDelivery() && addressComplete()) { fetchRates(); }
})();
