<?php

namespace GlobalPayments\Api\Utils\Logging;

use GlobalPayments\Api\Entities\IRequestLogger;
use GlobalPayments\Api\Gateways\GatewayResponse;
use GlobalPayments\Api\Utils\StringUtils;

class RequestConsoleLogger implements IRequestLogger
{
    private const SENSITIVE_KEYS = [
        'app_id',
        'nonce',
        'secret',
        'grant_type',
        'token',
        'password',
        'client_secret',
        'access_token',
        'refresh_token',
    ];

    public function requestSent(string $verb, string $endpoint, array $headers, $queryStringParams, $data): void
    {
        print_r(PHP_EOL . "Request/Response START" . PHP_EOL);
        print_r("Request START" . PHP_EOL);
        print_r("Request verb: " . $verb . PHP_EOL);
        print_r("Request endpoint: " . $endpoint . PHP_EOL);

        // Only redact truly sensitive headers
        $sensitiveHeaders = ['Authorization'];

        $sanitizedHeaders = [];
        foreach ($headers as $header) {
            $parts = explode(': ', $header, 2);
            if (count($parts) === 2) {
                $key = $parts[0];
                $value = $parts[1];
                $sanitizedHeaders[$key] = in_array($key, $sensitiveHeaders, true) ? 'REDACTED' : $value;
            }
        }
        print_r("Request headers: " . json_encode($sanitizedHeaders, JSON_PRETTY_PRINT) . PHP_EOL);

        if (!empty($data)) {
            // Sanitize sensitive data in the request body
            $sanitizedData = $data;

            // If the data is an array or object, convert it to JSON for processing
            if (is_array($sanitizedData) || is_object($sanitizedData)) {
                $sanitizedData = json_encode($sanitizedData, JSON_PRETTY_PRINT);
            }

            // Redact fields that should not appear in logs
            $sensitiveKeys = ['app_id', 'nonce', 'secret', 'grant_type'];
            foreach ($sensitiveKeys as $key) {
                $sanitizedData = preg_replace(
                    '/("' . preg_quote($key, '/') . '"\s*:\s*")[^"]+(")/',
                    '$1REDACTED$2',
                    $sanitizedData
                );
            }

            print_r("Request body: " . $sanitizedData . PHP_EOL);
        }

        print_r("REQUEST END" . PHP_EOL);
    }

    private function sanitizeRequestData(mixed $data, ?string $key = null): mixed
    {
        if ($key !== null && in_array(strtolower($key), self::SENSITIVE_KEYS, true)) {
            return 'REDACTED';
        }

        if (is_string($data) && StringUtils::isJson($data)) {
            $decoded = json_decode($data);
            return $this->sanitizeRequestData($decoded);
        }

        if (is_array($data)) {
            foreach ($data as $itemKey => $itemValue) {
                $data[$itemKey] = $this->sanitizeRequestData($itemValue, (string) $itemKey);
            }
            return $data;
        }

        if (is_object($data)) {
            foreach ($data as $itemKey => $itemValue) {
                $data->{$itemKey} = $this->sanitizeRequestData($itemValue, (string) $itemKey);
            }
            return $data;
        }

        return $data;
    }

    public function responseReceived(GatewayResponse $response): void
    {
        print_r("Response START" . PHP_EOL);
        print_r("Status code: " . $response->statusCode . PHP_EOL);
        $rs = clone $response;
        if (str_contains($rs->header, ': gzip')) {
            $rs->rawResponse = gzdecode($rs->rawResponse);
        }
        if (StringUtils::isJson($rs->rawResponse)) {
            $rs->rawResponse = json_encode(json_decode($rs->rawResponse), JSON_PRETTY_PRINT);
        }
        print_r("Response body: " . $rs->rawResponse . PHP_EOL);
        print_r("Response END" . PHP_EOL);
        print_r("Request/Response END" . PHP_EOL);
        print_r("=============================================");
    }

    public function responseError(\Exception $e, mixed $headers = ''): void
    {
        print_r("Exception START" . PHP_EOL);
        print_r("Response headers: " . $headers  . PHP_EOL);
        print_r("Error occurred while communicating with the gateway" . PHP_EOL);
        print_r("Exception type: " . get_class($e) . PHP_EOL);
        print_r("Exception message: " . $e->getMessage() . PHP_EOL);
        print_r("Exception END" . PHP_EOL);
        print_r("=============================================");
    }
}