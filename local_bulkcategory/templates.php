<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

/**
 * Saved Templates management page.
 * View, preview, and delete saved bulk category templates.
 *
 * @package    local_bulkcategory
 * @copyright  2026 SA Shirani
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once('../../config.php');
require_once($CFG->libdir . '/adminlib.php');

require_login();

$syscontext     = context_system::instance();
$isadmin        = is_siteadmin($USER);
$enablemanagers = (bool) get_config('local_bulkcategory', 'enablemanagers');
$ismanager      = has_capability('moodle/category:manage', $syscontext);

if (!$isadmin && !($enablemanagers && $ismanager)) {
    throw new moodle_exception('nopermission', 'error');
}

$PAGE->set_context($syscontext);
$PAGE->set_url(new moodle_url('/local/bulkcategory/templates.php'));
$PAGE->set_title('Bulk Category Templates');
$PAGE->set_heading('Saved Templates');
$PAGE->set_pagelayout('admin');

// Handle delete
$deleteid = optional_param('delete', 0, PARAM_INT);
if ($deleteid) {
    require_sesskey();
    $DB->delete_records('local_bulkcategory_template', ['id' => $deleteid]);
    redirect(new moodle_url('/local/bulkcategory/templates.php'), 'Template deleted.', null,
             \core\output\notification::NOTIFY_SUCCESS);
}

// Load all templates
$templates = $DB->get_records('local_bulkcategory_template', [], 'timecreated DESC');

echo $OUTPUT->header();
echo $OUTPUT->heading('Saved Templates');

// Nav
echo '<div style="display:flex;gap:10px;margin-bottom:18px;">';
echo '<a href="'.(new moodle_url('/local/bulkcategory/index.php'))->out(false).'" class="btn btn-primary btn-sm">&#8592; Back to Bulk Creator</a>';
echo '<a href="'.(new moodle_url('/local/bulkcategory/manage.php'))->out(false).'" class="btn btn-outline-secondary btn-sm">&#9998; Manage Categories</a>';
echo '</div>';

if (empty($templates)) {
    echo '<div class="alert alert-info">No templates saved yet. Go to the <a href="'
       . (new moodle_url('/local/bulkcategory/index.php'))->out(false)
       . '">Bulk Creator</a>, configure your levels, then click <strong>Save as Template</strong>.</div>';
    echo $OUTPUT->footer();
    exit;
}

echo '<p style="color:#6c757d;font-size:.9em;">'.count($templates).' template(s) saved. Click <strong>Load</strong> to use a template in the Bulk Creator.</p>';

echo '<div style="max-width:900px;">';
foreach ($templates as $tpl) {
    $levels = json_decode($tpl->levels_json, true) ?: [];
    echo '<div style="border:1px solid #dee2e6;border-radius:8px;margin-bottom:14px;overflow:hidden;">';

    // Header
    echo '<div style="background:#f8f9fa;padding:12px 16px;display:flex;align-items:center;gap:10px;border-bottom:1px solid #dee2e6;">';
    echo '<div style="flex:1;">';
    echo '<strong style="font-size:1.02em;">' . s($tpl->name) . '</strong>';
    if ($tpl->description) {
        echo '<div style="font-size:.83em;color:#6c757d;">' . s($tpl->description) . '</div>';
    }
    echo '<div style="font-size:.75em;color:#adb5bd;margin-top:2px;">';
    echo strtoupper($tpl->input_mode) . ' mode &nbsp;|&nbsp; Saved: ' . userdate($tpl->timecreated);
    $creator = $DB->get_record('user', ['id' => $tpl->createdby], 'id,firstname,lastname', IGNORE_MISSING);
    if ($creator) echo ' &nbsp;by ' . s(fullname($creator));
    echo '</div>';
    echo '</div>';

    // Action buttons
    $loadUrl = (new moodle_url('/local/bulkcategory/index.php'))->out(false);
    echo '<a href="'.$loadUrl.'" onclick="bccPreloadTemplate('.(int)$tpl->id.',\''
       . sesskey().'\'); return false;" class="btn btn-sm btn-success">&#128196; Load</a>';
    echo '&nbsp;';
    $delUrl = (new moodle_url('/local/bulkcategory/templates.php',
               ['delete' => $tpl->id, 'sesskey' => sesskey()]))->out(false);
    echo '<a href="'.$delUrl.'" class="btn btn-sm btn-outline-danger"'
       . ' onclick="return confirm(\'Delete this template?\')">&#128465; Delete</a>';
    echo '</div>';

    // Level preview
    if (!empty($levels) && $tpl->input_mode === 'form') {
        echo '<div style="padding:12px 16px;">';
        echo '<table style="width:100%;font-size:.85em;border-collapse:collapse;">';
        echo '<thead><tr style="background:#f8f9fa;">'
           . '<th style="padding:4px 8px;text-align:left;border-bottom:1px solid #dee2e6;">Level</th>'
           . '<th style="padding:4px 8px;text-align:left;border-bottom:1px solid #dee2e6;">Values</th>'
           . '<th style="padding:4px 8px;text-align:left;border-bottom:1px solid #dee2e6;">Prefix</th>'
           . '</tr></thead><tbody>';
        foreach ($levels as $idx => $lv) {
            echo '<tr style="border-bottom:1px solid #f0f0f0;">';
            echo '<td style="padding:4px 8px;font-weight:600;">' . s($lv['label'] ?? '') . '</td>';
            $vals = is_array($lv['values']) ? implode(', ', $lv['values']) : ($lv['values'] ?? '');
            echo '<td style="padding:4px 8px;font-family:monospace;font-size:.9em;">' . s($vals) . '</td>';
            echo '<td style="padding:4px 8px;color:#6c757d;">' . s($lv['prefix'] ?? '') . '</td>';
            echo '</tr>';
        }
        echo '</tbody></table></div>';
    } elseif ($tpl->input_mode === 'csv') {
        echo '<div style="padding:10px 16px;font-size:.83em;color:#6c757d;font-style:italic;">CSV import template — load to view content.</div>';
    }

    echo '</div>'; // card
}
echo '</div>';

// Hidden form for loading a template into the creator
echo '<form id="bcc-load-form" method="get" action="'.(new moodle_url('/local/bulkcategory/index.php'))->out(false).'" style="display:none;">';
echo '<input type="hidden" name="load_template" id="bcc-load-tpl-id" value="">';
echo '</form>';

echo <<<JS
<script>
function bccPreloadTemplate(tplId, sesskey) {
    // Redirect to index with load_template param — index.php will call AJAX to load it
    window.location = '<?php echo (new moodle_url('/local/bulkcategory/index.php'))->out(false); ?>&load_template=' + tplId;
}
</script>
JS;

echo $OUTPUT->footer();
