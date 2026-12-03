<?php
/**
 * Test helpers: save options before a qa test and put them back after it,
 * value and autoload flag both. An option that did not exist is deleted.
 * Included by qa tests; not loaded by the plugin.
 */
if (!defined('ABSPATH')) {
    exit;
}

/** Raw autoload column of an option row (on, off, auto, yes, ...), or null when there is no row. */
function qa_opt_autoload_raw($name)
{
    global $wpdb;
    return $wpdb->get_var($wpdb->prepare("SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", $name));
}

/** Autoload flag of an option row as true/false, or null when there is no row. */
function qa_opt_autoload($name)
{
    $a = qa_opt_autoload_raw($name);
    if ($a === null) {
        return null;
    }
    $on = function_exists('wp_autoload_values_to_autoload') ? wp_autoload_values_to_autoload() : ['yes'];
    return in_array($a, $on, true);
}

/** [name => ['v' => value or null, 'a' => autoload flag or null, 'r' => raw autoload column or null]] */
function qa_opt_snapshot(array $names)
{
    $snap = [];
    foreach ($names as $name) {
        wp_cache_delete($name, 'options');
        $snap[$name] = ['v' => get_option($name, null), 'a' => qa_opt_autoload($name), 'r' => qa_opt_autoload_raw($name)];
    }
    return $snap;
}

/** Names whose value or raw autoload column differs from the snapshot. */
function qa_opt_left(array $snap, array $skip = [])
{
    $left = [];
    foreach ($snap as $name => $s) {
        if (in_array($name, $skip, true)) {
            continue;
        }
        wp_cache_delete($name, 'options');
        if (get_option($name, null) !== $s['v'] || qa_opt_autoload_raw($name) !== $s['r']) {
            $left[] = $name;
        }
    }
    return $left;
}

/** Put every option in the snapshot back (except $skip); rewrites only rows that differ. */
function qa_opt_restore(array $snap, array $skip = [])
{
    global $wpdb;
    foreach (qa_opt_left($snap, $skip) as $name) {
        $s = $snap[$name];
        delete_option($name);
        if ($s['v'] === null) {
            continue;
        }
        add_option($name, $s['v'], '', $s['a']);
        // add_option() writes on/off; put back the exact column (e.g. auto).
        if ($s['r'] !== null && qa_opt_autoload_raw($name) !== $s['r']) {
            $wpdb->update($wpdb->options, ['autoload' => $s['r']], ['option_name' => $name]);
            wp_cache_delete('alloptions', 'options');
            wp_cache_delete($name, 'options');
        }
    }
}
