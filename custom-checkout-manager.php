<?php
/**
 * Plugin Name: Custom WooCommerce Checkout Manager
 * Description: WoodMart-style checkout field management. Configure billing and shipping fields and add your own checkout fields.
 * Version: 1.2.0
 * Author: Custom Development
 * Text Domain: custom-checkout-manager
 */

if (!defined('ABSPATH')) exit;

class Custom_Checkout_Manager {

    const OPTION_FIELDS = 'ccm_checkout_fields';
    const OPTION_CUSTOM = 'ccm_custom_checkout_fields';

    private $allowed_types = array('text', 'email', 'tel', 'number', 'textarea', 'select', 'checkbox');

    /**
     * WooCommerce core fields per section: suffix => array( default label, required by default ).
     */
    private $core = array(
        'billing' => array(
            'first_name' => array('First name', 1),
            'last_name'  => array('Last name', 1),
            'company'    => array('Company name', 0),
            'country'    => array('Country / Region', 1),
            'address_1'  => array('Street address', 1),
            'address_2'  => array('Apartment, suite, unit, etc.', 0),
            'city'       => array('Town / City', 1),
            'state'      => array('State / County', 1),
            'postcode'   => array('Postcode / ZIP', 1),
            'phone'      => array('Phone', 1),
            'email'      => array('Email address', 1),
        ),
        'shipping' => array(
            'first_name' => array('First name', 1),
            'last_name'  => array('Last name', 1),
            'company'    => array('Company name', 0),
            'country'    => array('Country / Region', 1),
            'address_1'  => array('Street address', 1),
            'address_2'  => array('Apartment, suite, unit, etc.', 0),
            'city'       => array('Town / City', 1),
            'state'      => array('State / County', 1),
            'postcode'   => array('Postcode / ZIP', 1),
        ),
    );

    /**
     * Fields managed by versions before 1.2.0. They keep their old defaults (enabled),
     * every other field defaults to OFF so updating the plugin does not change the checkout.
     */
    private $legacy = array(
        'billing_first_name' => array('First Name', 'first', 10),
        'billing_last_name'  => array('Last Name', 'last', 20),
        'billing_email'      => array('Email Address', 'first', 30),
        'billing_phone'      => array('Phone Number', 'last', 40),
        'billing_address_1'  => array('Present Address', 'wide', 50),
    );

    private $locale_overrides = null;

    public function __construct() {
        add_action('admin_menu', array($this, 'admin_menu'));
        add_action('admin_enqueue_scripts', array($this, 'admin_assets'));
        add_action('admin_init', array($this, 'save_settings'));
        add_filter('woocommerce_checkout_fields', array($this, 'customize_checkout'), 999);

        // Keep WooCommerce's country JS from overriding the labels / required flags / order set here.
        add_filter('woocommerce_get_country_locale', array($this, 'filter_country_locale'), 999);
        add_filter('woocommerce_get_country_locale_default', array($this, 'filter_locale_fields'), 999);

        // Save custom field values on the order and show them in the admin order screen.
        add_action('woocommerce_checkout_create_order', array($this, 'save_custom_order_meta'), 10, 2);
        add_action('woocommerce_admin_order_data_after_billing_address', array($this, 'admin_order_billing'));
        add_action('woocommerce_admin_order_data_after_shipping_address', array($this, 'admin_order_shipping'));
    }

    /* ------------------------------------------------------------------ */
    /* Admin                                                               */
    /* ------------------------------------------------------------------ */

    public function admin_menu() {
        add_submenu_page(
            'woocommerce', 'Checkout Field Manager', 'Checkout Field Manager',
            'manage_woocommerce', 'custom-checkout-manager', array($this, 'settings_page')
        );
    }

    public function admin_assets($hook) {
        if (false === strpos($hook, 'custom-checkout-manager')) return;
        wp_enqueue_script('jquery');
        wp_enqueue_script('jquery-ui-sortable');
    }

    /* ------------------------------------------------------------------ */
    /* Settings storage                                                    */
    /* ------------------------------------------------------------------ */

    private function default_settings($section) {
        $defaults = array();
        $priority = ('billing' === $section) ? 60 : 10;

        foreach ($this->core[$section] as $suffix => $def) {
            $key = $section . '_' . $suffix;

            if (isset($this->legacy[$key])) {
                list($label, $width, $prio) = $this->legacy[$key];
                $defaults[$key] = array(
                    'enabled'     => 1,
                    'label'       => $label,
                    'placeholder' => 'Enter ' . strtolower($label),
                    'required'    => 1,
                    'width'       => $width,
                    'priority'    => $prio,
                );
                continue;
            }

            $defaults[$key] = array(
                'enabled'     => 0,
                'label'       => '',
                'placeholder' => '',
                'required'    => $def[1],
                'width'       => ('first_name' === $suffix) ? 'first' : (('last_name' === $suffix) ? 'last' : 'wide'),
                'priority'    => $priority,
            );
            $priority += 10;
        }
        return $defaults;
    }

    /**
     * Settings for one section, sorted by priority.
     */
    private function get_section_settings($section) {
        $saved = get_option(self::OPTION_FIELDS, array());
        if (!is_array($saved)) $saved = array();

        $settings = array();
        $order = array();
        $i = 0;
        foreach ($this->default_settings($section) as $key => $default) {
            $settings[$key] = (isset($saved[$key]) && is_array($saved[$key])) ? wp_parse_args($saved[$key], $default) : $default;
            $order[$key] = array(absint($settings[$key]['priority']), $i++);
        }

        uksort($settings, function ($a, $b) use ($order) {
            if ($order[$a][0] === $order[$b][0]) return $order[$a][1] - $order[$b][1];
            return $order[$a][0] - $order[$b][0];
        });

        return $settings;
    }

    private function get_custom_fields($section = null) {
        $fields = get_option(self::OPTION_CUSTOM, array());
        if (!is_array($fields)) return array();

        $out = array();
        foreach ($fields as $f) {
            if (!is_array($f)) continue;
            if (empty($f['section']) || !isset($this->core[$f['section']])) $f['section'] = 'billing';
            if (null === $section || $section === $f['section']) $out[] = $f;
        }
        return $out;
    }

    public function save_settings() {
        if (
            (!isset($_POST['ccm_save']) && !isset($_POST['ccm_reset'])) ||
            !isset($_GET['page']) ||
            'custom-checkout-manager' !== sanitize_key(wp_unslash($_GET['page']))
        ) return;

        if (!current_user_can('manage_woocommerce')) return;
        check_admin_referer('ccm_save_settings');

        // Reset one tab back to defaults.
        if (isset($_POST['ccm_reset'])) {
            $section = sanitize_key(wp_unslash($_POST['ccm_reset']));
            if (!isset($this->core[$section])) return;

            $saved = get_option(self::OPTION_FIELDS, array());
            if (!is_array($saved)) $saved = array();
            foreach (array_keys($this->core[$section]) as $suffix) {
                unset($saved[$section . '_' . $suffix]);
            }
            update_option(self::OPTION_FIELDS, $saved);
            add_settings_error('ccm_messages', 'ccm_reset', ucfirst($section) . ' fields were reset to defaults.', 'success');
            return;
        }

        $posted = isset($_POST['fields']) && is_array($_POST['fields']) ? wp_unslash($_POST['fields']) : array();
        $settings = array();
        foreach ($this->core as $section => $fields) {
            foreach (array_keys($fields) as $suffix) {
                $key = $section . '_' . $suffix;
                $data = isset($posted[$key]) && is_array($posted[$key]) ? $posted[$key] : array();
                $settings[$key] = $this->sanitize_field_config($data);
            }
        }
        update_option(self::OPTION_FIELDS, $settings);

        $custom_posted = isset($_POST['custom_fields']) && is_array($_POST['custom_fields']) ? wp_unslash($_POST['custom_fields']) : array();
        $custom = array();
        foreach ($custom_posted as $row) {
            if (!is_array($row)) continue;
            $label = isset($row['label']) ? sanitize_text_field($row['label']) : '';
            if ('' === $label) continue;

            $section = isset($row['section']) ? sanitize_key($row['section']) : 'billing';
            if (!isset($this->core[$section])) $section = 'billing';

            $type = isset($row['type']) ? sanitize_key($row['type']) : 'text';
            if (!in_array($type, $this->allowed_types, true)) $type = 'text';

            $key = isset($row['key']) ? sanitize_key($row['key']) : '';
            if ('' === $key) $key = sanitize_title($label);
            $base = preg_replace('/^ccm_(shipping_)?/', '', $key);
            $key = ('shipping' === $section) ? 'ccm_shipping_' . $base : 'ccm_' . $base;
            $key = substr($key, 0, 45);

            $config = $this->sanitize_field_config($row);
            $config['label'] = $label;
            $config['key'] = $key;
            $config['type'] = $type;
            $config['section'] = $section;
            $config['options'] = isset($row['options']) ? sanitize_textarea_field($row['options']) : '';
            $custom[] = $config;
        }
        update_option(self::OPTION_CUSTOM, $custom);

        add_settings_error('ccm_messages', 'ccm_saved', 'Checkout settings saved successfully!', 'success');
    }

    private function sanitize_field_config($data) {
        $width = isset($data['width']) ? sanitize_key($data['width']) : 'wide';
        if (!in_array($width, array('first', 'last', 'wide'), true)) $width = 'wide';

        return array(
            'enabled'     => isset($data['enabled']) ? 1 : 0,
            'label'       => isset($data['label']) ? sanitize_text_field($data['label']) : '',
            'placeholder' => isset($data['placeholder']) ? sanitize_text_field($data['placeholder']) : '',
            'required'    => isset($data['required']) ? 1 : 0,
            'width'       => $width,
            'priority'    => isset($data['priority']) ? absint($data['priority']) : 10,
        );
    }

    /* ------------------------------------------------------------------ */
    /* Settings page                                                       */
    /* ------------------------------------------------------------------ */

    public function settings_page() {
        if (!current_user_can('manage_woocommerce')) return;
        $custom_count = count($this->get_custom_fields());
        settings_errors('ccm_messages');
        ?>
        <div class="wrap ccm-wrap">
            <h1>Checkout Field Manager</h1>
            <p>Turn fields on or off, change labels, positions and order (drag the <span class="dashicons dashicons-menu"></span> handle). These settings work with the classic WooCommerce checkout.</p>

            <h2 class="nav-tab-wrapper ccm-tabs">
                <a href="#billing" class="nav-tab ccm-tab nav-tab-active" data-tab="billing">Billing details</a>
                <a href="#shipping" class="nav-tab ccm-tab" data-tab="shipping">Shipping details</a>
            </h2>

            <form method="post" id="ccm-form">
                <?php wp_nonce_field('ccm_save_settings'); ?>

                <?php foreach (array_keys($this->core) as $section) : ?>
                    <div class="ccm-panel" data-panel="<?php echo esc_attr($section); ?>">
                        <?php if ('shipping' === $section) : ?>
                            <p class="description">Shipping fields appear when the customer ticks <em>"Ship to a different address?"</em> and the cart needs shipping. Make sure <strong>WooCommerce &rarr; Settings &rarr; Shipping &rarr; Shipping destination</strong> is not set to <em>"Force shipping to the customer billing address"</em>.</p>
                        <?php endif; ?>

                        <?php $this->render_core_table($section); ?>

                        <p>
                            <button type="submit" name="ccm_reset" value="<?php echo esc_attr($section); ?>" class="button ccm-reset-btn" formnovalidate
                                onclick="return confirm('Reset all <?php echo esc_js($section); ?> fields to defaults?');">Reset all</button>
                        </p>

                        <h2>Custom <?php echo esc_html($section); ?> fields</h2>
                        <p>Add extra fields to this section. For Dropdown fields, enter one option per line.</p>
                        <table class="widefat striped ccm-custom-table">
                            <thead><tr><th>Status</th><th>Field label</th><th>Type</th><th>Placeholder</th><th>Options (Dropdown)</th><th>Required</th><th>Position</th><th>Order</th><th>Remove</th></tr></thead>
                            <tbody class="ccm-custom-rows">
                            <?php
                            foreach ($this->get_custom_fields() as $i => $f) {
                                if ($f['section'] === $section) $this->render_custom_row($i, $f);
                            }
                            ?>
                            </tbody>
                        </table>
                        <p><button type="button" class="button ccm-add-field" data-section="<?php echo esc_attr($section); ?>">+ Add New Field</button></p>
                    </div>
                <?php endforeach; ?>

                <p><button type="submit" name="ccm_save" value="1" class="button button-primary button-large">Save Checkout Settings</button></p>
            </form>
        </div>

        <script type="text/html" id="tmpl-ccm-custom-row">
            <?php
            $this->render_custom_row('__INDEX__', array(
                'enabled' => 1, 'label' => '', 'type' => 'text', 'placeholder' => '', 'section' => '__SECTION__',
                'options' => '', 'required' => 0, 'width' => 'wide', 'priority' => 200,
            ));
            ?>
        </script>

        <style>
            .ccm-wrap .ccm-panel { display: none; margin-top: 16px; }
            .ccm-wrap .ccm-panel.is-active { display: block; }
            .ccm-table th, .ccm-table td { vertical-align: middle; padding: 12px 10px; }
            .ccm-table .ccm-handle { cursor: move; color: #50575e; width: 30px; text-align: center; }
            .ccm-table .ccm-name { color: #50575e; }
            .ccm-table input[type=text] { width: 100%; max-width: 240px; }
            .ccm-table .ccm-priority, .ccm-custom-table .ccm-priority { width: 70px; }
            .ccm-table tr.ui-sortable-helper { background: #fff; box-shadow: 0 2px 8px rgba(0,0,0,.15); display: table; }
            .ccm-table tr.ccm-placeholder td { background: #f0f6fc; height: 56px; }
            .ccm-toggle { position: relative; display: inline-block; width: 64px; height: 30px; }
            .ccm-toggle input { position: absolute; opacity: 0; width: 0; height: 0; }
            .ccm-slider { position: absolute; inset: 0; background: #fff; border: 1px solid #e2e4e7; border-radius: 30px; cursor: pointer; transition: .2s; }
            .ccm-slider:before { content: ""; position: absolute; width: 22px; height: 22px; left: 3px; top: 3px; background: #dcdcde; border-radius: 50%; transition: .2s; }
            .ccm-slider:after { content: attr(data-off); position: absolute; right: 10px; top: 7px; font-size: 10px; font-weight: 600; color: #50575e; }
            .ccm-toggle input:checked + .ccm-slider { background: #3858e9; border-color: #3858e9; }
            .ccm-toggle input:checked + .ccm-slider:before { transform: translateX(34px); background: #fff; }
            .ccm-toggle input:checked + .ccm-slider:after { content: attr(data-on); left: 10px; right: auto; color: #fff; }
            .ccm-toggle input:focus-visible + .ccm-slider { box-shadow: 0 0 0 2px #fff, 0 0 0 4px #2271b1; }
            .ccm-reset-btn { color: #d63638 !important; border-color: #d63638 !important; }
        </style>

        <script>
        jQuery(function($) {
            var index = <?php echo (int) $custom_count; ?>;
            var base = window.location.pathname + window.location.search;

            function activate(tab) {
                if (tab !== 'shipping') tab = 'billing';
                $('.ccm-tab').removeClass('nav-tab-active').filter('[data-tab="' + tab + '"]').addClass('nav-tab-active');
                $('.ccm-panel').removeClass('is-active').filter('[data-panel="' + tab + '"]').addClass('is-active');
                $('#ccm-form').attr('action', base + '#' + tab); // stay on this tab after saving
            }

            $('.ccm-tab').on('click', function(e) {
                e.preventDefault();
                var tab = $(this).data('tab');
                if (history.replaceState) history.replaceState(null, '', '#' + tab);
                activate(tab);
            });
            activate(window.location.hash.replace('#', ''));

            $('.ccm-sortable').sortable({
                handle: '.ccm-handle',
                axis: 'y',
                placeholder: 'ccm-placeholder',
                helper: function(e, tr) {
                    var $orig = tr.children(), $helper = tr.clone();
                    $helper.children().each(function(i) { $(this).width($orig.eq(i).outerWidth()); });
                    return $helper;
                },
                update: function() {
                    $(this).find('tr').each(function(i) {
                        $(this).find('.ccm-priority').val((i + 1) * 10);
                    });
                }
            });

            $('.ccm-add-field').on('click', function() {
                var section = $(this).data('section');
                var html = $('#tmpl-ccm-custom-row').html()
                    .replace(/__INDEX__/g, index++)
                    .replace(/__SECTION__/g, section);
                $(this).closest('.ccm-panel').find('.ccm-custom-rows').append(html);
            });

            $('#ccm-form').on('click', '.ccm-remove-row', function() {
                $(this).closest('tr').remove();
            });
        });
        </script>
        <?php
    }

    private function render_core_table($section) {
        ?>
        <table class="widefat ccm-table">
            <thead><tr><th></th><th>Name</th><th>Label</th><th>Placeholder</th><th>Position</th><th>Required</th><th>Status</th><th>Order</th></tr></thead>
            <tbody class="ccm-sortable">
            <?php foreach ($this->get_section_settings($section) as $key => $f) :
                $suffix = substr($key, strlen($section) + 1);
                $wc_label = $this->core[$section][$suffix][0];
                $name = 'fields[' . $key . ']';
                ?>
                <tr>
                    <td class="ccm-handle"><span class="dashicons dashicons-menu"></span></td>
                    <td class="ccm-name"><?php echo esc_html($key); ?></td>
                    <td><input type="text" name="<?php echo esc_attr($name); ?>[label]" value="<?php echo esc_attr($f['label']); ?>" placeholder="<?php echo esc_attr($wc_label); ?>"></td>
                    <td><input type="text" name="<?php echo esc_attr($name); ?>[placeholder]" value="<?php echo esc_attr($f['placeholder']); ?>" placeholder="Default"></td>
                    <td><?php $this->width_select($name . '[width]', $f['width']); ?></td>
                    <td><?php $this->toggle($name . '[required]', $f['required'], 'YES', 'NO'); ?></td>
                    <td><?php $this->toggle($name . '[enabled]', $f['enabled'], 'ON', 'OFF'); ?></td>
                    <td><input type="number" min="1" class="ccm-priority" name="<?php echo esc_attr($name); ?>[priority]" value="<?php echo esc_attr($f['priority']); ?>"></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <p class="description">Leave Label or Placeholder empty to use the WooCommerce default text.</p>
        <?php
    }

    private function toggle($name, $checked, $on, $off) {
        ?>
        <label class="ccm-toggle">
            <input type="checkbox" name="<?php echo esc_attr($name); ?>" value="1" <?php checked($checked, 1); ?>>
            <span class="ccm-slider" data-on="<?php echo esc_attr($on); ?>" data-off="<?php echo esc_attr($off); ?>"></span>
        </label>
        <?php
    }

    private function width_select($name, $selected) {
        ?>
        <select name="<?php echo esc_attr($name); ?>">
            <option value="first" <?php selected($selected, 'first'); ?>>Left</option>
            <option value="last" <?php selected($selected, 'last'); ?>>Right</option>
            <option value="wide" <?php selected($selected, 'wide'); ?>>Wide</option>
        </select>
        <?php
    }

    private function render_custom_row($i, $f) {
        $defaults = array('enabled' => 1, 'label' => '', 'type' => 'text', 'placeholder' => '', 'options' => '', 'required' => 0, 'width' => 'wide', 'priority' => 200, 'key' => '', 'section' => 'billing');
        $f = wp_parse_args($f, $defaults);
        $name = 'custom_fields[' . $i . ']';
        ?>
        <tr>
            <td><?php $this->toggle($name . '[enabled]', $f['enabled'], 'ON', 'OFF'); ?></td>
            <td>
                <input type="text" name="<?php echo esc_attr($name); ?>[label]" value="<?php echo esc_attr($f['label']); ?>" placeholder="e.g. Landmark">
                <input type="hidden" name="<?php echo esc_attr($name); ?>[key]" value="<?php echo esc_attr($f['key']); ?>">
                <input type="hidden" name="<?php echo esc_attr($name); ?>[section]" value="<?php echo esc_attr($f['section']); ?>">
            </td>
            <td>
                <select name="<?php echo esc_attr($name); ?>[type]">
                    <?php foreach (array('text' => 'Text', 'email' => 'Email', 'tel' => 'Phone', 'number' => 'Number', 'textarea' => 'Textarea', 'select' => 'Dropdown', 'checkbox' => 'Checkbox') as $type => $label) : ?>
                        <option value="<?php echo esc_attr($type); ?>" <?php selected($f['type'], $type); ?>><?php echo esc_html($label); ?></option>
                    <?php endforeach; ?>
                </select>
            </td>
            <td><input type="text" name="<?php echo esc_attr($name); ?>[placeholder]" value="<?php echo esc_attr($f['placeholder']); ?>"></td>
            <td><textarea name="<?php echo esc_attr($name); ?>[options]" rows="2" placeholder="Option 1&#10;Option 2"><?php echo esc_textarea($f['options']); ?></textarea></td>
            <td><?php $this->toggle($name . '[required]', $f['required'], 'YES', 'NO'); ?></td>
            <td><?php $this->width_select($name . '[width]', $f['width']); ?></td>
            <td><input type="number" min="1" class="ccm-priority" name="<?php echo esc_attr($name); ?>[priority]" value="<?php echo esc_attr($f['priority']); ?>"></td>
            <td><button type="button" class="button-link-delete ccm-remove-row">Remove</button></td>
        </tr>
        <?php
    }

    /* ------------------------------------------------------------------ */
    /* Checkout                                                            */
    /* ------------------------------------------------------------------ */

    public function customize_checkout($fields) {
        if (!function_exists('WC') || !WC()->countries) return $fields;

        foreach (array_keys($this->core) as $section) {
            $original = (isset($fields[$section]) && is_array($fields[$section])) ? $fields[$section] : array();
            $new = array();

            foreach ($this->get_section_settings($section) as $key => $f) {
                if (empty($f['enabled'])) continue;

                // Start from WooCommerce's own field so type, validation, autocomplete and address JS keep working.
                $field = isset($original[$key]) ? $original[$key] : array('type' => 'text');
                if ('' !== $f['label']) $field['label'] = $f['label'];
                if ('' !== $f['placeholder']) $field['placeholder'] = $f['placeholder'];
                $field['required'] = !empty($f['required']) && empty($field['hidden']);
                $field['class'] = $this->width_classes(isset($field['class']) ? $field['class'] : array(), $f['width']);
                $field['priority'] = absint($f['priority']);
                $new[$key] = $field;
            }

            foreach ($this->get_custom_fields($section) as $f) {
                if (empty($f['enabled']) || empty($f['label']) || empty($f['key'])) continue;
                $new[sanitize_key($f['key'])] = $this->build_custom_field($f);
            }

            // WooCommerce needs a country for shipping/tax; use the store country when the field is turned off.
            $country_key = $section . '_country';
            if (!isset($new[$country_key]) && ('billing' === $section || !empty($new))) {
                $new[$country_key] = array(
                    'type'     => 'hidden',
                    'label'    => '',
                    'required' => false,
                    'default'  => WC()->countries->get_base_country(),
                    'priority' => 999,
                );
            }

            $fields[$section] = $new;
        }

        // Order notes stay removed (unchanged from previous versions).
        $fields['order'] = array();

        return $fields;
    }

    private function width_classes($classes, $width) {
        $classes = array_diff((array) $classes, array('form-row-first', 'form-row-last', 'form-row-wide'));
        $classes[] = 'form-row-' . $width;
        return array_values($classes);
    }

    private function build_custom_field($f) {
        $type = isset($f['type']) && in_array($f['type'], $this->allowed_types, true) ? $f['type'] : 'text';
        $width = isset($f['width']) ? $f['width'] : 'wide';

        $field = array(
            'type'        => $type,
            'label'       => $f['label'],
            'placeholder' => isset($f['placeholder']) ? $f['placeholder'] : '',
            'required'    => !empty($f['required']),
            'class'       => array('form-row-' . $width),
            'priority'    => absint(isset($f['priority']) ? $f['priority'] : 200),
        );

        if ('select' === $type) {
            $options = preg_split('/\r\n|\r|\n/', (string) (isset($f['options']) ? $f['options'] : ''));
            $choices = array('' => 'Select ' . $f['label']);
            foreach ($options as $option) {
                $option = trim($option);
                if ('' !== $option) $choices[sanitize_text_field($option)] = sanitize_text_field($option);
            }
            $field['options'] = $choices;
        }

        if ('checkbox' === $type) {
            $field['default'] = 0;
        }

        return $field;
    }

    /* ------------------------------------------------------------------ */
    /* Country locale (WooCommerce address JS)                             */
    /* ------------------------------------------------------------------ */

    /**
     * Label / placeholder / required changes for the address fields, keyed by suffix (e.g. "state").
     * WooCommerce shares one locale for billing and shipping, so billing settings win when both are on.
     */
    private function get_locale_overrides() {
        if (null !== $this->locale_overrides) return $this->locale_overrides;

        $this->locale_overrides = array();
        foreach (array('shipping', 'billing') as $section) { // billing last so it wins
            foreach ($this->get_section_settings($section) as $key => $f) {
                if (empty($f['enabled'])) continue;
                $suffix = substr($key, strlen($section) + 1);
                if (in_array($suffix, array('phone', 'email', 'country'), true)) continue;

                $wc_required = (int) $this->core[$section][$suffix][1];
                $this->locale_overrides[$suffix] = array(
                    'label'       => $f['label'],
                    'placeholder' => $f['placeholder'],
                    'required'    => ((int) $f['required'] !== $wc_required) ? (bool) $f['required'] : null,
                );
            }
        }
        return $this->locale_overrides;
    }

    public function filter_country_locale($locale) {
        if (!is_array($locale)) return $locale;
        foreach ($locale as $country => $fields) {
            $locale[$country] = $this->filter_locale_fields($fields);
        }
        return $locale;
    }

    public function filter_locale_fields($fields) {
        if (!is_array($fields)) return $fields;
        $overrides = $this->get_locale_overrides();

        foreach ($fields as $suffix => $field) {
            if (!is_array($field)) continue;

            // Let the order chosen in the admin (drag & drop) win over the country defaults.
            unset($fields[$suffix]['priority']);

            if (!isset($overrides[$suffix]) || !empty($field['hidden'])) continue;
            $o = $overrides[$suffix];
            if ('' !== $o['label']) $fields[$suffix]['label'] = $o['label'];
            if ('' !== $o['placeholder']) $fields[$suffix]['placeholder'] = $o['placeholder'];
            if (null !== $o['required']) $fields[$suffix]['required'] = $o['required'];
        }
        return $fields;
    }

    /* ------------------------------------------------------------------ */
    /* Orders                                                              */
    /* ------------------------------------------------------------------ */

    public function save_custom_order_meta($order, $data) {
        foreach ($this->get_custom_fields() as $f) {
            if (empty($f['enabled']) || empty($f['key'])) continue;
            $key = sanitize_key($f['key']);
            if (!isset($data[$key]) || '' === $data[$key]) continue;
            $order->update_meta_data('_' . $key, wc_clean($data[$key]));
        }
    }

    public function admin_order_billing($order) {
        $this->admin_order_fields($order, 'billing');
    }

    public function admin_order_shipping($order) {
        $this->admin_order_fields($order, 'shipping');
    }

    private function admin_order_fields($order, $section) {
        foreach ($this->get_custom_fields($section) as $f) {
            if (empty($f['key'])) continue;
            $value = $order->get_meta('_' . sanitize_key($f['key']));
            if ('' === $value || null === $value) continue;
            if ('checkbox' === $f['type']) $value = $value ? 'Yes' : 'No';
            echo '<p><strong>' . esc_html($f['label']) . ':</strong> ' . esc_html($value) . '</p>';
        }
    }
}

new Custom_Checkout_Manager();
