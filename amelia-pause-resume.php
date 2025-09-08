<?php
/**
 * Plugin Name: Amelia Pause & Resume Packages
 * Description: Pause a user's Amelia package for 15 days, block bookings while paused, and extend package end date on resume.
 * Version: 1.9
 * Author: Your Name
 */

if (!defined('ABSPATH')) exit;

class Amelia_Pause_Resume {
    private $wpdb;
    private $pkg_table;
    private $users_table;
    private $packages_table;
    private $prefix;

    public function __construct() {
        global $wpdb;
        $this->wpdb = $wpdb;
        $this->prefix = $wpdb->prefix;
        $this->pkg_table = $this->prefix . 'amelia_packages_to_customers';
        $this->users_table = $this->prefix . 'amelia_users';
        $this->packages_table = $this->prefix . 'amelia_packages';

        add_action('wp_enqueue_scripts', [$this, 'enqueue_scripts']);
        add_shortcode('amelia_pause_controls', [$this, 'shortcode_pause_controls']);

        add_action('wp_ajax_amelia_pause_package', [$this, 'ajax_pause_package']);
        add_action('wp_ajax_amelia_resume_package', [$this, 'ajax_resume_package']);

        add_action('wp_ajax_wpamelia_executeBooking', [$this, 'block_if_paused'], 1);
        add_action('wp_ajax_nopriv_wpamelia_executeBooking', [$this, 'block_if_paused'], 1);
        add_action('wp_ajax_amelia_booking', [$this, 'block_if_paused'], 1);
        add_action('wp_ajax_nopriv_amelia_booking', [$this, 'block_if_paused'], 1);
    }

    public function enqueue_scripts() {
        wp_enqueue_script('jquery');
        wp_register_script('amelia-pause-resume-js', '', [], false, true);
        wp_enqueue_script('amelia-pause-resume-js');
    }

    public function shortcode_pause_controls($atts) {
        if (!is_user_logged_in()) return '<p>Please log in to manage your package.</p>';

        $atts = shortcode_atts(['package_id' => 0, 'debug' => false], $atts, 'amelia_pause_controls');
        $package_id = intval($atts['package_id']);
        $debug = filter_var($atts['debug'], FILTER_VALIDATE_BOOLEAN);
        $user_id = get_current_user_id();

        // Get Amelia user ID
        $amelia_user = $this->wpdb->get_row($this->wpdb->prepare("
            SELECT id FROM {$this->users_table} WHERE externalId = %d LIMIT 1
        ", $user_id));

        if (!$amelia_user) {
            if ($debug) return '<p>DEBUG: No Amelia user found for WordPress user ID ' . $user_id . '</p>';
            return '<p>No Amelia account found for your user.</p>';
        }

        $amelia_customer_id = intval($amelia_user->id);

        // Get ALL packages (don't filter by status - show all packages)
        $packages = $this->wpdb->get_results($this->wpdb->prepare("
            SELECT p.*, pkg.name as package_name 
            FROM {$this->pkg_table} p 
            LEFT JOIN {$this->packages_table} pkg ON p.packageId = pkg.id 
            WHERE p.customerId = %d 
            ORDER BY p.status = 'paused' ASC, p.end DESC
        ", $amelia_customer_id));

        if (empty($packages)) {
            if ($debug) return '<p>DEBUG: No packages found for Amelia customer ID ' . $amelia_customer_id . '</p>';
            return '<p>No packages found for your account.</p>';
        }

        // If specific package ID is requested, filter to that package
        if ($package_id > 0) {
            $filtered_packages = array_filter($packages, function($pkg) use ($package_id) {
                return $pkg->packageId == $package_id;
            });
            $packages = $filtered_packages ?: $packages;
        }

        $paused_packages_meta = [];
        $all_meta = get_user_meta($user_id);
        foreach ($all_meta as $key => $values) {
            if (strpos($key, 'amelia_paused_until_') === 0) {
                $pkg_id = str_replace('amelia_paused_until_', '', $key);
                $pause_start_key = 'amelia_pause_start_' . $pkg_id;
                $pause_start_val = get_user_meta($user_id, $pause_start_key, true);
                
                $paused_packages_meta[$pkg_id] = [
                    'paused_until' => $values[0],
                    'pause_start' => $pause_start_val,
                    'name' => $this->get_package_name($pkg_id)
                ];
            }
        }

        wp_localize_script('amelia-pause-resume-js', 'AmeliaPR', [
            'ajaxurl' => admin_url('admin-ajax.php'),
            'pausedPackages' => $paused_packages_meta,
            'userId' => $user_id
        ]);

        ob_start(); ?>
        <style>
        .amelia-pause-card {
            background: linear-gradient(135deg, #AD9F97 0%, #8A7A72 100%);
            border-radius: 12px;
            padding: 25px;
            color: white;
            box-shadow: 0 8px 25px rgba(0,0,0,0.15);
            border: 1px solid rgba(255,255,255,0.1);
            margin: 20px 0;
            position: relative;
            overflow: hidden;
        }
        
        .amelia-pause-card::before {
            content: '';
            position: absolute;
            top: -50%;
            right: -50%;
            width: 200%;
            height: 200%;
            background: radial-gradient(circle, rgba(255,255,255,0.1) 0%, transparent 70%);
            transform: rotate(45deg);
        }
        
        .amelia-pause-card__header {
            margin-bottom: 20px;
            position: relative;
            z-index: 2;
        }
        
        .amelia-pause-card__title {
            font-size: 18px;
            font-weight: 600;
            margin: 0 0 5px 0;
            color: white;
        }
        
        .amelia-pause-card__package {
            font-size: 16px;
            opacity: 0.9;
            margin: 0;
        }
        
        .amelia-pause-card__status {
            background: rgba(255,255,255,0.15);
            padding: 12px 15px;
            border-radius: 8px;
            margin: 15px 0;
            position: relative;
            z-index: 2;
            backdrop-filter: blur(10px);
            border: 1px solid rgba(255,255,255,0.1);
        }
        
        .amelia-pause-card__status strong {
            color: #fff;
            font-weight: 600;
        }
        
        .amelia-pause-card__button {
            background: rgba(255,255,255,0.2);
            color: white;
            border: 2px solid rgba(255,255,255,0.3);
            padding: 12px 20px;
            border-radius: 8px;
            cursor: pointer;
            font-weight: 600;
            transition: all 0.3s ease;
            display: inline-block;
            margin: 10px 0;
            position: relative;
            z-index: 2;
        }
        
        .amelia-pause-card__button:hover {
            background: rgba(255,255,255,0.3);
            transform: translateY(-2px);
            box-shadow: 0 5px 15px rgba(0,0,0,0.2);
        }
        
        .amelia-pause-card__button:active {
            transform: translateY(0);
        }
        
        .amelia-pause-card__button:disabled {
            opacity: 0.5;
            cursor: not-allowed;
        }
        
        .amelia-pause-card__info {
            font-size: 14px;
            opacity: 0.8;
            margin: 10px 0;
            position: relative;
            z-index: 2;
            font-style: italic;
        }
        
        .amelia-pause-card__expired {
            opacity: 0.6;
        }
        
        .amelia-pr-response {
            margin-top: 15px !important;
            padding: 10px 15px;
            border-radius: 6px;
            background: rgba(255,255,255,0.1);
            border: 1px solid rgba(255,255,255,0.1);
            position: relative;
            z-index: 2;
            color: white;
            font-weight: 500;
        }
        
        .amelia-pr-response.success {
            background: rgba(76, 175, 80, 0.3);
            border-color: rgba(76, 175, 80, 0.5);
        }
        
        .amelia-pr-response.error {
            background: rgba(244, 67, 54, 0.3);
            border-color: rgba(244, 67, 54, 0.5);
        }
        
        .amelia-pr-response a {
            color: white;
            text-decoration: underline;
            font-weight: bold;
        }
        
        .amelia-pr-response a:hover {
            text-decoration: none;
        }
        </style>
        
        <div class="amelia-pause-container">
            <?php foreach ($packages as $package): ?>
            <?php
            $package_id = intval($package->packageId);
            $paused_until_meta = 'amelia_paused_until_' . $package_id;
            $paused_until = get_user_meta($user_id, $paused_until_meta, true);
            $pause_start_meta = 'amelia_pause_start_' . $package_id;
            $pause_start = get_user_meta($user_id, $pause_start_meta, true);
            $is_expired = strtotime($package->end) < current_time('timestamp');
            $is_paused_in_db = $package->status === 'paused';
            $is_paused_by_meta = ($paused_until && strtotime($paused_until) > current_time('timestamp'));
            $is_paused = $is_paused_in_db || $is_paused_by_meta;
            ?>
            <div class="amelia-pause-card <?php echo $is_expired ? 'amelia-pause-card__expired' : ''; ?>" data-package-id="<?php echo $package_id; ?>">
                <div class="amelia-pause-card__header">
                    <h3 class="amelia-pause-card__title">Package Management</h3>
                    <p class="amelia-pause-card__package"><?php echo esc_html($package->package_name ?: 'Package #' . $package_id); ?></p>
                    <?php if ($debug): ?>
                    <p><small>Package ID: <?php echo $package_id; ?>, DB Status: <?php echo $package->status; ?>, End: <?php echo $package->end; ?></small></p>
                    <?php endif; ?>
                </div>
                
                <div class="amelia-pause-card__status">
                    <?php if ($is_expired): ?>
                        <p>Status: <strong>Expired</strong></p>
                        <p class="amelia-pause-card__info">This package expired on <?php echo date('F j, Y', strtotime($package->end)); ?></p>
                    
                    <?php elseif ($is_paused): 
                        // Calculate the correct remaining days
                        if ($is_paused_by_meta && $paused_until) {
                            // Use the actual pause end date from user meta
                            $remaining_seconds = strtotime($paused_until) - current_time('timestamp');
                            $days_left = ceil($remaining_seconds / (24 * 60 * 60));
                            $display_until = $paused_until;
                        } else {
                            // Fallback: calculate based on pause start + 15 days
                            $pause_start_time = $pause_start ? strtotime($pause_start) : current_time('timestamp');
                            $paused_until_time = $pause_start_time + (15 * 24 * 60 * 60);
                            $remaining_seconds = $paused_until_time - current_time('timestamp');
                            $days_left = ceil($remaining_seconds / (24 * 60 * 60));
                            $display_until = date('Y-m-d H:i:s', $paused_until_time);
                        }
                        
                        $can_resume = $days_left <= 0;
                        ?>
                        <p>Status: <strong>Paused until <?php echo esc_html(date('F j, Y', strtotime($display_until))); ?></strong></p>
                        <?php if ($can_resume): ?>
                            <button class="amelia-pause-card__button amelia-resume-btn" data-package="<?php echo esc_attr($package_id); ?>">
                                Resume Package
                            </button>
                        <?php else: ?>
                            <p class="amelia-pause-card__info">You can resume in <?php echo $days_left; ?> day<?php echo $days_left != 1 ? 's' : ''; ?></p>
                        <?php endif; ?>
                    
                    <?php else: ?>
                        <p>Status: <strong>Active</strong> (<?php echo $package->status; ?>)</p>
                        <p class="amelia-pause-card__info">Valid until: <?php echo date('F j, Y', strtotime($package->end)); ?></p>
                        <button class="amelia-pause-card__button amelia-pause-btn" data-package="<?php echo esc_attr($package_id); ?>">
                            Pause for 15 Days
                        </button>
                        <p class="amelia-pause-card__info">Pausing will extend your package end date by 15 days</p>
                    <?php endif; ?>
                </div>
                
                <div class="amelia-pr-response" id="response-<?php echo $package_id; ?>"></div>
            </div>
            <?php endforeach; ?>
        </div>

        <script>
        (function($){
            $(document).ready(function(){
                $('.amelia-pause-container').on('click', '.amelia-pause-btn', function(e){
                    e.preventDefault();
                    var packageId = $(this).data('package');
                    var $wrap = $(this).closest('.amelia-pause-card');
                    $('#response-' + packageId).text('Pausing...').removeClass('success error');
                    $.post(AmeliaPR.ajaxurl, { action: 'amelia_pause_package', package_id: packageId }, function(resp){
                        if (resp.success) {
                            $('#response-' + packageId).text(resp.data.message).addClass('success');
                            setTimeout(function(){ location.reload(); }, 1500);
                        } else {
                            if (resp.data && resp.data.message && resp.data.message.indexOf('Hold My Plan') !== -1) {
                                $('#response-' + packageId).html(resp.data.message).addClass('error');
                            } else {
                                $('#response-' + packageId).text(resp.data ? resp.data.message : 'Error').addClass('error');
                            }
                        }
                    }).fail(function() {
                        $('#response-' + packageId).text('Network error. Please try again.').addClass('error');
                    });
                });

                $('.amelia-pause-container').on('click', '.amelia-resume-btn', function(e){
                    e.preventDefault();
                    var packageId = $(this).data('package');
                    var $wrap = $(this).closest('.amelia-pause-card');

                    $('#response-' + packageId).text('Resuming...').removeClass('success error');
                    $.post(AmeliaPR.ajaxurl, { action: 'amelia_resume_package', package_id: packageId }, function(resp){
                        if (resp.success) {
                            $('#response-' + packageId).text(resp.data.message).addClass('success');
                            setTimeout(function(){ location.reload(); }, 1500);
                        } else {
                            $('#response-' + packageId).text(resp.data ? resp.data.message : 'Error').addClass('error');
                        }
                    }).fail(function() {
                        $('#response-' + packageId).text('Network error. Please try again.').addClass('error');
                    });
                });
            });
        })(jQuery);
        </script>
        <?php
        return ob_get_clean();
    }

    public function ajax_pause_package() {
        if (!is_user_logged_in()) wp_send_json_error(['message' => 'Not logged in.'], 403);

        $user_id = get_current_user_id();
        $package_id = isset($_POST['package_id']) ? intval($_POST['package_id']) : 0;
        if ($package_id <= 0) wp_send_json_error(['message' => 'Invalid package.'], 400);

        // Check if this is user's second pause attempt or beyond
        $pause_count_meta = 'amelia_pause_count_' . $package_id;
        $pause_count = get_user_meta($user_id, $pause_count_meta, true);
        $pause_count = $pause_count ? intval($pause_count) : 0;

        // If this is the second pause attempt or beyond, check for Hold My Plan purchase
        if ($pause_count >= 1) {
            $current_user = wp_get_current_user();
            $user_email = $current_user->user_email;
            $product_id = 10591;

            // Check if WooCommerce function exists
            if (!function_exists('wc_customer_bought_product')) {
                wp_send_json_error(['message' => 'WooCommerce not available.'], 500);
            }

            // Check if user has purchased the Hold My Plan product
            if (!wc_customer_bought_product($user_email, $user_id, $product_id)) {
                $message = 'To pause again, please purchase <a href="https://cchamppionsss.online/product/hold-my-plan/" target="_blank">Hold My Plan</a> first.';
                wp_send_json_error(['message' => $message], 403);
            }
        }

        // Get Amelia user ID
        $amelia_user = $this->wpdb->get_row($this->wpdb->prepare("
            SELECT id FROM {$this->users_table} WHERE externalId = %d LIMIT 1
        ", $user_id));

        if (!$amelia_user) wp_send_json_error(['message' => 'Amelia user not found.'], 404);

        $amelia_customer_id = intval($amelia_user->id);
        $row = $this->wpdb->get_row($this->wpdb->prepare("
            SELECT * FROM {$this->pkg_table} WHERE customerId = %d AND packageId = %d
        ", $amelia_customer_id, $package_id));
        
        if (!$row) wp_send_json_error(['message' => 'Package not found.'], 404);

        $paused_until = date('Y-m-d H:i:s', strtotime('+15 days', current_time('timestamp')));
        $pause_start = date('Y-m-d H:i:s', current_time('timestamp'));
        
        $meta_key = 'amelia_paused_until_' . $package_id;
        $pause_start_key = 'amelia_pause_start_' . $package_id;
        
        update_user_meta($user_id, $meta_key, $paused_until);
        update_user_meta($user_id, $pause_start_key, $pause_start);
        
        // Increment pause count
        update_user_meta($user_id, $pause_count_meta, $pause_count + 1);

        $this->wpdb->update(
            $this->pkg_table,
            ['status' => 'paused'],
            ['customerId' => $amelia_customer_id, 'packageId' => $package_id],
            ['%s'],
            ['%d','%d']
        );

        wp_send_json_success(['message' => 'Package paused until ' . $paused_until]);
    }

    public function ajax_resume_package() {
        if (!is_user_logged_in()) wp_send_json_error(['message' => 'Not logged in.'], 403);

        $user_id = get_current_user_id();
        $package_id = isset($_POST['package_id']) ? intval($_POST['package_id']) : 0;
        if ($package_id <= 0) wp_send_json_error(['message' => 'Invalid package.'], 400);

        // Get Amelia user ID
        $amelia_user = $this->wpdb->get_row($this->wpdb->prepare("
            SELECT id FROM {$this->users_table} WHERE externalId = %d LIMIT 1
        ", $user_id));

        if (!$amelia_user) wp_send_json_error(['message' => 'Amelia user not found.'], 404);

        $amelia_customer_id = intval($amelia_user->id);
        $row = $this->wpdb->get_row($this->wpdb->prepare("
            SELECT * FROM {$this->pkg_table} WHERE customerId = %d AND packageId = %d
        ", $amelia_customer_id, $package_id));
        
        if (!$row) wp_send_json_error(['message' => 'Package not found.'], 404);

        $pause_start_meta = 'amelia_pause_start_' . $package_id;
        $pause_start = get_user_meta($user_id, $pause_start_meta, true);
        
        if ($pause_start && (time() - strtotime($pause_start)) < (15 * 24 * 60 * 60)) {
            wp_send_json_error(['message' => 'You cannot resume your package before 15 days have passed.'], 403);
        }

        $meta_key = 'amelia_paused_until_' . $package_id;
        delete_user_meta($user_id, $meta_key);
        delete_user_meta($user_id, $pause_start_meta);

        $this->wpdb->update(
            $this->pkg_table,
            ['status' => 'approved', 'end' => date('Y-m-d H:i:s', strtotime($row->end . ' +15 days'))],
            ['customerId' => $amelia_customer_id, 'packageId' => $package_id],
            ['%s', '%s'],
            ['%d','%d']
        );

        wp_send_json_success(['message' => 'Package resumed and extended by 15 days.']);
    }

    public function block_if_paused() {
        if (!is_user_logged_in()) return;
        $user_id = get_current_user_id();
        $all_meta = get_user_meta($user_id);
        $now_ts = time();

        foreach ($all_meta as $key => $values) {
            if (strpos($key, 'amelia_paused_until_') === 0) {
                $val = maybe_unserialize($values[0]);
                if ($val && strtotime($val) > $now_ts) {
                    wp_send_json_error(['message' => 'Your package is paused until ' . $val . '. You cannot book during the pause.'], 403);
                } elseif ($val && strtotime($val) <= $now_ts) {
                    $pkg_id = str_replace('amelia_paused_until_', '', $key);
                    $pause_start_key = 'amelia_pause_start_' . $pkg_id;
                    delete_user_meta($user_id, $key);
                    delete_user_meta($user_id, $pause_start_key);
                }
            }
        }
    }

    private function get_package_name($package_id) {
        $row = $this->wpdb->get_row($this->wpdb->prepare("
            SELECT name FROM {$this->packages_table} WHERE id = %d LIMIT 1
        ", $package_id));

        return $row ? $row->name : 'Package #' . $package_id;
    }
}

new Amelia_Pause_Resume();