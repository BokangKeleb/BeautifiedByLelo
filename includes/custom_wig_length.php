<?php
/* Lengths are measured in inches, like the existing shop variants. No catalogue range is imposed on bespoke requests. */
const CUSTOM_WIG_LENGTH_UNIT = 'inches';
const CUSTOM_WIG_LENGTH_MAX_CHARS = 50; // Existing custom_wig_requests.length storage limit.
const CUSTOM_WIG_LENGTH_ERROR = 'Enter a length greater than 0 in inches, using numbers only (for example, 18 or 18.5).';

function custom_wig_length_error($value): string
{
    if (!is_string($value)) {
        return CUSTOM_WIG_LENGTH_ERROR;
    }
    $value = trim($value);
    if (strlen($value) > CUSTOM_WIG_LENGTH_MAX_CHARS) {
        return 'Length must be ' . CUSTOM_WIG_LENGTH_MAX_CHARS . ' characters or fewer.';
    }
    // Check decimal digits without rounding or converting the stored measurement to a float.
    if (!preg_match('/\A(?:[0-9]+(?:\.[0-9]*)?|\.[0-9]+)\z/', $value) || !preg_match('/[1-9]/', $value)) {
        return CUSTOM_WIG_LENGTH_ERROR;
    }
    return '';
}

function custom_wig_length_label(?string $value): string
{
    $value = trim($value ?? '');
    // Older free-text measurements retain exactly their existing meaning and unit.
    return $value !== '' && custom_wig_length_error($value) === '' ? $value . ' ' . CUSTOM_WIG_LENGTH_UNIT : $value;
}
