<?php
/* Pure packing and quote context: callers supply settings; no configuration, database or network reads. */
require_once __DIR__ . '/shiplogic.php';

function delivery_context_error(string $code, string $message, array $fields = []): never
{
    throw new ShiplogicQuoteException($code, $message, $code === 'invalid_input' ? 422 : 503, false, $fields);
}

function delivery_context_canonical($value)
{
    if (is_array($value)) {
        foreach ($value as $key => $item) { $value[$key] = delivery_context_canonical($item); }
        if (!array_is_list($value)) { ksort($value, SORT_STRING); }
    } elseif ((!is_scalar($value) && $value !== null) || (is_float($value) && !is_finite($value))) {
        delivery_context_error('configuration_error', 'Courier settings must contain finite numbers and plain configuration values.');
    }
    return $value;
}

function delivery_context_digest(array $value): string
{
    try {
        return hash('sha256', json_encode(delivery_context_canonical($value), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
    } catch (JsonException $e) {
        delivery_context_error('configuration_error', 'The courier quotation context could not be encoded.');
    }
}

function delivery_context_production(array $settings): bool
{
    return strtolower(trim((string) ($settings['environment'] ?? 'sandbox'))) === 'production';
}

/* Normalize exactly the address fields used by the rates payload. */
function delivery_context_address(array $address, bool $collection = false): array
{
    $address = array_merge(['country' => 'ZA', 'type' => $collection ? 'business' : 'residential'], $address);
    $clean = [];
    $code = $collection ? 'configuration_error' : 'invalid_input';
    foreach (['street_address', 'local_area', 'city', 'zone', 'country', 'code'] as $field) {
        $value = $address[$field] ?? null;
        if (!is_string($value) || strlen($value) > 250 || preg_match('/[\x00-\x1F\x7F]/', $value)
            || (trim($value) === '' && !($collection && $field === 'street_address'))) {
            delivery_context_error($code, $collection ? 'Configure a valid courier collection address.' : 'Supply a valid delivery address.', [$field]);
        }
        $clean[$field] = trim($value);
    }
    $clean['country'] = strtoupper($clean['country']);
    if ($clean['country'] !== 'ZA' || !preg_match('/^\d{4}$/D', $clean['code'])) {
        delivery_context_error($code, 'Courier quotations require a South African address and four-digit postcode.');
    }
    $provinces = ['EC' => 'Eastern Cape', 'FS' => 'Free State', 'GP' => 'Gauteng', 'KZN' => 'KwaZulu-Natal',
        'LP' => 'Limpopo', 'MP' => 'Mpumalanga', 'NC' => 'Northern Cape', 'NW' => 'North West', 'WC' => 'Western Cape'];
    $province = $provinces[strtoupper($clean['zone'])] ?? null;
    foreach ($provinces as $name) { if (strcasecmp($name, $clean['zone']) === 0) { $province = $name; break; } }
    if ($province === null) { delivery_context_error($code, 'Courier quotations require a South African province.'); }
    $clean['zone'] = $province;
    if (!is_string($address['type']) || !in_array($address['type'], ['business', 'residential'], true)) {
        delivery_context_error($code, 'Configure a valid courier address type.');
    }
    $company = $address['company'] ?? '';
    if (!is_string($company) || strlen($company) > 150 || preg_match('/[\x00-\x1F\x7F]/', $company)) {
        delivery_context_error($code, 'Courier company names must be plain text.');
    }
    $clean['type'] = $address['type'];
    $clean['company'] = trim($company);
    return $clean;
}

function delivery_context_quantity(array $items): int
{
    $count = 0;
    foreach ($items as $item) {
        $quantity = is_array($item) ? ($item['quantity'] ?? null) : null;
        if (is_string($quantity) && preg_match('/^[1-9]\d*$/D', $quantity)
            && strlen($quantity) <= strlen((string) PHP_INT_MAX)
            && (strlen($quantity) < strlen((string) PHP_INT_MAX) || strcmp($quantity, (string) PHP_INT_MAX) <= 0)) {
            $quantity = (int) $quantity;
        }
        if (!is_int($quantity) || $quantity < 1) { delivery_context_error('invalid_input', 'Cart quantities must be positive whole numbers.'); }
        if ($quantity > PHP_INT_MAX - $count) { delivery_context_error('packing_capacity_exceeded', 'This order needs a separate courier quotation.'); }
        $count += $quantity;
    }
    if ($count < 1) { delivery_context_error('invalid_input', 'A courier quotation requires a non-empty cart.'); }
    return $count;
}

function delivery_context_parcel(array $box, $weight): array
{
    $parcel = [];
    foreach (['length', 'width', 'height'] as $dimension) {
        $value = $box[$dimension] ?? null;
        if ((!is_int($value) && !is_float($value)) || !is_finite((float) $value) || $value <= 0 || $value > 1000) {
            delivery_context_error('packing_not_configured', 'Courier box dimensions and packed weights must be configured.');
        }
        $parcel['submitted_' . $dimension . '_cm'] = (float) $value;
    }
    if ((!is_int($weight) && !is_float($weight)) || !is_finite((float) $weight) || $weight <= 0 || $weight > 1000) {
        delivery_context_error('packing_not_configured', 'A configured packed weight is required for this box and quantity.');
    }
    $parcel['submitted_weight_kg'] = (float) $weight;
    return $parcel;
}

function delivery_build_physical_parcels(array $items, array $settings): array
{
    $count = delivery_context_quantity($items);
    if (!array_key_exists('packing', $settings)) {
        if (delivery_context_production($settings)) { delivery_context_error('packing_not_configured', 'Configure combined packed-parcel settings before enabling production courier quotations.'); }
        if ($count > 10) { delivery_context_error('packing_capacity_exceeded', 'This order needs more than ten physical courier parcels.'); }
        $legacy = $settings['parcel'] ?? null;
        if (!is_array($legacy)) { delivery_context_error('packing_not_configured', 'Configure a packed parcel before requesting courier quotations.'); }
        return array_fill(0, $count, delivery_context_parcel($legacy, $legacy['weight'] ?? null));
    }
    $packing = $settings['packing'];
    if (!is_array($packing) || ($packing['mode'] ?? null) !== 'combined') {
        delivery_context_error('packing_not_configured', 'Configure the combined courier packing policy.');
    }
    $medium = is_array($packing['medium'] ?? null) ? $packing['medium'] : [];
    if ($count === 1) { return [delivery_context_parcel($medium, $medium['weight_kg'] ?? null)]; }
    $capacity = $packing['large_capacity'] ?? null;
    if (!is_int($capacity) || $capacity < 2) { delivery_context_error('packing_not_configured', 'Confirm the maximum number of wigs that fit in one large box.'); }
    $fullBoxes = intdiv($count, $capacity);
    $remainder = $count % $capacity;
    $boxCount = $fullBoxes + ($remainder > 0 ? 1 : 0);
    if ($boxCount > 10) { delivery_context_error('packing_capacity_exceeded', 'This order needs more than ten physical courier parcels.'); }
    $large = is_array($packing['large'] ?? null) ? $packing['large'] : [];
    $weights = is_array($large['weights_kg'] ?? null) ? $large['weights_kg'] : [];
    $parcels = [];
    if ($fullBoxes > 0) { $parcels = array_fill(0, $fullBoxes, delivery_context_parcel($large, $weights[$capacity] ?? null)); }
    if ($remainder === 1) { $parcels[] = delivery_context_parcel($medium, $medium['weight_kg'] ?? null); }
    elseif ($remainder > 1) { $parcels[] = delivery_context_parcel($large, $weights[$remainder] ?? null); }
    return $parcels;
}

function delivery_context_day_policy($policy): array
{
    if (!is_array($policy) || ($policy['day_basis'] ?? null) !== 'calendar'
        || !is_int($policy['minimum_days'] ?? null) || !is_int($policy['maximum_days'] ?? null)
        || $policy['minimum_days'] < 0 || $policy['maximum_days'] < $policy['minimum_days'] || $policy['maximum_days'] > 3650) {
        delivery_context_error('configuration_error', 'Configure a valid calendar-day delivery preparation policy.');
    }
    return ['minimum_days' => $policy['minimum_days'], 'maximum_days' => $policy['maximum_days'], 'day_basis' => 'calendar'];
}

function delivery_context_preparation(array $settings): array
{
    if (!array_key_exists('preparation', $settings)) {
        if (delivery_context_production($settings)) { delivery_context_error('configuration_error', 'Configure preparation time before enabling production courier quotations.'); }
        return ['minimum_days' => 0, 'maximum_days' => 0, 'day_basis' => 'calendar'];
    }
    return delivery_context_day_policy($settings['preparation']);
}

function delivery_build_quote_context(array $address, array $items, float $declared, array $settings, ?DateTimeImmutable $now = null): array
{
    $zone = new DateTimeZone('Africa/Johannesburg');
    $today = ($now ?? new DateTimeImmutable('now', $zone))->setTimezone($zone)->setTime(0, 0);
    $preparation = delivery_context_preparation($settings);
    $dispatch = $today->modify('+' . $preparation['maximum_days'] . ' days')->format('Y-m-d');
    $originInput = $settings['collection'] ?? null;
    if (!is_array($originInput)) { delivery_context_error('configuration_error', 'Configure a courier collection address.'); }
    $origin = delivery_context_address($originInput, true);
    $destination = delivery_context_address($address);
    $parcels = delivery_build_physical_parcels($items, $settings);
    if (!is_finite($declared) || $declared < 0 || $declared > 1000000) {
        delivery_context_error('invalid_input', 'The declared parcel value must be between zero and one million rand.');
    }
    $originId = $settings['origin_id'] ?? null;
    if ($originId !== null && (!is_string($originId) || trim($originId) === '' || strlen($originId) > 150 || preg_match('/[\x00-\x1F\x7F]/', $originId))) {
        delivery_context_error('configuration_error', 'Configure a valid courier origin identifier.');
    }
    $originId = $originId !== null ? trim($originId) : 'origin-' . delivery_context_digest($origin);
    // Credentials influence rates, but only their opaque digest may leave this helper.
    $configurationHash = delivery_context_digest(['settings' => $settings, 'resolved_endpoint' => (new ShiplogicRatesService($settings))->endpointUrl()]);
    $context = ['parcels' => $parcels, 'collection_min_date' => $dispatch, 'configuration_hash' => $configurationHash,
        'origin' => $origin, 'origin_id' => $originId, 'source_day' => $today->format('Y-m-d'), 'preparation' => $preparation];
    $context['fingerprint'] = delivery_context_digest(['version' => 1, 'context' => $context, 'delivery_address' => $destination,
        'declared_value' => max(0.0, round($declared, 2))]);
    return $context;
}

function delivery_flat_fallback_allowed(array $result): bool
{
    return ($result['ok'] ?? null) === false && in_array($result['reason'] ?? null, ['disabled', 'temporary_api_failure'], true);
}

function delivery_preparation_notice(array $settings): string
{
    if (!array_key_exists('preparation', $settings)) { return ''; }
    $preparation = delivery_context_day_policy($settings['preparation']);
    $range = static fn(int $min, int $max): string => $min === $max ? (string) $min : $min . '–' . $max;
    $notice = 'Preparation takes ' . $range($preparation['minimum_days'], $preparation['maximum_days']) . ' calendar days after payment confirmation.';
    if (array_key_exists('standard_delivery', $settings)) {
        $standard = delivery_context_day_policy($settings['standard_delivery']);
        $notice .= ' Standard delivery usually takes another ' . $range($standard['minimum_days'], $standard['maximum_days'])
            . ' calendar days after dispatch, typically ' . $range($preparation['minimum_days'] + $standard['minimum_days'], $preparation['maximum_days'] + $standard['maximum_days'])
            . ' calendar days in total.';
    }
    return $notice . ' Faster courier options may be available after preparation.';
}
