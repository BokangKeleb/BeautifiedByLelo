<?php

/*
 * Custom Wig Request Page
 *
 * This page lets a customer describe the wig they want
 * and upload an inspiration image.
 *
 * The field names below match the current database:
 *
 * preferred_hairstyle
 * hair_type
 * colour
 * length
 * additional_requirements
 *
 * The server validates the request and inspiration photos before saving them.
 */

require_once "includes/shop.php";
require_once "includes/auth.php";   // customers must be logged in so we know who to send the quotation to
require_once "includes/custom_wigs.php";

$errors = [];
$old = [];
$lengthError = "";
$fields = ["preferred_hairstyle" => 150, "hair_type" => 100, "colour" => 100, "length" => CUSTOM_WIG_LENGTH_MAX_CHARS, "additional_requirements" => 2000];

if ($_SERVER["REQUEST_METHOD"] === "POST") {

    csrf_require();

    foreach ($fields as $name => $max) {
        $value = $_POST[$name] ?? "";
        $old[$name] = is_string($value) ? trim($value) : "";
        if ($name === "length") {
            $lengthError = custom_wig_length_error($value);
            if ($lengthError !== "") { $errors[] = $lengthError; }
        } elseif (!is_string($value)) {
            $errors[] = "Please enter your answers as text.";
        } elseif (mb_strlen($old[$name]) > $max) {
            $errors[] = "One of your answers is too long.";
        }
    }

    if ($old["preferred_hairstyle"] === "" && $old["additional_requirements"] === "") {
        $errors[] = "Please tell us the style you want, or describe it under additional requirements.";
    }

    // At least one picture is required (up to four): each must be a real image under 5 MB.
    $paths = [];
    if (!$errors) {
        [$paths, $uploadErrors] = custom_save_uploads($_FILES["inspiration_image"] ?? ["error" => [UPLOAD_ERR_NO_FILE]], __DIR__ . "/uploads/inspiration");
        $errors = array_merge($errors, $uploadErrors);
    }

    if (!$errors) {
        $pdo->beginTransaction();
        try {
        $pdo->prepare(
            "INSERT INTO custom_wig_requests
                (user_id, preferred_hairstyle, hair_type, colour, length, additional_requirements, inspiration_image, status)
             VALUES (?, ?, ?, ?, ?, ?, ?, 'Pending')"
        )->execute([
            customer_id(),
            $old["preferred_hairstyle"] ?: null, $old["hair_type"] ?: null, $old["colour"] ?: null,
            $old["length"], $old["additional_requirements"] ?: null, $paths[0],
        ]);
        $requestId = (int) $pdo->lastInsertId();

        foreach ($paths as $path) {
            $pdo->prepare("INSERT INTO custom_request_images (request_id, filename) VALUES (?, ?)")->execute([$requestId, $path]);
        }

        $who = $pdo->prepare("SELECT first_name, email FROM users WHERE user_id = ?");
        $who->execute([customer_id()]);
        $customer = $who->fetch();
        $cfg = require __DIR__ . "/includes/config.php";
        notification_email_queue($pdo, "custom-requested-owner:$requestId", $cfg["contact_email"], "New custom wig request #$requestId",
            ($customer["first_name"] ?? "Customer") . " (" . ($customer["email"] ?? "") . ") sent a custom wig request.\n\n"
            . "Style: " . $old["preferred_hairstyle"] . "\nHair type: " . $old["hair_type"] . "\nColour: " . $old["colour"]
            . "\nLength: " . custom_wig_length_label($old["length"]) . "\nAdditional requirements: " . $old["additional_requirements"],
            "admin/custom-requests.php#request-$requestId");
        $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            throw $e;
        }

        flash("success", "Request sent! We'll review it and send you a quotation. You can follow it under My account.");
        redirect("account.php?tab=requests");
    }
}

$pageTitle = "Custom wig request";
$pageScripts = ["js/script.js"];

include "includes/header.php";

?>

<main>

    <!-- =====================================================
         CUSTOM WIG REQUEST
         ===================================================== -->

    <section class="custom-request-page">


        <!-- =================================================
             PAGE INTRODUCTION
             ================================================= -->

        <div class="custom-request-header">

            <h1 class="custom-request-title">
                Custom Wig Request
            </h1>

            <p class="custom-request-description">
                Tell us what you want. After review, view your quotation and message Lelo in My account.
            </p>
            <p><a href="<?= e(url('account.php?tab=requests')) ?>">View your requests and continue the conversation on the website</a>.</p>

        </div>


        <?php foreach (array_unique($errors) as $err): ?>
            <p class="form-alert form-alert-error"><?= e($err) ?></p>
        <?php endforeach; ?>

        <!-- =================================================
             REQUEST CONTENT
             ================================================= -->

        <!--
            multipart/form-data is required because the form
            includes an image upload.

            The backend will handle the actual image storage
            later.
        -->
        <form
            class="custom-request-layout"
            method="post"
            action="<?= e(url("customise.php")) ?>"
            enctype="multipart/form-data">

            <?= csrf_field() ?>


            <!-- =================================================
                 LEFT: INSPIRATION UPLOAD
                 ================================================= -->

            <div class="custom-inspiration">

                <!--
                    The label makes the entire inspiration area
                    clickable, so customers don't have to click
                    a tiny file input.
                -->
                <label
                    for="inspiration-image"
                    class="inspiration-upload-area">

                    <!-- Default message shown before an image
                         is selected -->
                    <div
                        class="inspiration-default"
                        id="inspiration-default">

                        <span class="inspiration-title">
                            ADD INSPIRATION *
                        </span>

                        <span class="inspiration-description">
                            Upload up to 4 pictures of the wig or style
                            you would like (required). Choose them all at once.
                        </span>

                        <span class="inspiration-button">
                            CHOOSE IMAGE
                        </span>

                    </div>


                    <!--
                        The selected image will be displayed here
                        by JavaScript.
                    -->
                    <img
                        src=""
                        alt="Selected inspiration image"
                        width="600"
                        height="600"
                        class="inspiration-preview"
                        id="inspiration-preview">

                    <!--
                        Hidden visually, but still available
                        to the browser as the actual file input.
                    -->
                    <input
                        type="file"
                        id="inspiration-image"
                        name="inspiration_image[]"
                        multiple
                        accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp">

                </label>

                <div class="inspiration-thumbs" id="inspiration-thumbs"></div>
                <p class="inspiration-note" id="inspiration-note" role="alert"></p>

            </div>


            <!-- =================================================
                 RIGHT: REQUEST FORM
                 ================================================= -->

            <div class="custom-request-form">


                <!-- =================================================
                     PREFERRED STYLE
                     ================================================= -->

                <div class="custom-form-group">

                    <label for="preferred-hairstyle">
                        PREFERRED STYLE
                    </label>

                    <input
                        type="text"
                        id="preferred-hairstyle"
                        name="preferred_hairstyle"
                        value="<?= e($old["preferred_hairstyle"] ?? "") ?>"
                        maxlength="150"
                        placeholder="Enter your preferred hairstyle">

                </div>


                <!-- =================================================
                     HAIR TYPE
                     ================================================= -->

                <div class="custom-form-group">

                    <label for="hair-type">
                        HAIR TYPE
                    </label>

                    <input
                        type="text"
                        id="hair-type"
                        name="hair_type"
                        value="<?= e($old["hair_type"] ?? "") ?>"
                        maxlength="150"
                        placeholder="Enter your preferred hair type">

                </div>


                <!-- =================================================
                     COLOUR
                     ================================================= -->

                <div class="custom-form-group">

                    <label for="colour">
                        COLOUR
                    </label>

                    <input
                        type="text"
                        id="colour"
                        name="colour"
                        value="<?= e($old["colour"] ?? "") ?>"
                        maxlength="150"
                        placeholder="Enter your preferred colour">

                </div>


                <!-- =================================================
                     LENGTH
                     ================================================= -->

                <div class="custom-form-group">

                    <label for="length">
                        LENGTH (INCHES) <span aria-hidden="true">*</span>
                    </label>

                    <input
                        type="number"
                        id="length"
                        name="length"
                        value="<?= e($old["length"] ?? "") ?>"
                        min="0"
                        step="any"
                        inputmode="decimal"
                        required
                        data-max-length="<?= CUSTOM_WIG_LENGTH_MAX_CHARS ?>"
                        data-length-error="<?= e(CUSTOM_WIG_LENGTH_ERROR) ?>"
                        aria-describedby="length-help length-error"
                        aria-invalid="<?= $lengthError !== "" ? "true" : "false" ?>"
                        placeholder="For example, 18 or 18.5">
                    <small id="length-help" class="custom-length-help">Required. Enter a length greater than 0 in inches.</small>
                    <small id="length-error" class="custom-length-error" aria-live="polite"<?= $lengthError === "" ? " hidden" : "" ?>><?= e($lengthError) ?></small>

                </div>


                <!-- =================================================
                     ADDITIONAL REQUIREMENTS
                     ================================================= -->

                <div class="custom-form-group">

                    <label for="additional-requirements">
                        ADDITIONAL REQUIREMENTS
                    </label>

                    <textarea
                        id="additional-requirements"
                        name="additional_requirements"
                        placeholder="Tell us anything else we should know"><?= e($old["additional_requirements"] ?? "") ?></textarea>

                </div>


                <!-- =================================================
                     SUBMIT
                     ================================================= -->

                <button
                    type="submit"
                    class="custom-submit-button">
                    SUBMIT REQUEST
                </button>

            </div>

        </form>

    </section>

</main>


<?php

// Load the shared website footer.
include 'includes/footer.php';

?>
