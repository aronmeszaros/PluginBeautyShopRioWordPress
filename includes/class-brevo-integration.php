<?php
/**
 * Brevo integration for the homepage newsletter form.
 *
 * Sends Brevo's double opt-in email when someone signs up through the
 * [bsr_newsletter] form. After the contact confirms, Brevo adds them to
 * the configured list, which starts the welcome automation in Brevo.
 *
 * Settings: Beauty Shop Rio -> Brevo. The API key is stored in wp_options
 * and never printed back into the page.
 */

if (!defined('ABSPATH')) {
    exit;
}

class BSR_Brevo_Integration {

    const OPTION = 'bsr_brevo';
    const API = 'https://api.brevo.com/v3/';

    private static $instance = null;

    public static function get_instance() {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        add_action('bsr_newsletter_signup', array($this, 'on_signup'), 10, 2);
        add_action('bsr_newsletter_resubscribe', array($this, 'on_signup'), 10, 1);
        add_filter('bsr_skip_welcome_email', array($this, 'skip_welcome_email'), 10, 2);
        add_filter('bsr_newsletter_success_message', array($this, 'success_message'), 10, 2);

        if (is_admin()) {
            add_action('admin_menu', array($this, 'add_menu'), 20);
            add_action('admin_post_bsr_brevo_save', array($this, 'handle_save'));
        }
    }

    public static function is_hungarian() {
        return 0 === strpos(get_locale(), 'hu');
    }

    public static function settings() {
        $defaults = array(
            'enabled'         => false,
            'api_key'         => '',
            'list_id'         => 0,
            'doi_template_id' => 0,
            'redirect_url'    => home_url('/'),
            'success_message' => self::is_hungarian()
                ? 'Köszönjük! Küldtünk egy megerősítő e-mailt. Kérjük, kattintson a benne lévő gombra a feliratkozás befejezéséhez.'
                : 'Ďakujeme! Poslali sme vám potvrdzovací e-mail. Prihlásenie dokončíte kliknutím na tlačidlo v ňom.',
        );
        return wp_parse_args((array) get_option(self::OPTION, array()), $defaults);
    }

    public function is_active() {
        $s = self::settings();
        return $s['enabled'] && '' !== $s['api_key'] && $s['list_id'] > 0 && $s['doi_template_id'] > 0;
    }

    /** Brevo sends its own emails, so the plugin's wp_mail welcome is skipped. */
    public function skip_welcome_email($skip, $email) {
        return $this->is_active() ? true : $skip;
    }

    public function success_message($message, $email) {
        if (!$this->is_active()) {
            return $message;
        }
        $s = self::settings();
        return $s['success_message'];
    }

    public function on_signup($email, $source = 'website') {
        if (!$this->is_active()) {
            return;
        }
        $result = $this->send_double_optin($email);
        if (is_wp_error($result)) {
            error_log('BSR Brevo double opt-in error: ' . $result->get_error_message());
        }
    }

    public function send_double_optin($email) {
        $s = self::settings();
        $body = array(
            'email'          => $email,
            'includeListIds' => array((int) $s['list_id']),
            'templateId'     => (int) $s['doi_template_id'],
            'redirectionUrl' => $s['redirect_url'],
            'attributes'     => array('SIGNUP_SOURCE' => 'newsletter_form'),
        );
        return $this->request('POST', 'contacts/doubleOptinConfirmation', $body);
    }

    private function request($method, $path, $body = null, $api_key = null) {
        $s = self::settings();
        $args = array(
            'method'  => $method,
            'timeout' => 10,
            'headers' => array(
                'api-key'      => $api_key ? $api_key : $s['api_key'],
                'accept'       => 'application/json',
                'content-type' => 'application/json',
            ),
        );
        if (null !== $body) {
            $args['body'] = wp_json_encode($body);
        }
        $response = wp_remote_request(self::API . $path, $args);
        if (is_wp_error($response)) {
            return $response;
        }
        $code = (int) wp_remote_retrieve_response_code($response);
        $data = json_decode(wp_remote_retrieve_body($response), true);
        if ($code < 200 || $code >= 300) {
            $msg = is_array($data) && isset($data['message']) ? $data['message'] : 'no details';
            return new WP_Error('brevo_http_' . $code, 'Brevo HTTP ' . $code . ': ' . $msg);
        }
        return is_array($data) ? $data : true;
    }

    public function add_menu() {
        add_submenu_page(
            'beauty-shop-rio',
            'Brevo',
            'Brevo',
            'manage_options',
            'bsr-brevo',
            array($this, 'settings_page')
        );
    }

    public function handle_save() {
        if (!current_user_can('manage_options')) {
            wp_die('Forbidden');
        }
        check_admin_referer('bsr_brevo_save');

        $s = self::settings();
        $s['enabled']         = !empty($_POST['enabled']);
        $s['list_id']         = absint($_POST['list_id'] ?? 0);
        $s['doi_template_id'] = absint($_POST['doi_template_id'] ?? 0);
        $s['redirect_url']    = esc_url_raw(wp_unslash($_POST['redirect_url'] ?? home_url('/')));
        $s['success_message'] = sanitize_text_field(wp_unslash($_POST['success_message'] ?? ''));

        $new_key = trim(sanitize_text_field(wp_unslash($_POST['api_key'] ?? '')));
        if (!empty($_POST['clear_key'])) {
            $s['api_key'] = '';
        } elseif ('' !== $new_key) {
            $s['api_key'] = $new_key;
        }

        update_option(self::OPTION, $s, false);

        $status = 'saved';
        if ('' !== $s['api_key']) {
            $check = $this->request('GET', 'account');
            $status = is_wp_error($check) ? 'key_error' : 'key_ok';
            if (!is_wp_error($check) && isset($check['companyName'])) {
                set_transient('bsr_brevo_account', $check['companyName'] . ' (' . ($check['email'] ?? '') . ')', 300);
            } elseif (is_wp_error($check)) {
                set_transient('bsr_brevo_error', $check->get_error_message(), 300);
            }
        }
        wp_safe_redirect(add_query_arg(array('page' => 'bsr-brevo', 'status' => $status), admin_url('admin.php')));
        exit;
    }

    public function settings_page() {
        if (!current_user_can('manage_options')) {
            return;
        }
        $s = self::settings();
        $status = sanitize_key($_GET['status'] ?? '');
        ?>
        <div class="wrap">
            <h1>Brevo</h1>
            <p>Homepage newsletter form: sign-ups receive Brevo's double opt-in email. After they confirm, Brevo adds them to the list below, which starts the welcome automation.</p>

            <?php if ('key_ok' === $status) : ?>
                <div class="notice notice-success"><p>Saved. Connected to Brevo account: <strong><?php echo esc_html(get_transient('bsr_brevo_account')); ?></strong></p></div>
            <?php elseif ('key_error' === $status) : ?>
                <div class="notice notice-error"><p>Saved, but Brevo rejected the API key: <?php echo esc_html(get_transient('bsr_brevo_error')); ?></p></div>
            <?php elseif ('saved' === $status) : ?>
                <div class="notice notice-success"><p>Saved.</p></div>
            <?php endif; ?>

            <p><strong>Status:</strong>
                <?php echo $this->is_active() ? '<span style="color:#008a20">Active</span>' : '<span style="color:#b32d2e">Not active</span> (needs: enabled, API key, list ID, template ID)'; ?>
            </p>

            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="bsr_brevo_save">
                <?php wp_nonce_field('bsr_brevo_save'); ?>
                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row">Enabled</th>
                        <td><label><input type="checkbox" name="enabled" value="1" <?php checked($s['enabled']); ?>> Send homepage sign-ups to Brevo</label></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="bsr-brevo-key">API key</label></th>
                        <td>
                            <input type="password" id="bsr-brevo-key" name="api_key" value="" class="regular-text" autocomplete="new-password"
                                   placeholder="<?php echo '' !== $s['api_key'] ? esc_attr('Saved (ends in ' . substr($s['api_key'], -4) . '). Leave empty to keep it.') : 'xkeysib-...'; ?>">
                            <?php if ('' !== $s['api_key']) : ?>
                                <label style="margin-left:8px"><input type="checkbox" name="clear_key" value="1"> Remove saved key</label>
                            <?php endif; ?>
                            <p class="description">Brevo: Settings, SMTP &amp; API, API keys, Generate a new API key. Paste it here only.</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="bsr-brevo-list">List ID</label></th>
                        <td><input type="number" min="0" id="bsr-brevo-list" name="list_id" value="<?php echo esc_attr($s['list_id']); ?>" class="small-text"></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="bsr-brevo-tpl">Double opt-in template ID</label></th>
                        <td><input type="number" min="0" id="bsr-brevo-tpl" name="doi_template_id" value="<?php echo esc_attr($s['doi_template_id']); ?>" class="small-text"></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="bsr-brevo-redirect">After confirming, go to</label></th>
                        <td><input type="url" id="bsr-brevo-redirect" name="redirect_url" value="<?php echo esc_attr($s['redirect_url']); ?>" class="regular-text"></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="bsr-brevo-msg">Message after sign-up</label></th>
                        <td><input type="text" id="bsr-brevo-msg" name="success_message" value="<?php echo esc_attr($s['success_message']); ?>" class="large-text"></td>
                    </tr>
                </table>
                <?php submit_button('Save'); ?>
            </form>
        </div>
        <?php
    }
}

BSR_Brevo_Integration::get_instance();
