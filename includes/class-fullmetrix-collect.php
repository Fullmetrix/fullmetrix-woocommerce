<?php
defined('ABSPATH') || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- single-row lock and fresh connection check, never cached on purpose

class Fullmetrix_Collect {

    const HOOK = 'fullmetrix_collect';
    const GROUP = 'fullmetrix';
    const AJAX = 'fullmetrix_collect';
    const FEATURE = 'collect';
    const STATE_OPTION = 'fullmetrix_collect';
    const SITE_OPTION = 'fullmetrix_collect_site_url';
    const LOCK_OPTION = 'fullmetrix_collect_lock';
    const BROWSER_OPTION = 'fullmetrix_collect_browser';
    const CIRCUIT_OPTION = 'fullmetrix_http_state_collect';
    const CONFIG_OPTION = 'fullmetrix_plugin_config_last';
    const BACKGROUND_SECONDS = 20;
    const ADMIN_SECONDS = 10;
    const MIN_EXECUTE_MS = 1500;
    const EXECUTE_MARGIN_MS = 1000;
    const BROWSER_SECONDS = 12;
    const BROWSER_GAP = 20;
    const BURST_SECONDS = 900;
    const BURST_EVERY = 60;
    const MIN_POLL = 30;
    const MAX_POLL = 3600;
    const ACTIVE_POLL = 60;
    const MIN_LEFT_MS = 6000;
    const LOCK_MARGIN = 60;
    const RETRY_PAUSE = 2;
    const CLAIM_TIMEOUT = 15;
    const PUSH_TIMEOUT = 30;
    const PRIORITY = 50;
    const GZIP_LEVEL = 5;
    const STREAM_PREFIX = 'stream/';
    const STREAM_ENTITIES = array('orders', 'refunds', 'customers', 'products', 'categories', 'coupons', 'subscriptions');

    private $src;
    private $deadline;
    private $secret = '';
    private $code = '';
    private $last_left = 0;

    public function __construct($src, $seconds) {
        $this->src = $src;
        $this->deadline = microtime(true) + $seconds;
    }

    public static function on_action() {
        if (!self::enabled()) {
            self::stand_down();
            return;
        }
        if ((new static(self::background_source(), self::BACKGROUND_SECONDS))->run() !== null) {
            self::follow_up();
        }
    }

    public static function on_tick() {
        if (!self::enabled()) {
            self::stand_down();
            return;
        }
        if (self::is_due()) {
            self::on_action();
        }
    }

    public static function ajax() {
        if (!current_user_can('manage_woocommerce') || !check_ajax_referer(self::AJAX, 'nonce', false)) {
            wp_send_json(array('more' => false), 403);
        }
        if ((new static('bo', self::ADMIN_SECONDS))->run() !== null) {
            self::follow_up();
        }
        $state = self::state();
        wp_send_json(array('more' => $state['active']));
    }

    public static function stand_down() {
        try {
            if (function_exists('as_unschedule_all_actions')) {
                as_unschedule_all_actions(self::HOOK);
            }
        } catch (\Throwable $e) {
            unset($e);
        }
        $state = self::state();
        if ($state['active']) {
            $state['active'] = false;
            self::save($state);
        }
    }

    public static function defer_browser_pass() {
        try {
            if (!self::enabled() || self::circuit_open() || !self::is_due()) {
                return false;
            }
            if (self::claim_row(self::BROWSER_OPTION, self::BROWSER_GAP) === null) {
                return false;
            }
            add_action('wp_loaded', array(__CLASS__, 'browser_pass'), -1000);
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    public static function browser_pass() {
        try {
            if (function_exists('session_status') && session_status() === PHP_SESSION_ACTIVE) {
                session_write_close();
            }
            ignore_user_abort(true);
            (new static('t', self::BROWSER_SECONDS))->run();
            self::follow_up();
        } catch (\Throwable $e) {
            exit;
        }
        exit;
    }

    public static function connected($site_url) {
        update_option(self::SITE_OPTION, (string) $site_url, false);
        self::start_burst();
    }

    public static function request_burst() {
        $state = self::state();
        $state['kick'] = true;
        self::save($state);
    }

    public static function kick() {
        $state = self::state();
        if (!$state['kick']) {
            return;
        }
        $state['kick'] = false;
        self::save($state);
        if (self::enabled()) {
            self::start_burst();
        }
    }

    public static function start_burst() {
        $state = self::state();
        $state['burst_until'] = time() + self::BURST_SECONDS;
        $state['due'] = 0;
        $state['active'] = true;
        $state['kick'] = false;
        self::save($state);
        self::schedule_next(0);
    }

    public static function reset($forget_site = false) {
        try {
            if (function_exists('as_unschedule_all_actions')) {
                as_unschedule_all_actions(self::HOOK);
            }
        } catch (\Throwable $e) {
            unset($e);
        }
        delete_option(self::STATE_OPTION);
        delete_option(self::LOCK_OPTION);
        delete_option(self::BROWSER_OPTION);
        if ($forget_site) {
            delete_option(self::SITE_OPTION);
        }
    }

    public static function enabled() {
        if (!get_option('fullmetrix_registered', false)
            || (string) get_option('fullmetrix_connection_code', '') === ''
            || (string) get_option('fullmetrix_connection_secret', '') === '') {
            return false;
        }
        $config = get_option(self::CONFIG_OPTION);
        return !(is_array($config) && isset($config['features'][self::FEATURE]) && $config['features'][self::FEATURE] === false);
    }

    public static function is_due() {
        $state = self::state();
        $now = time();
        return $state['due'] <= $now || $now < $state['burst_until'];
    }

    public static function state() {
        $state = get_option(self::STATE_OPTION);
        $state = is_array($state) ? $state : array();
        return array(
            'due' => isset($state['due']) ? (int) $state['due'] : 0,
            'active' => !empty($state['active']),
            'burst_until' => isset($state['burst_until']) ? (int) $state['burst_until'] : 0,
            'kick' => !empty($state['kick']),
        );
    }

    public static function schedule_next($delay) {
        if (!function_exists('as_schedule_single_action') || !function_exists('as_get_scheduled_actions') || !did_action('init')) {
            return false;
        }
        try {
            $at = time() + max(0, (int) $delay);
            $pending = array(
                'hook' => self::HOOK,
                'group' => self::GROUP,
                'status' => 'pending',
                'per_page' => 1,
            );
            if (!empty(as_get_scheduled_actions($pending + array('date' => $at, 'date_compare' => '<='), 'ids'))) {
                return false;
            }
            if (!empty(as_get_scheduled_actions($pending, 'ids'))) {
                if (!function_exists('as_unschedule_action')) {
                    return false;
                }
                as_unschedule_action(self::HOOK, array(), self::GROUP);
            }
            $args = array($at, self::HOOK, array(), self::GROUP);
            if (self::accepts_priority()) {
                $args[] = false;
                $args[] = self::PRIORITY;
            }
            return (int) call_user_func_array('as_schedule_single_action', $args) > 0;
        } catch (\Throwable $e) {
            return false;
        }
    }

    public function run() {
        if (!self::enabled() || self::circuit_open()) {
            return null;
        }
        $this->secret = (string) get_option('fullmetrix_connection_secret', '');
        $this->code = (string) get_option('fullmetrix_connection_code', '');
        $token = self::claim_row(self::LOCK_OPTION, (int) ceil($this->deadline - microtime(true)) + self::LOCK_MARGIN);
        if ($token === null) {
            return null;
        }

        $outcome = array('ok' => false, 'reply' => null, 'pending' => false);
        $context = null;
        try {
            $context = $this->enter_neutral();
            $outcome = $this->loop();
        } catch (\Throwable $e) {
            $outcome = array('ok' => false, 'reply' => null, 'pending' => false);
        } finally {
            if ($context !== null) {
                $this->leave_neutral($context);
            }
            self::release_row(self::LOCK_OPTION, $token);
        }

        Fullmetrix_Http::report(Fullmetrix_Http::COLLECT, $outcome['ok']);
        if ($outcome['reply'] !== null) {
            self::remember($outcome['reply']['poll'], $outcome['pending']);
        }
        return $outcome;
    }

    protected function pause($seconds) {
        sleep($seconds);
    }

    private function loop() {
        $pass = bin2hex(random_bytes(16));
        $this->last_left = $this->left_ms();
        $body = wp_json_encode(array(
            'v' => 1,
            'pass' => $pass,
            'src' => $this->src,
            'left_ms' => $this->last_left,
            'module_version' => FULLMETRIX_VERSION,
            'platform_version' => defined('WC_VERSION') ? (string) WC_VERSION : '',
            'php_version' => PHP_VERSION,
            'site_url' => self::site_url(),
        ));
        $claimed = $this->send('/collect/claim', 'fm_op=collect.claim', $body, 'application/json', self::CLAIM_TIMEOUT, 'claim');
        $reply = $claimed['reply'];
        if ($reply === null) {
            return array('ok' => false, 'reply' => null, 'pending' => false);
        }

        while ($reply['request'] !== null) {
            if ($this->left_ms() < self::MIN_EXECUTE_MS) {
                return array('ok' => true, 'reply' => $reply, 'pending' => true);
            }
            $page = $this->execute($reply['request']);
            if (function_exists('wp_cache_flush_runtime')) {
                wp_cache_flush_runtime();
            }
            if (!$this->still_connected()) {
                return array('ok' => true, 'reply' => null, 'pending' => false);
            }
            $next = $this->push($reply['request'], $page, $pass);
            if ($next === null) {
                return array('ok' => false, 'reply' => null, 'pending' => false);
            }
            $reply = $next;
        }

        $starved = $reply['poll'] <= self::ACTIVE_POLL && $this->last_left < self::MIN_LEFT_MS;
        return array('ok' => true, 'reply' => $reply, 'pending' => $starved);
    }

    private function execute($request) {
        $op = $request['op'];
        $query = $request['query'];
        try {
            if ($op === 'counts') {
                return self::page(200, (string) wp_json_encode(Fullmetrix_API::counts_payload()), 0, false, '');
            }
            if ($op === 'updated') {
                $payload = Fullmetrix_API::updated_payload(
                    self::param($query, 'type'),
                    self::param($query, 'days'),
                    self::param($query, 'hours'),
                    self::param($query, 'limit'),
                    self::param($query, 'offset')
                );
                return self::page(200, (string) wp_json_encode($payload), count($payload['items']), false, '');
            }
            $entity = strpos($op, self::STREAM_PREFIX) === 0 ? substr($op, strlen(self::STREAM_PREFIX)) : '';
            if (!in_array($entity, self::STREAM_ENTITIES, true)) {
                return self::page(400, (string) wp_json_encode(array('success' => false, 'error' => 'unknown_op')), 0, false, '');
            }
            $from_id = self::param($query, 'from_id');
            $since = self::param($query, 'since');
            $exporter = new Fullmetrix_Fast_Stream_Exporter();
            $result = $exporter->export_page(
                $entity,
                self::param($query, 'sync_type') === 'incremental' ? 'incremental' : 'full',
                $since === '' ? null : $since,
                ctype_digit($from_id) ? $from_id : '0',
                $request['max_bytes'],
                $request['batch'],
                min($request['budget_ms'], $this->left_ms() - self::EXECUTE_MARGIN_MS)
            );
            return self::page(200, $result['body'], $result['count'], $result['more'], $result['cursor']);
        } catch (Fullmetrix_Page_Failed $e) {
            return self::failure($e->getMessage());
        } catch (\Throwable $e) {
            return self::failure('exception');
        }
    }

    private function push($request, $page, $pass) {
        $wire = $page['body'];
        $encoding = 'none';
        if (function_exists('gzencode')) {
            $zipped = gzencode($page['body'], self::GZIP_LEVEL);
            if (is_string($zipped)) {
                $wire = $zipped;
                $encoding = 'gzip';
            }
        }

        for ($attempt = 0; $attempt < 2; $attempt++) {
            if ($attempt > 0) {
                $this->pause(self::RETRY_PAUSE);
            }
            $this->last_left = $this->left_ms();
            $query = self::query_string(array(
                'fm_op' => 'collect.push',
                'rid' => $request['id'],
                'pass' => $pass,
                'src' => $this->src,
                'left_ms' => $this->last_left,
                'status' => $page['status'],
                'enc' => $encoding,
                'count' => $page['count'],
                'more' => $page['more'] ? '1' : '0',
                'cursor' => $page['cursor'],
            ));
            $result = $this->send('/collect/push', $query, $wire, 'application/octet-stream', self::PUSH_TIMEOUT, 'push');
            if ($result['reply'] !== null) {
                return $result['reply'];
            }
            if (!self::retryable($result['status'])) {
                return null;
            }
        }
        return null;
    }

    private function send($path, $query, $body, $content_type, $max_timeout, $kind) {
        $nonce = bin2hex(random_bytes(16));
        $timestamp = Fullmetrix_Signature::now_ms();
        $headers = array(
            Fullmetrix_Signature::HEADER_VERSION => '2',
            Fullmetrix_Signature::HEADER_CODE => $this->code,
            Fullmetrix_Signature::HEADER_TIMESTAMP => $timestamp,
            Fullmetrix_Signature::HEADER_NONCE => $nonce,
            Fullmetrix_Signature::HEADER_SIGNATURE => Fullmetrix_Signature::sign_request($this->secret, 'POST', $query, $timestamp, $nonce, $body),
            'Content-Type' => $content_type,
            'X-Fullmetrix-Plugin-Version' => FULLMETRIX_VERSION,
            'Expect' => '',
        );
        $timeout = max(1, min($max_timeout, (int) ceil($this->left_ms() / 1000) + 10));

        $response = Fullmetrix_Http::request('POST', FULLMETRIX_API_BASE . $path . '?' . $query, array(
            'headers' => $headers,
            'body' => $body,
            'redirection' => 0,
            'sslverify' => true,
        ), $timeout, Fullmetrix_Http::COLLECT);

        if ($response === null || is_wp_error($response)) {
            return array('status' => 0, 'reply' => null);
        }
        $status = (int) wp_remote_retrieve_response_code($response);
        if ($status !== 200) {
            return array('status' => $status, 'reply' => null);
        }
        $text = (string) wp_remote_retrieve_body($response);
        $signed_at = wp_remote_retrieve_header($response, Fullmetrix_Signature::HEADER_TIMESTAMP);
        $signature = wp_remote_retrieve_header($response, Fullmetrix_Signature::HEADER_BODY_SIGNATURE);
        if (!Fullmetrix_Signature::verify_response($this->secret, $nonce, $signed_at, $signature, $text)) {
            return array('status' => 0, 'reply' => null);
        }
        $reply = self::parse_reply(json_decode($text, true), $kind);
        return array('status' => $reply === null ? 0 : 200, 'reply' => $reply);
    }

    private function still_connected() {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name IN (%s, %s)",
            'fullmetrix_connection_code',
            'fullmetrix_registered'
        ), ARRAY_A);
        if (!is_array($rows)) {
            return false;
        }
        $values = array();
        foreach ($rows as $row) {
            $values[$row['option_name']] = (string) $row['option_value'];
        }
        return isset($values['fullmetrix_connection_code'], $values['fullmetrix_registered'])
            && hash_equals($this->code, $values['fullmetrix_connection_code'])
            && $values['fullmetrix_registered'] !== ''
            && $values['fullmetrix_registered'] !== '0';
    }

    private function enter_neutral() {
        $saved = array(
            'user' => get_current_user_id(),
            'locale' => false,
            'customer' => null,
            'swapped' => false,
            'server' => array(),
        );
        foreach (array('HTTPS', 'SERVER_PORT') as $key) {
            $saved['server'][$key] = isset($_SERVER[$key]) ? array(sanitize_text_field(wp_unslash($_SERVER[$key]))) : null;
        }

        wp_set_current_user(0);
        if (function_exists('switch_to_locale')) {
            $saved['locale'] = switch_to_locale(get_locale());
        }
        $neutral = self::neutral_customer();
        if ($neutral !== null) {
            $saved['customer'] = WC()->customer;
            $saved['swapped'] = true;
            WC()->customer = $neutral;
        }

        if (wp_parse_url(self::site_url(), PHP_URL_SCHEME) === 'https') {
            $_SERVER['HTTPS'] = 'on';
        } else {
            unset($_SERVER['HTTPS']);
            if (isset($_SERVER['SERVER_PORT']) && sanitize_text_field(wp_unslash($_SERVER['SERVER_PORT'])) === '443') {
                $_SERVER['SERVER_PORT'] = '80';
            }
        }

        return $saved;
    }

    private function leave_neutral($saved) {
        foreach ($saved['server'] as $key => $value) {
            if ($value === null) {
                unset($_SERVER[$key]);
            } else {
                $_SERVER[$key] = $value[0];
            }
        }
        if ($saved['swapped']) {
            WC()->customer = $saved['customer'];
        }
        if ($saved['locale'] && function_exists('restore_previous_locale')) {
            restore_previous_locale();
        }
        wp_set_current_user($saved['user']);
    }

    private static function neutral_customer() {
        if (!function_exists('WC') || !class_exists('WC_Customer')) {
            return null;
        }
        $wc = WC();
        if (!is_object($wc) || empty($wc->customer) || empty($wc->countries)) {
            return null;
        }
        try {
            $base = $wc->countries;
            $customer = new WC_Customer(0, false);
            $customer->set_billing_location($base->get_base_country(), $base->get_base_state(), $base->get_base_postcode(), $base->get_base_city());
            $customer->set_shipping_location($base->get_base_country(), $base->get_base_state(), $base->get_base_postcode(), $base->get_base_city());
            $customer->set_is_vat_exempt(false);
            return $customer;
        } catch (\Throwable $e) {
            return null;
        }
    }

    public static function follow_up() {
        $state = self::state();
        $now = time();
        if ($state['active'] && $state['due'] <= $now) {
            $delay = 1;
        } elseif ($state['active']) {
            $delay = min(self::BURST_EVERY, $state['due'] - $now);
        } elseif ($now < $state['burst_until']) {
            $delay = self::BURST_EVERY;
        } else {
            return;
        }
        self::schedule_next($delay);
    }

    private static function remember($poll, $pending) {
        $poll = max(self::MIN_POLL, min(self::MAX_POLL, (int) $poll));
        $state = self::state();
        $state['due'] = $pending ? time() : time() + $poll;
        $state['active'] = $pending || $poll <= self::ACTIVE_POLL;
        self::save($state);
    }

    private static function save($state) {
        if (get_option(self::STATE_OPTION) === $state) {
            return;
        }
        update_option(self::STATE_OPTION, $state, false);
    }

    private static function claim_row($name, $ttl) {
        global $wpdb;
        $token = (time() + max(1, (int) $ttl)) . ':' . bin2hex(random_bytes(8));
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $inserted = $wpdb->query($wpdb->prepare(
                "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
                $name,
                $token
            ));
            if ($inserted === 1) {
                return $token;
            }
            $held = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name));
            if (is_string($held) && (int) $held > time()) {
                return null;
            }
            if (is_string($held)) {
                $wpdb->query($wpdb->prepare(
                    "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s",
                    $name,
                    $held
                ));
            }
        }
        return null;
    }

    private static function release_row($name, $token) {
        global $wpdb;
        $wpdb->query($wpdb->prepare(
            "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s",
            $name,
            $token
        ));
    }

    private static function circuit_open() {
        $state = get_option(self::CIRCUIT_OPTION);
        return is_array($state) && isset($state['open_until']) && (int) $state['open_until'] > time();
    }

    private static function site_url() {
        $stored = get_option(self::SITE_OPTION, '');
        return is_string($stored) && $stored !== '' ? $stored : home_url();
    }

    private static function background_source() {
        return PHP_SAPI === 'cli' ? 'cli' : 'cron';
    }

    private static function accepts_priority() {
        try {
            $function = new ReflectionFunction('as_schedule_single_action');
            return $function->getNumberOfParameters() >= 6;
        } catch (\Throwable $e) {
            return false;
        }
    }

    private static function retryable($status) {
        return $status === 0 || $status === 429 || $status >= 500;
    }

    private static function parse_reply($data, $kind) {
        if (!is_array($data) || !isset($data['v'], $data['kind'], $data['poll_after_s']) || $data['v'] !== 1 || $data['kind'] !== $kind || !is_int($data['poll_after_s'])) {
            return null;
        }
        $request = array_key_exists('request', $data) ? $data['request'] : null;
        if ($request !== null && !self::valid_request($request)) {
            return null;
        }
        return array('request' => $request, 'poll' => $data['poll_after_s']);
    }

    private static function valid_request($request) {
        if (!is_array($request) || !isset($request['id'], $request['op'], $request['max_bytes'], $request['batch'], $request['budget_ms'])) {
            return false;
        }
        if (!is_string($request['id']) || $request['id'] === '' || strlen($request['id']) > 120 || !is_string($request['op'])) {
            return false;
        }
        if (!isset($request['query']) || !is_array($request['query'])) {
            return false;
        }
        return is_int($request['max_bytes']) && is_int($request['batch']) && is_int($request['budget_ms']);
    }

    private static function param($query, $name) {
        return isset($query[$name]) && is_scalar($query[$name]) ? (string) $query[$name] : '';
    }

    private static function page($status, $body, $count, $more, $cursor) {
        return array('status' => $status, 'body' => $body, 'count' => (int) $count, 'more' => (bool) $more, 'cursor' => (string) $cursor);
    }

    private static function failure($code) {
        return self::page(500, (string) wp_json_encode(array('success' => false, 'error' => $code)), 0, true, '');
    }

    private static function query_string($params) {
        $parts = array();
        foreach ($params as $name => $value) {
            $parts[] = rawurlencode($name) . '=' . rawurlencode((string) $value);
        }
        return implode('&', $parts);
    }

    private function left_ms() {
        return max(0, (int) round(($this->deadline - microtime(true)) * 1000));
    }
}
