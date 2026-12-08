<?php
/**
 * WordPress Ultimate Cache Purge Pro - PHP Web Version
 * 
 * Cara pakai:
 * 1. Simpan file ini sebagai wp-purge-cache.php di root WordPress
 * 2. Akses via browser: https://domain.com/wp-purge-cache.php
 * 3. HAPUS file ini setelah selesai digunakan (keamanan!)
 */

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-cache, no-store, must-revalidate');
header('X-Robots-Tag: noindex, nofollow');

$WP_PATH = __DIR__;
$IS_CLI  = (php_sapi_name() === 'cli');

// Cek WordPress
if (!file_exists($WP_PATH . '/wp-config.php')) {
    die('Error: WordPress tidak ditemukan di path ini.');
}

require_once $WP_PATH . '/wp-load.php';

$SITE_URL       = get_option('siteurl');
$SITE_URL_CLEAN = preg_replace('#^https?://#', '', rtrim($SITE_URL, '/'));

// ==============================================
// HELPER FUNCTIONS
// ==============================================
function out($msg, $type = 'info') {
    static $is_browser = null;
    if ($is_browser === null) {
        $is_browser = (php_sapi_name() !== 'cli');
    }

    if ($is_browser) {
        $colors = [
            'info'    => '#333',
            'success' => '#0a7d2b',
            'warning' => '#b8860b',
            'error'   => '#c0392b',
            'title'   => '#1a5490',
        ];
        $color = $colors[$type] ?? '#333';
        echo '<div style="color:' . $color . '; font-family: monospace; margin: 2px 0;">' . htmlspecialchars($msg) . '</div>';
    } else {
        echo $msg . PHP_EOL;
    }
    @flush();
    @ob_flush();
}

function out_ok($msg)   { out('  ✓ ' . $msg, 'success'); }
function out_fail($msg) { out('  ✗ ' . $msg, 'error'); }

function purge_dir($dir) {
    if (!is_dir($dir)) return false;
    $files   = glob($dir . '*');
    $success = true;
    foreach ($files as $file) {
        if (is_file($file) || is_link($file)) {
            $success = @unlink($file) && $success;
        } elseif (is_dir($file)) {
            $success = delete_dir_recursive($file) && $success;
        }
    }
    return $success;
}

function delete_dir_recursive($dir) {
    if (!is_dir($dir)) return false;
    $files   = array_diff(scandir($dir), ['.', '..']);
    $success = true;
    foreach ($files as $file) {
        $path = $dir . DIRECTORY_SEPARATOR . $file;
        if (is_dir($path) && !is_link($path)) {
            $success = delete_dir_recursive($path) && $success;
        } else {
            $success = @unlink($path) && $success;
        }
    }
    return @rmdir($dir) && $success;
}

function is_plugin_active_safe($plugin_slug) {
    $active_plugins = (array) get_option('active_plugins', []);
    foreach ($active_plugins as $plugin) {
        if (strpos($plugin, $plugin_slug . '/') === 0 || $plugin === $plugin_slug . '.php') {
            return true;
        }
    }
    if (is_multisite()) {
        $network_plugins = (array) get_site_option('active_sitewide_plugins', []);
        foreach ($network_plugins as $plugin => $ts) {
            if (strpos($plugin, $plugin_slug . '/') === 0 || $plugin === $plugin_slug . '.php') {
                return true;
            }
        }
    }
    return false;
}

// ==============================================
// FUNGSI UTAMA
// ==============================================
function purge_all_wp_cache() {
    global $WP_PATH, $SITE_URL, $SITE_URL_CLEAN;

    out('==============================================', 'title');
    out(' WORDPRESS ULTIMATE CACHE PURGE PRO (PHP)', 'title');
    out(' Tanggal: ' . date('Y-m-d H:i:s'), 'info');
    out(' Situs: ' . $SITE_URL, 'info');
    out('==============================================', 'title');
    out('');

    purge_wp_core_cache();
    purge_object_cache();
    purge_plugin_cache();
    purge_server_cache();
    purge_cdn_cache();
    purge_browser_cache();

    out('');
    out('==============================================', 'title');
    out(' SEMUA CACHE TELAH DIBERSIHKAN!', 'success');
    out(' Konten terbaru sekarang seharusnya terlihat.', 'info');
    out('==============================================', 'title');
}

// 1. WordPress Core Cache
function purge_wp_core_cache() {
    global $WP_PATH;

    out('[1] Membersihkan WordPress Core Cache...', 'title');

    global $wpdb;
    $wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE '_transient_%' OR option_name LIKE '_site_transient_%'");
    $wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE '_transient_timeout_%' OR option_name LIKE '_site_transient_timeout_%'");
    wp_cache_flush();
    out_ok('Transients cleared');

    flush_rewrite_rules(false);
    out_ok('Rewrite rules flushed');

    $cache_dir = $WP_PATH . '/wp-content/cache/';
    if (is_dir($cache_dir)) {
        if (purge_dir($cache_dir)) {
            out_ok('Cache files removed');
        } else {
            out_fail('Gagal menghapus beberapa file cache');
        }
    } else {
        out('  - Direktori cache tidak ditemukan', 'warning');
    }
}

// 2. Object Cache
function purge_object_cache() {
    global $WP_PATH;

    out('[2] Membersihkan Object Cache...', 'title');

    wp_cache_flush();
    out_ok('WordPress object cache flushed');

    if (is_plugin_active_safe('redis-cache')) {
        wp_cache_flush();
        out_ok('Redis cache flushed');
    }

    $object_cache_file = $WP_PATH . '/wp-content/object-cache.php';
    if (file_exists($object_cache_file)) {
        $backup = $object_cache_file . '.backup-' . date('YmdHis');
        if (@rename($object_cache_file, $backup)) {
            out_ok('object-cache.php dinonaktifkan (backup: ' . basename($backup) . ')');
        } else {
            out_fail('Gagal menonaktifkan object-cache.php');
        }
    }
}

// 3. Plugin Cache
function purge_plugin_cache() {
    global $WP_PATH;

    out('[3] Membersihkan Plugin Cache...', 'title');

    // WP Rocket
    if (is_plugin_active_safe('wp-rocket')) {
        if (function_exists('rocket_clean_domain')) {
            rocket_clean_domain();
            out_ok('WP Rocket cache cleared');
        } elseif (function_exists('rocket_clean_files')) {
            rocket_clean_files(home_url());
            out_ok('WP Rocket cache cleared');
        } else {
            $dir = $WP_PATH . '/wp-content/cache/wp-rocket/';
            if (is_dir($dir) && purge_dir($dir)) {
                out_ok('WP Rocket cache dir cleared');
            } else {
                out_fail('WP Rocket cache tidak bisa dibersihkan');
            }
        }
    }

    // W3 Total Cache
    if (is_plugin_active_safe('w3-total-cache')) {
        if (function_exists('w3tc_flush_all')) {
            w3tc_flush_all();
            out_ok('W3 Total Cache cleared');
        } else {
            $dir = $WP_PATH . '/wp-content/cache/';
            if (is_dir($dir) && purge_dir($dir)) {
                out_ok('W3TC cache dir cleared');
            }
        }
    }

    // LiteSpeed Cache
    if (is_plugin_active_safe('litespeed-cache')) {
        if (class_exists('LiteSpeed_Cache_API')) {
            LiteSpeed_Cache_API::purge_all();
            out_ok('LiteSpeed Cache cleared');
        } elseif (has_action('litespeed_purge_all')) {
            do_action('litespeed_purge_all');
            out_ok('LiteSpeed Cache cleared (via action)');
        } else {
            $dir = $WP_PATH . '/wp-content/litespeed/';
            if (is_dir($dir) && purge_dir($dir)) {
                out_ok('LiteSpeed cache dir cleared');
            }
        }
    }

    // Autoptimize
    if (is_plugin_active_safe('autoptimize')) {
        $dir = $WP_PATH . '/wp-content/cache/autoptimize/';
        if (is_dir($dir) && purge_dir($dir)) {
            out_ok('Autoptimize cache cleared');
        } else {
            out_fail('Autoptimize cache dir tidak ditemukan');
        }
    }

    // WP Super Cache
    if (is_plugin_active_safe('wp-super-cache')) {
        if (function_exists('wp_cache_clear_cache')) {
            wp_cache_clear_cache();
            out_ok('WP Super Cache cleared');
        } else {
            $dir = $WP_PATH . '/wp-content/cache/supercache/';
            if (is_dir($dir) && purge_dir($dir)) {
                out_ok('WP Super Cache dir cleared');
            }
        }
    }

    // Cloudflare (plugin resmi)
    if (is_plugin_active_safe('cloudflare')) {
        if (has_action('cloudflare_purge_everything')) {
            do_action('cloudflare_purge_everything');
            out_ok('Cloudflare cache purged');
        } else {
            out('  - Cloudflare plugin aktif, purge via action tidak tersedia', 'warning');
        }
    }

    // WP Fastest Cache
    if (is_plugin_active_safe('wp-fastest-cache')) {
        $dir = $WP_PATH . '/wp-content/cache/all/';
        if (is_dir($dir) && purge_dir($dir)) {
            out_ok('WP Fastest Cache cleared');
        }
    }

    // Cache Enabler
    if (is_plugin_active_safe('cache-enabler')) {
        $dir = $WP_PATH . '/wp-content/cache/cache-enabler/';
        if (is_dir($dir) && purge_dir($dir)) {
            out_ok('Cache Enabler cleared');
        }
    }
}

// 4. Server-Level Cache
function purge_server_cache() {
    out('[4] Membersihkan Server-Level Cache...', 'title');

    if (function_exists('opcache_reset')) {
        if (@opcache_reset()) {
            out_ok('OPcache reset');
        } else {
            out('  - OPcache reset gagal (mungkin restriction)', 'warning');
        }
    } else {
        out('  - OPcache tidak tersedia', 'warning');
    }

    if (function_exists('apcu_clear_cache')) {
        if (@apcu_clear_cache()) {
            out_ok('APCu cache cleared');
        }
    }

    if (function_exists('shell_exec')) {
        if (@shell_exec('command -v nginx 2>/dev/null')) {
            @shell_exec('sudo service nginx reload 2>&1');
            out_ok('Nginx reload attempted');
        }
        if (@shell_exec('command -v apachectl 2>/dev/null')) {
            @shell_exec('sudo apachectl graceful 2>&1');
            out_ok('Apache graceful attempted');
        }
        if (@shell_exec('command -v varnishadm 2>/dev/null')) {
            @shell_exec('sudo varnishadm "ban req.url ~ /" 2>&1');
            out_ok('Varnish cache banned');
        }
    } else {
        out('  - shell_exec tidak tersedia, skip server-level commands', 'warning');
    }
}

// 5. CDN Cache
function purge_cdn_cache() {
    global $SITE_URL, $SITE_URL_CLEAN;

    out('[5] Membersihkan CDN Cache...', 'title');

    $userAgent = "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/91.0.4472.124 Safari/537.36";
    $purgeUrl  = (strpos($SITE_URL, 'https://') === 0) ? $SITE_URL : 'https://' . $SITE_URL_CLEAN;

    $headers = [
        'Host: ' . $SITE_URL_CLEAN,
        'User-Agent: ' . $userAgent,
        'Cache-Tag: *',
        'X-Purge-Method: wildcard',
    ];

    $ch = curl_init($purgeUrl);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST  => 'PURGE',
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 10,
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => false,
    ]);
    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err      = curl_error($ch);
    curl_close($ch);

    if ($response !== false && $httpCode >= 200 && $httpCode < 400) {
        out_ok('CDN cache purge sent (HTTP ' . $httpCode . ')');
    } else {
        out('  - CDN purge tidak direspons CDN (HTTP ' . $httpCode . ')' . ($err ? ' Error: ' . $err : ''), 'warning');
    }
}

// 6. Browser Cache
function purge_browser_cache() {
    global $WP_PATH;

    out('[6] Membersihkan Browser Cache...', 'title');

    $newVersion = time();
    update_option('asset_version', $newVersion);
    out_ok('Asset version updated to ' . $newVersion);

    $htaccess = $WP_PATH . '/.htaccess';
    if (file_exists($htaccess) && is_writable($htaccess)) {
        $content = file_get_contents($htaccess);
        $content = preg_replace('/^Header set Cache-Control.*$/m', '', $content);
        $content = rtrim($content) . "\n" . 'Header set Cache-Control "no-cache, must-revalidate"' . "\n";
        if (@file_put_contents($htaccess, $content)) {
            out_ok('Cache-Control header updated di .htaccess');
        } else {
            out_fail('Gagal update .htaccess');
        }
    } else {
        out('  - .htaccess tidak writable, skip header update', 'warning');
    }
}

// ==============================================
// EKSEKUSI
// ==============================================
if (!$IS_CLI) {
    echo '<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex, nofollow">
<title>WP Ultimate Cache Purge Pro</title>
<style>
    body { background: #f4f6f8; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; padding: 20px; }
    .container { max-width: 900px; margin: 0 auto; background: #fff; border-radius: 8px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); padding: 24px; }
    h1 { color: #1a5490; border-bottom: 2px solid #1a5490; padding-bottom: 10px; }
    .warning { background: #fff3cd; border-left: 4px solid #ffc107; padding: 12px; margin: 15px 0; border-radius: 4px; color: #856404; }
    .footer { margin-top: 20px; padding-top: 15px; border-top: 1px solid #ddd; font-size: 12px; color: #888; text-align: center; }
</style>
</head>
<body>
<div class="container">
<h1>🧹 WordPress Ultimate Cache Purge Pro</h1>
<div class="warning">
    ⚠️ <strong>PENTING:</strong> Hapus file ini setelah selesai digunakan untuk keamanan!
</div>
<div id="output">';
}

purge_all_wp_cache();

if (!$IS_CLI) {
    echo '</div>
<div class="footer">
    Selesai pada ' . date('Y-m-d H:i:s') . ' &middot; Hapus file ini sekarang!
</div>
</div>
</body>
</html>';
}