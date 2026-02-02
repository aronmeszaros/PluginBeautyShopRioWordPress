<?php
/**
 * Newsletter Form Component - Standalone form shortcode
 */

if (!defined('ABSPATH')) {
    exit;
}

class BSR_Newsletter_Form {
    
    private static $instance = null;
    
    public static function get_instance() {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }
    
    public function render($atts) {
        $atts = shortcode_atts(array(
            'placeholder' => __('Váš email', 'beauty-shop-rio'),
            'button_text' => __('Poslať', 'beauty-shop-rio'),
            'show_messages' => 'true'
        ), $atts);
        
        ob_start();
        ?>
        <form class="bsr-signup-form" data-bsr-newsletter-form>
            <input type="email" placeholder="<?php echo esc_attr($atts['placeholder']); ?>" class="bsr-email-input" required>
            <button type="submit" class="bsr-submit-btn"><?php echo esc_html($atts['button_text']); ?></button>
        </form>
        
        <?php if ($atts['show_messages'] === 'true'): ?>
        <div class="bsr-form-messages" style="display: none;">
            <div class="bsr-success-message" style="display: none;">
                <?php _e('✅ Ďakujeme! Úspešne ste sa prihlásili na odber noviniek.', 'beauty-shop-rio'); ?>
            </div>
            <div class="bsr-error-message" style="display: none;">
                <?php _e('❌ <span class="bsr-error-text">Chyba pri prihlasovaní.</span>', 'beauty-shop-rio'); ?>
            </div>
        </div>
        <?php endif; ?>
        <?php
        return ob_get_clean();
    }
}

