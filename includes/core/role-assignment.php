<?php

if (!defined('ABSPATH')) {
    exit;
}

// User meta listing the roles this plugin added to the user (see S7 notes below).
if (!defined('IAL_REG_ADDED_ROLES_META')) {
    define('IAL_REG_ADDED_ROLES_META', '_ial_reg_added_roles');
}

/**
 * Capabilities that open the back office. A role holding any of them is never
 * handed out by a product, whoever configured it: registering a serial must not
 * be a way to become an editor, a shop manager or an administrator.
 */
function ial_backoffice_capabilities()
{
    return array(
        'edit_posts',
        'manage_options',
        'manage_woocommerce',
        'edit_shop_orders',
        'edit_users',
        'promote_users',
        'list_users',
        'delete_users',
        'create_users',
        'install_plugins',
        'activate_plugins',
        'edit_theme_options',
        'unfiltered_html',
    );
}

/**
 * Can a product hand out this role? Only if it exists and grants none of the
 * back-office capabilities.
 */
function ial_role_is_assignable($role_key)
{
    $role = get_role($role_key);
    if (!$role) {
        return false;
    }

    foreach (ial_backoffice_capabilities() as $cap) {
        if ($role->has_cap($cap)) {
            return false;
        }
    }

    return true;
}

/**
 * Reduce a list of role keys to the ones a product may assign: existing roles
 * without back-office capabilities, sanitized and de-duplicated.
 */
function ial_filter_assignable_roles($roles)
{
    if (!is_array($roles)) {
        return array();
    }

    $valid_role_keys = array_keys(wp_roles()->get_names());
    $clean           = array();

    foreach ($roles as $role_key) {
        if (!is_scalar($role_key)) {
            continue;
        }
        $role_key = sanitize_key($role_key);
        if ($role_key && in_array($role_key, $valid_role_keys, true) && ial_role_is_assignable($role_key)) {
            $clean[] = $role_key;
        }
    }

    return array_values(array_unique($clean));
}

/*
 * Which roles did this plugin add?
 *
 * WordPress does not record where a role came from, so a role a product hands
 * out can also have been given by something else (a role changer on purchase,
 * an admin). Since 3.9.0 the roles this plugin adds are listed in the user meta
 * IAL_REG_ADDED_ROLES_META, and unbinding only takes back roles on that list.
 *
 * Users from before 3.9.0 have no list. Until the plugin first records one for
 * them, unbinding keeps the old behaviour and removes the product's roles, so
 * nothing they got from a registration is left behind. The first time a list
 * is written for them it is seeded with what that old behaviour would have
 * removed: the roles they hold that are configured on products they had
 * already registered.
 */

/**
 * Roles recorded as added by this plugin, or null when the user predates the
 * record.
 */
function ial_get_plugin_added_roles($user_id)
{
    $user_id = (int) $user_id;
    if (!$user_id || !metadata_exists('user', $user_id, IAL_REG_ADDED_ROLES_META)) {
        return null;
    }

    $roles = get_user_meta($user_id, IAL_REG_ADDED_ROLES_META, true);

    return is_array($roles) ? array_values(array_filter(array_map('sanitize_key', $roles))) : array();
}

/**
 * The recorded list, or the seed for a user who has none yet: roles they hold
 * that are configured on products they had registered before this operation.
 *
 * @param WP_User $user
 * @param int     $exclude_serial_id Serial being registered right now, so that
 *                                   its product does not count as a past one.
 */
function ial_plugin_added_roles_or_seed($user, $exclude_serial_id = 0)
{
    $recorded = ial_get_plugin_added_roles($user->ID);
    if (is_array($recorded)) {
        return $recorded;
    }

    $seed = array();
    foreach (ial_user_registered_product_ids($user->ID, $exclude_serial_id) as $pid) {
        foreach (ial_filter_assignable_roles(get_post_meta($pid, 'assign_roles', true)) as $role_key) {
            if (in_array($role_key, (array) $user->roles, true)) {
                $seed[] = $role_key;
            }
        }
    }

    return array_values(array_unique($seed));
}

/**
 * Store the list, keeping only roles the user actually holds.
 *
 * @param WP_User $user
 * @param array   $roles
 */
function ial_set_plugin_added_roles($user, $roles)
{
    $roles = array_values(array_unique(array_intersect((array) $roles, (array) $user->roles)));
    update_user_meta($user->ID, IAL_REG_ADDED_ROLES_META, $roles);
}

/**
 * Product IDs the user has a registered serial of, optionally leaving one
 * serial out.
 */
function ial_user_registered_product_ids($user_id, $exclude_serial_id = 0)
{
    global $wpdb;
    $user_id = (int) $user_id;
    if (!$user_id) {
        return array();
    }

    $ids = $wpdb->get_col($wpdb->prepare(
        "SELECT DISTINCT pm_prod.meta_value
           FROM {$wpdb->posts} s
           JOIN {$wpdb->postmeta} sm_uid  ON sm_uid.post_id  = s.ID AND sm_uid.meta_key  = 'uid' AND sm_uid.meta_value = %d
           JOIN {$wpdb->postmeta} sm_prod ON sm_prod.post_id = s.ID AND sm_prod.meta_key = 'production'
           JOIN {$wpdb->postmeta} pm_prod ON pm_prod.post_id = sm_prod.meta_value AND pm_prod.meta_key = 'product'
          WHERE s.post_type   = 'ial_serial'
            AND s.post_status = 'publish'
            AND s.ID <> %d",
        $user_id,
        (int) $exclude_serial_id
    ));

    return array_filter(array_map('intval', (array) $ids));
}

/**
 * Assign configured roles to a user when they successfully register a serial.
 *
 * Hooks into the existing `ial_user_registered_product` action fired from the
 * frontend registration form. Reads the `assign_roles` meta from the product
 * and adds each role to the user (additive — existing roles are preserved).
 * Roles with back-office capabilities are skipped, and the roles actually
 * added are recorded so that unbinding only takes back those.
 *
 * After role assignment, fires the public action `ial_user_product_registered`
 * for third-party extensions.
 */
add_action('ial_user_registered_product', 'ial_assign_roles_on_registration', 10, 3);
function ial_assign_roles_on_registration($serial_id, $user_id, $product_id)
{
    $user_id    = (int) $user_id;
    $product_id = (int) $product_id;

    if (!$user_id || !$product_id) {
        return;
    }

    $user = get_userdata($user_id);
    if (!$user) {
        return;
    }

    $roles_to_assign = ial_filter_assignable_roles(get_post_meta($product_id, 'assign_roles', true));

    // Written on every registration, so a user starts being tracked the first
    // time they register anything, before any role decision depends on it.
    $added_by_plugin = ial_plugin_added_roles_or_seed($user, (int) $serial_id);

    foreach ($roles_to_assign as $role_key) {
        // Already held: from an earlier registration or from somewhere else.
        // Either way there is nothing to add, and nothing new to claim.
        if (in_array($role_key, (array) $user->roles, true)) {
            continue;
        }
        $user->add_role($role_key);
        $added_by_plugin[] = $role_key;
    }

    ial_set_plugin_added_roles($user, $added_by_plugin);

    /**
     * Fires after a user has registered a serial of a product and any
     * configured roles have been assigned.
     *
     * @param int $user_id        ID of the user who completed the registration.
     * @param int $ial_product_id ID of the `ial_product` whose serial was registered.
     */
    do_action('ial_user_product_registered', $user_id, $product_id);
}

/**
 * Remove roles configured on a product from a user, but only if the user
 * does not still hold the role through a serial they still have registered.
 *
 * Defensive: only touches roles that are *currently configured* on the
 * unbinding product, and of those only the ones this plugin recorded adding
 * (users from before that record keep the old behaviour, see above). Roles
 * with back-office capabilities are never taken away: the plugin no longer
 * hands them out, and removing one could lock a member of staff out.
 */
add_action('ial_user_unbound_product', 'ial_remove_roles_on_unbind', 10, 4);
function ial_remove_roles_on_unbind($serial_id, $user_id, $product_id, $motivo)
{
    $user_id    = (int) $user_id;
    $product_id = (int) $product_id;
    if (!$user_id || !$product_id) {
        return;
    }

    $user = get_userdata($user_id);
    if (!$user) {
        return;
    }

    $roles_on_product = ial_filter_assignable_roles(get_post_meta($product_id, 'assign_roles', true));
    if (empty($roles_on_product)) {
        return;
    }

    // null: the user predates the record, so every configured role is fair game.
    $added_by_plugin = ial_get_plugin_added_roles($user_id);
    $record_changed  = false;

    foreach ($roles_on_product as $role_key) {
        if (is_array($added_by_plugin) && !in_array($role_key, $added_by_plugin, true)) {
            continue; // Given by something else: not ours to take back.
        }
        // Skip if the user still gets this role via a serial they still hold.
        if (function_exists('ial_user_other_products_with_role')
            && ial_user_other_products_with_role($user_id, $role_key, $product_id)) {
            continue;
        }
        $user->remove_role($role_key);

        if (is_array($added_by_plugin)) {
            $added_by_plugin = array_values(array_diff($added_by_plugin, array($role_key)));
            $record_changed  = true;
        }
    }

    if ($record_changed) {
        ial_set_plugin_added_roles($user, $added_by_plugin);
    }
}

/**
 * Count serials of a product, broken down by registration state.
 * Returns array('registered' => N, 'unregistered' => M, 'total' => N+M).
 */
function ial_count_product_serials_by_state($product_id)
{
    global $wpdb;
    $product_id = (int) $product_id;
    $out = array('registered' => 0, 'unregistered' => 0, 'total' => 0);
    if (!$product_id) {
        return $out;
    }

    $rows = $wpdb->get_results($wpdb->prepare(
        "SELECT (CASE WHEN sm_uid.meta_value IS NOT NULL AND sm_uid.meta_value <> '' THEN 1 ELSE 0 END) AS is_registered,
                COUNT(*) AS c
           FROM {$wpdb->posts} s
           JOIN {$wpdb->postmeta} sm_prod ON sm_prod.post_id = s.ID AND sm_prod.meta_key = 'production'
           JOIN {$wpdb->postmeta} pm_prod ON pm_prod.post_id = sm_prod.meta_value AND pm_prod.meta_key = 'product'
      LEFT JOIN {$wpdb->postmeta} sm_uid  ON sm_uid.post_id  = s.ID AND sm_uid.meta_key  = 'uid'
          WHERE s.post_type = 'ial_serial'
            AND s.post_status = 'publish'
            AND pm_prod.meta_value = %d
       GROUP BY is_registered",
        $product_id
    ));

    foreach ((array) $rows as $row) {
        if ((int) $row->is_registered === 1) {
            $out['registered'] = (int) $row->c;
        } else {
            $out['unregistered'] = (int) $row->c;
        }
    }
    $out['total'] = $out['registered'] + $out['unregistered'];
    return $out;
}

/**
 * Apply the currently-configured roles of a product to every user who has
 * registered a serial of it. Idempotent: skips role assignments already in
 * place. Returns stats.
 */
function ial_apply_roles_to_product_registrations($product_id)
{
    global $wpdb;
    $product_id = (int) $product_id;
    $result = array(
        'users_total'      => 0,
        'users_updated'    => 0,
        'roles_added'      => 0,
        'roles_configured' => array(),
    );
    if (!$product_id) {
        return $result;
    }

    // Existing roles without back-office capabilities only.
    $roles_filtered = ial_filter_assignable_roles(get_post_meta($product_id, 'assign_roles', true));
    if (empty($roles_filtered)) {
        return $result;
    }
    $result['roles_configured'] = $roles_filtered;

    // Distinct user IDs that registered any serial of this product.
    $user_ids = $wpdb->get_col($wpdb->prepare(
        "SELECT DISTINCT sm_uid.meta_value
           FROM {$wpdb->posts} s
           JOIN {$wpdb->postmeta} sm_prod ON sm_prod.post_id = s.ID AND sm_prod.meta_key = 'production'
           JOIN {$wpdb->postmeta} pm_prod ON pm_prod.post_id = sm_prod.meta_value AND pm_prod.meta_key = 'product'
           JOIN {$wpdb->postmeta} sm_uid  ON sm_uid.post_id  = s.ID AND sm_uid.meta_key  = 'uid'
          WHERE s.post_type = 'ial_serial'
            AND s.post_status = 'publish'
            AND pm_prod.meta_value = %d
            AND sm_uid.meta_value <> ''",
        $product_id
    ));

    $result['users_total'] = count($user_ids);

    foreach ($user_ids as $uid) {
        $uid = (int) $uid;
        if (!$uid) {
            continue;
        }
        $user = get_userdata($uid);
        if (!$user) {
            continue;
        }
        $added_for_user  = 0;
        $added_by_plugin = null;
        foreach ($roles_filtered as $role_key) {
            if (!in_array($role_key, (array) $user->roles, true)) {
                // Read (or seed) the record before the first change.
                if ($added_by_plugin === null) {
                    $added_by_plugin = ial_plugin_added_roles_or_seed($user);
                }
                $user->add_role($role_key);
                $added_by_plugin[] = $role_key;
                $added_for_user++;
            }
        }
        if ($added_for_user > 0) {
            ial_set_plugin_added_roles($user, $added_by_plugin);
            $result['users_updated']++;
            $result['roles_added'] += $added_for_user;
        }
    }

    return $result;
}

/**
 * AJAX endpoint for the "Apply current roles to existing registrations"
 * button on the Product edit screen.
 */
add_action('wp_ajax_ial_apply_roles_retroactively', 'ial_ajax_apply_roles_retroactively');
function ial_ajax_apply_roles_retroactively()
{
    $product_id = isset($_POST['product_id']) ? (int) $_POST['product_id'] : 0;

    if (!$product_id || !current_user_can('manage_woocommerce') || !current_user_can('edit_post', $product_id)) {
        wp_send_json_error(array('message' => __('You do not have permission to perform this action.', 'ial-reg')), 403);
    }

    check_ajax_referer('ial_apply_roles_' . $product_id, 'nonce');

    $stats = ial_apply_roles_to_product_registrations($product_id);
    wp_send_json_success($stats);
}
