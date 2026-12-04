<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Personal data export and erasure (Tools → Export Personal Data / Erase
 * Personal Data).
 *
 * What a customer leaves on a serial: the name, purchase date and seller they
 * typed when registering, the link to their account (`uid`) and, once they
 * unbind, an audit block in the serial's notes with their account ID, email,
 * the reason they gave and the registration data moved there.
 *
 * Erasing anonymises all of that but never deletes a serial, and registered
 * serials stay linked to the account: clearing `uid` would release the unit
 * for anyone to register, which is the owner's call, not an erasure's.
 */

add_filter('wp_privacy_personal_data_exporters', 'ial_register_privacy_exporter');
function ial_register_privacy_exporter($exporters)
{
    $exporters['wp-product-serials'] = array(
        'exporter_friendly_name' => __('Product serials', 'ial-reg'),
        'callback'               => 'ial_privacy_export_serials',
    );
    return $exporters;
}

add_filter('wp_privacy_personal_data_erasers', 'ial_register_privacy_eraser');
function ial_register_privacy_eraser($erasers)
{
    $erasers['wp-product-serials'] = array(
        'eraser_friendly_name' => __('Product serials', 'ial-reg'),
        'callback'             => 'ial_privacy_erase_serials',
    );
    return $erasers;
}

/**
 * Who the request is about: the email, plus the account ID when one exists.
 */
function ial_privacy_subject($email_address)
{
    $email = trim((string) $email_address);
    $user  = $email !== '' ? get_user_by('email', $email) : false;

    return array(
        'email'   => $email,
        'user_id' => $user ? (int) $user->ID : 0,
    );
}

/**
 * Serials the subject owns (`uid`), and every serial whose notes mention them:
 * their email, or the "(ID n," of an unbind audit line.
 *
 * @return array{owned: int[], all: int[]}
 */
function ial_privacy_find_serials($subject)
{
    global $wpdb;

    $owned = array();
    if ($subject['user_id']) {
        $owned = $wpdb->get_col($wpdb->prepare(
            "SELECT s.ID
               FROM {$wpdb->posts} s
               JOIN {$wpdb->postmeta} m ON m.post_id = s.ID AND m.meta_key = 'uid'
              WHERE s.post_type = 'ial_serial'
                AND m.meta_value = %s",
            (string) $subject['user_id']
        ));
    }

    $likes = array();
    if ($subject['email'] !== '') {
        $likes[] = '%' . $wpdb->esc_like($subject['email']) . '%';
    }
    if ($subject['user_id']) {
        $likes[] = '%' . $wpdb->esc_like('(ID ' . $subject['user_id'] . ',') . '%';
    }

    $noted = array();
    if (!empty($likes)) {
        $where = implode(' OR ', array_fill(0, count($likes), 'm.meta_value LIKE %s'));
        $noted = $wpdb->get_col($wpdb->prepare(
            "SELECT DISTINCT s.ID
               FROM {$wpdb->posts} s
               JOIN {$wpdb->postmeta} m ON m.post_id = s.ID AND m.meta_key = 'notes'
              WHERE s.post_type = 'ial_serial'
                AND ($where)",
            $likes
        ));
    }

    $owned = array_map('intval', (array) $owned);
    $all   = array_values(array_unique(array_merge($owned, array_map('intval', (array) $noted))));
    sort($all);

    return array('owned' => $owned, 'all' => $all);
}

/**
 * An unbind audit block as ial_unbind_serial() writes it:
 * "[date] Desvinculado por el usuario (ID n, email). Motivo: …", with the
 * optional "Registro anterior: …" line, up to the next blank line.
 *
 * Groups: 1 date and label, 2 account ID, 3 email, 4 ". Motivo:", 5 the rest.
 */
function ial_privacy_audit_regex()
{
    return '/^(\[[^\]\r\n]*\] ' . preg_quote(__('Desvinculado por el usuario', 'ial-reg'), '/') . ' )'
        . '\(ID (\d+), ([^)\r\n]*)\)'
        . '(\. ' . preg_quote(__('Motivo:', 'ial-reg'), '/') . ')'
        . '(.*?)(?=\r?\n\r?\n|\z)/sm';
}

/**
 * The subject's email as a whole address, so that a@b.co does not match
 * inside xa@b.com.
 */
function ial_privacy_email_regex($email)
{
    return '/(?<![\w.+-])' . preg_quote($email, '/') . '(?![\w-]|\.\w)/i';
}

function ial_privacy_block_is_subjects($id, $email, $subject)
{
    return ($subject['user_id'] && (int) $id === $subject['user_id'])
        || ($subject['email'] !== '' && strcasecmp(trim($email), $subject['email']) === 0);
}

/**
 * The parts of a notes field that are about the subject: their audit blocks,
 * plus any other line that carries their email. The rest of the notes may be
 * about other owners of the same unit, so it is never exported whole.
 */
function ial_privacy_note_excerpts($notes, $subject)
{
    $notes    = (string) $notes;
    $excerpts = array();

    if (preg_match_all(ial_privacy_audit_regex(), $notes, $matches, PREG_SET_ORDER)) {
        foreach ($matches as $m) {
            if (ial_privacy_block_is_subjects($m[2], $m[3], $subject)) {
                $excerpts[] = trim($m[0]);
            }
        }
    }

    if ($subject['email'] !== '') {
        $rest = (string) preg_replace(ial_privacy_audit_regex(), '', $notes);
        foreach (preg_split('/\r\n|\r|\n/', $rest) as $line) {
            if (preg_match(ial_privacy_email_regex($subject['email']), $line)) {
                $excerpts[] = trim($line);
            }
        }
    }

    return $excerpts;
}

/**
 * Notes with the subject's audit blocks anonymised (date and account ID stay,
 * they tell when the unit changed hands) and their email replaced anywhere else.
 */
function ial_privacy_anonymize_notes($notes, $subject)
{
    $notes      = (string) $notes;
    $anon_email = wp_privacy_anonymize_data('email');
    $anon_text  = wp_privacy_anonymize_data('text');

    $clean = preg_replace_callback(
        ial_privacy_audit_regex(),
        function ($m) use ($subject, $anon_email, $anon_text) {
            if (!ial_privacy_block_is_subjects($m[2], $m[3], $subject)) {
                return $m[0];
            }
            return $m[1] . '(ID ' . $m[2] . ', ' . $anon_email . ')' . $m[4] . ' ' . $anon_text;
        },
        $notes
    );
    if (!is_string($clean)) {
        $clean = $notes;
    }

    if ($subject['email'] !== '') {
        $replaced = preg_replace(ial_privacy_email_regex($subject['email']), $anon_email, $clean);
        if (is_string($replaced)) {
            $clean = $replaced;
        }
    }

    return $clean;
}

function ial_privacy_serial_product_title($serial_id)
{
    $production_id = (int) get_post_meta($serial_id, 'production', true);
    $product_id    = $production_id ? (int) get_post_meta($production_id, 'product', true) : 0;

    return $product_id ? (string) get_post_field('post_title', $product_id) : '';
}

function ial_privacy_export_serials($email_address, $page = 1)
{
    $subject = ial_privacy_subject($email_address);
    $found   = ial_privacy_find_serials($subject);
    $items   = array();

    foreach ($found['all'] as $serial_id) {
        $owned    = in_array($serial_id, $found['owned'], true);
        $excerpts = ial_privacy_note_excerpts(get_post_meta($serial_id, 'notes', true), $subject);
        if (!$owned && empty($excerpts)) {
            continue;
        }

        $data = array(
            array('name' => __('Serial number', 'ial-reg'), 'value' => (string) get_post_field('post_title', $serial_id)),
        );

        $product = ial_privacy_serial_product_title($serial_id);
        if ($product !== '') {
            $data[] = array('name' => __('Product', 'ial-reg'), 'value' => $product);
        }

        if ($owned) {
            foreach (array(
                'u_name'   => __('Name', 'ial-reg'),
                'purchase' => __('Purchase date', 'ial-reg'),
                'seller'   => __('Seller', 'ial-reg'),
            ) as $meta_key => $label) {
                $value = trim((string) get_post_meta($serial_id, $meta_key, true));
                if ($value !== '') {
                    $data[] = array('name' => $label, 'value' => $value);
                }
            }
        }

        if (!empty($excerpts)) {
            $data[] = array('name' => __('Notes', 'ial-reg'), 'value' => implode("\n\n", $excerpts));
        }

        $items[] = array(
            'group_id'          => 'ial-serials',
            'group_label'       => __('Registered products', 'ial-reg'),
            'group_description' => __('Product serials registered to this account, and the record kept when one was unbound.', 'ial-reg'),
            'item_id'           => 'ial-serial-' . $serial_id,
            'data'              => $data,
        );
    }

    return array(
        'data' => $items,
        'done' => true,
    );
}

function ial_privacy_erase_serials($email_address, $page = 1)
{
    $subject   = ial_privacy_subject($email_address);
    $found     = ial_privacy_find_serials($subject);
    $anon_text = wp_privacy_anonymize_data('text');
    $removed   = false;
    $messages  = array();

    foreach ($found['owned'] as $serial_id) {
        foreach (array('u_name', 'purchase', 'seller') as $meta_key) {
            $value = (string) get_post_meta($serial_id, $meta_key, true);
            if ($value !== '' && $value !== $anon_text) {
                update_post_meta($serial_id, $meta_key, $anon_text);
                $removed = true;
            }
        }
    }

    foreach ($found['all'] as $serial_id) {
        $notes = (string) get_post_meta($serial_id, 'notes', true);
        $clean = ial_privacy_anonymize_notes($notes, $subject);
        if ($clean !== $notes) {
            update_post_meta($serial_id, 'notes', wp_slash($clean));
            $removed = true;
        }
    }

    if (!empty($found['owned'])) {
        $messages[] = sprintf(
            /* translators: %d: number of serials */
            _n(
                '%d registered serial stays linked to the account so that nobody else can register it. Unbind or delete it under Product Serials → Serials if that link has to go too.',
                '%d registered serials stay linked to the account so that nobody else can register them. Unbind or delete them under Product Serials → Serials if that link has to go too.',
                count($found['owned']),
                'ial-reg'
            ),
            count($found['owned'])
        );
    }

    return array(
        'items_removed'  => $removed,
        'items_retained' => !empty($found['owned']),
        'messages'       => $messages,
        'done'           => true,
    );
}
