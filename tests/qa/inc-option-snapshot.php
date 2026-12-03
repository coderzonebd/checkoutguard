<?php
/**
 * Test helpers: save options before a qa test and put them back after it,
 * value and autoload flag both. An option that did not exist is deleted.
 * Included by qa tests; not loaded by the plugin.
 */
if (!defined('ABSPATH')) {
    exit;
}

/** Autoload flag of an option row as true/false, or null when there is no row. */
function qa_opt_autoload($name)
{
    global $wpdb;
    $a = $wpdb->get_var($wpdb->prepare("SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", $name));
    if ($a === null) {
        return null;
    }
    $on = function_exists('wp_autoload_values_to_autoload') ? wp_autoload_values_to_autoload() : ['yes'];
    return in_array($a, $on, true);
}

/** [name => ['v' => value or null, 'a' => autoload or null]] */
function qa_opt_snapshot(array $names)
{
    $snap = [];
    foreach ($names as $name) {
        wp_cache_delete($name, 'options');
        $snap[$name] = ['v' => get_option($name, null), 'a' => qa_opt_autoload($name)];
    }
    return $snap;
}

/** Names whose value or autoload flag differs from the snapshot. */
function qa_opt_left(array $snap, array $skip = [])
{
    $left = [];
    foreach ($snap as $name => $s) {
        if (in_array($name, $skip, true)) {
            continue;
        }
        wp_cache_delete($name, 'options');
        if (get_option($name, null) !== $s['v'] || qa_opt_autoload($name) !== $s['a']) {
            $left[] = $name;
        }
    }
    return $left;
}

/** Put every option in the snapshot back (except $skip); rewrites only rows that differ. */
function qa_opt_restore(array $snap, array $skip = [])
{
    foreach (qa_opt_left($snap, $skip) as $name) {
        $s = $snap[$name];
        delete_option($name);
        if ($s['v'] !== null) {
            add_option($name, $s['v'], '', $s['a']);
        }
    }
}
