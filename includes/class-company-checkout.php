<?php
/**
 * Company purchase at checkout and Slovak e-invoice (Peppol) identifiers.
 *
 * - Checkbox "Nakupujem na firmu" in the classic checkout. When ticked, the
 *   company name, IČO, DIČ and IČ DPH fields appear (validated for SK).
 * - The values are stored as billing fields (_billing_ico, _billing_dic,
 *   _billing_ic_dph) and shown in the formatted billing address, so they
 *   appear on the PDF invoice, in emails, My Account and the admin order.
 * - For the PDF Invoices & Packing Slips e-invoice (Peppol BIS 3.0):
 *   customer Peppol endpoint 0245:DIČ, customer VAT = IČ DPH,
 *   customer registration number = IČO, and the Slovak scheme 0245 is added
 *   to the plugin's EAS list.
 */

if (!defined('ABSPATH')) {
    exit;
}

class BSR_Company_Checkout {

    const EAS_SK_DIC = '0245';

    private static $instance = null;

    public static function get_instance() {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        // Checkout fields.
        add_filter('woocommerce_billing_fields', array($this, 'billing_fields'), 20);
        add_filter('woocommerce_checkout_posted_data', array($this, 'clear_if_not_company'));
        add_action('woocommerce_after_checkout_validation', array($this, 'validate'), 10, 2);
        add_action('woocommerce_checkout_create_order', array($this, 'set_peppol_endpoint'), 20, 2);
        add_action('wp_footer', array($this, 'toggle_script'));
        add_filter('woocommerce_form_field', array($this, 'label_markers'), 10, 4);

        // Admin order screen: editable fields.
        add_filter('woocommerce_admin_billing_fields', array($this, 'admin_billing_fields'));
        add_action('woocommerce_process_shop_order_meta', array($this, 'admin_set_peppol_endpoint'), 60);

        // Formatted billing address (PDF invoice, emails, My Account, admin).
        add_filter('woocommerce_localisation_address_formats', array($this, 'address_formats'), 20);
        add_filter('woocommerce_formatted_address_replacements', array($this, 'address_replacements'), 10, 2);
        add_filter('woocommerce_order_formatted_billing_address', array($this, 'order_address_args'), 10, 2);
        add_filter('woocommerce_my_account_my_address_formatted_address', array($this, 'account_address_args'), 10, 3);

        // PDF Invoices & Packing Slips: identifiers for the e-invoice.
        add_filter('wpo_ips_edi_en16931_eas', array($this, 'add_sk_eas'));
        add_filter('wpo_wcpdf_order_customer_vat_number_meta_keys', array($this, 'vat_meta_keys'));
        add_filter('wpo_wcpdf_order_customer_registration_number_meta_keys', array($this, 'registration_meta_keys'));
    }

    /* ---------- Checkout ---------- */

    public function billing_fields($fields) {
        $fields['billing_is_company'] = array(
            'type'     => 'checkbox',
            'label'    => 'Nakupujem na firmu',
            'required' => false,
            'class'    => array('form-row-wide', 'bsr-is-company'),
            'priority' => 25,
        );

        $fields['billing_company'] = array_merge(
            isset($fields['billing_company']) ? $fields['billing_company'] : array(),
            array(
                'label'    => 'Názov firmy',
                'required' => false,
                'class'    => array('form-row-wide', 'bsr-company-field'),
                'priority' => 26,
                'hidden'   => false,
            )
        );

        $fields['billing_ico'] = array(
            'label'       => 'IČO',
            'required'    => false,
            'class'       => array('form-row-first', 'bsr-company-field'),
            'priority'    => 27,
            'custom_attributes' => array('inputmode' => 'numeric', 'maxlength' => 12),
        );
        $fields['billing_dic'] = array(
            'label'       => 'DIČ',
            'required'    => false,
            'class'       => array('form-row-last', 'bsr-company-field'),
            'priority'    => 28,
            'custom_attributes' => array('inputmode' => 'numeric', 'maxlength' => 12),
        );
        $fields['billing_ic_dph'] = array(
            'label'       => 'IČ DPH (ak ste platiteľ DPH)',
            'required'    => false,
            'class'       => array('form-row-wide', 'bsr-company-field'),
            'priority'    => 29,
            'placeholder' => 'SK1234567890',
            'custom_attributes' => array('maxlength' => 16),
        );

        return $fields;
    }

    public static function normalize($value) {
        return strtoupper(preg_replace('/[\s\.\-\/]/', '', (string) $value));
    }

    /** B2C orders: drop any company values the browser may still send. */
    public function clear_if_not_company($data) {
        if (empty($data['billing_is_company'])) {
            foreach (array('billing_company', 'billing_ico', 'billing_dic', 'billing_ic_dph') as $key) {
                $data[$key] = '';
            }
            return $data;
        }
        foreach (array('billing_ico', 'billing_dic', 'billing_ic_dph') as $key) {
            if (isset($data[$key])) {
                $data[$key] = self::normalize($data[$key]);
            }
        }
        return $data;
    }

    public function validate($data, $errors) {
        if (empty($data['billing_is_company'])) {
            return;
        }
        $country = isset($data['billing_country']) ? $data['billing_country'] : '';
        $company = trim((string) ($data['billing_company'] ?? ''));
        $ico     = (string) ($data['billing_ico'] ?? '');
        $dic     = (string) ($data['billing_dic'] ?? '');
        $icdph   = (string) ($data['billing_ic_dph'] ?? '');

        if ('' === $company) {
            $errors->add('validation', '<strong>Názov firmy</strong> je povinný údaj pri nákupe na firmu.');
        }

        if ('SK' === $country) {
            if (!preg_match('/^\d{8}$/', $ico)) {
                $errors->add('validation', '<strong>IČO</strong> musí mať 8 číslic.');
            }
            if (!preg_match('/^\d{10}$/', $dic)) {
                $errors->add('validation', '<strong>DIČ</strong> musí mať 10 číslic.');
            }
            if ('' !== $icdph && !preg_match('/^SK\d{10}$/', $icdph)) {
                $errors->add('validation', '<strong>IČ DPH</strong> musí mať tvar SK a 10 číslic.');
            }
            if ('' !== $icdph && '' !== $dic && substr($icdph, 2) !== $dic) {
                $errors->add('validation', '<strong>IČ DPH</strong> sa nezhoduje s DIČ (IČ DPH = SK + DIČ).');
            }
        } elseif ('' !== $icdph && !preg_match('/^[A-Z]{2}[0-9A-Z]{2,13}$/', $icdph)) {
            $errors->add('validation', '<strong>IČ DPH</strong> musí začínať kódom krajiny, napr. CZ12345678.');
        }
    }

    /** Slovak B2B customer: Peppol endpoint 0245:DIČ on the order. */
    public function set_peppol_endpoint($order, $data) {
        $this->apply_peppol_endpoint($order);
    }

    private function apply_peppol_endpoint($order) {
        $dic = self::normalize($order->get_meta('_billing_dic'));
        if ('SK' === $order->get_billing_country() && preg_match('/^\d{10}$/', $dic)) {
            $order->update_meta_data('_peppol_endpoint_id', $dic);
            $order->update_meta_data('_peppol_endpoint_eas', self::EAS_SK_DIC);
        } elseif ('' === $dic && self::EAS_SK_DIC === $order->get_meta('_peppol_endpoint_eas')) {
            $order->delete_meta_data('_peppol_endpoint_id');
            $order->delete_meta_data('_peppol_endpoint_eas');
        }
    }

    /**
     * The company fields are validated in PHP only when the box is ticked,
     * so WooCommerce marks them "(voliteľné)". Show them as required
     * instead, and drop the marker from the checkbox itself.
     */
    public function label_markers($field, $key, $args, $value) {
        $optional = '/<span class="optional">.*?<\/span>/u';
        if (in_array($key, array('billing_company', 'billing_ico', 'billing_dic'), true)) {
            $field = preg_replace($optional, '<abbr class="required" title="povinné">*</abbr>', $field, 1);
        } elseif ('billing_is_company' === $key) {
            $field = preg_replace($optional, '', $field, 1);
        }
        return $field;
    }

    public function toggle_script() {
        if (!function_exists('is_checkout') || !is_checkout() || is_order_received_page()) {
            return;
        }
        ?>
        <script>
        (function () {
            function toggle() {
                var box = document.getElementById('billing_is_company');
                if (!box) { return; }
                var rows = document.querySelectorAll('.bsr-company-field');
                for (var i = 0; i < rows.length; i++) {
                    rows[i].style.display = box.checked ? '' : 'none';
                }
            }
            document.addEventListener('change', function (e) {
                if (e.target && e.target.id === 'billing_is_company') { toggle(); }
            });
            document.addEventListener('DOMContentLoaded', toggle);
            if (window.jQuery) { jQuery(document.body).on('updated_checkout', toggle); }
            toggle();
        })();
        </script>
        <?php
    }

    /* ---------- Admin order ---------- */

    public function admin_billing_fields($fields) {
        $fields['ico']    = array('label' => 'IČO', 'show' => false);
        $fields['dic']    = array('label' => 'DIČ', 'show' => false);
        $fields['ic_dph'] = array('label' => 'IČ DPH', 'show' => false);
        return $fields;
    }

    public function admin_set_peppol_endpoint($order_id) {
        $order = wc_get_order($order_id);
        if (!$order) {
            return;
        }
        $this->apply_peppol_endpoint($order);
        $order->save();
    }

    /* ---------- Formatted address ---------- */

    public function address_formats($formats) {
        foreach ($formats as $country => $format) {
            if (false === strpos($format, '{bsr_ico}')) {
                $formats[$country] = $format . "\n{bsr_ico}\n{bsr_dic}\n{bsr_ic_dph}";
            }
        }
        return $formats;
    }

    public function address_replacements($replacements, $args) {
        $replacements['{bsr_ico}']    = !empty($args['bsr_ico']) ? 'IČO: ' . $args['bsr_ico'] : '';
        $replacements['{bsr_dic}']    = !empty($args['bsr_dic']) ? 'DIČ: ' . $args['bsr_dic'] : '';
        $replacements['{bsr_ic_dph}'] = !empty($args['bsr_ic_dph']) ? 'IČ DPH: ' . $args['bsr_ic_dph'] : '';
        return $replacements;
    }

    public function order_address_args($address, $order) {
        if (!is_array($address)) {
            return $address;
        }
        $address['bsr_ico']    = $order->get_meta('_billing_ico');
        $address['bsr_dic']    = $order->get_meta('_billing_dic');
        $address['bsr_ic_dph'] = $order->get_meta('_billing_ic_dph');
        return $address;
    }

    public function account_address_args($address, $customer_id, $type) {
        if ('billing' === $type && is_array($address)) {
            $address['bsr_ico']    = get_user_meta($customer_id, 'billing_ico', true);
            $address['bsr_dic']    = get_user_meta($customer_id, 'billing_dic', true);
            $address['bsr_ic_dph'] = get_user_meta($customer_id, 'billing_ic_dph', true);
        }
        return $address;
    }

    /* ---------- PDF Invoices & Packing Slips (e-invoice) ---------- */

    public function add_sk_eas($extra) {
        $extra[self::EAS_SK_DIC] = 'Slovakia tax identification number (DIČ)';
        return $extra;
    }

    /**
     * IČ DPH is the customer's VAT number. The plugin's default list also
     * contains _billing_dic (used as VAT by another plugin); our DIČ is not a
     * VAT number, so it is removed to keep non-VAT payers without one.
     */
    public function vat_meta_keys($keys) {
        $keys = array_values(array_diff($keys, array('_billing_dic')));
        array_unshift($keys, '_billing_ic_dph');
        return $keys;
    }

    public function registration_meta_keys($keys) {
        array_unshift($keys, '_billing_ico');
        return $keys;
    }
}

BSR_Company_Checkout::get_instance();
