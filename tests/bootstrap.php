<?php

/**
 * PHPUnit bootstrap for Nhanh Data 2-Way Syncer.
 *
 * Stubs the WordPress + WooCommerce functions the plugin depends on so unit
 * tests can run without a full WP install. State is kept in $GLOBALS so tests
 * can seed and assert on it.
 */

// ---------------------------------------------------------------------------
// WordPress constants
// ---------------------------------------------------------------------------

if (!defined('ABSPATH')) {
    define('ABSPATH', __DIR__ . '/fixtures/');
}
if (!defined('ARRAY_A')) {
    define('ARRAY_A', 'ARRAY_A');
}
if (!defined('OBJECT')) {
    define('OBJECT', 'OBJECT');
}
if (!defined('ARRAY_N')) {
    define('ARRAY_N', 'ARRAY_N');
}
if (!defined('MINUTE_IN_SECONDS')) {
    define('MINUTE_IN_SECONDS', 60);
}
if (!defined('HOUR_IN_SECONDS')) {
    define('HOUR_IN_SECONDS', 3600);
}
if (!defined('DAY_IN_SECONDS')) {
    define('DAY_IN_SECONDS', 86400);
}
if (!defined('NHANH_SYNCER_VERSION')) {
    define('NHANH_SYNCER_VERSION', '0.1.0');
}
if (!defined('NHANH_SYNCER_DB_VERSION')) {
    define('NHANH_SYNCER_DB_VERSION', '1.0.0');
}
if (!defined('NHANH_SYNCER_FILE')) {
    define('NHANH_SYNCER_FILE', __FILE__);
}
if (!defined('NHANH_SYNCER_PATH')) {
    define('NHANH_SYNCER_PATH', __DIR__ . '/../');
}
if (!defined('NHANH_SYNCER_URL')) {
    define('NHANH_SYNCER_URL', 'http://example.com/');
}
if (!defined('NHANH_SYNCER_BASENAME')) {
    define('NHANH_SYNCER_BASENAME', 'nhanh-data-2way-syncer/nhanh-data-2way-syncer.php');
}

// ---------------------------------------------------------------------------
// Generic WordPress functions
// ---------------------------------------------------------------------------

if (!function_exists('add_action')) {
    function add_action($hook, $callback, $priority = 10, $accepted_args = 1) {}
}
if (!function_exists('add_filter')) {
    function add_filter($hook, $callback, $priority = 10, $accepted_args = 1) {
        $GLOBALS['__wp_filters'][$hook][] = [
            'callback'      => $callback,
            'priority'      => $priority,
            'accepted_args' => $accepted_args,
        ];
        return true;
    }
}
if (!function_exists('do_action')) {
    function do_action($hook, ...$args) {}
}
if (!function_exists('apply_filters')) {
    function apply_filters($hook, $value, ...$args) { return $value; }
}
if (!function_exists('add_menu_page')) {
    function add_menu_page(...$args) {}
}
if (!function_exists('add_submenu_page')) {
    function add_submenu_page(...$args) {}
}
if (!function_exists('is_admin')) {
    function is_admin() { return false; }
}
if (!function_exists('current_user_can')) {
    function current_user_can($capability) { return true; }
}
if (!function_exists('admin_url')) {
    function admin_url($path = '') { return 'http://example.com/wp-admin/' . ltrim($path, '/'); }
}
if (!function_exists('home_url')) {
    function home_url($path = '') { return 'http://example.com/' . ltrim($path, '/'); }
}
if (!function_exists('wp_safe_redirect')) {
    function wp_safe_redirect($location, $status = 302) {}
}
if (!function_exists('wp_die')) {
    function wp_die($message = '') { throw new \RuntimeException((string) $message); }
}
if (!function_exists('check_admin_referer')) {
    function check_admin_referer($action, $query_arg = false) {}
}
if (!function_exists('sanitize_text_field')) {
    function sanitize_text_field($str) { return trim(strip_tags((string) $str)); }
}
if (!function_exists('sanitize_key')) {
    function sanitize_key($str) { return strtolower(preg_replace('/[^a-z0-9_\-]/', '', (string) $str)); }
}
if (!function_exists('esc_url_raw')) {
    function esc_url_raw($url) { return filter_var($url, FILTER_SANITIZE_URL); }
}
if (!function_exists('esc_html__')) {
    function esc_html__($text, $domain = 'default') { return $text; }
}
if (!function_exists('__')) {
    function __($text, $domain = 'default') { return $text; }
}
if (!function_exists('_e')) {
    function _e($text, $domain = 'default') { echo $text; }
}
if (!function_exists('esc_html_e')) {
    function esc_html_e($text, $domain = 'default') { echo $text; }
}
if (!function_exists('_x')) {
    function _x($text, $context, $domain = 'default') { return $text; }
}
if (!function_exists('_n')) {
    function _n($single, $plural, $number, $domain = 'default') { return $number === 1 ? $single : $plural; }
}
if (!function_exists('esc_html')) {
    function esc_html($text) { return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8'); }
}
if (!function_exists('esc_attr')) {
    function esc_attr($text) { return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8'); }
}
if (!function_exists('esc_url')) {
    function esc_url($url) { return filter_var($url, FILTER_SANITIZE_URL); }
}
if (!function_exists('wp_unslash')) {
    function wp_unslash($value) { return is_array($value) ? array_map('wp_unslash', $value) : stripslashes((string) $value); }
}
if (!function_exists('wp_json_encode')) {
    function wp_json_encode($data) { return json_encode($data); }
}
if (!function_exists('current_time')) {
    function current_time($type = 'mysql', $gmt = 0) {
        if ($type === 'mysql' || $type === 'mysql2') {
            return $gmt ? gmdate('Y-m-d H:i:s') : date('Y-m-d H:i:s');
        }
        return time();
    }
}
if (!function_exists('get_option')) {
    function get_option($option, $default = false) { return $GLOBALS['__wp_options'][$option] ?? $default; }
}
if (!function_exists('update_option')) {
    function update_option($option, $value) { $GLOBALS['__wp_options'][$option] = $value; return true; }
}
if (!function_exists('delete_option')) {
    function delete_option($option) { unset($GLOBALS['__wp_options'][$option]); return true; }
}
if (!function_exists('add_query_arg')) {
    function add_query_arg($args, $url) {
        $query = is_array($args) ? http_build_query($args) : ($args . '=' . rawurlencode($args));
        return $url . (strpos($url, '?') === false ? '?' : '&') . $query;
    }
}
if (!function_exists('wp_generate_password')) {
    function wp_generate_password($length = 12, $special_chars = true, $extra_special_chars = false) {
        return substr(bin2hex(random_bytes((int) ceil($length / 2))), 0, $length);
    }
}
if (!function_exists('set_transient')) {
    function set_transient($key, $value, $expiration = 0) { $GLOBALS['__wp_transients'][$key] = $value; return true; }
}
if (!function_exists('get_transient')) {
    function get_transient($key) { return $GLOBALS['__wp_transients'][$key] ?? false; }
}
if (!function_exists('delete_transient')) {
    function delete_transient($key) { unset($GLOBALS['__wp_transients'][$key]); return true; }
}
if (!function_exists('number_format_i18n')) {
    function number_format_i18n($number, $decimals = 0) { return number_format((float) $number, $decimals); }
}
if (!function_exists('wpautop')) {
    function wpautop($text) { return '<p>' . $text . '</p>'; }
}
if (!function_exists('wp_filter_post_html')) {
    function wp_filter_post_html($html) { return $html; }
}
if (!function_exists('sanitize_title')) {
    function sanitize_title($title) {
        $title = strtolower(trim((string) $title));
        $title = preg_replace('/[^a-z0-9]+/', '-', $title);
        return trim($title, '-');
    }
}
if (!function_exists('is_wp_error')) {
    function is_wp_error($thing) { return $thing instanceof \WP_Error; }
}
if (!function_exists('wp_slash')) {
    function wp_slash($value) { return is_array($value) ? array_map('wp_slash', $value) : addslashes((string) $value); }
}
if (!function_exists('get_current_user_id')) {
    function get_current_user_id() { return 1; }
}

// ---------------------------------------------------------------------------
// Cron stubs
// ---------------------------------------------------------------------------

if (!function_exists('wp_schedule_event')) {
    function wp_schedule_event($timestamp, $recurrence, $hook, $args = []) {
        $GLOBALS['__wp_cron_events'][$hook] = ['timestamp' => $timestamp, 'recurrence' => $recurrence, 'args' => $args];
        return true;
    }
}
if (!function_exists('wp_clear_scheduled_hook')) {
    function wp_clear_scheduled_hook($hook, $args = []) { unset($GLOBALS['__wp_cron_events'][$hook]); return true; }
}
if (!function_exists('wp_schedule_single_event')) {
    function wp_schedule_single_event($timestamp, $hook, $args = []) {
        $GLOBALS['__wp_cron_events'][$hook . '_once'] = ['timestamp' => $timestamp, 'hook' => $hook, 'args' => $args];
        return true;
    }
}
if (!function_exists('wp_next_scheduled')) {
    function wp_next_scheduled($hook, $args = []) { return $GLOBALS['__wp_cron_events'][$hook]['timestamp'] ?? false; }
}

// ---------------------------------------------------------------------------
// WP_Error stub
// ---------------------------------------------------------------------------

if (!class_exists('WP_Error')) {
    class WP_Error
    {
        private $errors = [];
        public function __construct($code = '', $message = '')
        {
            if ($code !== '') {
                $this->errors[$code] = $message;
            }
        }
        public function get_error_message()
        {
            return implode('; ', $this->errors);
        }
    }
}

// ---------------------------------------------------------------------------
// WooCommerce stubs
// ---------------------------------------------------------------------------

if (!class_exists('WooCommerce')) {
    class WooCommerce
    {
        public static $version = '9.0.0';
    }
}

if (!class_exists('WC_Product')) {
    class WC_Product
    {
        public $id = 0;
        private $data = [];
        private $meta = [];

        public function set_name($name) { $this->data['name'] = $name; return $this; }
        public function set_sku($sku) { $this->data['sku'] = $sku; return $this; }
        public function set_price($price) { $this->data['price'] = $price; return $this; }
        public function set_regular_price($price) { $this->data['regular_price'] = $price; $this->data['price'] = $price; return $this; }
        public function set_sale_price($price) { $this->data['sale_price'] = $price; if ($price !== '' && $price !== null) $this->data['price'] = $price; return $this; }
        public function set_manage_stock($v) { $this->data['manage_stock'] = (bool)$v; return $this; }
        public function set_stock_quantity($qty) { $this->data['stock_qty'] = $qty; return $this; }
        public function set_stock_status($status) { $this->data['stock_status'] = $status; return $this; }
        public function set_description($desc) { $this->data['description'] = $desc; return $this; }
        public function set_short_description($desc) { $this->data['short_description'] = $desc; return $this; }
        public function set_status($status) { $this->data['status'] = $status; return $this; }
        public function set_category_ids($ids) { $this->data['category_ids'] = $ids; return $this; }
        public function set_image_id($id) { $this->data['image_id'] = (int)$id; return $this; }
        public function get_image_id() { return (int)($this->data['image_id'] ?? 0); }
        public function set_gallery_image_ids($ids) { $this->data['gallery_image_ids'] = $ids; return $this; }
        public function get_gallery_image_ids() { return $this->data['gallery_image_ids'] ?? []; }
        public function set_images($images) { $this->data['images'] = $images; return $this; }
        public function set_weight($v) { $this->data['weight'] = $v; return $this; }
        public function set_length($v) { $this->data['length'] = $v; return $this; }
        public function set_width($v) { $this->data['width'] = $v; return $this; }
        public function set_height($v) { $this->data['height'] = $v; return $this; }
        public function update_meta_data($k,$v) { $this->meta[$k] = $v; $this->data['meta'][$k] = $v; return $this; }
        public function get_meta($k,$single=true) { return $this->meta[$k] ?? ''; }

        public function save()
        {
            if ($this->id <= 0) {
                $this->id = $GLOBALS['__next_wc_product_id']++;
            }
            $GLOBALS['__wc_products'][$this->id] = $this;
            return $this->id;
        }

        public function get_data() { return $this->data; }
        public function get_id() { return $this->id; }
    }
}

if (!function_exists('wc_get_product_id_by_sku')) {
    function wc_get_product_id_by_sku($sku) {
        foreach ($GLOBALS['__wc_products'] ?? [] as $id => $product) {
            $data = method_exists($product, 'get_data') ? $product->get_data() : [];
            if (isset($data['sku']) && $data['sku'] === $sku) {
                return (int) $id;
            }
        }
        return 0;
    }
}
if (!function_exists('wc_get_product')) {
    function wc_get_product($id) { return $GLOBALS['__wc_products'][$id] ?? null; }
}

// ---------------------------------------------------------------------------
// Term stubs
// ---------------------------------------------------------------------------

if (!class_exists('WP_Term')) {
    class WP_Term
    {
        public $term_id;
        public $name;
        public $taxonomy;
        public $parent = 0;
        public $slug = '';
        public $description = '';
        public function __construct($id, $name, $taxonomy, $parent = 0, $slug = '', $description = '')
        {
            $this->term_id = $id;
            $this->name = $name;
            $this->taxonomy = $taxonomy;
            $this->parent = $parent;
            $this->slug = $slug;
            $this->description = $description;
        }
    }
}
if (!function_exists('date_i18n')) {
    function date_i18n($format, $timestamp = null) { return date($format, $timestamp ?: time()); }
}
if (!function_exists('get_term')) {
    function get_term($term_id, $taxonomy = '') { return $GLOBALS['__wp_terms'][$term_id] ?? null; }
}
if (!function_exists('get_term_by')) {
    function get_term_by($field, $value, $taxonomy = '') {
        foreach ($GLOBALS['__wp_terms'] ?? [] as $term) {
            if ($term->taxonomy === $taxonomy && isset($term->{$field}) && $term->{$field} === $value) {
                return $term;
            }
        }
        return false;
    }
}
if (!function_exists('wp_insert_term')) {
    function wp_insert_term($term, $taxonomy, $args = []) {
        $id = $GLOBALS['__next_term_id']++;
        $GLOBALS['__wp_terms'][$id] = new WP_Term(
            $id,
            $term,
            $taxonomy,
            (int) ($args['parent'] ?? 0),
            (string) ($args['slug'] ?? ''),
            (string) ($args['description'] ?? '')
        );
        return ['term_id' => $id, 'term_taxonomy_id' => $id];
    }
}
if (!function_exists('wp_update_term')) {
    function wp_update_term($term_id, $taxonomy, $args = []) {
        if (isset($GLOBALS['__wp_terms'][$term_id])) {
            if (array_key_exists('name', $args)) {
                $GLOBALS['__wp_terms'][$term_id]->name = $args['name'];
            }
            if (array_key_exists('parent', $args)) {
                $GLOBALS['__wp_terms'][$term_id]->parent = (int) $args['parent'];
            }
            if (array_key_exists('description', $args)) {
                $GLOBALS['__wp_terms'][$term_id]->description = (string) $args['description'];
            }
            if (array_key_exists('slug', $args)) {
                $GLOBALS['__wp_terms'][$term_id]->slug = (string) $args['slug'];
            }
        }
        return ['term_id' => $term_id, 'term_taxonomy_id' => $term_id];
    }
}
if (!function_exists('wp_delete_term')) {
    function wp_delete_term($term_id, $taxonomy) {
        unset($GLOBALS['__wp_terms'][$term_id]);
        return true;
    }
}
if (!function_exists('is_taxonomy_hierarchical')) {
    function is_taxonomy_hierarchical($taxonomy) {
        $hierarchical = $GLOBALS['__hierarchical_taxonomies'] ?? ['product_cat'];
        return in_array($taxonomy, $hierarchical, true);
    }
}


if (!function_exists('wp_set_object_terms')) {
    function wp_set_object_terms($object_id, $terms, $taxonomy, $append = false) {
        if (!isset($GLOBALS['__wp_object_terms'][$taxonomy])) $GLOBALS['__wp_object_terms'][$taxonomy] = [];
        $GLOBALS['__wp_object_terms'][$taxonomy][$object_id] = array_values(array_map('intval', (array)$terms));
        return $GLOBALS['__wp_object_terms'][$taxonomy][$object_id];
    }
}

if (!function_exists('wp_insert_attachment')) {
    function wp_insert_attachment($args, $file = false, $parent = 0) {
        $id = $GLOBALS['__next_attachment_id'] ?? 1000;
        $GLOBALS['__next_attachment_id'] = $id + 1;
        $attachment = new stdClass();
        $attachment->ID = $id;
        $attachment->post_mime_type = $args['post_mime_type'] ?? 'image/jpeg';
        $attachment->post_title = $args['post_title'] ?? '';
        $attachment->post_content = $args['post_content'] ?? '';
        $attachment->post_status = $args['post_status'] ?? 'inherit';
        $attachment->post_parent = $args['post_parent'] ?? $parent;
        $attachment->guid = $args['guid'] ?? '';
        $GLOBALS['__wp_attachments'][$id] = $attachment;
        return $id;
    }
}

if (!function_exists('wp_update_attachment_metadata')) {
    function wp_update_attachment_metadata($attachment_id, $data) {
        if (isset($GLOBALS['__wp_attachments'][$attachment_id])) {
            $GLOBALS['__wp_attachments'][$attachment_id]->metadata = $data;
        }
        return true;
    }
}

if (!function_exists('wp_generate_attachment_metadata')) {
    function wp_generate_attachment_metadata($attachment_id, $file) {
        return [];
    }
}

if (!function_exists('wp_upload_bits')) {
    function wp_upload_bits($name, $deprecated, $bits, $time = null) {
        return [
            'file' => '/tmp/' . $name,
            'url' => 'http://example.com/wp-content/uploads/' . $name,
            'error' => false,
        ];
    }
}

if (!function_exists('attachment_url_to_postid')) {
    function attachment_url_to_postid($url) {
        foreach ($GLOBALS['__wp_attachments'] ?? [] as $id => $att) {
            if (isset($att->guid) && $att->guid === $url) {
                return (int) $id;
            }
        }
        return 0;
    }
}

if (!function_exists('get_posts')) {
    function get_posts($args = []) {
        $results = [];
        foreach ($GLOBALS['__wp_attachments'] ?? [] as $id => $att) {
            $match = true;
            if (isset($args['post_type']) && $args['post_type'] !== 'attachment') {
                continue;
            }
            // Handle meta query for _nhanh_image_url
            if (isset($args['meta_key']) && $args['meta_key'] === '_nhanh_image_url' && isset($args['meta_value'])) {
                $metaValue = $args['meta_value'];
                // Check if this attachment has the matching meta
                $postMeta = $GLOBALS['__wp_post_meta'][$id] ?? [];
                if (!isset($postMeta['_nhanh_image_url']) || $postMeta['_nhanh_image_url'] !== $metaValue) {
                    continue;
                }
            }
            $results[] = (object) ['ID' => $id];
        }
        // Apply posts_per_page limit
        if (isset($args['posts_per_page']) && count($results) > $args['posts_per_page']) {
            $results = array_slice($results, 0, $args['posts_per_page']);
        }
        return $results;
    }
}

if (!function_exists('update_post_meta')) {
    function update_post_meta($post_id, $meta_key, $meta_value) {
        if (!isset($GLOBALS['__wp_post_meta'][$post_id])) {
            $GLOBALS['__wp_post_meta'][$post_id] = [];
        }
        $GLOBALS['__wp_post_meta'][$post_id][$meta_key] = $meta_value;
        return true;
    }
}

if (!function_exists('get_post_meta')) {
    function get_post_meta($post_id, $meta_key = '', $single = false) {
        if ($meta_key === '') {
            return $GLOBALS['__wp_post_meta'][$post_id] ?? [];
        }
        $value = $GLOBALS['__wp_post_meta'][$post_id][$meta_key] ?? '';
        return $single ? $value : [$value];
    }
}

if (!function_exists('delete_post_meta')) {
    function delete_post_meta($post_id, $meta_key) {
        if (isset($GLOBALS['__wp_post_meta'][$post_id][$meta_key])) {
            unset($GLOBALS['__wp_post_meta'][$post_id][$meta_key]);
        }
        return true;
    }
}

if (!function_exists('get_post')) {
    function get_post($post = null) {
        $id = 0;
        if (is_object($post) && isset($post->ID)) {
            $id = (int) $post->ID;
        } elseif (is_numeric($post)) {
            $id = (int) $post;
        }
        if ($id <= 0) {
            return null;
        }
        if (isset($GLOBALS['__wp_attachments'][$id])) {
            return $GLOBALS['__wp_attachments'][$id];
        }
        return $GLOBALS['__wp_posts'][$id] ?? null;
    }
}

// ---------------------------------------------------------------------------
// wpdb: small in-memory SQL-ish mock
// ---------------------------------------------------------------------------

if (!class_exists('wpdb')) {
    class wpdb
    {
        public $prefix = 'wp_';
        public $insert_id = 0;
        public $num_rows = 0;
        /** @var array<string,array<int,array<string,mixed>>> */
        public $tables = [];

        public function get_charset_collate() { return ''; }

        public function prepare($query, ...$args)
        {
            if (count($args) === 1 && is_array($args[0])) {
                $args = $args[0];
            }
            foreach ($args as $arg) {
                if ($arg === null) {
                    $query = preg_replace('/%s/', 'NULL', $query, 1);
                } elseif (is_int($arg) || is_float($arg)) {
                    $query = preg_replace('/%d/', (string) $arg, $query, 1);
                } elseif (is_array($arg)) {
                    $query = preg_replace('/%s/', "'" . addslashes(json_encode($arg)) . "'", $query, 1);
                } else {
                    $query = preg_replace('/%s/', "'" . addslashes((string) $arg) . "'", $query, 1);
                }
            }
            return $query;
        }

        private function conditions(string $where): array
        {
            $conds = [];
            foreach (preg_split('/\s+AND\s+/i', $where) as $part) {
                $part = trim($part);
                if ($part === '') {
                    continue;
                }
                // IS [NOT] NULL
                if (preg_match('/(\w+)\s+IS\s+(NOT\s+)?NULL$/i', $part, $m)) {
                    $conds[$m[1]] = ['op' => $m[2] ? 'is_not_null' : 'is_null'];
                    continue;
                }
                // col <> value | col != value
                if (preg_match('/(\w+)\s*(?:!=|<>)\s*(.+)$/i', $part, $m)) {
                    $conds[$m[1]] = ['op' => 'neq', 'value' => trim($m[2], "'\"")];
                    continue;
                }
                // col IN ('a','b')
                if (preg_match('/(\w+)\s+IN\s*\(([^)]*)\)$/i', $part, $m)) {
                    $values = array_values(array_filter(array_map(function ($v) {
                        return trim(trim($v), "'\" ");
                    }, explode(',', $m[2])), function ($v) {
                        return $v !== '';
                    }));
                    $conds[$m[1]] = ['op' => 'in', 'values' => $values];
                    continue;
                }
                // col = value
                if (preg_match('/(\w+)\s*=\s*(.+)$/', $part, $m)) {
                    $conds[$m[1]] = ['op' => 'eq', 'value' => trim($m[2], "'\"")];
                }
            }
            return $conds;
        }

        private function matches(array $row, array $conds): bool
        {
            foreach ($conds as $key => $cond) {
                if (!is_array($cond) || !isset($cond['op'])) {
                    if (!array_key_exists($key, $row)) {
                        return false;
                    }
                    if ((string) $row[$key] !== (string) $cond) {
                        return false;
                    }
                    continue;
                }

                $current = array_key_exists($key, $row) ? $row[$key] : null;
                $op = $cond['op'];

                if ($op === 'eq' && (string) $current !== (string) ($cond['value'] ?? '')) {
                    return false;
                }
                if ($op === 'neq' && (string) $current === (string) ($cond['value'] ?? '')) {
                    return false;
                }
                if ($op === 'is_null' && $current !== null) {
                    return false;
                }
                if ($op === 'is_not_null' && ($current === null || (string) $current === '')) {
                    return false;
                }
                if ($op === 'in' && !in_array((string) $current, array_map('strval', $cond['values'] ?? []), true)) {
                    return false;
                }
            }
            return true;
        }

        private function select(string $query): array
        {
            if (!preg_match('/FROM\s+([A-Za-z0-9_]+)(.*)$/is', $query, $m)) {
                return [];
            }

            $table = $m[1];
            $rest = $m[2];
            $rows = $this->tables[$table] ?? [];

            $conds = [];
            if (preg_match('/WHERE\s+(.*?)(?:\s+ORDER\s+BY|\s+LIMIT|$)/is', $rest, $wm)) {
                $conds = $this->conditions($wm[1]);
            }

            $out = [];
            foreach ($rows as $row) {
                $ok = $this->matches($row, $conds);
                if (!$ok) {
                    continue;
                }
                $out[] = $row;
            }

            if (preg_match('/ORDER\s+BY\s+([A-Za-z0-9_]+)(\s+ASC|\s+DESC)?/i', $rest, $om)) {
                $col = $om[1];
                $dir = strtoupper(trim($om[2] ?? 'ASC')) === 'DESC' ? -1 : 1;
                usort($out, function ($a, $b) use ($col, $dir) {
                    return strcmp((string) ($a[$col] ?? ''), (string) ($b[$col] ?? '')) * $dir;
                });
            }

            if (preg_match('/LIMIT\s+(\d+)/i', $rest, $lm)) {
                $out = array_slice($out, 0, (int) $lm[1]);
            }

            return $out;
        }

        public function insert($table, $data)
        {
            $this->tables[$table] = $this->tables[$table] ?? [];
            $id = count($this->tables[$table]) + 1;
            $data['id'] = $id;
            $this->tables[$table][$id] = $data;
            $this->insert_id = $id;
            $this->num_rows = 1;
            return 1;
        }

        public function replace($table, $data, $format = null)
        {
            // WordPress REPLACE INTO: upsert by matching key (nhanh_order_id for maps).
            $key = isset($data['nhanh_order_id']) ? 'nhanh_order_id' : 'id';
            foreach ($this->tables[$table] ?? [] as $rowKey => $row) {
                if ((string) ($row[$key] ?? '') === (string) ($data[$key] ?? '')) {
                    $this->tables[$table][$rowKey] = array_merge($row, $data);
                    $this->num_rows = 1;
                    return 1;
                }
            }
            return $this->insert($table, $data);
        }

        public function update($table, $data, $where)
        {
            // Accept both raw scalars (id => 5) and parsed conditions.
            $conds = [];
            foreach ($where as $key => $value) {
                $conds[$key] = is_array($value) && isset($value['op'])
                    ? $value
                    : ['op' => 'eq', 'value' => $value];
            }

            $count = 0;
            foreach ($this->tables[$table] ?? [] as $key => $row) {
                if ($this->matches($row, $conds)) {
                    $this->tables[$table][$key] = array_merge($row, $data);
                    $count++;
                }
            }
            $this->num_rows = $count;
            return $count;
        }

        public function delete($table, $where)
        {
            $count = 0;
            foreach ($this->tables[$table] ?? [] as $key => $row) {
                $match = true;
                foreach ($where as $k => $v) {
                    if ((string) ($row[$k] ?? null) !== (string) $v) {
                        $match = false;
                        break;
                    }
                }
                if ($match) {
                    unset($this->tables[$table][$key]);
                    $count++;
                }
            }
            $this->num_rows = $count;
            return $count;
        }

        public function get_col($query)
        {
            $rows = $this->select($query);
            $out = [];
            foreach ($rows as $row) {
                $values = array_values($row);
                $out[] = $values[0] ?? null;
            }
            return $out;
        }

        public function query($query)
        {
            if (preg_match('/^\s*DELETE\s+FROM\s+([A-Za-z0-9_]+)/i', $query, $m)) {
                $this->tables[$m[1]] = [];
                return 0;
            }
            return $this->select($query);
        }

        public function get_var($query)
        {
            $rows = $this->select($query);
            if (!$rows) {
                return null;
            }

            // Aggregates: COUNT(*), SUM(col), MAX(col)
            if (preg_match('/SELECT\s+(COUNT|SUM|MAX|MIN)\s*\(\s*(\*|\w+)\s*\)/i', $query, $m)) {
                $fn = strtoupper($m[1]);
                $col = $m[2];
                if ($fn === 'COUNT') {
                    return count($rows);
                }
                $sum = 0;
                foreach ($rows as $row) {
                    if ($col !== '*' && array_key_exists($col, $row) && is_numeric($row[$col])) {
                        $sum += (float) $row[$col];
                    }
                }
                return $fn === 'SUM' ? $sum : $sum;
            }

            // Honour "SELECT id FROM ..." by returning the id column.
            if (preg_match('/SELECT\s+id\s+FROM/i', $query) && array_key_exists('id', $rows[0])) {
                return $rows[0]['id'];
            }
            $values = array_values($rows[0]);
            return $values[0] ?? null;
        }

        public function get_row($query, $output = OBJECT)
        {
            $rows = $this->select($query);
            if (!$rows) {
                return null;
            }
            return $output === ARRAY_A ? $rows[0] : (object) $rows[0];
        }

        public function get_results($query, $output = OBJECT)
        {
            $rows = $this->select($query);
            $this->num_rows = count($rows);
            $out = [];
            foreach ($rows as $row) {
                $out[] = $output === ARRAY_A ? $row : (object) $row;
            }
            return $out;
        }
    }
}

// ---------------------------------------------------------------------------
// WooCommerce order + customer stubs (used by order sync tests)
// ---------------------------------------------------------------------------

if (!class_exists('WC_Product_Simple')) {
    class WC_Product_Simple extends WC_Product
    {
        public function is_type($type) { return $type === 'simple'; }
    }
}

if (!class_exists('WC_Order_Item_Product')) {
    class WC_Order_Item_Product
    {
        private $data = [];
        private $meta = [];

        public function __construct($product = null, $quantity = 1)
        {
            $productData = ($product && method_exists($product, 'get_data')) ? $product->get_data() : [];
            $this->data = [
                'name' => $productData['name'] ?? '',
                'quantity' => (int) $quantity,
                'subtotal' => (float) ($productData['price'] ?? 0) * (int) $quantity,
                'total' => (float) ($productData['price'] ?? 0) * (int) $quantity,
            ];
        }

        public function set_name($v) { $this->data['name'] = $v; return $this; }
        public function get_name() { return $this->data['name'] ?? ''; }
        public function set_quantity($v) { $this->data['quantity'] = (int) $v; return $this; }
        public function get_quantity() { return (int) ($this->data['quantity'] ?? 0); }
        public function set_subtotal($v) { $this->data['subtotal'] = (float) $v; return $this; }
        public function get_subtotal() { return (float) ($this->data['subtotal'] ?? 0); }
        public function set_total($v) { $this->data['total'] = (float) $v; return $this; }
        public function get_total() { return (float) ($this->data['total'] ?? 0); }
        public function update_meta_data($k, $v) { $this->meta[$k] = $v; return $this; }
        public function get_meta($k) { return $this->meta[$k] ?? ''; }
        public function save() { return true; }
    }
}

if (!class_exists('WC_Order')) {
    class WC_Order
    {
        private $id = 0;
        private $data = [];
        private $meta = [];
        /** @var WC_Order_Item_Product[] */
        private $items = [];

        public function __construct($args = [])
        {
            $this->data['customer_id'] = (int) ($args['customer_id'] ?? 0);
            if (!empty($args['id'])) {
                $this->id = (int) $args['id'];
            }
        }

        public function get_id() { return $this->id; }
        public function set_id($id) { $this->id = (int) $id; return $this; }
        public function set_customer_id($v) { $this->data['customer_id'] = (int) $v; return $this; }
        public function get_customer_id() { return (int) ($this->data['customer_id'] ?? 0); }
        public function set_status($v) { $this->data['status'] = (string) $v; return $this; }
        public function get_status() { return $this->data['status'] ?? ''; }
        public function set_payment_method($v) { $this->data['payment_method'] = (string) $v; return $this; }
        public function get_payment_method() { return $this->data['payment_method'] ?? ''; }
        public function set_payment_method_title($v) { $this->data['payment_method_title'] = (string) $v; return $this; }
        public function get_payment_method_title() { return $this->data['payment_method_title'] ?? ''; }

        public function set_shipping_total($v) { $this->data['shipping_total'] = (float) $v; return $this; }
        public function get_shipping_total() { return (float) ($this->data['shipping_total'] ?? 0); }
        public function set_discount_total($v) { $this->data['discount_total'] = (float) $v; return $this; }
        public function get_discount_total() { return (float) ($this->data['discount_total'] ?? 0); }
        public function set_total($v) { $this->data['total'] = (float) $v; return $this; }
        public function get_total() { return (float) ($this->data['total'] ?? 0); }
        public function calculate_totals() { return $this; }

        public function update_meta_data($k, $v) { $this->meta[$k] = $v; return $this; }
        public function get_meta($k) { return $this->meta[$k] ?? ''; }

        public function add_product($product, $quantity = 1, $args = [])
        {
            $item = new WC_Order_Item_Product($product, $quantity);
            $this->items[] = $item;
            return count($this->items);
        }

        /** @return WC_Order_Item_Product[] */
        public function get_items() { return $this->items; }

        public function save()
        {
            if ($this->id <= 0) {
                $this->id = (int) $GLOBALS['__next_wc_order_id']++;
            }
            $GLOBALS['__wc_orders'][$this->id] = $this;
            return $this->id;
        }

        // Explicit setters/getters mirror WC_Order's real API. method_exists()
        // checks in production code must keep working.
        public function set_billing_first_name($v) { $this->data['billing_first_name'] = $v; return $this; }
        public function get_billing_first_name() { return $this->data['billing_first_name'] ?? ''; }
        public function set_billing_last_name($v) { $this->data['billing_last_name'] = $v; return $this; }
        public function get_billing_last_name() { return $this->data['billing_last_name'] ?? ''; }
        public function set_billing_phone($v) { $this->data['billing_phone'] = $v; return $this; }
        public function get_billing_phone() { return $this->data['billing_phone'] ?? ''; }
        public function set_billing_email($v) { $this->data['billing_email'] = $v; return $this; }
        public function get_billing_email() { return $this->data['billing_email'] ?? ''; }
        public function set_billing_address_1($v) { $this->data['billing_address_1'] = $v; return $this; }
        public function get_billing_address_1() { return $this->data['billing_address_1'] ?? ''; }
        public function set_billing_city($v) { $this->data['billing_city'] = $v; return $this; }
        public function get_billing_city() { return $this->data['billing_city'] ?? ''; }
        public function set_billing_state($v) { $this->data['billing_state'] = $v; return $this; }
        public function get_billing_state() { return $this->data['billing_state'] ?? ''; }
        public function set_shipping_first_name($v) { $this->data['shipping_first_name'] = $v; return $this; }
        public function get_shipping_first_name() { return $this->data['shipping_first_name'] ?? ''; }
        public function set_shipping_last_name($v) { $this->data['shipping_last_name'] = $v; return $this; }
        public function get_shipping_last_name() { return $this->data['shipping_last_name'] ?? ''; }
        public function set_shipping_phone($v) { $this->data['shipping_phone'] = $v; return $this; }
        public function get_shipping_phone() { return $this->data['shipping_phone'] ?? ''; }
        public function set_shipping_email($v) { $this->data['shipping_email'] = $v; return $this; }
        public function get_shipping_email() { return $this->data['shipping_email'] ?? ''; }
        public function set_shipping_address_1($v) { $this->data['shipping_address_1'] = $v; return $this; }
        public function get_shipping_address_1() { return $this->data['shipping_address_1'] ?? ''; }
        public function set_shipping_city($v) { $this->data['shipping_city'] = $v; return $this; }
        public function get_shipping_city() { return $this->data['shipping_city'] ?? ''; }
        public function set_shipping_state($v) { $this->data['shipping_state'] = $v; return $this; }
        public function get_shipping_state() { return $this->data['shipping_state'] ?? ''; }
    }
}

if (!function_exists('wc_create_order')) {
    function wc_create_order($args = [])
    {
        $order = new WC_Order($args);
        $order->save();
        return $order;
    }
}
if (!function_exists('wc_get_order')) {
    function wc_get_order($id) { return $GLOBALS['__wc_orders'][(int) $id] ?? false; }
}
if (!function_exists('sanitize_user')) {
    function sanitize_user($username) { return preg_replace('/[^A-Za-z0-9_.\-@]/', '', (string) $username); }
}
if (!class_exists('WP_User')) {
    class WP_User
    {
        public $ID = 0;
        public function __construct($id) { $this->ID = (int) $id; }
    }
}
if (!function_exists('get_user_by')) {
    function get_user_by($field, $value)
    {
        foreach ($GLOBALS['__wp_users'] ?? [] as $user) {
            if ($field === 'email' && ($GLOBALS['__wp_user_meta'][$user->ID]['billing_email'] ?? '') === $value) {
                return $user;
            }
            if ($field === 'login' && ($GLOBALS['__wp_user_logins'][$user->ID] ?? '') === $value) {
                return $user;
            }
        }
        return false;
    }
}
if (!function_exists('get_users')) {
    function get_users($args = [])
    {
        $out = [];
        $metaKey = $args['meta_key'] ?? '';
        $metaValue = $args['meta_value'] ?? '';
        foreach ($GLOBALS['__wp_users'] ?? [] as $user) {
            if ($metaKey !== '' && ($GLOBALS['__wp_user_meta'][$user->ID][$metaKey] ?? '') !== $metaValue) {
                continue;
            }
            $out[] = $user;
            if (!empty($args['number']) && count($out) >= (int) $args['number']) {
                break;
            }
        }
        return $out;
    }
}
if (!function_exists('wc_create_new_customer')) {
    function wc_create_new_customer($email, $username = '', $password = '')
    {
        $id = (int) $GLOBALS['__next_user_id']++;
        $GLOBALS['__wp_users'][$id] = new WP_User($id);
        $GLOBALS['__wp_user_logins'][$id] = $username;
        $GLOBALS['__wp_user_meta'][$id]['billing_email'] = $email;
        return $id;
    }
}
if (!function_exists('update_user_meta')) {
    function update_user_meta($userId, $key, $value)
    {
        $GLOBALS['__wp_user_meta'][(int) $userId][$key] = $value;
        return true;
    }
}
if (!function_exists('get_user_meta')) {
    function get_user_meta($userId, $key, $single = true)
    {
        return $GLOBALS['__wp_user_meta'][(int) $userId][$key] ?? ($single ? '' : []);
    }
}

// ---------------------------------------------------------------------------
// Global state
// ---------------------------------------------------------------------------

$GLOBALS['wpdb'] = new wpdb();
$GLOBALS['__wp_options'] = $GLOBALS['__wp_options'] ?? [];
$GLOBALS['__wp_transients'] = $GLOBALS['__wp_transients'] ?? [];
$GLOBALS['__wp_cron_events'] = $GLOBALS['__wp_cron_events'] ?? [];
$GLOBALS['__wc_products'] = $GLOBALS['__wc_products'] ?? [];
$GLOBALS['__next_wc_product_id'] = $GLOBALS['__next_wc_product_id'] ?? 1000;
$GLOBALS['__wp_terms'] = $GLOBALS['__wp_terms'] ?? [];
$GLOBALS['__hierarchical_taxonomies'] = $GLOBALS['__hierarchical_taxonomies'] ?? ['product_cat'];
$GLOBALS['__next_term_id'] = $GLOBALS['__next_term_id'] ?? 100;
$GLOBALS['__wc_orders'] = $GLOBALS['__wc_orders'] ?? [];
$GLOBALS['__next_wc_order_id'] = $GLOBALS['__next_wc_order_id'] ?? 5000;
$GLOBALS['__wp_users'] = $GLOBALS['__wp_users'] ?? [];
$GLOBALS['__wp_user_meta'] = $GLOBALS['__wp_user_meta'] ?? [];
$GLOBALS['__wp_user_logins'] = $GLOBALS['__wp_user_logins'] ?? [];
$GLOBALS['__next_user_id'] = $GLOBALS['__next_user_id'] ?? 10;