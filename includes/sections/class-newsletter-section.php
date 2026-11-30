<?php
/**
 * Newsletter Section Component
 */

if (!defined('ABSPATH')) {
    exit;
}

class BSR_Newsletter_Section {
    
    private static $instance = null;
    
    public static function get_instance() {
        if (null === self::$instance) {
            self::$instance = new self();
        }
        return self::$instance;
    }
    
    public function render($atts) {
        $atts = shortcode_atts(array(
            'product_image' => BSR_PLUGIN_URL . 'assets/images/newsletter.png',
            'title' => 'Iratkozzon fel a hírlevélre',
            'description' => 'Adja meg e-mail címét, és legyen az elsők között, akik értesülnek a kedvezményekről és újdonságokról.',
            'show_form' => 'true',
            'source' => get_option('bsr_newsletter_default_source', 'website'),
            'campaign' => get_option('bsr_newsletter_default_campaign', '')
        ), $atts);
        
        ob_start();
        ?>
        <section class="bsr-newsletter">
            <div class="bsr-container">
                <div class="bsr-newsletter-content">
                    <div class="bsr-newsletter-image">
                        <?php if ($atts['product_image']): ?>
                            <img src="<?php echo $atts['product_image']; ?>" 
                                                     alt="Newsletter Image" 
                                                     class="bsr-card-image"
                                                     loading="lazy">
                        <?php else: ?>
                            <div class="bsr-newsletter-placeholder">Newsletter Image</div>
                        <?php endif; ?>
                    </div>
                    
                    <div class="bsr-newsletter-form">
                        <h2><?php echo esc_html($atts['title']); ?></h2>
                        <p><?php echo esc_html($atts['description']); ?></p>
                        
                        <?php if ($atts['show_form'] === 'true'): ?>
                        <form class="bsr-signup-form" data-bsr-newsletter-form data-source="<?php echo esc_attr($atts['source']); ?>" data-campaign="<?php echo esc_attr($atts['campaign']); ?>">
                            <input type="email" placeholder="E-mail cím" class="bsr-email-input" required>
                            <button type="submit" class="bsr-submit-btn">Küldés</button>
                        </form>
                        
                        <div class="bsr-form-messages" style="display: none;">
                            <div class="bsr-success-message" style="display: none;">
                                ✅ Köszönjük! Sikeresen feliratkozott a hírlevélre.
                            </div>
                            <div class="bsr-error-message" style="display: none;">
                                ❌ <span class="bsr-error-text">Hiba a feliratkozáskor.</span>
                            </div>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </section>
        <?php
        return ob_get_clean();
    }
}