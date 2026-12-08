/*
 * Beautified by Lelo
 * Custom Wig Request JavaScript
 *
 * Handles the inspiration pictures before the form is sent:
 *  - up to 4 pictures, JPG / PNG / WEBP, each under 5 MB
 *  - shows the first picture large and the rest as small thumbnails
 *  - at least one picture is required, so the form will not send without one
 *  - desired length must be a positive decimal measurement in inches
 * The server checks all of this again, so it cannot be skipped.
 */

const inspirationInput = document.getElementById("inspiration-image");
const inspirationPreview = document.getElementById("inspiration-preview");
const inspirationDefault = document.getElementById("inspiration-default");
const inspirationThumbs = document.getElementById("inspiration-thumbs");
const inspirationNote = document.getElementById("inspiration-note");

const lengthInput = document.getElementById("length");
const lengthError = document.getElementById("length-error");

if (lengthInput) {
    const validateLength = function (showError) {
        const value = lengthInput.value.trim();
        const maxLength = Number(lengthInput.dataset.maxLength);
        const valid = !lengthInput.validity.badInput && value.length <= maxLength
            && /^(?:[0-9]+(?:\.[0-9]*)?|\.[0-9]+)$/.test(value) && /[1-9]/.test(value);
        const message = valid ? "" : (value.length > maxLength
            ? "Length must be " + maxLength + " characters or fewer."
            : lengthInput.dataset.lengthError);
        lengthInput.setCustomValidity(message);
        if (showError) {
            lengthInput.setAttribute("aria-invalid", valid ? "false" : "true");
            if (lengthError) {
                lengthError.textContent = message;
                lengthError.hidden = valid;
            }
        }
        return valid;
    };
    lengthInput.addEventListener("input", function () { validateLength(true); });
    lengthInput.addEventListener("blur", function () { validateLength(true); });
    lengthInput.addEventListener("invalid", function () { validateLength(true); });
    if (lengthInput.form) {
        lengthInput.form.addEventListener("submit", function (event) {
            if (!validateLength(true)) {
                event.preventDefault();
                lengthInput.reportValidity();
            }
        });
    }
    validateLength(Boolean(lengthError && lengthError.textContent.trim()));
}

if (inspirationInput && inspirationPreview && inspirationDefault) {

    const MAX_FILES = 4;
    const MAX_SIZE = 5 * 1024 * 1024;
    const ALLOWED = ["image/jpeg", "image/png", "image/webp"];

    const say = function (text) {
        if (inspirationNote) {
            inspirationNote.textContent = text;
        }
    };

    // Keep an explicit ratio even while a newly selected local file is loading.
    const showFile = function (image, file) {
        const objectUrl = URL.createObjectURL(file);
        image.width = 600;
        image.height = 600;
        image.onload = function () {
            image.width = image.naturalWidth;
            image.height = image.naturalHeight;
            URL.revokeObjectURL(objectUrl);
        };
        image.onerror = function () {
            URL.revokeObjectURL(objectUrl);
        };
        image.src = objectUrl;
    };

    const reset = function () {
        inspirationInput.value = "";
        inspirationPreview.style.display = "none";
        inspirationPreview.removeAttribute("src");
        inspirationDefault.style.display = "";
        if (inspirationThumbs) {
            inspirationThumbs.innerHTML = "";
        }
    };

    inspirationInput.addEventListener("change", function () {

        const files = Array.from(this.files);
        say("");

        if (files.length === 0) {
            reset();
            return;
        }

        if (files.length > MAX_FILES) {
            reset();
            say("You can add up to " + MAX_FILES + " pictures. Please choose again.");
            return;
        }

        for (const file of files) {
            if (!ALLOWED.includes(file.type)) {
                reset();
                say("Each picture must be a JPG, PNG or WEBP image.");
                return;
            }
            if (file.size > MAX_SIZE) {
                reset();
                say("Each picture must be smaller than 5 MB. \"" + file.name + "\" is too big.");
                return;
            }
        }

        // First picture large.
        showFile(inspirationPreview, files[0]);
        inspirationPreview.style.display = "block";
        inspirationDefault.style.display = "none";

        // All pictures as thumbnails.
        if (inspirationThumbs) {
            inspirationThumbs.innerHTML = "";
            files.forEach(function (file, index) {
                const img = document.createElement("img");
                img.alt = "Picture " + (index + 1) + " of " + files.length;
                showFile(img, file);
                inspirationThumbs.appendChild(img);
            });
        }

        say(files.length + (files.length === 1 ? " picture" : " pictures") + " selected.");
    });

    // The form will not send without a picture.
    const form = inspirationInput.closest("form");
    if (form) {
        form.addEventListener("submit", function (event) {
            if (inspirationInput.files.length === 0) {
                event.preventDefault();
                say("Please add at least one picture of the wig or style you want.");
                inspirationInput.closest(".custom-inspiration").scrollIntoView({ behavior: "smooth", block: "center" });
            }
        });
    }
}
