<?php

if (!defined('ABSPATH')) {
    exit;
}

if (!class_exists('EFP_WC_MVP_API_Client')) {
class EFP_WC_MVP_API_Client
{
    public function post_invoice($endpoint, $api_key, $payload)
    {
        $endpoint = esc_url_raw(trim((string) $endpoint));
        $api_key = trim((string) $api_key);

        if ($endpoint === '') {
            return new WP_Error('efp_missing_endpoint', 'eFakturaPRO API endpoint is missing.');
        }

        if ($api_key === '') {
            return new WP_Error('efp_missing_api_key', 'eFakturaPRO API key is missing.');
        }

        $response = wp_remote_post($endpoint, array(
            'timeout' => 30,
            'headers' => array(
                'Authorization' => 'Bearer ' . $api_key,
                'Content-Type' => 'application/json; charset=utf-8',
                'Accept' => 'application/json',
            ),
            'body' => wp_json_encode($payload, JSON_UNESCAPED_UNICODE),
        ));

        if (is_wp_error($response)) {
            return $response;
        }

        $status_code = (int) wp_remote_retrieve_response_code($response);
        $body = (string) wp_remote_retrieve_body($response);
        $decoded = json_decode($body, true);

        if (!is_array($decoded)) {
            return new WP_Error(
                'efp_invalid_response',
                'eFakturaPRO returned a non-JSON response.',
                array('status_code' => $status_code, 'body' => $body)
            );
        }

        $invoice_created_email_failed = isset($decoded['status'])
            && $decoded['status'] === 'invoice_created_email_failed'
            && isset($decoded['invoice'])
            && is_array($decoded['invoice'])
            && !empty($decoded['invoice']['id']);

        if ($invoice_created_email_failed) {
            $decoded['_efp_partial_success'] = true;
            return $decoded;
        }

        if ($status_code < 200 || $status_code >= 300 || (isset($decoded['success']) && $decoded['success'] === false)) {
            $message = isset($decoded['error']['message'])
                ? (string) $decoded['error']['message']
                : 'eFakturaPRO invoice sync failed.';
            $code = isset($decoded['error']['code'])
                ? (string) $decoded['error']['code']
                : 'efp_api_error';

            return new WP_Error($code, $message, array(
                'status_code' => $status_code,
                'response' => $decoded,
                'delivery_mode' => isset($payload['deliveryMode']) ? (string) $payload['deliveryMode'] : '',
                'idempotency_key' => isset($payload['idempotencyKey']) ? (string) $payload['idempotencyKey'] : '',
            ));
        }

        return $decoded;
    }
}
}
