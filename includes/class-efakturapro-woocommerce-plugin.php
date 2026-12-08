<?php

if (!defined('ABSPATH')) {
    exit;
}

if (!class_exists('EFP_WC_MVP_Plugin')) {
class EFP_WC_MVP_Plugin
{
    const OPTION_KEY = 'efakturapro_wc_settings';

    const META_INVOICE_ID = 'efakturapro_invoice_id';
    const META_INVOICE_NUMBER = 'efakturapro_invoice_number';
    const META_DOCUMENT_TYPE = 'efakturapro_document_type';
    const META_PUBLIC_URL = 'efakturapro_public_url';
    const META_PDF_URL = 'efakturapro_pdf_url';
    const META_SYNC_STATUS = 'efakturapro_sync_status';
    const META_LAST_ERROR = 'efakturapro_last_error';
    const META_SYNCED_AT = 'efakturapro_synced_at';
    const META_IDEMPOTENCY_KEY = 'efakturapro_idempotency_key';
    const META_FORCE_SEND_COUNTER = 'efakturapro_force_send_counter';
    const META_LAST_AUTO_EVENT = 'efakturapro_last_auto_event';
    const META_LAST_AUTO_SKIP = 'efakturapro_last_auto_skip';
    const META_EMAIL_STATUS = 'efakturapro_email_status';
    const META_EMAIL_PROVIDER = 'efakturapro_email_provider';
    const META_EMAIL_SENT_AT = 'efakturapro_email_sent_at';
    const META_EMAIL_ERROR = 'efakturapro_email_error';
    const META_SEND_STARTED_AT = 'efakturapro_send_started_at';
    const DEFERRED_SEND_HOOK = 'efp_wc_deferred_send_order';
    const AUTO_SEND_DELAY_SECONDS = 30;

    private static $instance = null;

    private $mapper;
    private $api_client;

    public static function boot()
    {
        if (!class_exists('WooCommerce')) {
            add_action('admin_notices', array(__CLASS__, 'missing_woocommerce_notice'));
            return;
        }

        self::$instance = new self();
        self::$instance->hooks();
    }

    public static function missing_woocommerce_notice()
    {
        echo '<div class="notice notice-error"><p>eFakturaPRO for WooCommerce requires WooCommerce to be active.</p></div>';
    }

    public function __construct()
    {
        $this->mapper = new EFP_WC_MVP_Mapper();
        $this->api_client = new EFP_WC_MVP_API_Client();
    }

    private function hooks()
    {
        add_action('admin_menu', array($this, 'admin_menu'));
        add_action('admin_init', array($this, 'handle_settings_save'));
        add_action('rest_api_init', array($this, 'register_rest_routes'));
        add_filter('woocommerce_order_actions', array($this, 'add_order_action'));
        add_action('woocommerce_order_action_efakturapro_send_invoice', array($this, 'handle_manual_order_action'));
        add_action('woocommerce_order_action_efakturapro_force_send_invoice', array($this, 'handle_force_order_action'));
        add_action('woocommerce_checkout_order_processed', array($this, 'handle_checkout_order_processed'), 20, 3);
        add_action('woocommerce_checkout_order_created', array($this, 'handle_checkout_order_created'), 20, 1);
        add_action('woocommerce_checkout_update_order_meta', array($this, 'handle_checkout_update_order_meta'), 20, 2);
        add_action('woocommerce_store_api_checkout_order_processed', array($this, 'handle_store_api_checkout_order_processed'), 20, 1);
        add_action('__experimental_woocommerce_blocks_checkout_order_processed', array($this, 'handle_blocks_checkout_order_processed'), 20, 1);
        add_action('woocommerce_new_order', array($this, 'handle_new_order'), 20, 2);
        add_action('woocommerce_order_status_changed', array($this, 'handle_status_changed'), 20, 4);
        add_action('woocommerce_payment_complete', array($this, 'handle_payment_complete'), 20, 1);
        add_action('woocommerce_thankyou', array($this, 'handle_thankyou'), 20, 1);
        add_action(self::DEFERRED_SEND_HOOK, array($this, 'handle_deferred_send_order'), 10, 2);
    }

    public static function defaults()
    {
        return array(
            'enabled' => 'no',
            'api_endpoint' => 'https://api.efakturapro.sk/api/v1/integrations/invoices',
            'api_key' => '',
            'document_type' => 'PROFORMA',
            'template_type' => '',
            'delivery_mode' => 'CREATE_AND_RETURN',
            'email_body_template' => '',
            'trigger_status' => 'checkout_order_processed',
            'vat_mode' => 'woo_tax_or_zero',
            'zero_vat_category' => 'auto',
            'variable_symbol_source' => 'order_number',
            'variable_symbol_meta_key' => '',
            'mapping_test_order_id' => '',
            'field_mapping' => array(),
            'due_days' => '14',
            'shipping_as_item' => 'yes',
            'debug_mode' => 'no',
            'managed_webhook' => 'yes',
            'webhook_id' => '',
            'webhook_secret' => '',
            'webhook_last_error' => '',
        );
    }

    public function settings()
    {
        $settings = wp_parse_args(get_option(self::OPTION_KEY, array()), self::defaults());
        if ($settings['vat_mode'] === 'woo_tax_or_default') {
            $settings['vat_mode'] = 'woo_tax_or_zero';
        }
        return $settings;
    }

    public function admin_menu()
    {
        add_submenu_page(
            'woocommerce',
            'eFakturaPRO',
            'eFakturaPRO',
            'manage_woocommerce',
            'efakturapro-woocommerce',
            array($this, 'render_settings_page')
        );
    }

    public function register_rest_routes()
    {
        register_rest_route('efakturapro/v1', '/woocommerce-order-created', array(
            'methods' => 'POST',
            'callback' => array($this, 'handle_managed_webhook_order_created'),
            'permission_callback' => '__return_true',
        ));
    }

    public function handle_settings_save()
    {
        if (empty($_POST['efp_wc_action']) || $_POST['efp_wc_action'] !== 'save_settings') {
            return;
        }

        if (!current_user_can('manage_woocommerce')) {
            wp_die('Insufficient permissions.');
        }

        check_admin_referer('efp_wc_save_settings');

        $existing_settings = $this->settings();
        $settings = array(
            'enabled' => empty($_POST['enabled']) ? 'no' : 'yes',
            'api_endpoint' => esc_url_raw(wp_unslash(isset($_POST['api_endpoint']) ? $_POST['api_endpoint'] : '')),
            'api_key' => sanitize_text_field(wp_unslash(isset($_POST['api_key']) ? $_POST['api_key'] : '')),
            'document_type' => $this->sanitize_choice(
                isset($_POST['document_type']) ? sanitize_text_field(wp_unslash($_POST['document_type'])) : '',
                array('INVOICE', 'PROFORMA'),
                'INVOICE'
            ),
            'template_type' => $this->sanitize_choice(
                isset($_POST['template_type']) ? sanitize_text_field(wp_unslash($_POST['template_type'])) : '',
                array('', 'minimalist', 'tomorrow', 'futuro', 'modern', 'zen', 'pro'),
                ''
            ),
            'delivery_mode' => $this->sanitize_choice(
                isset($_POST['delivery_mode']) ? sanitize_text_field(wp_unslash($_POST['delivery_mode'])) : '',
                array('CREATE_AND_RETURN', 'CREATE_AND_SEND_CONNECTED_EMAIL'),
                'CREATE_AND_RETURN'
            ),
            'email_body_template' => sanitize_textarea_field(wp_unslash(isset($_POST['email_body_template']) ? $_POST['email_body_template'] : '')),
            'trigger_status' => 'checkout_order_processed',
            'vat_mode' => $this->sanitize_choice(
                isset($_POST['vat_mode']) ? sanitize_text_field(wp_unslash($_POST['vat_mode'])) : '',
                array('woo_tax_or_zero', 'force_zero_np'),
                'woo_tax_or_zero'
            ),
            'zero_vat_category' => $this->sanitize_choice(
                isset($_POST['zero_vat_category']) ? sanitize_text_field(wp_unslash($_POST['zero_vat_category'])) : '',
                array('auto', 'Z', 'NP'),
                'auto'
            ),
            'variable_symbol_source' => $this->sanitize_choice(
                isset($_POST['variable_symbol_source']) ? sanitize_text_field(wp_unslash($_POST['variable_symbol_source'])) : '',
                array('order_number', 'order_id', 'efakturapro_number', 'custom_meta'),
                'order_number'
            ),
            'variable_symbol_meta_key' => sanitize_text_field(wp_unslash(isset($_POST['variable_symbol_meta_key']) ? $_POST['variable_symbol_meta_key'] : '')),
            'mapping_test_order_id' => (string) (isset($_POST['mapping_test_order_id']) ? absint(wp_unslash($_POST['mapping_test_order_id'])) : 0),
            'field_mapping' => $this->sanitize_field_mapping(isset($_POST['field_mapping']) ? map_deep(wp_unslash($_POST['field_mapping']), 'sanitize_text_field') : array()),
            'due_days' => (string) (isset($_POST['due_days']) ? absint(wp_unslash($_POST['due_days'])) : 14),
            'shipping_as_item' => empty($_POST['shipping_as_item']) ? 'no' : 'yes',
            'debug_mode' => empty($_POST['debug_mode']) ? 'no' : 'yes',
            'managed_webhook' => 'yes',
            'webhook_id' => isset($existing_settings['webhook_id']) ? (string) $existing_settings['webhook_id'] : '',
            'webhook_secret' => isset($existing_settings['webhook_secret']) ? (string) $existing_settings['webhook_secret'] : '',
            'webhook_last_error' => '',
        );

        if ($settings['webhook_secret'] === '') {
            $settings['webhook_secret'] = wp_generate_password(48, false, false);
        }

        $settings = $this->sync_managed_webhook_settings($settings);

        update_option(self::OPTION_KEY, $settings, false);
        add_settings_error('efp_wc_settings', 'saved', 'eFakturaPRO settings saved.', 'updated');
    }

    private function sync_managed_webhook_settings($settings)
    {
        if (!class_exists('WC_Webhook')) {
            $settings['webhook_last_error'] = 'WooCommerce webhook API is not available.';
            return $settings;
        }

        $should_be_active = $settings['enabled'] === 'yes'
            && $settings['managed_webhook'] === 'yes'
            && $settings['trigger_status'] === 'checkout_order_processed'
            && trim((string) $settings['api_key']) !== ''
            && trim((string) $settings['api_endpoint']) !== '';

        try {
            $webhook = null;
            $webhook_id = max(0, (int) $settings['webhook_id']);
            if ($webhook_id > 0) {
                $webhook = new WC_Webhook($webhook_id);
                if (!$webhook->get_id()) {
                    $webhook = null;
                    $settings['webhook_id'] = '';
                }
            }

            if (!$should_be_active) {
                if ($webhook && $webhook->get_id()) {
                    $webhook->set_status('disabled');
                    $webhook->save();
                }
                return $settings;
            }

            if (!$webhook) {
                $webhook = new WC_Webhook();
            }

            $webhook->set_name('eFakturaPRO order created');
            $webhook->set_status('active');
            $webhook->set_topic('order.created');
            $webhook->set_delivery_url($this->managed_webhook_delivery_url());
            $webhook->set_secret($settings['webhook_secret']);
            if (method_exists($webhook, 'set_api_version')) {
                $webhook->set_api_version('wp_api_v3');
            }
            $settings['webhook_id'] = (string) $webhook->save();
            $settings['webhook_last_error'] = '';
        } catch (Throwable $error) {
            $settings['webhook_last_error'] = $error->getMessage();
        }

        return $settings;
    }

    private function managed_webhook_delivery_url()
    {
        return rest_url('efakturapro/v1/woocommerce-order-created');
    }

    public function render_settings_page()
    {
        $settings = $this->settings();
        $mapping_order = !empty($settings['mapping_test_order_id']) && function_exists('wc_get_order')
            ? wc_get_order((int) $settings['mapping_test_order_id'])
            : null;
        if (!is_a($mapping_order, 'WC_Order') && function_exists('wc_get_orders')) {
            $orders = wc_get_orders(array('limit' => 1, 'orderby' => 'date', 'order' => 'DESC'));
            $mapping_order = !empty($orders) && is_a($orders[0], 'WC_Order') ? $orders[0] : null;
        }
        settings_errors('efp_wc_settings');
        ?>
        <div class="wrap">
            <h1>eFakturaPRO for WooCommerce</h1>
            <p>This plugin maps WooCommerce orders to the canonical eFakturaPRO integration payload. It does not create invoices locally.</p>
            <form method="post">
                <?php wp_nonce_field('efp_wc_save_settings'); ?>
                <input type="hidden" name="efp_wc_action" value="save_settings" />
                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row">Enabled</th>
                        <td><label><input type="checkbox" name="enabled" value="yes" <?php checked($settings['enabled'], 'yes'); ?> /> Send orders automatically</label></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="efp_api_endpoint">API endpoint</label></th>
                        <td><input id="efp_api_endpoint" name="api_endpoint" type="url" class="regular-text" value="<?php echo esc_attr($settings['api_endpoint']); ?>" /></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="efp_api_key">API key</label></th>
                        <td><input id="efp_api_key" name="api_key" type="password" class="regular-text" value="<?php echo esc_attr($settings['api_key']); ?>" autocomplete="off" /></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="efp_document_type">Document type</label></th>
                        <td>
                            <select id="efp_document_type" name="document_type">
                                <option value="PROFORMA" <?php selected($settings['document_type'], 'PROFORMA'); ?>>Issue advance / proforma invoice after order</option>
                                <option value="INVOICE" <?php selected($settings['document_type'], 'INVOICE'); ?>>Issue final invoice after order</option>
                            </select>
                            <p class="description">The selected document is created automatically after a WooCommerce order is placed.</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="efp_template_type">Document template</label></th>
                        <td>
                            <select id="efp_template_type" name="template_type">
                                <option value="" <?php selected($settings['template_type'], ''); ?>>Use eFakturaPRO default</option>
                                <option value="minimalist" <?php selected($settings['template_type'], 'minimalist'); ?>>Minimalist</option>
                                <option value="tomorrow" <?php selected($settings['template_type'], 'tomorrow'); ?>>Tomorrow</option>
                                <option value="futuro" <?php selected($settings['template_type'], 'futuro'); ?>>Futuro</option>
                                <option value="modern" <?php selected($settings['template_type'], 'modern'); ?>>Modern</option>
                                <option value="zen" <?php selected($settings['template_type'], 'zen'); ?>>Zen</option>
                                <option value="pro" <?php selected($settings['template_type'], 'pro'); ?>>PRO</option>
                            </select>
                            <p class="description">Leave on default to let eFakturaPRO decide. Choose a template here to force the same render for documents created from WooCommerce orders.</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="efp_delivery_mode">Delivery mode</label></th>
                        <td>
                            <select id="efp_delivery_mode" name="delivery_mode">
                                <option value="CREATE_AND_RETURN" <?php selected($settings['delivery_mode'], 'CREATE_AND_RETURN'); ?>>Create document only</option>
                                <option value="CREATE_AND_SEND_CONNECTED_EMAIL" <?php selected($settings['delivery_mode'], 'CREATE_AND_SEND_CONNECTED_EMAIL'); ?>>Create document and email it from eFakturaPRO</option>
                            </select>
                            <p class="description">Email delivery uses the client's mapped email address and the connected Gmail/Outlook account in eFakturaPRO. The API key must allow document email sending.</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="efp_email_body_template">Email message</label></th>
                        <td>
                            <textarea id="efp_email_body_template" name="email_body_template" class="large-text" rows="8" placeholder="<?php echo esc_attr($this->default_email_body_template()); ?>"><?php echo esc_textarea($settings['email_body_template']); ?></textarea>
                            <p class="description">Leave empty to use the default message. You can use {document_label}, {order_number}, {source_site}, and {site_name}. The public document link and eFakturaPRO promo line are added automatically.</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="efp_vat_mode">VAT mode</label></th>
                        <td>
                            <select id="efp_vat_mode" name="vat_mode">
                                <option value="woo_tax_or_zero" <?php selected($settings['vat_mode'], 'woo_tax_or_zero'); ?>>Use WooCommerce order taxes</option>
                                <option value="force_zero_np" <?php selected($settings['vat_mode'], 'force_zero_np'); ?>>Non-VAT / services outside VAT scope: always 0%, category NP</option>
                            </select>
                            <p class="description">Recommended: keep WooCommerce as the source of truth. The plugin sends the tax rate calculated on each WooCommerce order line.</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="efp_zero_vat_category">Zero-tax category</label></th>
                        <td>
                            <select id="efp_zero_vat_category" name="zero_vat_category">
                                <option value="auto" <?php selected($settings['zero_vat_category'], 'auto'); ?>>Auto / let eFakturaPRO national layer decide</option>
                                <option value="Z" <?php selected($settings['zero_vat_category'], 'Z'); ?>>Zero-rated VAT category Z</option>
                                <option value="NP" <?php selected($settings['zero_vat_category'], 'NP'); ?>>Outside VAT scope category NP</option>
                            </select>
                            <p class="description">Use Auto unless WooCommerce cannot distinguish zero-rated goods from services outside VAT scope.</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="efp_due_days">Due days</label></th>
                        <td><input id="efp_due_days" name="due_days" type="number" min="0" step="1" value="<?php echo esc_attr($settings['due_days']); ?>" /></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="efp_variable_symbol_source">Variable symbol</label></th>
                        <td>
                            <select id="efp_variable_symbol_source" name="variable_symbol_source">
                                <option value="order_number" <?php selected($settings['variable_symbol_source'], 'order_number'); ?>>Use WooCommerce order number</option>
                                <option value="order_id" <?php selected($settings['variable_symbol_source'], 'order_id'); ?>>Use WooCommerce order ID</option>
                                <option value="efakturapro_number" <?php selected($settings['variable_symbol_source'], 'efakturapro_number'); ?>>Use eFakturaPRO document number</option>
                                <option value="custom_meta" <?php selected($settings['variable_symbol_source'], 'custom_meta'); ?>>Use custom order meta key</option>
                            </select>
                            <input type="text" name="variable_symbol_meta_key" value="<?php echo esc_attr($settings['variable_symbol_meta_key']); ?>" placeholder="custom_meta_key" />
                            <p class="description">Only digits are sent. If eFakturaPRO document number is selected, the plugin leaves VS empty and eFakturaPRO fills it from its generated document number.</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row">Shipping</th>
                        <td><label><input type="checkbox" name="shipping_as_item" value="yes" <?php checked($settings['shipping_as_item'], 'yes'); ?> /> Map non-zero shipping as a separate invoice item</label></td>
                    </tr>
                    <tr>
                        <th scope="row">Diagnostics</th>
                        <td>
                            <label><input type="checkbox" name="debug_mode" value="yes" <?php checked($settings['debug_mode'], 'yes'); ?> /> Write automatic trigger diagnostics to order notes</label>
                            <p class="description">Use only while testing. The plugin always stores the last automatic event in order meta; this option also writes visible notes on the order.</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row">Managed WooCommerce webhook</th>
                        <td>
                            <p class="description">The plugin creates and maintains the WooCommerce order-created webhook automatically. Customers do not configure WooCommerce webhooks manually.</p>
                            <?php if (!empty($settings['webhook_id'])) : ?>
                                <p class="description">Webhook ID: <?php echo esc_html($settings['webhook_id']); ?></p>
                            <?php endif; ?>
                            <?php if (!empty($settings['webhook_last_error'])) : ?>
                                <p class="description" style="color:#b32d2e;">Last webhook setup error: <?php echo esc_html($settings['webhook_last_error']); ?></p>
                            <?php endif; ?>
                        </td>
                    </tr>
                </table>

                <h2>Field mapping</h2>
                <p>WooCommerce standard billing fields are used by default. If your checkout stores billing data in custom fields, map them here.</p>
                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row"><label for="efp_mapping_test_order_id">Preview order ID</label></th>
                        <td>
                            <input id="efp_mapping_test_order_id" name="mapping_test_order_id" type="number" min="0" step="1" value="<?php echo esc_attr($settings['mapping_test_order_id']); ?>" />
                            <p class="description">Optional. If empty, the plugin uses the latest WooCommerce order for preview. If no order exists yet, use standard fields or type a custom meta key manually.</p>
                        </td>
                    </tr>
                    <?php foreach ($this->field_mapping_targets() as $target_key => $label) : ?>
                        <?php $this->render_field_mapping_row($target_key, $label, $settings, $mapping_order); ?>
                    <?php endforeach; ?>
                </table>
                <?php $this->render_mapping_preview($mapping_order, $settings); ?>
                <?php submit_button('Save settings'); ?>
            </form>
        </div>
        <?php
    }

    public function add_order_action($actions)
    {
        $actions['efakturapro_send_invoice'] = 'Send to eFakturaPRO';
        $actions['efakturapro_force_send_invoice'] = 'Force resend to eFakturaPRO (creates new invoice)';
        return $actions;
    }

    public function handle_manual_order_action($order)
    {
        if (!is_a($order, 'WC_Order')) {
            return;
        }

        $this->send_order($order, false, 'manual');
    }

    public function handle_force_order_action($order)
    {
        if (!is_a($order, 'WC_Order')) {
            return;
        }

        $this->send_order($order, true, 'manual_force');
    }

    public function handle_managed_webhook_order_created($request)
    {
        $settings = $this->settings();

        if (!$this->uses_managed_webhook_for_order_placed($settings)) {
            return new WP_REST_Response(array('success' => false, 'status' => 'disabled'), 409);
        }

        $body = method_exists($request, 'get_body') ? (string) $request->get_body() : '';
        $signature = method_exists($request, 'get_header') ? (string) $request->get_header('x-wc-webhook-signature') : '';
        $secret = isset($settings['webhook_secret']) ? (string) $settings['webhook_secret'] : '';

        if ($secret === '' || $signature === '') {
            return new WP_REST_Response(array('success' => false, 'status' => 'missing_signature'), 401);
        }

        $expected = base64_encode(hash_hmac('sha256', $body, $secret, true));

        if (!hash_equals($expected, $signature)) {
            return new WP_REST_Response(array('success' => false, 'status' => 'invalid_signature'), 401);
        }

        $payload = json_decode($body, true);
        $order_id = isset($payload['id']) ? (int) $payload['id'] : 0;
        $order = $order_id > 0 ? wc_get_order($order_id) : null;

        if (!is_a($order, 'WC_Order')) {
            return new WP_REST_Response(array('success' => false, 'status' => 'order_not_found'), 404);
        }

        $this->queue_order_send($order, 'managed_webhook_order_created');

        return new WP_REST_Response(array(
            'success' => true,
            'status' => 'queued',
            'invoiceId' => (string) $order->get_meta(self::META_INVOICE_ID),
            'invoiceNumber' => (string) $order->get_meta(self::META_INVOICE_NUMBER),
        ), 200);
    }

    public function handle_status_changed($order_id, $old_status, $new_status, $order)
    {
        $settings = $this->settings();

        if (!is_a($order, 'WC_Order')) {
            $order = wc_get_order($order_id);
        }

        if (!is_a($order, 'WC_Order')) {
            return;
        }

        if ($settings['enabled'] !== 'yes') {
            $this->store_auto_skip($order, 'status_' . $new_status, 'disabled');
            return;
        }

        if ($settings['trigger_status'] === 'payment_complete') {
            $this->store_auto_skip($order, 'status_' . $new_status, 'trigger_payment_complete_only');
            return;
        }

        if ($settings['trigger_status'] === 'new_order') {
            $this->store_auto_skip($order, 'status_' . $new_status, 'trigger_new_order_only');
            return;
        }

        if ($settings['trigger_status'] === 'checkout_order_processed') {
            if (!in_array((string) $new_status, array('pending', 'on-hold', 'processing'), true)) {
                $this->store_auto_skip($order, 'status_' . $new_status, 'waiting_for_order_placed_fallback_status');
                return;
            }
        } elseif ((string) $new_status !== (string) $settings['trigger_status']) {
            $this->store_auto_skip($order, 'status_' . $new_status, 'trigger_mismatch_' . $settings['trigger_status']);
            return;
        }

        $this->queue_order_send($order, 'status_' . $new_status);
    }

    public function handle_checkout_order_processed($order_id, $posted_data, $order)
    {
        if (!is_a($order, 'WC_Order')) {
            $order = wc_get_order($order_id);
        }

        $this->handle_order_placed_event($order, 'checkout_order_processed');
    }

    public function handle_checkout_order_created($order)
    {
        $this->handle_order_placed_event($order, 'checkout_order_created');
    }

    public function handle_checkout_update_order_meta($order_id, $data = array())
    {
        $order = function_exists('wc_get_order') ? wc_get_order($order_id) : null;
        $this->handle_order_placed_event($order, 'checkout_update_order_meta');
    }

    public function handle_store_api_checkout_order_processed($order)
    {
        $this->handle_order_placed_event($order, 'store_api_checkout_order_processed');
    }

    public function handle_blocks_checkout_order_processed($order)
    {
        $this->handle_order_placed_event($order, 'blocks_checkout_order_processed');
    }

    public function handle_thankyou($order_id)
    {
        $order = function_exists('wc_get_order') ? wc_get_order($order_id) : null;
        $this->handle_order_placed_event($order, 'thankyou');
    }

    public function handle_new_order($order_id, $order)
    {
        $settings = $this->settings();

        if ($settings['enabled'] !== 'yes' || !in_array($settings['trigger_status'], array('new_order', 'checkout_order_processed'), true)) {
            if (is_a($order, 'WC_Order')) {
                $this->store_auto_skip($order, 'new_order', 'trigger_not_new_or_order_placed');
            }
            return;
        }

        if (!is_a($order, 'WC_Order')) {
            $order = wc_get_order($order_id);
        }

        if (!is_a($order, 'WC_Order')) {
            return;
        }

        $this->queue_order_send($order, $settings['trigger_status'] === 'checkout_order_processed' ? 'new_order_fallback' : 'new_order');
    }

    private function handle_order_placed_event($order, $trigger)
    {
        if (!is_a($order, 'WC_Order')) {
            return;
        }

        $settings = $this->settings();

        if ($settings['enabled'] !== 'yes') {
            $this->store_auto_skip($order, $trigger, 'disabled');
            return;
        }

        if ($settings['trigger_status'] !== 'checkout_order_processed') {
            $this->store_auto_skip($order, $trigger, 'trigger_mismatch_' . $settings['trigger_status']);
            return;
        }

        $this->queue_order_send($order, $trigger);
    }

    private function uses_managed_webhook_for_order_placed($settings)
    {
        return isset($settings['managed_webhook'])
            && $settings['managed_webhook'] === 'yes'
            && isset($settings['trigger_status'])
            && $settings['trigger_status'] === 'checkout_order_processed';
    }

    public function handle_payment_complete($order_id)
    {
        $settings = $this->settings();

        if ($settings['enabled'] !== 'yes' || $settings['trigger_status'] !== 'payment_complete') {
            return;
        }

        $order = wc_get_order($order_id);
        if (!is_a($order, 'WC_Order')) {
            return;
        }

        $this->queue_order_send($order, 'payment_complete');
    }

    public function handle_deferred_send_order($order_id, $trigger = 'deferred')
    {
        $order = function_exists('wc_get_order') ? wc_get_order((int) $order_id) : null;
        if (!is_a($order, 'WC_Order')) {
            return;
        }

        $this->send_order($order, false, 'deferred_' . (string) $trigger);
    }

    private function queue_order_send($order, $trigger)
    {
        if (!is_a($order, 'WC_Order')) {
            return;
        }

        $order_id = (int) $order->get_id();
        $existing_invoice_id = trim((string) $order->get_meta(self::META_INVOICE_ID));
        $current_status = trim((string) $order->get_meta(self::META_SYNC_STATUS));
        if ($existing_invoice_id !== '' || in_array($current_status, array('synced', 'idempotent_replay'), true)) {
            $this->store_auto_skip($order, (string) $trigger, 'already_' . ($existing_invoice_id !== '' ? 'synced' : $current_status));
            return;
        }

        if (in_array($current_status, array('queued', 'sending'), true) && !$this->is_stale_in_progress_order($order)) {
            if ($this->should_try_inline_after_meta($trigger)) {
                $this->send_order($order, false, 'inline_after_meta_' . (string) $trigger);
            } else {
                $this->store_auto_skip($order, (string) $trigger, 'already_' . $current_status);
            }
            return;
        }

        if ($current_status === 'queued' && $this->should_try_inline_after_meta($trigger)) {
            $this->send_order($order, false, 'inline_after_meta_' . (string) $trigger);
            return;
        }

        $args = array($order_id, (string) $trigger);

        $order->update_meta_data(self::META_LAST_AUTO_EVENT, (string) $trigger);
        $order->update_meta_data(self::META_LAST_AUTO_SKIP, 'queued');
        $order->update_meta_data(self::META_SYNC_STATUS, 'queued');
        $order->update_meta_data(self::META_SEND_STARTED_AT, gmdate('c'));
        $order->save();
        $this->log_auto_event($order, (string) $trigger, 'queued_deferred_send');

        if (function_exists('wp_next_scheduled') && wp_next_scheduled(self::DEFERRED_SEND_HOOK, $args)) {
            return;
        }

        if (function_exists('wp_schedule_single_event')) {
            wp_schedule_single_event(time() + self::AUTO_SEND_DELAY_SECONDS, self::DEFERRED_SEND_HOOK, $args);
        }

        if ($this->should_try_inline_after_meta($trigger)) {
            $this->send_order($order, false, 'inline_after_meta_' . (string) $trigger);
        }
    }

    private function should_try_inline_after_meta($trigger)
    {
        return in_array((string) $trigger, array(
            'checkout_update_order_meta',
            'thankyou',
            'status_pending',
            'status_on-hold',
            'status_processing',
        ), true);
    }

    private function send_order($order, $force, $trigger)
    {
        $order->update_meta_data(self::META_LAST_AUTO_EVENT, (string) $trigger);
        $order->update_meta_data(self::META_LAST_AUTO_SKIP, '');
        $this->log_auto_event($order, (string) $trigger, 'send_attempt');

        $existing_invoice_id = trim((string) $order->get_meta(self::META_INVOICE_ID));
        if (!$force && $existing_invoice_id !== '') {
            $this->store_status($order, 'already_synced', '', array(
                'note' => 'eFakturaPRO invoice already exists. No duplicate invoice was created.',
            ));
            return;
        }

        $settings = $this->settings();
        $idempotency_suffix = $force ? $this->next_force_idempotency_suffix($order) : '';
        $payload = $this->mapper->build_payload($order, $settings, $idempotency_suffix);
        $order->update_meta_data(self::META_IDEMPOTENCY_KEY, $payload['idempotencyKey']);
        $order->update_meta_data(self::META_SYNC_STATUS, 'sending');
        $order->update_meta_data(self::META_SEND_STARTED_AT, gmdate('c'));
        $order->save();

        $result = $this->api_client->post_invoice($settings['api_endpoint'], $settings['api_key'], $payload);
        $email_fallback_error = '';

        if (is_wp_error($result) && $this->should_create_document_after_email_preflight_failure($settings, $result)) {
            $email_fallback_error = $this->format_wp_error_for_note($result);
            $fallback_settings = $settings;
            $fallback_settings['delivery_mode'] = 'CREATE_AND_RETURN';
            $fallback_payload = $this->mapper->build_payload($order, $fallback_settings, $idempotency_suffix);
            $order->update_meta_data(self::META_IDEMPOTENCY_KEY, $fallback_payload['idempotencyKey']);
            $order->update_meta_data(self::META_EMAIL_STATUS, 'failed');
            $order->update_meta_data(self::META_EMAIL_ERROR, $email_fallback_error);
            $order->save();

            $result = $this->api_client->post_invoice($fallback_settings['api_endpoint'], $fallback_settings['api_key'], $fallback_payload);
        }

        if (is_wp_error($result)) {
            $message = $this->format_wp_error_for_note($result);
            if ($email_fallback_error !== '') {
                $message = 'Email delivery failed first: ' . $email_fallback_error . ' | Create-only fallback failed: ' . $message;
            }
            $this->store_status($order, 'failed', $message);
            $order->add_order_note('eFakturaPRO sync failed: ' . $message);
            return;
        }

        $invoice = isset($result['invoice']) && is_array($result['invoice']) ? $result['invoice'] : array();
        $links = isset($result['links']) && is_array($result['links']) ? $result['links'] : array();
        $delivery = isset($result['delivery']) && is_array($result['delivery']) ? $result['delivery'] : array();
        $partial_email_failure = $email_fallback_error !== ''
            || !empty($result['_efp_partial_success'])
            || (isset($result['status']) && $result['status'] === 'invoice_created_email_failed');
        $email_error = '';
        if (isset($result['error']['message'])) {
            $email_error = (string) $result['error']['message'];
        }
        if ($email_error === '' && $email_fallback_error !== '') {
            $email_error = $email_fallback_error;
        }

        $order->update_meta_data(self::META_INVOICE_ID, isset($invoice['id']) ? (string) $invoice['id'] : '');
        $order->update_meta_data(self::META_INVOICE_NUMBER, isset($invoice['number']) ? (string) $invoice['number'] : '');
        $order->update_meta_data(self::META_DOCUMENT_TYPE, isset($invoice['documentType']) ? (string) $invoice['documentType'] : (string) $settings['document_type']);
        $order->update_meta_data(self::META_PUBLIC_URL, isset($links['publicUrl']) ? (string) $links['publicUrl'] : '');
        $order->update_meta_data(self::META_PDF_URL, isset($links['pdfUrl']) ? (string) $links['pdfUrl'] : '');
        $order->update_meta_data(self::META_SYNC_STATUS, $partial_email_failure ? 'email_failed' : (!empty($result['idempotentReplay']) ? 'idempotent_replay' : 'synced'));
        $order->update_meta_data(self::META_LAST_ERROR, $partial_email_failure ? $email_error : '');
        $order->update_meta_data(self::META_EMAIL_STATUS, isset($delivery['emailStatus']) ? (string) $delivery['emailStatus'] : 'not_sent');
        $order->update_meta_data(self::META_EMAIL_PROVIDER, isset($delivery['provider']) ? (string) $delivery['provider'] : '');
        $order->update_meta_data(self::META_EMAIL_SENT_AT, isset($delivery['sentAt']) ? (string) $delivery['sentAt'] : '');
        $order->update_meta_data(self::META_EMAIL_ERROR, $partial_email_failure ? $email_error : '');
        $order->update_meta_data(self::META_SYNCED_AT, gmdate('c'));
        $order->update_meta_data(self::META_SEND_STARTED_AT, '');
        $order->save();

        if ($partial_email_failure) {
            $message = sprintf(
                'eFakturaPRO created the document via %s, but email delivery failed. Invoice: %s. Error: %s',
                $trigger,
                isset($invoice['number']) ? (string) $invoice['number'] : '(unknown)',
                $email_error !== '' ? $email_error : '(unknown)'
            );
        } else {
            $email_status = isset($delivery['emailStatus']) ? (string) $delivery['emailStatus'] : 'not_sent';
            $message = sprintf(
                'eFakturaPRO sync succeeded via %s. Invoice: %s. Email: %s. Public URL: %s',
                $trigger,
                isset($invoice['number']) ? (string) $invoice['number'] : '(unknown)',
                $email_status,
                isset($links['publicUrl']) ? (string) $links['publicUrl'] : '(none)'
            );
        }
        $order->add_order_note($message);
    }

    private function store_auto_skip($order, $event, $reason)
    {
        if (!is_a($order, 'WC_Order')) {
            return;
        }

        $order->update_meta_data(self::META_LAST_AUTO_EVENT, (string) $event);
        $order->update_meta_data(self::META_LAST_AUTO_SKIP, (string) $reason);
        $order->save();
        $this->log_auto_event($order, (string) $event, 'skip_' . (string) $reason);
    }

    private function should_create_document_after_email_preflight_failure($settings, $error)
    {
        if (!isset($settings['delivery_mode']) || $settings['delivery_mode'] !== 'CREATE_AND_SEND_CONNECTED_EMAIL') {
            return false;
        }

        $code = is_wp_error($error) ? (string) $error->get_error_code() : '';
        $message = is_wp_error($error) ? strtolower((string) $error->get_error_message()) : '';
        $email_error_codes = array(
            'MISSING_SCOPE',
            'FEATURE_NOT_AVAILABLE',
            'CONNECTED_EMAIL_REQUIRED',
            'EMAIL_PROVIDER_NOT_CONNECTED',
            'INTEGRATED_EMAIL_REQUIRES_PLUS',
            'UNSUPPORTED_PROVIDER',
            'DELIVERY_TO_REQUIRED',
            'RECIPIENT_REQUIRED',
        );

        if (in_array($code, $email_error_codes, true)) {
            return true;
        }

        return strpos($message, 'email') !== false
            || strpos($message, 'gmail') !== false
            || strpos($message, 'outlook') !== false
            || strpos($message, 'connected') !== false
            || strpos($message, 'mail') !== false;
    }

    private function is_stale_in_progress_order($order)
    {
        $started_at = trim((string) $order->get_meta(self::META_SEND_STARTED_AT));
        if ($started_at === '') {
            return true;
        }

        $timestamp = strtotime($started_at);
        if (!$timestamp) {
            return true;
        }

        return (time() - $timestamp) > 120;
    }

    private function format_wp_error_for_note($error)
    {
        if (!is_wp_error($error)) {
            return (string) $error;
        }

        $code = (string) $error->get_error_code();
        $message = (string) $error->get_error_message();
        $data = $error->get_error_data();
        $details = array();
        if (is_array($data)) {
            if (isset($data['status_code'])) {
                $details[] = 'HTTP ' . (string) $data['status_code'];
            }
            if (isset($data['delivery_mode']) && $data['delivery_mode'] !== '') {
                $details[] = 'mode ' . (string) $data['delivery_mode'];
            }
            if (isset($data['idempotency_key']) && $data['idempotency_key'] !== '') {
                $details[] = 'idempotency ' . (string) $data['idempotency_key'];
            }
            if (isset($data['response']['error']['code'])) {
                $details[] = 'apiCode ' . (string) $data['response']['error']['code'];
            }
        }

        $prefix = $code !== '' ? $code . ': ' : '';
        return $prefix . $message . (count($details) > 0 ? ' (' . implode(', ', $details) . ')' : '');
    }

    private function log_auto_event($order, $event, $message)
    {
        if (function_exists('wc_get_logger')) {
            wc_get_logger()->info(
                sprintf('Order %s event %s: %s', $order->get_id(), $event, $message),
                array('source' => 'efakturapro-woocommerce')
            );
        }

        $settings = $this->settings();
        if (isset($settings['debug_mode']) && $settings['debug_mode'] === 'yes') {
            $order->add_order_note(sprintf('eFakturaPRO diagnostic: %s - %s', $event, $message));
        }
    }

    private function store_status($order, $status, $error_message = '', $extra = array())
    {
        $order->update_meta_data(self::META_SYNC_STATUS, (string) $status);
        $order->update_meta_data(self::META_LAST_ERROR, (string) $error_message);
        $order->update_meta_data(self::META_SYNCED_AT, gmdate('c'));
        if ($status !== 'sending' && $status !== 'queued') {
            $order->update_meta_data(self::META_SEND_STARTED_AT, '');
        }
        $order->save();

        if (!empty($extra['note'])) {
            $order->add_order_note((string) $extra['note']);
        }
    }

    private function next_force_idempotency_suffix($order)
    {
        $counter = max(0, (int) $order->get_meta(self::META_FORCE_SEND_COUNTER)) + 1;
        $order->update_meta_data(self::META_FORCE_SEND_COUNTER, (string) $counter);
        return 'force-' . $counter;
    }

    private function sanitize_choice($value, $allowed, $fallback)
    {
        $value = (string) $value;
        return in_array($value, $allowed, true) ? $value : $fallback;
    }

    private function default_email_body_template()
    {
        return "Dobry den,\n\nv prilohe Vam posielame doklad k {document_label} {order_number} z\n{source_site}.\n\nS pozdravom,\n{site_name}";
    }

    private function field_mapping_targets()
    {
        return array(
            'client_name' => 'Client name',
            'client_company' => 'Company name',
            'client_email' => 'Client email',
            'client_street' => 'Street / address',
            'client_city' => 'City',
            'client_zip' => 'ZIP / postal code',
            'client_country' => 'Country',
            'client_ico' => 'Company registration number',
            'client_dic' => 'Tax ID',
            'client_ic_dph' => 'VAT ID',
        );
    }

    private function field_mapping_options($order = null)
    {
        $options = array(
            '' => 'Auto-detect',
            'billing_full_name' => 'Woo billing full name',
            'billing_company' => 'Woo billing company',
            'billing_email' => 'Woo billing email',
            'billing_address_1' => 'Woo billing address 1',
            'billing_address_2' => 'Woo billing address 2',
            'billing_city' => 'Woo billing city',
            'billing_postcode' => 'Woo billing postcode',
            'billing_country' => 'Woo billing country',
            'billing_ico' => 'Woo/meta company registration number',
            'billing_dic' => 'Woo/meta tax ID',
            'billing_ic_dph' => 'Woo/meta VAT ID',
        );

        if (is_a($order, 'WC_Order') && method_exists($order, 'get_meta_data')) {
            foreach ($order->get_meta_data() as $meta) {
                if (!is_object($meta) || !method_exists($meta, 'get_data')) {
                    continue;
                }
                $data = $meta->get_data();
                $key = isset($data['key']) ? trim((string) $data['key']) : '';
                if ($key === '' || strpos($key, 'efakturapro') !== false) {
                    continue;
                }
                $value = isset($data['value']) && is_scalar($data['value']) ? trim((string) $data['value']) : '';
                $options['meta:' . $key] = 'Meta: ' . $key . ($value !== '' ? ' = ' . substr($value, 0, 45) : '');
            }
        }

        return $options;
    }

    private function render_field_mapping_row($target_key, $label, $settings, $order)
    {
        $mapping = isset($settings['field_mapping']) && is_array($settings['field_mapping']) ? $settings['field_mapping'] : array();
        $value = isset($mapping[$target_key]) ? (string) $mapping[$target_key] : '';
        $custom_value = strpos($value, 'meta:') === 0 ? substr($value, 5) : '';
        $select_value = $custom_value !== '' && !isset($this->field_mapping_options($order)[$value]) ? '__custom__' : $value;
        ?>
        <tr>
            <th scope="row"><label for="efp_mapping_<?php echo esc_attr($target_key); ?>"><?php echo esc_html($label); ?></label></th>
            <td>
                <select id="efp_mapping_<?php echo esc_attr($target_key); ?>" name="field_mapping[<?php echo esc_attr($target_key); ?>][source]">
                    <?php foreach ($this->field_mapping_options($order) as $option_value => $option_label) : ?>
                        <option value="<?php echo esc_attr($option_value); ?>" <?php selected($select_value, $option_value); ?>><?php echo esc_html($option_label); ?></option>
                    <?php endforeach; ?>
                    <option value="__custom__" <?php selected($select_value, '__custom__'); ?>>Custom meta key...</option>
                </select>
                <input type="text" name="field_mapping[<?php echo esc_attr($target_key); ?>][custom]" value="<?php echo esc_attr($custom_value); ?>" placeholder="custom_meta_key" />
            </td>
        </tr>
        <?php
    }

    private function render_mapping_preview($order, $settings)
    {
        if (!is_a($order, 'WC_Order')) {
            ?>
            <h3>Address preview</h3>
            <p class="description">No WooCommerce order is available yet. Save standard fields or custom meta keys now; preview will appear after the first order exists.</p>
            <?php
            return;
        }

        try {
            $payload = $this->mapper->build_payload($order, $settings, 'preview');
            $client = isset($payload['client']) && is_array($payload['client']) ? $payload['client'] : array();
            $address = isset($client['address']) && is_array($client['address']) ? $client['address'] : array();
            $address_lines = array_filter(array(
                isset($address['street']) ? (string) $address['street'] : '',
                trim((isset($address['zip']) ? (string) $address['zip'] : '') . ' ' . (isset($address['city']) ? (string) $address['city'] : '')),
                isset($address['country']) ? (string) $address['country'] : '',
            ));
            ?>
            <h3>Address preview</h3>
            <p class="description">Preview uses order #<?php echo esc_html($order->get_order_number()); ?>. Save settings first, then refresh this page to verify changed mappings.</p>
            <table class="widefat striped" style="max-width: 760px;">
                <tbody>
                    <tr>
                        <th scope="row" style="width: 220px;">Client name</th>
                        <td><?php echo esc_html(isset($client['name']) ? $client['name'] : ''); ?></td>
                    </tr>
                    <tr>
                        <th scope="row">Email</th>
                        <td><?php echo esc_html(isset($client['email']) ? $client['email'] : ''); ?></td>
                    </tr>
                    <tr>
                        <th scope="row">Address</th>
                        <td><?php echo empty($address_lines) ? '<em>Empty</em>' : esc_html(implode(', ', $address_lines)); ?></td>
                    </tr>
                    <tr>
                        <th scope="row">Company registration number</th>
                        <td><?php echo esc_html(isset($client['registrationNumber']) ? $client['registrationNumber'] : ''); ?></td>
                    </tr>
                    <tr>
                        <th scope="row">Tax ID</th>
                        <td><?php echo esc_html(isset($client['taxId']) ? $client['taxId'] : ''); ?></td>
                    </tr>
                    <tr>
                        <th scope="row">VAT ID</th>
                        <td><?php echo esc_html(isset($client['vatId']) ? $client['vatId'] : ''); ?></td>
                    </tr>
                </tbody>
            </table>
            <?php if (empty($client['name']) || empty($address['street']) || empty($address['city']) || empty($address['zip'])) : ?>
                <p class="notice notice-warning" style="padding: 10px 12px; max-width: 736px;">Some billing fields are empty in the preview. The invoice can still be created, but the client address may look incomplete.</p>
            <?php endif; ?>
            <?php
        } catch (Exception $error) {
            ?>
            <h3>Address preview</h3>
            <p class="notice notice-error" style="padding: 10px 12px; max-width: 736px;">Preview failed: <?php echo esc_html($error->getMessage()); ?></p>
            <?php
        }
    }

    private function sanitize_field_mapping($input)
    {
        $targets = $this->field_mapping_targets();
        $mapping = array();

        if (!is_array($input)) {
            return $mapping;
        }

        foreach ($targets as $target_key => $label) {
            $row = isset($input[$target_key]) && is_array($input[$target_key]) ? $input[$target_key] : array();
            $source = isset($row['source']) ? sanitize_text_field((string) $row['source']) : '';
            $custom = isset($row['custom']) ? sanitize_text_field((string) $row['custom']) : '';

            if ($source === '__custom__' && $custom !== '') {
                $mapping[$target_key] = 'meta:' . $custom;
            } elseif ($source !== '' && $source !== '__custom__') {
                $mapping[$target_key] = $source;
            }
        }

        return $mapping;
    }
}
}
