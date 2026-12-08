<?php

/*
 * ShipLogic (The Courier Guy) price quotes.
 * Quotation only: this never books a shipment. It has no database or payment dependencies.
 * The API key comes from config.local.php and is only ever used on the server.
 */
final class ShiplogicQuoteException extends RuntimeException
{
    public string $errorCode;
    public int $httpStatus;
    public bool $retryable;
    public array $fields;

    public function __construct(string $code, string $message, int $status, bool $retryable = false, array $fields = [])
    {
        parent::__construct($message);
        $this->errorCode = $code;
        $this->httpStatus = $status;
        $this->retryable = $retryable;
        $this->fields = $fields;
    }
}

final class ShiplogicRatesService
{
    private const MAX_RESPONSE_BYTES = 1048576;
    private array $config;
    private array $collectionAddress;
    private $transport;

    /* $transport is only for offline tests; it is never set from visitor input. */
    public function __construct(array $config, ?callable $transport = null)
    {
        $this->config = $config;
        $this->collectionAddress = array_merge(['type' => 'business', 'country' => 'ZA'], $config['collection'] ?? []);
        $this->transport = $transport;
    }

    public static function fromConfig(?array $settings = null): self
    {
        if ($settings === null) {
            $all = require __DIR__ . '/config.php';
            $settings = $all['shiplogic'] ?? [];
        }
        return new self($settings);
    }

    public function isEnabled(): bool
    {
        return !empty($this->config['enabled']) && trim((string) ($this->config['api_key'] ?? '')) !== '';
    }

    public function quote(array $input): array
    {
        if (!$this->isEnabled()) {
            throw new ShiplogicQuoteException('not_configured', 'Courier delivery prices are not switched on.', 503);
        }
        $payload = $this->buildPayload($input);
        $token = $this->readToken();
        $response = $this->transport
            ? ($this->transport)($this->apiUrl(), $payload, $token)
            : $this->postRates($payload, $token);
        $rates = $this->parseResponse($response);

        return [
            'ok' => true,
            'status' => $rates ? 'rates_available' : 'no_services',
            'environment' => (string) ($this->config['environment'] ?? 'sandbox'),
            'carrier' => 'The Courier Guy',
            'currency' => 'ZAR',
            'quoted_at' => (new DateTimeImmutable('now', new DateTimeZone('Africa/Johannesburg')))->format(DATE_ATOM),
            'payload' => $payload,
            'rates' => $rates,
        ];
    }

    public function endpointUrl(): string
    {
        return $this->apiUrl();
    }

    private function apiUrl(): string
    {
        $override = trim((string) ($this->config['api_url'] ?? ''));
        if ($override !== '') {
            return $override;
        }
        // Current Bearer-token routes; an environment label now selects its default host.
        return match ((string) ($this->config['environment'] ?? 'sandbox')) {
            'production' => 'https://api.portal.thecourierguy.co.za/v2/rates',
            'sandbox' => 'https://api.shiplogic.com/v2/rates',
            default => throw new ShiplogicQuoteException('configuration_error', 'The courier environment must be sandbox or production.', 503),
        };
    }

    public function buildPayload(array $input): array
    {
        $delivery = $this->validateAddress($input['delivery_address'] ?? null, false);
        $collection = $this->validateAddress($this->collectionAddress, true);
        $parcels = $input['parcels'] ?? null;
        if (!is_array($parcels) || !array_is_list($parcels) || count($parcels) < 1 || count($parcels) > 10) {
            $this->invalidInput('Supply between 1 and 10 parcels.', ['parcels']);
        }
        $cleanParcels = [];
        foreach ($parcels as $index => $parcel) {
            $clean = [];
            foreach (['submitted_length_cm', 'submitted_width_cm', 'submitted_height_cm', 'submitted_weight_kg'] as $field) {
                $value = is_array($parcel) ? ($parcel[$field] ?? null) : null;
                if ((!is_int($value) && !is_float($value)) || !is_finite((float) $value) || $value <= 0 || $value > 1000) {
                    $this->invalidInput('Parcel dimensions (cm) and weight (kg) must be positive JSON numbers, no greater than 1000.', ["parcels.$index.$field"]);
                }
                $clean[$field] = (float) $value;
            }
            $cleanParcels[] = $clean;
        }
        $declared = $input['declared_value'] ?? 0;
        if ((!is_int($declared) && !is_float($declared)) || !is_finite((float) $declared) || $declared < 0 || $declared > 1000000) {
            $this->invalidInput('declared_value must be a JSON number between 0 and 1000000 rand.', ['declared_value']);
        }
        $today = (new DateTimeImmutable('today', new DateTimeZone('Africa/Johannesburg')))->format('Y-m-d');
        $date = $input['collection_min_date'] ?? $today;
        $parsed = is_string($date) ? DateTimeImmutable::createFromFormat('!Y-m-d', $date, new DateTimeZone('Africa/Johannesburg')) : false;
        if (!$parsed || $parsed->format('Y-m-d') !== $date || $date < $today) {
            $this->invalidInput('collection_min_date must be a valid YYYY-MM-DD date, today or later in South Africa.', ['collection_min_date']);
        }
        return [
            'collection_address' => $collection,
            'delivery_address' => $delivery,
            'parcels' => $cleanParcels,
            'declared_value' => (float) $declared,
            'collection_min_date' => $date,
        ];
    }

    private function validateAddress($address, bool $collection): array
    {
        $prefix = $collection ? 'collection_address' : 'delivery_address';
        if (!is_array($address)) {
            $this->invalidInput('Supply a structured South African delivery_address object.', [$prefix]);
        }
        $clean = [];
        foreach (['street_address', 'local_area', 'city', 'zone', 'country', 'code'] as $field) {
            $value = $address[$field] ?? null;
            if (!is_string($value) || strlen($value) > 250 || preg_match('/[\x00-\x1F\x7F]/', $value)
                || (trim($value) === '' && !($collection && $field === 'street_address'))) {
                $this->invalidInput('Address fields must be non-empty text (the collection street may be blank).', ["$prefix.$field"]);
            }
            $clean[$field] = trim($value);
        }
        $clean['country'] = strtoupper($clean['country']);
        if ($clean['country'] !== 'ZA' || !preg_match('/^\d{4}$/D', $clean['code'])) {
            $this->invalidInput('Only South African addresses are supported; country must be ZA and code a four-digit string.', ["$prefix.country", "$prefix.code"]);
        }
        $provinces = [
            'EC' => 'Eastern Cape', 'FS' => 'Free State', 'GP' => 'Gauteng', 'KZN' => 'KwaZulu-Natal',
            'LP' => 'Limpopo', 'MP' => 'Mpumalanga', 'NC' => 'Northern Cape', 'NW' => 'North West', 'WC' => 'Western Cape',
        ];
        $province = $provinces[strtoupper($clean['zone'])] ?? null;
        foreach ($provinces as $name) {
            if (strcasecmp($name, $clean['zone']) === 0) {
                $province = $name;
            }
        }
        if ($province === null) {
            $this->invalidInput('zone must be a South African province name or abbreviation.', ["$prefix.zone"]);
        }
        $clean['zone'] = $province;
        $type = $address['type'] ?? 'residential';
        if (!is_string($type) || !in_array($type, ['business', 'residential'], true)) {
            $this->invalidInput('Address type must be business or residential for this door-to-door quotation endpoint.', ["$prefix.type"]);
        }
        $company = $address['company'] ?? '';
        if (!is_string($company) || strlen($company) > 150 || preg_match('/[\x00-\x1F\x7F]/', $company)) {
            $this->invalidInput('company must be plain text, at most 150 bytes.', ["$prefix.company"]);
        }
        $clean['type'] = $type;
        $clean['company'] = trim($company);
        return $clean;
    }

    private function invalidInput(string $message, array $fields): void
    {
        throw new ShiplogicQuoteException('invalid_input', $message, 422, false, $fields);
    }

    private function readToken(): string
    {
        $token = trim((string) ($this->config['api_key'] ?? ''));
        if ($token === '' || strlen($token) > 4096 || preg_match('/[^\x21-\x7E]/', $token)) {
            throw new ShiplogicQuoteException('configuration_error', 'The courier API key is missing or invalid.', 503);
        }
        return $token;
    }

    private function postRates(array $payload, string $token): array
    {
        if (!extension_loaded('curl')) {
            throw new ShiplogicQuoteException('configuration_error', 'PHP cURL is required for delivery quotations.', 503);
        }
        $url = $this->apiUrl();
        // HTTPS only. (Plain http is allowed solely when a test fake is set up in the private config.)
        $insecureTest = !empty($this->config['allow_insecure_test_url']);
        if (!$insecureTest && !str_starts_with($url, 'https://')) {
            throw new ShiplogicQuoteException('configuration_error', 'The courier API address must use https.', 503);
        }
        $ch = curl_init($url);
        $body = '';
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_THROW_ON_ERROR),
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $token, 'Content-Type: application/json', 'Accept: application/json'],
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_FOLLOWLOCATION => false, // Never forward the Bearer key to a redirect.
            CURLOPT_PROTOCOLS => $insecureTest ? (CURLPROTO_HTTPS | CURLPROTO_HTTP) : CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body): int {
                if (strlen($body) + strlen($chunk) > self::MAX_RESPONSE_BYTES) {
                    return 0;
                }
                $body .= $chunk;
                return strlen($chunk);
            },
        ]);
        $success = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($success === false) {
            // Never expose curl diagnostics, headers, request bodies or the key.
            throw new ShiplogicQuoteException('temporary_api_failure', 'The delivery quotation service could not be reached. Please try again later.', 503, true);
        }
        return ['status' => $status, 'body' => $body];
    }

    private function parseResponse(array $response): array
    {
        $status = (int) ($response['status'] ?? 0);
        if ($status === 401 || $status === 403) {
            throw new ShiplogicQuoteException('invalid_credentials', 'ShipLogic rejected the API key or account access.', 503);
        }
        if ($status === 0 || $status === 408 || $status === 429 || $status >= 500) {
            throw new ShiplogicQuoteException('temporary_api_failure', 'The delivery quotation service is temporarily unavailable. Please try again later.', 503, true);
        }
        $body = $response['body'] ?? '';
        $data = is_string($body) ? json_decode($body, true) : null;
        if ($status < 200 || $status >= 300) {
            $this->throwApiError($status, $data, is_string($body) ? $body : '');
        }
        // Associative decoding turns both {} and [] into []; verify the JSON type too.
        $object = is_string($body) ? json_decode($body) : null;
        if (!is_object($object) || !isset($object->rates) || !is_array($object->rates)
            || !is_array($data) || !isset($data['rates']) || !is_array($data['rates']) || !array_is_list($data['rates'])) {
            throw new ShiplogicQuoteException('unexpected_api_response', 'Shiplogic returned an unexpected quotation response. Please try again later.', 502, true);
        }
        $rates = [];
        foreach ($data['rates'] as $rate) {
            if (!is_array($rate) || !isset($rate['service_level']) || !is_array($rate['service_level'])) {
                $this->unexpectedRate();
            }
            $service = $rate['service_level'];
            $price = $rate['rate'] ?? null;
            if (!is_numeric($price) || is_bool($price) || !is_finite((float) $price) || $price < 0
                || !is_string($service['name'] ?? null) || trim($service['name']) === ''
                || (!is_int($service['id'] ?? null) && !is_string($service['id'] ?? null))
                || !is_string($service['code'] ?? null) || $service['code'] === '') {
                $this->unexpectedRate();
            }
            $window = [];
            foreach (['collection_min_date', 'collection_max_date', 'delivery_min_date', 'delivery_max_date'] as $field) {
                $value = $rate[$field] ?? $service[$field] ?? null;
                $window[$field] = is_string($value) ? $value : null;
            }
            // Observed sandbox schema uses service_level.delivery_date_from/to.
            $window['delivery_min_date'] = $window['delivery_min_date']
                ?? (is_string($service['delivery_date_from'] ?? null) ? $service['delivery_date_from'] : null);
            $window['delivery_max_date'] = $window['delivery_max_date']
                ?? (is_string($service['delivery_date_to'] ?? null) ? $service['delivery_date_to'] : null);
            $window['collection_date'] = is_string($service['collection_date'] ?? null) ? $service['collection_date'] : null;
            $cutoffs = [];
            foreach (['rate' => $rate, 'service_level' => $service] as $source => $values) {
                foreach ($values as $key => $value) {
                    if (preg_match('/cut_?off/i', (string) $key)) {
                        $cutoffs[$source][$key] = $value;
                    }
                }
            }
            $rates[] = [
                'service_name' => $service['name'],
                'service_id' => $service['id'],
                'service_code' => $service['code'],
                'service_description' => is_string($service['description'] ?? null) ? $service['description'] : null,
                'quoted_price' => (float) $price,
                'currency' => 'ZAR',
                'estimated_window' => $window,
                'cutoff_info' => $cutoffs ?: null,
            ];
        }
        return $rates;
    }

    private function unexpectedRate(): void
    {
        // A malformed rate is not free delivery, and must not become an empty-list success.
        throw new ShiplogicQuoteException('unexpected_api_response', 'Shiplogic returned an incomplete service or price. Please try again later.', 502, true);
    }

    private function throwApiError(int $status, $data, string $body): void
    {
        // Classify only explicit errors; never echo upstream text (it can contain secrets/addresses).
        $text = strtolower(is_array($data) ? json_encode($data) : substr($body, 0, 8192));
        if (($status === 400 || $status === 422) && preg_match('/no (?:available )?(?:rates|services)|no service levels|no coverage|not serviceable|outside (?:the )?service area/', $text)) {
            throw new ShiplogicQuoteException('no_services', 'Shiplogic has no available services for these locations, parcels or requested date.', 422);
        }
        if (($status === 400 || $status === 422) && preg_match('/(?:invalid|unrecognised|unrecognized|unknown|missing|incomplete|unable to (?:geocode|resolve|validate)|could not (?:geocode|resolve|validate))[^.\n]{0,80}address|address[^.\n]{0,80}(?:invalid|not found|not recognised|not recognized|missing|incomplete|could not be geocoded|cannot be geocoded)|geocod(?:e|ing) (?:failed|failure)/', $text)) {
            throw new ShiplogicQuoteException('invalid_address', 'Shiplogic explicitly rejected an address. Check the delivery address.', 422);
        }
        throw new ShiplogicQuoteException('api_request_rejected', 'Shiplogic rejected the quotation request. Check the account setup, parcel details and collection address.', 502);
    }
}
