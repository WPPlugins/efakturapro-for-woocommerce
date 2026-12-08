<?php

if (!defined('ABSPATH')) {
    exit;
}

if (!class_exists('EFP_WC_MVP_Mapper')) {
class EFP_WC_MVP_Mapper
{
    public function build_payload($order, $settings, $idempotency_suffix = '')
    {
        $delivery_mode = $this->delivery_mode($settings);
        $issue_date = $this->order_date($order);
        $due_date = $this->due_date($issue_date, (int) $settings['due_days']);
        $order_number = (string) $order->get_order_number();
        $order_id = (string) $order->get_id();
        $document_type = $this->document_type($settings);
        $template_type = $this->template_type($settings);
        $variable_symbol = $this->variable_symbol($order, $settings, $order_number, $order_id);
        $source_site = $this->source_site_host();
        $site_name = $this->site_name($source_site);

        $payload = array(
            'idempotencyKey' => $this->idempotency_key($order, $delivery_mode, $document_type, $idempotency_suffix),
            'deliveryMode' => $delivery_mode,
            'order' => array(
                'number' => $order_number,
                'date' => $issue_date,
                'buyerReference' => $order_number,
            ),
            'client' => $this->client($order, $settings),
            'invoice' => array(
                'documentType' => $document_type,
                'issueDate' => $issue_date,
                'dueDate' => $due_date,
                'taxSupplyDate' => $issue_date,
                'currency' => (string) $order->get_currency(),
                'variableSymbol' => $variable_symbol,
                'language' => $this->language($order),
                'buyerReference' => $order_number,
                'orderReference' => $order_number,
                'note' => sprintf('Objednavka %s z %s.', $order_number, $source_site !== '' ? $source_site : 'WooCommerce'),
            ),
            'items' => $this->items($order, $settings),
            'metadata' => array(
                'source' => 'woocommerce',
                'sourceLabel' => 'WooCommerce',
                'sourceScenarioId' => 'woocommerce-plugin-v1',
                'sourceOrderId' => $order_id,
                'sourceOrderNumber' => $order_number,
                'sourceSite' => $source_site,
                'sourceSiteUrl' => function_exists('home_url') ? (string) home_url('/') : '',
                'sourceTaxSystem' => 'woocommerce',
                'sourceTaxCountry' => $this->woocommerce_tax_country(),
                'documentType' => $document_type,
            ),
        );

        if ($template_type !== '') {
            $payload['invoice']['templateType'] = $template_type;
        }

        if ($delivery_mode === 'CREATE_AND_SEND_CONNECTED_EMAIL') {
            $client = isset($payload['client']) && is_array($payload['client']) ? $payload['client'] : array();
            $recipient_email = $this->first_value(array(
                isset($client['email']) ? $client['email'] : '',
                $order->get_billing_email(),
            ));
            $document_label = $document_type === 'PROFORMA' ? 'zalohovej fakture' : 'fakture';
            $payload['delivery'] = array(
                'to' => $recipient_email,
                'body' => $this->email_body($settings, array(
                    'document_label' => $document_label,
                    'order_number' => $order_number,
                    'source_site' => $source_site !== '' ? $source_site : 'WooCommerce',
                    'site_name' => $site_name,
                )),
                'attachPdf' => true,
                'includePublicLink' => true,
                'promoText' => 'Doklad vystaveny pomocou efakturaPRO - www.efakturapro.sk',
            );
        }

        return $payload;
    }

    public function idempotency_key($order, $delivery_mode, $document_type = 'INVOICE', $suffix = '')
    {
        $key = sprintf(
            'woocommerce-order-%s-%s-%s-%s',
            (string) get_current_blog_id(),
            (string) $order->get_id(),
            (string) $document_type,
            (string) $delivery_mode
        );

        $suffix = trim((string) $suffix);
        return $suffix !== '' ? $key . '-' . $suffix : $key;
    }

    private function delivery_mode($settings)
    {
        return $settings['delivery_mode'] === 'CREATE_AND_SEND_CONNECTED_EMAIL'
            ? 'CREATE_AND_SEND_CONNECTED_EMAIL'
            : 'CREATE_AND_RETURN';
    }

    private function document_type($settings)
    {
        return isset($settings['document_type']) && $settings['document_type'] === 'PROFORMA'
            ? 'PROFORMA'
            : 'INVOICE';
    }

    private function template_type($settings)
    {
        $template_type = isset($settings['template_type']) ? trim((string) $settings['template_type']) : '';
        $allowed = array('minimalist', 'tomorrow', 'futuro', 'modern', 'zen', 'pro');
        return in_array($template_type, $allowed, true) ? $template_type : '';
    }

    private function email_body($settings, $tokens)
    {
        $template = isset($settings['email_body_template']) ? trim((string) $settings['email_body_template']) : '';
        if ($template === '') {
            $template = "Dobry den,\n\nv prilohe Vam posielame doklad k {document_label} {order_number} z\n{source_site}.\n\nS pozdravom,\n{site_name}";
        }

        $replacements = array();
        foreach ($tokens as $key => $value) {
            $replacements['{' . $key . '}'] = (string) $value;
        }

        return trim(strtr($template, $replacements));
    }

    private function site_name($source_site)
    {
        if (function_exists('get_bloginfo')) {
            $name = trim((string) get_bloginfo('name'));
            if ($name !== '') {
                return $name;
            }
        }

        return $source_site !== '' ? $source_site : 'WooCommerce';
    }

    private function client($order, $settings)
    {
        $company = $this->first_value(array(
            $this->mapped_value($order, $settings, 'client_company'),
            $order->get_billing_company(),
            $this->first_meta($order, array('_billing_company', 'billing_company', 'company', 'firma', 'spolocnost')),
            $this->first_meta_like($order, array('company', 'firma', 'spolocnost', 'organizacia')),
        ));
        $first_name = $this->first_value(array(
            $order->get_billing_first_name(),
            $this->first_meta($order, array('_billing_first_name', 'billing_first_name', 'first_name', 'firstname', 'meno')),
            $this->first_meta_like($order, array('first_name', 'firstname', 'krstne_meno', 'meno')),
        ));
        $last_name = $this->first_value(array(
            $order->get_billing_last_name(),
            $this->first_meta($order, array('_billing_last_name', 'billing_last_name', 'last_name', 'lastname', 'priezvisko')),
            $this->first_meta_like($order, array('last_name', 'lastname', 'priezvisko', 'surname')),
        ));
        $full_name = $this->first_value(array(
            $this->mapped_value($order, $settings, 'client_name'),
            trim($first_name . ' ' . $last_name),
            $order->get_formatted_billing_full_name(),
            $this->first_meta($order, array('_billing_full_name', 'billing_full_name', 'full_name', 'name', 'customer_name', 'meno_a_priezvisko')),
            $this->first_meta_like($order, array('full_name', 'customer_name', 'meno_a_priezvisko', 'meno_priezvisko', 'kontaktna_osoba', 'objednavatel')),
        ));
        $name = $company !== ''
            ? $company
            : $full_name;

        if ($name === '') {
            $name = (string) $order->get_billing_email();
        }

        $street = $this->first_value(array(
            $this->mapped_value($order, $settings, 'client_street'),
            trim((string) $order->get_billing_address_1() . ' ' . (string) $order->get_billing_address_2()),
            $this->first_meta($order, array('_billing_address_1', 'billing_address_1', 'address_1', 'address', 'street', 'ulica', 'adresa')),
            $this->first_meta_like($order, array('address_1', 'billing_address', 'street', 'ulica', 'adresa', 'sidlo')),
        ));
        $city = $this->first_value(array(
            $this->mapped_value($order, $settings, 'client_city'),
            $order->get_billing_city(),
            $this->first_meta($order, array('_billing_city', 'billing_city', 'city', 'mesto')),
            $this->first_meta_like($order, array('city', 'mesto', 'obec')),
        ));
        $zip = $this->first_value(array(
            $this->mapped_value($order, $settings, 'client_zip'),
            $order->get_billing_postcode(),
            $this->first_meta($order, array('_billing_postcode', 'billing_postcode', 'postcode', 'zip', 'psc')),
            $this->first_meta_like($order, array('postcode', 'postal', 'zip', 'psc')),
        ));
        $country = $this->first_value(array(
            $this->mapped_value($order, $settings, 'client_country'),
            $order->get_billing_country(),
            $this->first_meta($order, array('_billing_country', 'billing_country', 'country', 'krajina')),
            $this->first_meta_like($order, array('country', 'krajina', 'stat')),
        ));
        $email = $this->first_value(array(
            $this->mapped_value($order, $settings, 'client_email'),
            $order->get_billing_email(),
        ));

        $registration_number = $this->first_value(array($this->mapped_value($order, $settings, 'client_ico'), $this->first_meta($order, array('_billing_ico', 'billing_ico', '_billing_company_id', 'billing_company_id')), $this->first_meta_like($order, array('ico', 'company_id', 'registration_number', 'company_number'))));
        $tax_id = $this->first_value(array($this->mapped_value($order, $settings, 'client_dic'), $this->first_meta($order, array('_billing_dic', 'billing_dic', '_billing_tax_id', 'billing_tax_id')), $this->first_meta_like($order, array('dic', 'tax_id', 'tax_number'))));
        $vat_id = $this->first_value(array($this->mapped_value($order, $settings, 'client_ic_dph'), $this->first_meta($order, array('_billing_ic_dph', 'billing_ic_dph', '_billing_vat_id', 'billing_vat_id')), $this->first_meta_like($order, array('ic_dph', 'icdph', 'vat_id', 'vat_number'))));
        $address_parts = $this->normalize_address_parts($street, $city, $zip);
        $street = $address_parts['street'];
        $city = $address_parts['city'];
        $zip = $address_parts['zip'];

        return array(
            'externalId' => $this->customer_external_id($order),
            'name' => $name,
            'ico' => $registration_number,
            'registrationNumber' => $registration_number,
            'companyRegistrationNumber' => $registration_number,
            'dic' => $tax_id,
            'taxId' => $tax_id,
            'icDph' => $vat_id,
            'vatId' => $vat_id,
            'email' => $email,
            'peppolIdentifier' => $this->first_meta($order, array('_billing_peppol_identifier', 'billing_peppol_identifier')),
            'address' => array(
                'street' => $street,
                'city' => $city,
                'zip' => $zip,
                'country' => $country,
            ),
        );
    }

    private function customer_external_id($order)
    {
        $customer_id = (int) $order->get_customer_id();
        if ($customer_id > 0) {
            return 'woocommerce-customer-' . $customer_id;
        }

        $email = trim((string) $order->get_billing_email());
        return $email !== '' ? 'woocommerce-email-' . strtolower($email) : 'woocommerce-order-' . $order->get_id();
    }

    private function normalize_address_parts($street, $city, $zip)
    {
        $street = trim((string) $street);
        $city = trim((string) $city);
        $zip = trim((string) $zip);

        if ($street !== '' && ($city === '' || $zip === '')) {
            $parts = array_map('trim', explode(',', $street));
            if (count($parts) >= 2) {
                $tail = trim(implode(', ', array_slice($parts, 1)));
                if (preg_match('/\\b(\\d{3}\\s?\\d{2}|\\d{2}-\\d{3}|\\d{4})\\b\\s*(.*)$/u', $tail, $matches)) {
                    if ($zip === '') {
                        $zip = trim($matches[1]);
                    }
                    if ($city === '') {
                        $city = trim($matches[2]);
                    }
                    $street = trim($parts[0]);
                }
            }
        }

        return array(
            'street' => $street,
            'city' => $city,
            'zip' => $zip,
        );
    }

    private function items($order, $settings)
    {
        $items = array();

        foreach ($order->get_items('line_item') as $item) {
            if (!is_a($item, 'WC_Order_Item_Product')) {
                continue;
            }

            $quantity = (float) $item->get_quantity();
            if ($quantity <= 0) {
                continue;
            }

            $total = (float) $item->get_total();
            $total_tax = (float) $item->get_total_tax();
            $unit_price = $this->unit_price($total, $quantity);
            $product = $item->get_product();
            $sku = $product ? (string) $product->get_sku() : '';
            $description = $sku !== '' ? 'SKU ' . $sku : '';
            $vat_rate = $this->vat_rate($total, $total_tax, $settings);
            $vat_category = $this->vat_category($vat_rate, $settings);
            $product_context = $this->product_context($item, $product, $sku);

            $mapped_item = array(
                'name' => (string) $item->get_name(),
                'description' => $description,
                'quantity' => $quantity,
                'unit' => 'ks',
                'unitCode' => 'H87',
                'unitPrice' => $unit_price,
                'priceIncludesVat' => false,
                'vatRate' => $vat_rate,
                'externalItemId' => (string) $item->get_id(),
                'externalProductId' => $product_context['externalProductId'],
                'externalVariationId' => $product_context['externalVariationId'],
                'sku' => $sku,
                'sourceItemType' => 'line_item',
                'sourceProductType' => $product_context['sourceProductType'],
                'saleTypeHint' => $product_context['saleTypeHint'],
                'isVirtual' => $product_context['isVirtual'],
                'isDownloadable' => $product_context['isDownloadable'],
                'inventoryHint' => $product_context['inventoryHint'],
            );

            if (!empty($product_context['subscription'])) {
                $mapped_item['subscription'] = $product_context['subscription'];
            }

            if (!empty($product_context['servicePeriod'])) {
                $mapped_item['servicePeriod'] = $product_context['servicePeriod'];
            }

            if ($vat_category !== '') {
                $mapped_item['vatCategory'] = $vat_category;
            }

            $items[] = $mapped_item;
        }

        if (!empty($settings['shipping_as_item'])) {
            $shipping_total = (float) $order->get_shipping_total();
            $shipping_tax = (float) $order->get_shipping_tax();

            if ($shipping_total + $shipping_tax > 0) {
                $vat_rate = $this->vat_rate($shipping_total, $shipping_tax, $settings);
                $vat_category = $this->vat_category($vat_rate, $settings);
                $shipping_item = array(
                    'name' => 'Shipping',
                    'description' => $this->shipping_description($order),
                    'quantity' => 1,
                    'unit' => 'ks',
                    'unitCode' => 'H87',
                    'unitPrice' => $this->unit_price($shipping_total, 1),
                    'priceIncludesVat' => false,
                    'vatRate' => $vat_rate,
                    'sourceItemType' => 'shipping',
                    'saleTypeHint' => 'shipping_service',
                    'inventoryHint' => array(
                        'source' => 'woocommerce',
                        'shouldAffectInventory' => false,
                    ),
                );

                if ($vat_category !== '') {
                    $shipping_item['vatCategory'] = $vat_category;
                }

                $items[] = $shipping_item;
            }
        }

        return $items;
    }

    private function product_context($item, $product, $sku)
    {
        $product_id = $product && method_exists($product, 'get_id') ? (string) $product->get_id() : '';
        $variation_id = method_exists($item, 'get_variation_id') ? (string) $item->get_variation_id() : '';
        if ($variation_id === '0') {
            $variation_id = '';
        }

        $product_type = $product && method_exists($product, 'get_type') ? (string) $product->get_type() : '';
        $is_virtual = $product && method_exists($product, 'is_virtual') ? (bool) $product->is_virtual() : false;
        $is_downloadable = $product && method_exists($product, 'is_downloadable') ? (bool) $product->is_downloadable() : false;
        $is_subscription = $this->is_subscription_product($product, $item, $product_type);
        $sale_type_hint = $this->sale_type_hint($product_type, $is_virtual, $is_downloadable, $is_subscription);
        $service_period = $this->service_period($item);
        $subscription = $this->subscription_context($item, $is_subscription);

        return array(
            'externalProductId' => $product_id,
            'externalVariationId' => $variation_id,
            'sourceProductType' => $product_type,
            'saleTypeHint' => $sale_type_hint,
            'isVirtual' => $is_virtual,
            'isDownloadable' => $is_downloadable,
            'subscription' => $subscription,
            'servicePeriod' => $service_period,
            'inventoryHint' => array(
                'source' => 'woocommerce',
                'sku' => (string) $sku,
                'externalProductId' => $product_id,
                'externalVariationId' => $variation_id,
                'shouldAffectInventory' => $sale_type_hint === 'goods',
            ),
        );
    }

    private function is_subscription_product($product, $item, $product_type)
    {
        if (in_array($product_type, array('subscription', 'variable-subscription', 'subscription_variation'), true)) {
            return true;
        }

        if (class_exists('WC_Subscriptions_Product') && $product && method_exists('WC_Subscriptions_Product', 'is_subscription')) {
            try {
                if (WC_Subscriptions_Product::is_subscription($product)) {
                    return true;
                }
            } catch (Exception $error) {
                // Ignore extension-specific errors; product type and item meta are still useful hints.
            }
        }

        return $this->first_item_meta($item, array('_subscription_period', 'subscription_period', '_subscription_interval', 'subscription_interval')) !== '';
    }

    private function sale_type_hint($product_type, $is_virtual, $is_downloadable, $is_subscription)
    {
        if ($is_subscription) {
            return 'subscription_service';
        }

        if ($is_virtual || $is_downloadable) {
            return 'service';
        }

        if (in_array($product_type, array('simple', 'variable', 'variation', 'grouped', 'external'), true)) {
            return 'goods';
        }

        return 'unknown';
    }

    private function subscription_context($item, $is_subscription)
    {
        $period = $this->first_item_meta($item, array('_subscription_period', 'subscription_period'));
        $interval = $this->first_item_meta($item, array('_subscription_interval', 'subscription_interval'));
        $length = $this->first_item_meta($item, array('_subscription_length', 'subscription_length'));

        if (!$is_subscription && $period === '' && $interval === '' && $length === '') {
            return array();
        }

        return array_filter(array(
            'isSubscription' => (bool) $is_subscription,
            'period' => $period,
            'interval' => $interval,
            'length' => $length,
        ), function ($value) {
            return $value !== '' && $value !== null;
        });
    }

    private function service_period($item)
    {
        $start = $this->first_item_meta($item, array('_service_period_start', 'service_period_start', '_subscription_start_date', 'subscription_start_date'));
        $end = $this->first_item_meta($item, array('_service_period_end', 'service_period_end', '_subscription_end_date', 'subscription_end_date'));

        if ($start === '' && $end === '') {
            return array();
        }

        return array_filter(array(
            'startDate' => $this->date_only($start),
            'endDate' => $this->date_only($end),
        ));
    }

    private function unit_price($net_total, $quantity)
    {
        return round(((float) $net_total) / max(1, (float) $quantity), 6);
    }

    private function vat_rate($net_total, $tax_total, $settings)
    {
        $net_total = (float) $net_total;
        $tax_total = (float) $tax_total;
        $vat_mode = isset($settings['vat_mode']) ? (string) $settings['vat_mode'] : 'woo_tax_or_zero';

        if ($vat_mode === 'force_zero_np') {
            return 0;
        }

        if ($net_total > 0 && $tax_total > 0) {
            return round(($tax_total / $net_total) * 100, 2);
        }

        return 0;
    }

    private function vat_category($vat_rate, $settings)
    {
        $vat_mode = isset($settings['vat_mode']) ? (string) $settings['vat_mode'] : 'woo_tax_or_zero';
        $zero_vat_category = isset($settings['zero_vat_category']) ? (string) $settings['zero_vat_category'] : 'auto';

        if ($vat_mode === 'force_zero_np') {
            return 'NP';
        }

        if ((float) $vat_rate > 0) {
            return 'S';
        }

        return in_array($zero_vat_category, array('Z', 'NP'), true) ? $zero_vat_category : '';
    }

    private function order_date($order)
    {
        $created = $order->get_date_created();
        if ($created) {
            return $created->date('Y-m-d');
        }

        return gmdate('Y-m-d');
    }

    private function due_date($issue_date, $due_days)
    {
        try {
            $timestamp = strtotime($issue_date . ' +' . max(0, (int) $due_days) . ' days');
            return gmdate('Y-m-d', $timestamp ? $timestamp : time());
        } catch (Exception $error) {
            return gmdate('Y-m-d', strtotime('+' . max(0, (int) $due_days) . ' days'));
        }
    }

    private function variable_symbol($order, $settings, $order_number, $order_id)
    {
        $source = isset($settings['variable_symbol_source']) ? (string) $settings['variable_symbol_source'] : 'order_number';
        if ($source === 'efakturapro_number') {
            return '';
        }

        if ($source === 'order_id') {
            return $this->digits((string) $order_id);
        }

        if ($source === 'custom_meta') {
            $meta_key = isset($settings['variable_symbol_meta_key']) ? trim((string) $settings['variable_symbol_meta_key']) : '';
            if ($meta_key !== '') {
                $meta_value = $this->first_meta($order, array($meta_key));
                $digits = $this->digits($meta_value);
                if ($digits !== '') {
                    return $digits;
                }
            }
        }

        $digits = $this->digits((string) $order_number);
        return $digits !== '' ? $digits : $this->digits((string) $order_id);
    }

    private function digits($value)
    {
        $digits = preg_replace('/\D+/', '', (string) $value);
        return substr((string) $digits, -10);
    }

    private function language($order)
    {
        $locale = get_locale();
        if (is_string($locale) && strlen($locale) >= 2) {
            return strtolower(substr($locale, 0, 2));
        }

        $country = (string) $order->get_billing_country();
        return $country !== '' ? strtolower($country) : 'sk';
    }

    private function shipping_description($order)
    {
        $methods = array();
        foreach ($order->get_shipping_methods() as $method) {
            $methods[] = (string) $method->get_name();
        }

        return empty($methods) ? 'WooCommerce shipping' : implode(', ', $methods);
    }

    private function first_meta($order, $keys)
    {
        foreach ($keys as $key) {
            $value = trim((string) $order->get_meta($key));
            if ($value !== '') {
                return $value;
            }
        }

        return '';
    }

    private function first_item_meta($item, $keys)
    {
        foreach ($keys as $key) {
            $value = method_exists($item, 'get_meta') ? $item->get_meta($key, true) : '';
            $value = $this->stringify_meta_value($value);
            if ($value !== '') {
                return $value;
            }
        }

        return '';
    }

    private function date_only($value)
    {
        $value = trim((string) $value);
        if ($value === '') {
            return '';
        }

        $timestamp = strtotime($value);
        return $timestamp ? gmdate('Y-m-d', $timestamp) : $value;
    }

    private function mapped_value($order, $settings, $target_key)
    {
        $mapping = isset($settings['field_mapping']) && is_array($settings['field_mapping']) ? $settings['field_mapping'] : array();
        $source = isset($mapping[$target_key]) ? trim((string) $mapping[$target_key]) : '';
        if ($source === '') {
            return '';
        }

        if (strpos($source, 'meta:') === 0) {
            return $this->first_meta($order, array(substr($source, 5)));
        }

        switch ($source) {
            case 'billing_full_name':
                return trim((string) $order->get_formatted_billing_full_name());
            case 'billing_company':
                return trim((string) $order->get_billing_company());
            case 'billing_email':
                return trim((string) $order->get_billing_email());
            case 'billing_address_1':
                return trim((string) $order->get_billing_address_1());
            case 'billing_address_2':
                return trim((string) $order->get_billing_address_2());
            case 'billing_city':
                return trim((string) $order->get_billing_city());
            case 'billing_postcode':
                return trim((string) $order->get_billing_postcode());
            case 'billing_country':
                return trim((string) $order->get_billing_country());
            case 'billing_ico':
                return $this->first_meta($order, array('_billing_ico', 'billing_ico', '_billing_company_id', 'billing_company_id'));
            case 'billing_dic':
                return $this->first_meta($order, array('_billing_dic', 'billing_dic', '_billing_tax_id', 'billing_tax_id'));
            case 'billing_ic_dph':
                return $this->first_meta($order, array('_billing_ic_dph', 'billing_ic_dph', '_billing_vat_id', 'billing_vat_id'));
            default:
                return '';
        }
    }

    private function first_meta_like($order, $patterns)
    {
        if (!method_exists($order, 'get_meta_data')) {
            return '';
        }

        foreach ($order->get_meta_data() as $meta) {
            if (!is_object($meta) || !method_exists($meta, 'get_data')) {
                continue;
            }

            $data = $meta->get_data();
            $key = isset($data['key']) ? $this->normalize_meta_key($data['key']) : '';
            if ($key === '' || strpos($key, 'efakturapro') !== false) {
                continue;
            }

            foreach ($patterns as $pattern) {
                $pattern = $this->normalize_meta_key($pattern);
                if ($pattern !== '' && strpos($key, $pattern) !== false) {
                    $value = $this->stringify_meta_value(isset($data['value']) ? $data['value'] : '');
                    if ($value !== '') {
                        return $value;
                    }
                }
            }
        }

        return '';
    }

    private function normalize_meta_key($value)
    {
        $value = strtolower(trim((string) $value));
        if (function_exists('remove_accents')) {
            $value = remove_accents($value);
        }

        $value = preg_replace('/[^a-z0-9]+/', '_', $value);
        return trim((string) $value, '_');
    }

    private function stringify_meta_value($value)
    {
        if (is_array($value)) {
            $parts = array();
            foreach ($value as $item) {
                if (is_scalar($item)) {
                    $item = trim((string) $item);
                    if ($item !== '') {
                        $parts[] = $item;
                    }
                }
            }
            return implode(', ', $parts);
        }

        if (!is_scalar($value)) {
            return '';
        }

        return trim((string) $value);
    }

    private function first_value($values)
    {
        foreach ($values as $value) {
            $value = trim((string) $value);
            if ($value !== '') {
                return $value;
            }
        }

        return '';
    }

    private function source_site_host()
    {
        $url = function_exists('home_url') ? (string) home_url('/') : '';
        if ($url === '') {
            return '';
        }

        $host = wp_parse_url($url, PHP_URL_HOST);
        return is_string($host) ? $host : $url;
    }

    private function woocommerce_tax_country()
    {
        if (!function_exists('get_option')) {
            return '';
        }

        $default_country = (string) get_option('woocommerce_default_country', '');
        if ($default_country === '') {
            return '';
        }

        $parts = explode(':', $default_country);
        return strtoupper((string) $parts[0]);
    }
}
}
