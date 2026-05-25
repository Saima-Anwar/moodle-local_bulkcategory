<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

/**
 * Bulk Category Creator — main page
 *
 * Phase 1 : Interactive form with:
 *           - Category Tree Browser (click to navigate, click to select parents)
 *           - Dynamic Level Builder (any number of levels, any names/values)
 *           - CSV Import tab (paste or upload)
 *           - Template system (save/load from DB)
 *
 * Phase 2 : Full tree preview before anything is created.
 * Phase 3 : Create all categories and show results + audit log.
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
$PAGE->set_url(new moodle_url('/local/bulkcategory/index.php'));
$PAGE->set_title(get_string('pagetitle', 'local_bulkcategory'));
$PAGE->set_heading(get_string('pageheading', 'local_bulkcategory'));
$PAGE->set_pagelayout('admin');

// =======================================================================
// HELPERS
// =======================================================================

function bcc_parse_values(string $input): array {
    $out = [];
    foreach (explode(',', $input) as $t) {
        $v = trim($t);
        if ($v !== '') $out[] = $v;
    }
    return array_values(array_unique($out));
}

function bcc_collect_levels_from_post(): array {
    $names    = optional_param_array('level_names',    [], PARAM_TEXT);
    $values   = optional_param_array('level_values',   [], PARAM_TEXT);
    $prefixes = optional_param_array('level_prefixes', [], PARAM_TEXT);
    $levels   = [];
    for ($i = 0; $i < count($names); $i++) {
        $label  = trim($names[$i] ?? '');
        $vals   = bcc_parse_values($values[$i] ?? '');
        $prefix = trim($prefixes[$i] ?? '');
        if ($label !== '' && !empty($vals)) {
            $levels[] = ['label' => $label, 'values' => $vals, 'prefix' => $prefix];
        }
    }
    return $levels;
}

function bcc_parse_csv_to_tree(string $text, array $prefixes = []): array {
    $lines = array_values(array_filter(
        array_map('trim', explode("\n", str_replace("\r", '', $text)))
    ));
    if (empty($lines)) return ['headers' => [], 'tree' => []];

    $headers = str_getcsv(array_shift($lines));
    $tree    = [];

    foreach ($lines as $line) {
        if (trim($line) === '') continue;
        $row  = str_getcsv($line);
        $node = &$tree;
        foreach ($row as $idx => $raw) {
            $raw  = trim($raw);
            if ($raw === '') continue;
            $name = trim($prefixes[$idx] ?? '') . $raw;
            if (!array_key_exists($name, $node)) $node[$name] = [];
            $node = &$node[$name];
        }
        unset($node);
    }
    return ['headers' => $headers, 'tree' => $tree];
}

function bcc_count_tree_nodes(array $tree): int {
    $n = 0;
    foreach ($tree as $children) { $n++; if (!empty($children)) $n += bcc_count_tree_nodes($children); }
    return $n;
}

function bcc_tree_to_preview_nodes(array $tree): array {
    $nodes = [];
    foreach ($tree as $name => $children) {
        $nodes[] = ['name' => (string)$name,
                    'children' => !empty($children) ? bcc_tree_to_preview_nodes($children) : []];
    }
    return $nodes;
}

function bcc_find_category(string $name, int $pid): ?stdClass {
    global $DB;
    return $DB->get_record('course_categories', ['name' => $name, 'parent' => $pid],
                           'id,name,parent', IGNORE_MISSING) ?: null;
}

function bcc_create_category(string $name, int $pid, array &$stats, array &$log): ?stdClass {
    $ex = bcc_find_category($name, $pid);
    if ($ex) { $stats['skipped']++; $log[] = ['type'=>'skipped','name'=>$name]; return $ex; }
    try {
        $cat = core_course_category::create(['name' => $name, 'parent' => $pid, 'visible' => 1]);
        $stats['created']++; $log[] = ['type'=>'created','name'=>$name];
        return (object)['id' => $cat->id, 'name' => $name];
    } catch (Throwable $e) {
        $stats['errors']++; $log[] = ['type'=>'error','name'=>$name,'msg'=>$e->getMessage()];
        return null;
    }
}

function bcc_create_from_levels(array $levels, int $depth, int $pid, array &$stats, array &$log): void {
    if ($depth >= count($levels)) return;
    foreach ($levels[$depth]['values'] as $val) {
        $cat = bcc_create_category($levels[$depth]['prefix'] . $val, $pid, $stats, $log);
        if ($cat) bcc_create_from_levels($levels, $depth + 1, $cat->id, $stats, $log);
    }
}

function bcc_create_from_tree(array $tree, int $pid, array &$stats, array &$log): void {
    foreach ($tree as $name => $children) {
        $cat = bcc_create_category((string)$name, $pid, $stats, $log);
        if ($cat && !empty($children)) bcc_create_from_tree($children, $cat->id, $stats, $log);
    }
}

function bcc_build_level_nodes(array $levels, int $depth, int &$total): array {
    if ($depth >= count($levels)) return [];
    $nodes = [];
    foreach ($levels[$depth]['values'] as $val) {
        $total++;
        $nodes[] = ['name' => $levels[$depth]['prefix'] . $val,
                    'children' => bcc_build_level_nodes($levels, $depth + 1, $total)];
    }
    return $nodes;
}

function bcc_render_tree_html(array $nodes, int $depth = 0): string {
    if (empty($nodes)) return '';
    $html = '<ul style="list-style:none;padding-left:' . ($depth ? '20px' : '0') . ';margin:3px 0;">';
    foreach ($nodes as $n) {
        $icon  = !empty($n['children']) ? '&#128193;' : '&#128196;';
        $html .= '<li style="padding:2px 0;">' . $icon . ' ' . s($n['name']);
        if (!empty($n['children'])) $html .= bcc_render_tree_html($n['children'], $depth + 1);
        $html .= '</li>';
    }
    return $html . '</ul>';
}

function bcc_json_nodes_to_tree(array $nodes, int $depth = 0): array {
    if ($depth > 15) return [];
    $tree = [];
    foreach (array_slice($nodes, 0, 500) as $node) {
        $name = mb_substr(trim((string)($node['name'] ?? '')), 0, 200);
        if ($name === '') continue;
        $children = $node['children'] ?? [];
        $tree[$name] = is_array($children) ? bcc_json_nodes_to_tree($children, $depth + 1) : [];
    }
    return $tree;
}

function bcc_save_audit_log(array $pids, string $inputmode, array $levelsOrTree,
                             array $stats): void {
    global $DB, $USER;
    $DB->insert_record('local_bulkcategory_log', (object)[
        'userid'      => $USER->id,
        'input_mode'  => $inputmode,
        'programids'  => json_encode($pids),
        'levels_json' => json_encode($levelsOrTree),
        'created'     => $stats['created'],
        'skipped'     => $stats['skipped'],
        'errors'      => $stats['errors'],
        'timecreated' => time(),
    ]);
}

// =======================================================================
// SECURITY HELPERS
// =======================================================================

/**
 * Validate that all IDs in the array are real existing category IDs.
 * Returns only the valid ones. Prevents spoofed IDs from being acted on.
 */
function bcc_validate_category_ids(array $ids): array {
    global $DB;
    $valid = [];
    foreach ($ids as $id) {
        $id = (int) $id;
        if ($id > 0 && $DB->record_exists('course_categories', ['id' => $id])) {
            $valid[] = $id;
        }
    }
    return $valid;
}

/**
 * Validate and sanitise levels array from decoded JSON.
 * Enforces maximum counts and strips oversized strings.
 */
function bcc_sanitise_levels(array $raw): array {
    $clean = [];
    foreach (array_slice($raw, 0, 15) as $lv) {   // max 15 levels
        if (!is_array($lv)) continue;
        $vals = [];
        // values may be stored as array (decoded) or comma string
        if (is_array($lv['values'] ?? null)) {
            $vals = array_slice(array_map('strval', $lv['values']), 0, 100);
        }
        $clean[] = [
            'label'  => mb_substr(trim((string)($lv['label']  ?? '')), 0, 100),
            'values' => $vals,
            'prefix' => mb_substr(trim((string)($lv['prefix'] ?? '')), 0, 50),
        ];
    }
    return $clean;
}

/**
 * Validate JSON payload size before decoding.
 * Prevents memory exhaustion via crafted huge payloads.
 */
function bcc_safe_json_decode(string $raw, int $maxbytes = 65536): ?array {
    if (strlen($raw) > $maxbytes) {
        return null;
    }
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : null;
}

// =======================================================================
// PHASE 3 — CREATE
// =======================================================================
$action = optional_param('action', 'form', PARAM_ALPHA);

if ($action === 'create') {
    require_sesskey();

    $inputmode = required_param('input_mode', PARAM_ALPHA);
    if (!in_array($inputmode, ['form', 'csv', 'build'], true)) {
        throw new moodle_exception('invalidparameter', 'error');
    }

    $rawpids    = optional_param('programids', '[]', PARAM_RAW);
    $rawlevels  = optional_param('levelsdata', '[]', PARAM_RAW);
    $rawcsvtree = optional_param('csvtree',    '[]', PARAM_RAW);
    $rawbuild   = optional_param('build_tree', '[]', PARAM_RAW);

    $pids       = bcc_safe_json_decode($rawpids,    65536)  ?? [];
    $levelsdata = bcc_safe_json_decode($rawlevels,  32768)  ?? [];
    $csvtree    = bcc_safe_json_decode($rawcsvtree, 524288) ?? [];
    $buildnodes = bcc_safe_json_decode($rawbuild,   524288) ?? [];

    $stats = ['created' => 0, 'skipped' => 0, 'errors' => 0];
    $log   = [];

    if ($inputmode === 'build') {
        $buildtree = bcc_json_nodes_to_tree($buildnodes);
        if (empty($buildtree)) {
            throw new moodle_exception('invalidparameter', 'error', '', 'No categories to create');
        }
        $pids = bcc_validate_category_ids($pids);
        $parentid = !empty($pids) ? (int)$pids[0] : 0;
        bcc_create_from_tree($buildtree, $parentid, $stats, $log);
        bcc_save_audit_log($pids, $inputmode, $buildtree, $stats);
    } else {
        $pids = bcc_validate_category_ids($pids);
        if (empty($pids)) {
            throw new moodle_exception('invalidparameter', 'error', '', 'No valid program IDs');
        }
        $levelsdata = bcc_sanitise_levels($levelsdata);
        foreach ($pids as $pid) {
            $pid = (int)$pid;
            if ($inputmode === 'csv') bcc_create_from_tree($csvtree, $pid, $stats, $log);
            else                      bcc_create_from_levels($levelsdata, 0, $pid, $stats, $log);
        }
        bcc_save_audit_log($pids, $inputmode, $inputmode === 'csv' ? $csvtree : $levelsdata, $stats);
    }

    echo $OUTPUT->header();
    echo $OUTPUT->heading(get_string('resulthead', 'local_bulkcategory'));

    // Summary boxes
    echo '<div style="display:flex;gap:16px;margin:20px 0;max-width:700px;">';
    foreach ([
        ['created','#d4edda','#c3e6cb','#155724', get_string('totalcreated','local_bulkcategory')],
        ['skipped','#fff3cd','#ffc107','#856404', get_string('totalskipped','local_bulkcategory')],
        ['errors', '#f8d7da','#f5c6cb','#721c24', get_string('totalerrors', 'local_bulkcategory')],
    ] as [$k,$bg,$br,$c,$lbl]) {
        echo '<div style="flex:1;padding:20px;background:'.$bg.';border:1px solid '.$br
           . ';border-radius:8px;text-align:center;">'
           . '<div style="font-size:2.2em;font-weight:700;color:'.$c.';">'.$stats[$k].'</div>'
           . '<div style="color:'.$c.';font-weight:600;">'.$lbl.'</div></div>';
    }
    echo '</div>';

    // Log
    echo '<details><summary style="cursor:pointer;font-weight:600;padding:8px 12px;'
       . 'background:#f8f9fa;border:1px solid #dee2e6;border-radius:4px;">'
       . 'Show Detailed Log (' . count($log) . ' entries)</summary>'
       . '<div style="max-height:400px;overflow-y:auto;border:1px solid #dee2e6;border-top:none;padding:12px;">'
       . '<table class="generaltable" style="width:100%;font-size:.88em;">'
       . '<thead><tr><th style="width:100px;">Status</th><th>Category</th></tr></thead><tbody>';
    foreach ($log as $e) {
        if ($e['type'] === 'created') {
            $badge = '<span style="background:#28a745;color:#fff;padding:2px 8px;border-radius:3px;">CREATED</span>';
        } else if ($e['type'] === 'skipped') {
            $badge = '<span style="background:#ffc107;color:#212529;padding:2px 8px;border-radius:3px;">SKIPPED</span>';
        } else {
            $badge = '<span style="background:#dc3545;color:#fff;padding:2px 8px;border-radius:3px;">ERROR</span>';
        }
        $detail = s($e['name']) . ($e['type']==='error' ? ' — <small style="color:#dc3545;">'.s($e['msg']??'').'</small>' : '');
        echo '<tr><td>'.$badge.'</td><td>'.$detail.'</td></tr>';
    }
    echo '</tbody></table></div></details>';

    echo '<script>try{sessionStorage.removeItem("bccBuildTree");}catch(e){}</script>';
    echo '<div style="margin-top:24px;display:flex;gap:12px;flex-wrap:wrap;">';
    echo '<a href="'.(new moodle_url('/local/bulkcategory/index.php'))->out(false).'" class="btn btn-primary">'.get_string('btnagain','local_bulkcategory').'</a>';
    echo '<a href="'.(new moodle_url('/local/bulkcategory/manage.php'))->out(false).'" class="btn btn-outline-secondary">'.get_string('managelink','local_bulkcategory').'</a>';
    echo '<a href="'.(new moodle_url('/local/bulkcategory/courses.php'))->out(false).'" class="btn btn-outline-secondary">'.get_string('coursecreator_nav','local_bulkcategory').'</a>';
    echo '<a href="'.(new moodle_url('/course/management.php'))->out(false).'" class="btn btn-outline-secondary">View Course Categories</a>';
    echo '</div>';
    echo $OUTPUT->footer();
    exit;
}

// =======================================================================
// PHASE 2 — PREVIEW
// =======================================================================
if ($action === 'preview') {

    $inputmode  = optional_param('input_mode', 'form', PARAM_ALPHA);
    if (!in_array($inputmode, ['form', 'csv', 'build'], true)) {
        $inputmode = 'form';
    }

    $programids = optional_param_array('programs', [], PARAM_INT);
    $errors     = [];
    $levels     = [];
    $csvtree    = [];
    $csvtext    = '';
    $buildtree  = [];

    $programids = bcc_validate_category_ids($programids);

    if ($inputmode === 'form') {
        if (empty($programids)) $errors[] = get_string('err_noprograms', 'local_bulkcategory');
        $levels = bcc_collect_levels_from_post();
        if (count($levels) > 15) $levels = array_slice($levels, 0, 15);
        foreach ($levels as &$lv) {
            $lv['values'] = array_slice($lv['values'], 0, 100);
            $lv['label']  = mb_substr($lv['label'],  0, 100);
            $lv['prefix'] = mb_substr($lv['prefix'], 0, 50);
        }
        unset($lv);
        if (empty($levels)) $errors[] = get_string('err_nolevels', 'local_bulkcategory');
    } elseif ($inputmode === 'csv') {
        if (empty($programids)) $errors[] = get_string('err_noprograms', 'local_bulkcategory');
        $csvtext     = optional_param('csv_text', '', PARAM_RAW);
        $csvprefraw  = optional_param('csv_prefix_row', '', PARAM_TEXT);
        $csvprefixes = bcc_parse_values($csvprefraw);
        if (strlen($csvtext) > 524288) {
            $errors[] = 'CSV content is too large (max 512 KB).';
        } elseif (trim($csvtext) === '') {
            $errors[] = get_string('err_nocsv', 'local_bulkcategory');
        }
    } else {
        // build mode — parent is optional
        $rawbuild  = optional_param('build_tree', '[]', PARAM_RAW);
        $buildnodes = bcc_safe_json_decode($rawbuild, 524288) ?? [];
        $buildtree  = bcc_json_nodes_to_tree($buildnodes);
        if (empty($buildtree)) $errors[] = 'Please add at least one category in the tree builder.';
    }

    if (!empty($errors)) {
        $repopulate = true;
        echo $OUTPUT->header();
        echo $OUTPUT->heading(get_string('pageheading', 'local_bulkcategory'));
        foreach ($errors as $err) echo $OUTPUT->notification($err, 'notifyproblem');
        goto render_form;
    }

    // Build preview
    $allcats     = core_course_category::make_categories_list();
    $previewTree = [];
    $totalNodes  = 0;

    if ($inputmode === 'form') {
        foreach ($programids as $pid) {
            $t = 0;
            $previewTree[] = ['id' => (int)$pid, 'path' => $allcats[$pid] ?? 'Unknown',
                              'children' => bcc_build_level_nodes($levels, 0, $t)];
            $totalNodes += $t;
        }
        $transferLevels  = $levels;
        $transferCsvTree = [];
        $transferBuild   = [];
    } elseif ($inputmode === 'csv') {
        $parsed  = bcc_parse_csv_to_tree($csvtext, $csvprefixes);
        $csvtree = $parsed['tree'];
        $perProg = bcc_count_tree_nodes($csvtree);
        foreach ($programids as $pid) {
            $previewTree[] = ['id' => (int)$pid, 'path' => $allcats[$pid] ?? 'Unknown',
                              'children' => bcc_tree_to_preview_nodes($csvtree)];
        }
        $totalNodes      = $perProg * count($programids);
        $transferLevels  = [];
        $transferCsvTree = $csvtree;
        $transferBuild   = [];
    } else {
        // build mode
        $parentid = !empty($programids) ? (int)$programids[0] : 0;
        $parentlabel = $parentid > 0 ? ($allcats[$parentid] ?? 'Unknown') : 'Top Level (no parent)';
        $previewTree[] = ['id' => $parentid, 'path' => $parentlabel,
                          'children' => bcc_tree_to_preview_nodes($buildtree)];
        $totalNodes    = bcc_count_tree_nodes($buildtree);
        $transferLevels  = [];
        $transferCsvTree = [];
        $transferBuild   = $buildnodes;
    }

    echo $OUTPUT->header();
    echo $OUTPUT->heading(get_string('previewtitle', 'local_bulkcategory'));

    echo '<p class="alert alert-info mb-3">'
       . get_string('previewnotice', 'local_bulkcategory')
       . ' <strong>' . $totalNodes . ' ' . get_string('categories', 'local_bulkcategory') . '</strong></p>';

    foreach ($previewTree as $branch) {
        echo '<div style="margin-bottom:16px;border:1px solid #dee2e6;border-radius:6px;overflow:hidden;">';
        echo '<div style="background:#0f6cbf;color:#fff;padding:10px 16px;font-weight:600;">'
           . '&#128204; Under: <strong>' . s($branch['path']) . '</strong></div>';
        echo '<div style="padding:12px 16px;">' . bcc_render_tree_html($branch['children']) . '</div>';
        echo '</div>';
    }

    echo '<form method="post" action="'.(new moodle_url('/local/bulkcategory/index.php'))->out(false).'">';
    echo '<input type="hidden" name="action"      value="create">';
    echo '<input type="hidden" name="sesskey"     value="'.sesskey().'">';
    echo '<input type="hidden" name="input_mode"  value="'.s($inputmode).'">';
    echo '<input type="hidden" name="programids"  value="'.s(json_encode($programids)).'">';
    echo '<input type="hidden" name="levelsdata"  value="'.s(json_encode($transferLevels)).'">';
    echo '<input type="hidden" name="csvtree"     value="'.s(json_encode($transferCsvTree)).'">';
    echo '<input type="hidden" name="build_tree"  value="'.s(json_encode($transferBuild)).'">';

    echo '<div style="margin-top:20px;display:flex;gap:12px;">';
    echo '<a href="'.(new moodle_url('/local/bulkcategory/index.php'))->out(false).'" class="btn btn-outline-secondary">'.get_string('btnback','local_bulkcategory').'</a>';
    echo '<button type="submit" class="btn btn-success btn-lg">'.get_string('btncreate','local_bulkcategory').'</button>';
    echo '</div></form>';
    echo $OUTPUT->footer();
    exit;
}

// =======================================================================
// PHASE 1 — FORM
// =======================================================================
if (!isset($repopulate)) {
    $programids           = [];
    $inputmode            = 'form';
    $defaultLevelNames    = ['Degree Level', 'Session', 'Shift', 'Semester', 'Section'];
    $defaultLevelValues   = ['Under Graduate, Graduate, Post Graduate', '', 'Morning, Afternoon', '1,2,3,4,5,6,7,8', 'A,B,C'];
    $defaultLevelPrefixes = ['', '', '', 'Semester ', 'Section '];
    $csvtext              = '';
    $csvprefraw           = '';
} else {
    $inputmode            = optional_param('input_mode',     'form', PARAM_ALPHA);
    $defaultLevelNames    = optional_param_array('level_names',    [], PARAM_TEXT);
    $defaultLevelValues   = optional_param_array('level_values',   [], PARAM_TEXT);
    $defaultLevelPrefixes = optional_param_array('level_prefixes', [], PARAM_TEXT);
    $csvtext              = optional_param('csv_text',       '', PARAM_RAW);
    $csvprefraw           = optional_param('csv_prefix_row', '', PARAM_TEXT);
}

// Load saved templates for the sidebar
$savedTemplates = $DB->get_records(
    'local_bulkcategory_template', [], 'timecreated DESC', 'id,name,description,input_mode'
);

render_form:

$ajaxUrl     = (new moodle_url('/local/bulkcategory/ajax.php'))->out(false);
$coursesUrl  = (new moodle_url('/local/bulkcategory/courses.php'))->out(false);
$toplevelcats = $DB->get_records('course_categories', ['parent' => 0], 'sortorder ASC', 'id, name');

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('pageheading', 'local_bulkcategory'));

// Quick nav bar
echo '<div style="display:flex;gap:10px;margin-bottom:18px;flex-wrap:wrap;">';
echo '<a href="'.(new moodle_url('/local/bulkcategory/manage.php'))->out(false).'" class="btn btn-sm btn-outline-secondary">&#9998; Manage / Edit / Delete</a>';
echo '<a href="'.(new moodle_url('/local/bulkcategory/courses.php'))->out(false).'" class="btn btn-sm btn-outline-secondary">&#127979; '.get_string('coursecreator_nav','local_bulkcategory').'</a>';
echo '<a href="'.(new moodle_url('/local/bulkcategory/templates.php'))->out(false).'" class="btn btn-sm btn-outline-secondary">&#128196; Saved Templates</a>';
echo '<a href="'.(new moodle_url('/course/management.php'))->out(false).'" class="btn btn-sm btn-outline-secondary">&#128193; View All Categories</a>';
echo '</div>';

?>
<style>
/* ---- Layout ---- */
.bcc-layout         { display:flex;gap:20px;align-items:flex-start;max-width:1200px; }
.bcc-main           { flex:1;min-width:0; }
.bcc-sidebar        { width:260px;flex-shrink:0; }
/* ---- Cards ---- */
.bcc-card           { background:#fff;border:1px solid #dee2e6;border-radius:8px;
                      padding:20px;margin-bottom:18px; }
.bcc-card-title     { font-size:1.02em;font-weight:700;color:#0f6cbf;
                      border-bottom:2px solid #0f6cbf;padding-bottom:6px;margin-bottom:16px; }
/* ---- Category tree browser ---- */
.bcc-tree-browser   { border:1px solid #dee2e6;border-radius:6px;
                      max-height:380px;overflow-y:auto;background:#fafafa; }
.bcc-tree-node      { display:flex;align-items:center;gap:4px;padding:5px 10px;
                      border-bottom:1px solid #f0f0f0;cursor:default; }
.bcc-tree-node:hover{ background:#e8f0fe; }
.bcc-expand-btn     { background:none;border:none;cursor:pointer;color:#0f6cbf;
                      width:20px;text-align:center;font-size:.85em;padding:0;flex-shrink:0; }
.bcc-select-btn     { margin-left:auto;background:none;border:1px solid #0f6cbf;
                      color:#0f6cbf;border-radius:3px;padding:1px 8px;cursor:pointer;
                      font-size:.8em;white-space:nowrap; }
.bcc-select-btn:hover { background:#0f6cbf;color:#fff; }
.bcc-node-name      { flex:1;font-size:.92em; }
/* ---- Selected tags ---- */
.bcc-selected-area  { min-height:40px;border:1px dashed #ced4da;border-radius:4px;
                      padding:6px 8px;display:flex;flex-wrap:wrap;gap:6px;margin-top:8px; }
.bcc-tag            { display:flex;align-items:center;gap:4px;background:#e8f0fe;
                      border:1px solid #0f6cbf;border-radius:20px;padding:3px 10px;
                      font-size:.82em;max-width:100%;overflow:hidden; }
.bcc-tag span       { overflow:hidden;text-overflow:ellipsis;white-space:nowrap;max-width:200px; }
.bcc-tag button     { background:none;border:none;color:#0f6cbf;cursor:pointer;
                      font-size:1em;padding:0;line-height:1; }
/* ---- Tabs ---- */
.bcc-tab-bar        { display:flex;border-bottom:2px solid #dee2e6;margin-bottom:0; }
.bcc-tab            { padding:9px 20px;cursor:pointer;border:1px solid transparent;
                      border-bottom:none;border-radius:4px 4px 0 0;font-weight:600;
                      color:#6c757d; }
.bcc-tab.active     { background:#fff;border-color:#dee2e6;color:#0f6cbf;
                      margin-bottom:-2px;border-bottom:2px solid #fff; }
.bcc-tab-panel      { display:none; }
.bcc-tab-panel.active{ display:block;padding-top:18px; }
/* ---- Levels table ---- */
#bcc-levels-table   { width:100%;border-collapse:collapse; }
#bcc-levels-table th{ background:#f8f9fa;padding:8px 10px;font-size:.83em;
                      text-align:left;border-bottom:2px solid #dee2e6; }
#bcc-levels-table td{ padding:5px 5px;vertical-align:middle;border-bottom:1px solid #f0f0f0; }
.bcc-input          { width:100%;padding:6px 10px;border:1px solid #ced4da;
                      border-radius:4px;font-size:.9em; }
.bcc-drag-handle    { color:#adb5bd;cursor:move;text-align:center;width:24px;font-size:1.1em; }
.bcc-row-remove     { background:none;border:1px solid #dc3545;color:#dc3545;
                      border-radius:3px;padding:2px 8px;cursor:pointer; }
.bcc-row-remove:hover{ background:#dc3545;color:#fff; }
#bcc-add-level      { border:1px dashed #0f6cbf;color:#0f6cbf;background:none;
                      border-radius:4px;padding:5px 14px;cursor:pointer;margin-top:8px;
                      font-size:.88em; }
#bcc-add-level:hover{ background:#e8f0fe; }
/* ---- Search ---- */
.bcc-search-wrap    { position:relative;margin-bottom:8px; }
.bcc-search-input   { width:100%;padding:7px 32px 7px 10px;border:1px solid #ced4da;
                      border-radius:4px;font-size:.9em; }
.bcc-search-clear   { position:absolute;right:8px;top:50%;transform:translateY(-50%);
                      background:none;border:none;cursor:pointer;color:#adb5bd;font-size:1.1em; }
/* ---- Sidebar ---- */
.bcc-tpl-item       { padding:8px 10px;border-bottom:1px solid #f0f0f0;
                      display:flex;align-items:center;gap:6px; }
.bcc-tpl-item:last-child{ border-bottom:none; }
.bcc-tpl-load       { margin-left:auto;background:none;border:1px solid #28a745;
                      color:#28a745;border-radius:3px;padding:1px 8px;cursor:pointer;
                      font-size:.78em;white-space:nowrap; }
.bcc-tpl-load:hover { background:#28a745;color:#fff; }
</style>

<div class="bcc-layout">

<!-- ===== MAIN COLUMN ===== -->
<div class="bcc-main">
<form method="post" action="<?php echo (new moodle_url('/local/bulkcategory/index.php'))->out(false); ?>"
      id="bcc-main-form" enctype="multipart/form-data">
<input type="hidden" name="action"     value="preview">
<input type="hidden" name="sesskey"    value="<?php echo sesskey(); ?>">
<input type="hidden" name="input_mode" id="bcc-input-mode" value="<?php echo s($inputmode); ?>">

<!-- Hidden inputs that hold selected program IDs -->
<div id="bcc-programs-hidden"></div>

<!-- ===== CARD 1: Category Tree Browser ===== -->
<div class="bcc-card">
  <div class="bcc-card-title">Step 1 — Select Where to Create (Department / Program)</div>
  <p style="font-size:.85em;color:#6c757d;margin-bottom:10px;">
    Navigate the tree and click <strong>📌 Create under this</strong> on the <strong>Department</strong> (or any category)
    you want to build your structure inside. You can select multiple — the same structure will be created under each one.
  </p>

  <!-- Search box -->
  <div class="bcc-search-wrap">
    <input type="text" id="bcc-cat-search" class="bcc-search-input"
           placeholder="&#128269; Search categories by name..."
           oninput="bccSearchCategories(this.value)">
    <button type="button" class="bcc-search-clear" onclick="bccClearSearch()" title="Clear">&#10005;</button>
  </div>

  <!-- Tree container -->
  <div class="bcc-tree-browser" id="bcc-tree-root">
    <div style="padding:12px;color:#6c757d;font-size:.9em;">Loading categories...</div>
  </div>

  <!-- Selected programs display -->
  <div style="margin-top:10px;">
    <div style="font-size:.83em;font-weight:600;color:#495057;margin-bottom:4px;">
      Selected Programs: <span id="bcc-sel-count" style="color:#0f6cbf;">0</span>
    </div>
    <div class="bcc-selected-area" id="bcc-selected-area">
      <span style="color:#adb5bd;font-size:.82em;" id="bcc-sel-placeholder">No programs selected yet.</span>
    </div>
  </div>
</div>

<!-- ===== CARD 2: Tabs — Form / CSV ===== -->
<div class="bcc-card" style="padding-top:0;">
  <div class="bcc-tab-bar">
    <div class="bcc-tab <?php echo $inputmode === 'form' ? 'active' : ''; ?>"
         id="tab-form-btn" onclick="bccSwitchTab('form')">&#9998; Create by Form</div>
    <div class="bcc-tab <?php echo $inputmode === 'csv' ? 'active' : ''; ?>"
         id="tab-csv-btn"  onclick="bccSwitchTab('csv')">&#128196; Create from CSV</div>
    <div class="bcc-tab <?php echo $inputmode === 'build' ? 'active' : ''; ?>"
         id="tab-build-btn" onclick="bccSwitchTab('build')">&#127959; Build Structure</div>
  </div>

  <!-- ===== FORM TAB ===== -->
  <div id="tab-form-panel" class="bcc-tab-panel <?php echo $inputmode === 'form' ? 'active' : ''; ?>">
    <div class="bcc-card-title">Step 2 — Define Hierarchy Levels</div>
    <p style="font-size:.84em;color:#6c757d;margin-bottom:12px;">
      Each row = one level of the hierarchy. Values are comma-separated. Use the <strong>&#8597;</strong>
      handle to drag and reorder. Click <strong>+ Add Level</strong> for more levels.
      All fields are free text — no restrictions on names or values.
    </p>
    <div style="background:#fff3cd;border:1px solid #ffc107;border-radius:5px;padding:10px 14px;font-size:.83em;margin-bottom:14px;">
      <strong>&#9432; This tab creates the same structure under every shift and semester equally.</strong><br>
      If different semesters or shifts have different numbers of sections — use the <strong><a href="#" onclick="bccSwitchTab('csv');return false;">Import by CSV tab</a></strong> instead.
    </div>

    <table id="bcc-levels-table">
      <thead>
        <tr>
          <th style="width:24px;"></th>
          <th style="width:160px;">Level Name</th>
          <th>Values <span style="color:red">*</span></th>
          <th style="width:160px;" title="Optional text added before each value. Example: label=&quot;Semester &quot; + values &quot;1,2,3&quot; creates: Semester 1, Semester 2, Semester 3">Label before each value <span style="color:#6c757d;font-size:.8em;">(?)</span></th>
          <th style="width:50px;"></th>
        </tr>
      </thead>
      <tbody id="bcc-levels-body">
        <?php foreach ($defaultLevelNames as $idx => $lname): ?>
        <tr class="bcc-level-row">
          <td class="bcc-drag-handle">&#8597;</td>
          <td><input type="text" name="level_names[]" class="bcc-input"
               value="<?php echo s($lname); ?>" placeholder="e.g. Session"></td>
          <td><input type="text" name="level_values[]" class="bcc-input"
               value="<?php echo s($defaultLevelValues[$idx] ?? ''); ?>"
               placeholder="e.g. Fall-2026, Spring-2027"></td>
          <td><input type="text" name="level_prefixes[]" class="bcc-input"
               value="<?php echo s($defaultLevelPrefixes[$idx] ?? ''); ?>"
               placeholder="e.g. Semester "></td>
          <td><button type="button" class="bcc-row-remove" onclick="bccRemoveLevel(this)">&#10005;</button></td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
    <button type="button" id="bcc-add-level" onclick="bccAddLevel()">+ Add Level</button>
  </div>

  <!-- ===== CSV TAB ===== -->
  <div id="tab-csv-panel" class="bcc-tab-panel <?php echo $inputmode === 'csv' ? 'active' : ''; ?>">
    <div class="bcc-card-title">Step 2 — Create from CSV</div>

    <!-- What to create toggle -->
    <div style="background:#f0f4ff;border:1px solid #b8c8f0;border-radius:6px;padding:12px 16px;margin-bottom:16px;">
      <strong>What do you want to create?</strong>&nbsp;&nbsp;
      <label style="cursor:pointer;margin-right:20px;">
        <input type="radio" name="bcc_csv_mode_radio" value="cat" checked onchange="bccCsvModeToggle('cat')">
        &nbsp;Category structure (Sessions, Semesters, Sections…)
      </label>
      <label style="cursor:pointer;">
        <input type="radio" name="bcc_csv_mode_radio" value="course" onchange="bccCsvModeToggle('course')">
        &nbsp;Courses + enrol teachers
      </label>
    </div>

    <!-- CATEGORIES sub-section -->
    <div id="bcc-csv-cat-section">
      <div class="alert alert-secondary" style="font-size:.84em;">
        <strong>Format:</strong> First row = column headers (level names). Each row = one exact path.<br>
        Select the parent in <strong>Step 1</strong> above — only the sub-levels go here.<br><br>
        <code>Session,Shift,Semester,Section<br>
        Fall-2026,Morning,Semester 1,Section A<br>
        Fall-2026,Morning,Semester 1,Section B<br>
        Fall-2026,Afternoon,Semester 2,Section A</code>
      </div>
      <div style="margin-bottom:14px;">
        <button type="button" class="btn btn-sm btn-outline-success" onclick="bccDownloadCsvTemplate()">
          &#11015; Download Template
        </button>
      </div>
      <div>
        <label style="font-weight:600;display:block;margin-bottom:5px;">Column Prefixes (optional)</label>
        <input type="text" name="csv_prefix_row" class="form-control"
               style="max-width:420px;font-size:.88em;"
               value="<?php echo s($csvprefraw ?? ''); ?>"
               placeholder="e.g.  ,  ,  Semester ,  Section ">
        <div style="font-size:.8em;color:#6c757d;margin-top:3px;">One prefix per column, comma-separated.</div>
      </div>
    </div>

    <!-- COURSES sub-section -->
    <div id="bcc-csv-course-section" style="display:none;">
      <div class="alert alert-secondary" style="font-size:.84em;">
        <strong>Format:</strong> Any number of category columns, then these 3 fixed columns at the end:<br>
        <code>Course Full Name, Course Short Name, Teacher Email</code><br><br>
        <code>Faculty,Department,Program,Session,Shift,Semester,Section,Course Full Name,Course Short Name,Teacher Email<br>
        Faculty of Computing,CS,BSCS,Fall-2026,Morning,Semester 1,Section A,Intro to Programming,CS101-F26-M-1-A,teacher@uni.edu</code><br><br>
        Categories are created automatically if they don't exist. Leave Teacher Email blank to skip enrolment.
      </div>
      <div style="margin-bottom:14px;">
        <button type="button" class="btn btn-sm btn-outline-success" onclick="bccDownloadCourseCsvTemplate()">
          &#11015; Download Template
        </button>
      </div>
      <div style="margin-bottom:14px;">
        <label style="font-weight:600;display:block;margin-bottom:5px;">Root Category (optional)</label>
        <select name="root_catid" id="bcc-course-rootcat" class="form-control" style="max-width:380px;">
          <option value="0">— Top level —</option>
          <?php foreach ($toplevelcats as $cat): ?>
          <option value="<?php echo (int)$cat->id; ?>"><?php echo s($cat->name); ?></option>
          <?php endforeach; ?>
        </select>
        <div style="font-size:.8em;color:#6c757d;margin-top:3px;">If selected, all categories from your CSV are created inside this root.</div>
      </div>
      <input type="hidden" name="phase" id="bcc-course-phase" value="" disabled>
    </div>

    <!-- Shared: file upload + paste area -->
    <div style="margin-bottom:14px;margin-top:16px;">
      <label style="font-weight:600;display:block;margin-bottom:5px;">Upload CSV File</label>
      <input type="file" accept=".csv,.txt" class="form-control"
             style="padding:4px;" onchange="bccLoadFile(this)">
      <div style="font-size:.8em;color:#6c757d;margin-top:3px;">Uploading a file fills the text area below automatically.</div>
    </div>

    <div style="margin-bottom:14px;">
      <label style="font-weight:600;display:block;margin-bottom:5px;">Paste CSV Content <span style="color:red">*</span></label>
      <textarea name="csv_text" id="bcc-csv-text" rows="10" class="form-control"
                style="font-family:monospace;font-size:.84em;"
                placeholder="Session,Shift,Semester,Section&#10;Fall-2026,Morning,1,A&#10;Fall-2026,Morning,1,B"><?php echo s($csvtext); ?></textarea>
    </div>
  </div>

  <!-- ===== BUILD STRUCTURE TAB ===== -->
  <div id="tab-build-panel" class="bcc-tab-panel <?php echo $inputmode === 'build' ? 'active' : ''; ?>">
    <div class="bcc-card-title">Step 2 — Build Structure Manually</div>
    <p style="font-size:.84em;color:#6c757d;margin-bottom:14px;">
      Plan your category structure below — <strong>nothing is created in Moodle until you click Preview Categories</strong>.
      Use <strong>Step 1</strong> above to optionally place it under an existing category, or leave empty to create at top level.
      The ✕ button only removes an item from this plan, not from Moodle.
    </p>

    <!-- Add root category -->
    <div style="display:flex;gap:8px;margin-bottom:12px;align-items:center;">
      <input type="text" id="bcc-build-root-input" class="form-control form-control-sm"
             style="max-width:340px;" placeholder="e.g. Faculty of Computer Science &amp; Engineering"
             onkeydown="if(event.key==='Enter'){event.preventDefault();bccBuildAddRoot();}">
      <button type="button" class="btn btn-sm btn-primary" onclick="bccBuildAddRoot()">+ Add Category</button>
    </div>

    <!-- Tree display -->
    <div id="bcc-build-tree-container"
         style="border:1px solid #dee2e6;border-radius:6px;min-height:80px;max-height:420px;overflow-y:auto;background:#fafafa;margin-bottom:10px;">
      <div style="padding:16px;color:#adb5bd;font-size:.88em;text-align:center;">
        No categories added yet. Type a name above and click <strong>+ Add Category</strong>.
      </div>
    </div>

    <input type="hidden" name="build_tree" id="bcc-build-json" value="[]">
  </div>
</div>

<!-- ===== Submit ===== -->
<div>
  <button type="submit" class="btn btn-primary btn-lg" onclick="return bccValidateSubmit()">
    &#128065; Preview Categories
  </button>
</div>

</form>
</div><!-- /main -->

<!-- ===== SIDEBAR ===== -->
<div class="bcc-sidebar">

  <!-- Save Template -->
  <div class="bcc-card">
    <div class="bcc-card-title" style="font-size:.95em;">&#128190; Save as Template</div>
    <p style="font-size:.8em;color:#6c757d;margin-bottom:10px;">
      Save the current level configuration so you can reuse it next semester without re-entering everything.
    </p>
    <input type="text" id="bcc-tpl-name" class="form-control form-control-sm mb-2"
           placeholder="Template name, e.g. UG 8-Sem 3-Section">
    <textarea id="bcc-tpl-desc" class="form-control form-control-sm mb-2" rows="2"
              placeholder="Optional description"></textarea>
    <button type="button" class="btn btn-sm btn-success w-100" onclick="bccSaveTemplate()">
      Save Template
    </button>
    <div id="bcc-tpl-save-msg" style="font-size:.8em;margin-top:5px;"></div>
  </div>

  <!-- Saved Templates -->
  <div class="bcc-card">
    <div class="bcc-card-title" style="font-size:.95em;">&#128196; Saved Templates</div>
    <div id="bcc-templates-list">
      <?php if (empty($savedTemplates)): ?>
        <div style="font-size:.82em;color:#adb5bd;padding:8px 0;">No templates saved yet.</div>
      <?php else: ?>
        <?php foreach ($savedTemplates as $tpl): ?>
        <div class="bcc-tpl-item">
          <div style="flex:1;min-width:0;">
            <div style="font-weight:600;font-size:.88em;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;">
              <?php echo s($tpl->name); ?></div>
            <?php if ($tpl->description): ?>
            <div style="font-size:.75em;color:#6c757d;"><?php echo s($tpl->description); ?></div>
            <?php endif; ?>
            <div style="font-size:.72em;color:#adb5bd;"><?php echo strtoupper($tpl->input_mode); ?> mode</div>
          </div>
          <button type="button" class="bcc-tpl-load"
                  onclick="bccLoadTemplate(<?php echo (int)$tpl->id; ?>)">Load</button>
        </div>
        <?php endforeach; ?>
      <?php endif; ?>
    </div>
    <div style="margin-top:10px;">
      <a href="<?php echo (new moodle_url('/local/bulkcategory/templates.php'))->out(false); ?>"
         style="font-size:.8em;color:#0f6cbf;">Manage all templates &rarr;</a>
    </div>
  </div>

</div><!-- /sidebar -->
</div><!-- /layout -->

<script>
// =======================================================================
// GLOBALS
// =======================================================================
var BCC_AJAX    = '<?php echo $ajaxUrl; ?>';
var BCC_SESSKEY = '<?php echo sesskey(); ?>';
var bccSelected = {}; // {id: {id, name, path}}

// =======================================================================
// CATEGORY TREE BROWSER
// =======================================================================
function bccLoadChildren(parentid, containerEl, depth) {
    depth = depth || 0;
    containerEl.innerHTML = '<div style="padding:8px 10px;color:#adb5bd;font-size:.82em;">Loading...</div>';

    fetch(BCC_AJAX + '?action=get_children&parentid=' + parentid)
        .then(function(r){ return r.json(); })
        .then(function(data){
            containerEl.innerHTML = '';
            if (!data.categories || data.categories.length === 0) {
                containerEl.innerHTML = '<div style="padding:8px 10px;color:#adb5bd;font-size:.8em;font-style:italic;">No sub-categories found.</div>';
                return;
            }
            data.categories.forEach(function(cat){
                var row = document.createElement('div');
                row.className = 'bcc-tree-node';
                row.style.paddingLeft = (10 + depth * 20) + 'px';
                row.dataset.catid   = cat.id;
                row.dataset.catname = cat.name;

                // Expand arrow
                var arrow = document.createElement('button');
                arrow.type = 'button';
                arrow.className = 'bcc-expand-btn';
                arrow.innerHTML = cat.haschildren ? '&#9654;' : '&nbsp;';
                arrow.title = cat.haschildren ? 'Expand' : '';
                if (cat.haschildren) {
                    arrow.onclick = function(){ bccToggleExpand(cat.id, row, depth); };
                }
                row.appendChild(arrow);

                // Name
                var nameSpan = document.createElement('span');
                nameSpan.className = 'bcc-node-name';
                nameSpan.textContent = cat.name;
                row.appendChild(nameSpan);

                // Select button
                var selBtn = document.createElement('button');
                selBtn.type = 'button';
                selBtn.className = 'bcc-select-btn';
                selBtn.dataset.catid = cat.id;
                selBtn.innerHTML = bccSelected[cat.id] ? '&#10003; Selected' : '&#128204; Create under this';
                selBtn.style.background = bccSelected[cat.id] ? '#0f6cbf' : '';
                selBtn.style.color = bccSelected[cat.id] ? '#fff' : '';
                selBtn.onclick = function(){ bccToggleSelect(cat.id, cat.name, row); };
                row.appendChild(selBtn);

                containerEl.appendChild(row);
            });
        })
        .catch(function(){ containerEl.innerHTML = '<div style="padding:8px;color:#dc3545;">Failed to load categories.</div>'; });
}

function bccToggleExpand(catid, rowEl, depth) {
    var arrow   = rowEl.querySelector('.bcc-expand-btn');
    var nextEl  = rowEl.nextElementSibling;
    var isOpen  = nextEl && nextEl.classList.contains('bcc-subtree-container') && nextEl.dataset.parent == catid;

    if (isOpen) {
        // Collapse
        nextEl.remove();
        arrow.innerHTML = '&#9654;';
    } else {
        // Expand
        var subContainer = document.createElement('div');
        subContainer.className = 'bcc-subtree-container';
        subContainer.dataset.parent = catid;
        rowEl.insertAdjacentElement('afterend', subContainer);
        arrow.innerHTML = '&#9660;';
        bccLoadChildren(catid, subContainer, depth + 1);
    }
}

function bccToggleSelect(catid, catname, rowEl) {
    var btn = rowEl.querySelector('.bcc-select-btn');
    if (bccSelected[catid]) {
        // Deselect
        delete bccSelected[catid];
        btn.innerHTML = 'Select';
        btn.style.background = '';
        btn.style.color = '';
    } else {
        // Select — build full path
        var path = bccBuildPath(catid);
        bccSelected[catid] = {id: catid, name: catname, path: path || catname};
        btn.innerHTML = '&#10003; Selected';
        btn.style.background = '#0f6cbf';
        btn.style.color = '#fff';
    }
    bccRenderSelected();
}

function bccBuildPath(catid) {
    // Walk up the DOM to reconstruct path from rendered rows
    var rows = document.querySelectorAll('#bcc-tree-root .bcc-tree-node[data-catid="' + catid + '"]');
    if (!rows.length) return '';
    return rows[0].querySelector('.bcc-node-name').textContent;
}

function bccRenderSelected() {
    var area  = document.getElementById('bcc-selected-area');
    var count = document.getElementById('bcc-sel-count');
    var ph    = document.getElementById('bcc-sel-placeholder');
    var hidden = document.getElementById('bcc-programs-hidden');

    area.innerHTML = '';
    hidden.innerHTML = '';

    var keys = Object.keys(bccSelected);
    count.textContent = keys.length;

    if (keys.length === 0) {
        area.appendChild(document.createTextNode(''));
        if (ph) { ph.style.display = ''; ph.textContent = 'No programs selected yet.'; area.appendChild(ph); }
    } else {
        keys.forEach(function(id){
            var item = bccSelected[id];
            // Tag
            var tag  = document.createElement('div');
            tag.className = 'bcc-tag';
            tag.innerHTML = '<span title="' + item.path + '">' + item.path + '</span>'
                          + '<button type="button" title="Remove" onclick="bccDeselect(' + id + ')">&#10005;</button>';
            area.appendChild(tag);
            // Hidden input
            var inp = document.createElement('input');
            inp.type = 'hidden'; inp.name = 'programs[]'; inp.value = id;
            hidden.appendChild(inp);
        });
    }
}

function bccDeselect(catid) {
    delete bccSelected[catid];
    // Also update button state in tree
    var btns = document.querySelectorAll('.bcc-select-btn[data-catid="' + catid + '"]');
    btns.forEach(function(b){ b.innerHTML = 'Select'; b.style.background=''; b.style.color=''; });
    bccRenderSelected();
}

// Search — debounced (400ms), minimum 3 chars, user feedback at each stage
var bccSearchTimer = null;
var bccLastQuery   = '';

function bccSearchCategories(q) {
    clearTimeout(bccSearchTimer);
    q = q.trim();

    // Immediately show hint if too short
    if (q.length === 0) {
        bccLoadChildren(0, document.getElementById('bcc-tree-root'), 0);
        return;
    }
    if (q.length < 3) {
        document.getElementById('bcc-tree-root').innerHTML =
            '<div style="padding:10px;color:#adb5bd;font-size:.84em;">Type at least 3 characters to search...</div>';
        return;
    }
    // Skip if same as last fired query
    if (q === bccLastQuery) return;

    // Debounce: wait 400ms after user stops typing before hitting the server
    bccSearchTimer = setTimeout(function() {
        bccLastQuery = q;
        var root = document.getElementById('bcc-tree-root');
        root.innerHTML = '<div style="padding:10px;color:#6c757d;font-size:.84em;">&#128269; Searching...</div>';

        fetch(BCC_AJAX + '?action=search&q=' + encodeURIComponent(q))
            .then(function(r){ return r.json(); })
            .then(function(data){
                root.innerHTML = '';
                if (data.error === 'min3chars') return;
                if (!data.categories || data.categories.length === 0) {
                    root.innerHTML = '<div style="padding:10px;color:#6c757d;font-size:.84em;">No categories found for <strong>' + escHtml(q) + '</strong>.</div>';
                    return;
                }
            data.categories.forEach(function(cat){
                var row = document.createElement('div');
                row.className = 'bcc-tree-node';
                row.dataset.catid   = cat.id;
                row.dataset.catname = cat.name;

                var nameSpan = document.createElement('span');
                nameSpan.className = 'bcc-node-name';
                nameSpan.innerHTML = '<strong>' + escHtml(cat.name) + '</strong> '
                                   + '<small style="color:#6c757d;">' + escHtml(cat.path) + '</small>';
                row.appendChild(nameSpan);

                var selBtn = document.createElement('button');
                selBtn.type = 'button'; selBtn.className = 'bcc-select-btn';
                selBtn.dataset.catid = cat.id;
                selBtn.innerHTML = bccSelected[cat.id] ? '&#10003; Selected' : '&#128204; Create under this';
                selBtn.style.background = bccSelected[cat.id] ? '#0f6cbf' : '';
                selBtn.style.color = bccSelected[cat.id] ? '#fff' : '';
                selBtn.onclick = function(){
                    bccToggleSelect(cat.id, cat.name, row);
                    // Also update path with full path from search result
                    if (bccSelected[cat.id]) bccSelected[cat.id].path = cat.path;
                    bccRenderSelected();
                };
                row.appendChild(selBtn);
                root.appendChild(row);
            });
        })
        .catch(function(){
            document.getElementById('bcc-tree-root').innerHTML =
                '<div style="padding:10px;color:#dc3545;font-size:.84em;">Search failed. Please try again.</div>';
        });
    }, 400); // 400ms debounce — waits for user to stop typing
}

function bccClearSearch() {
    clearTimeout(bccSearchTimer);
    bccLastQuery = '';
    document.getElementById('bcc-cat-search').value = '';
    bccLoadChildren(0, document.getElementById('bcc-tree-root'), 0);
}

function escHtml(s) {
    return String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
}

// Initial load
bccLoadChildren(0, document.getElementById('bcc-tree-root'), 0);

// =======================================================================
// TABS
// =======================================================================
function bccSwitchTab(mode) {
    ['form','csv','build'].forEach(function(m){
        document.getElementById('tab-'+m+'-panel').classList.toggle('active', m === mode);
        document.getElementById('tab-'+m+'-btn').classList.toggle('active',   m === mode);
    });
    document.getElementById('bcc-input-mode').value = mode;
}

// =======================================================================
// DYNAMIC LEVEL ROWS
// =======================================================================
function bccAddLevel() {
    var tr = document.createElement('tr');
    tr.className = 'bcc-level-row';
    tr.innerHTML = '<td class="bcc-drag-handle">&#8597;</td>'
      + '<td><input type="text" name="level_names[]" class="bcc-input" placeholder="e.g. Shift"></td>'
      + '<td><input type="text" name="level_values[]" class="bcc-input" placeholder="e.g. Morning, Afternoon"></td>'
      + '<td><input type="text" name="level_prefixes[]" class="bcc-input" placeholder=""></td>'
      + '<td><button type="button" class="bcc-row-remove" onclick="bccRemoveLevel(this)">&#10005;</button></td>';
    document.getElementById('bcc-levels-body').appendChild(tr);
    tr.querySelector('input').focus();
}

function bccRemoveLevel(btn) {
    if (document.querySelectorAll('.bcc-level-row').length <= 1) {
        alert('At least one level is required.'); return;
    }
    btn.closest('.bcc-level-row').remove();
}

// Drag reorder
(function(){
    var src = null;
    document.addEventListener('dragstart', function(e){
        var r = e.target.closest('.bcc-level-row');
        if (r){ src = r; r.style.opacity = '.4'; e.dataTransfer.effectAllowed = 'move'; }
    });
    document.addEventListener('dragend', function(e){
        var r = e.target.closest('.bcc-level-row'); if (r) r.style.opacity='1';
    });
    document.addEventListener('dragover', function(e){
        var r = e.target.closest('.bcc-level-row');
        if (r && src && r !== src){ e.preventDefault(); e.dataTransfer.dropEffect='move'; }
    });
    document.addEventListener('drop', function(e){
        var r = e.target.closest('.bcc-level-row');
        if (r && src && r !== src){
            e.preventDefault();
            var b = document.getElementById('bcc-levels-body'), rows = Array.from(b.querySelectorAll('.bcc-level-row'));
            if (rows.indexOf(src) < rows.indexOf(r)) b.insertBefore(src, r.nextSibling);
            else b.insertBefore(src, r);
        }
    });
    document.addEventListener('mousedown', function(e){
        if (e.target.classList.contains('bcc-drag-handle'))
            e.target.closest('.bcc-level-row')?.setAttribute('draggable','true');
    });
    document.addEventListener('mouseup', function(){
        document.querySelectorAll('.bcc-level-row[draggable="true"]')
            .forEach(function(r){ r.setAttribute('draggable','false'); });
    });
})();

// =======================================================================
// CSV FILE READER
// =======================================================================
function bccLoadFile(input) {
    if (!input.files || !input.files[0]) return;
    var r = new FileReader();
    r.onload = function(e){ document.getElementById('bcc-csv-text').value = e.target.result; };
    r.readAsText(input.files[0]);
}

// =======================================================================
// TEMPLATES
// =======================================================================
function bccSaveTemplate() {
    var name = document.getElementById('bcc-tpl-name').value.trim();
    if (!name) { alert('Please enter a template name.'); return; }

    var mode   = document.getElementById('bcc-input-mode').value;
    var levels = [];
    if (mode === 'form') {
        var names    = Array.from(document.querySelectorAll('input[name="level_names[]"]')).map(i=>i.value.trim());
        var values   = Array.from(document.querySelectorAll('input[name="level_values[]"]')).map(i=>i.value.trim());
        var prefixes = Array.from(document.querySelectorAll('input[name="level_prefixes[]"]')).map(i=>i.value.trim());
        names.forEach(function(n,i){ if(n) levels.push({label:n, values:values[i]||'', prefix:prefixes[i]||''}); });
    }

    var fd = new FormData();
    fd.append('action',      'save_template');
    fd.append('sesskey',     BCC_SESSKEY);
    fd.append('tpl_name',    name);
    fd.append('tpl_desc',    document.getElementById('bcc-tpl-desc').value.trim());
    fd.append('input_mode',  mode);
    fd.append('levels_json', JSON.stringify(levels));

    fetch(BCC_AJAX, { method:'POST', body:fd })
        .then(function(r){ return r.json(); })
        .then(function(d){
            if (d.error) { document.getElementById('bcc-tpl-save-msg').innerHTML = '<span style="color:#dc3545;">Error: '+d.error+'</span>'; return; }
            document.getElementById('bcc-tpl-save-msg').innerHTML = '<span style="color:#28a745;">&#10003; Saved!</span>';
            document.getElementById('bcc-tpl-name').value = '';
            document.getElementById('bcc-tpl-desc').value = '';
            // Refresh template list
            location.reload();
        });
}

function bccLoadTemplate(tplId) {
    fetch(BCC_AJAX + '?action=load_template&tpl_id=' + tplId)
        .then(function(r){ return r.json(); })
        .then(function(d){
            if (d.error) { alert('Could not load template: ' + d.error); return; }

            // Switch to correct tab
            bccSwitchTab(d.input_mode || 'form');

            // Fill levels
            if (d.input_mode === 'form' && d.levels) {
                var tbody = document.getElementById('bcc-levels-body');
                tbody.innerHTML = '';
                d.levels.forEach(function(lv){
                    var tr = document.createElement('tr');
                    tr.className = 'bcc-level-row';
                    tr.innerHTML = '<td class="bcc-drag-handle">&#8597;</td>'
                      + '<td><input type="text" name="level_names[]" class="bcc-input" value="'+escHtml(lv.label||'')+'"></td>'
                      + '<td><input type="text" name="level_values[]" class="bcc-input" value="'+escHtml(lv.values||'')+'"></td>'
                      + '<td><input type="text" name="level_prefixes[]" class="bcc-input" value="'+escHtml(lv.prefix||'')+'"></td>'
                      + '<td><button type="button" class="bcc-row-remove" onclick="bccRemoveLevel(this)">&#10005;</button></td>';
                    tbody.appendChild(tr);
                });
                alert('Template "' + d.name + '" loaded. Now select your parent program(s) and click Preview.');
            }
        });
}

// =======================================================================
// BUILD STRUCTURE TREE
// =======================================================================
var bccBuildNodes  = {};
var bccBuildRootIds = [];
var bccBuildNextId  = 1;

function bccBuildAddRoot() {
    var inp  = document.getElementById('bcc-build-root-input');
    var name = inp.value.trim();
    if (!name) { inp.focus(); return; }
    bccBuildAddNode(name, null);
    inp.value = '';
    inp.focus();
}

function bccBuildAddNode(name, parentId) {
    var id = bccBuildNextId++;
    bccBuildNodes[id] = {id: id, name: name, parentId: parentId, childIds: []};
    if (parentId === null) {
        bccBuildRootIds.push(id);
    } else {
        bccBuildNodes[parentId].childIds.push(id);
    }
    bccBuildRender();
}

function bccBuildDeleteNode(nodeId) {
    function del(id) {
        var n = bccBuildNodes[id];
        if (!n) return;
        n.childIds.forEach(del);
        delete bccBuildNodes[id];
    }
    var node = bccBuildNodes[nodeId];
    if (!node) return;
    if (node.parentId === null) {
        bccBuildRootIds = bccBuildRootIds.filter(function(i){ return i !== nodeId; });
    } else {
        var p = bccBuildNodes[node.parentId];
        if (p) p.childIds = p.childIds.filter(function(i){ return i !== nodeId; });
    }
    del(nodeId);
    bccBuildRender();
}

function bccBuildToArray(ids) {
    return ids.map(function(id) {
        var n = bccBuildNodes[id];
        return {name: n.name, children: bccBuildToArray(n.childIds)};
    });
}

function bccBuildSerialize() {
    var arr = bccBuildToArray(bccBuildRootIds);
    document.getElementById('bcc-build-json').value = JSON.stringify(arr);
    try { sessionStorage.setItem('bccBuildTree', JSON.stringify(arr)); } catch(e){}
}

function bccBuildRestoreFromArray(nodes, parentId) {
    nodes.forEach(function(n) {
        var name = (n.name || '').trim();
        if (!name) return;
        var id = bccBuildNextId++;
        bccBuildNodes[id] = {id: id, name: name, parentId: parentId, childIds: []};
        if (parentId === null) bccBuildRootIds.push(id);
        else bccBuildNodes[parentId].childIds.push(id);
        if (n.children && n.children.length) bccBuildRestoreFromArray(n.children, id);
    });
}

function bccBuildMoveNode(nodeId, dir) {
    var node = bccBuildNodes[nodeId];
    if (!node) return;
    var siblings = node.parentId === null ? bccBuildRootIds : bccBuildNodes[node.parentId].childIds;
    var idx = siblings.indexOf(nodeId);
    var swapIdx = idx + dir;
    if (swapIdx < 0 || swapIdx >= siblings.length) return;
    var tmp = siblings[idx]; siblings[idx] = siblings[swapIdx]; siblings[swapIdx] = tmp;
    bccBuildRender();
}

function bccBuildRender() {
    var wrap = document.getElementById('bcc-build-tree-container');
    wrap.innerHTML = '';
    if (bccBuildRootIds.length === 0) {
        wrap.innerHTML = '<div style="padding:16px;color:#adb5bd;font-size:.88em;text-align:center;">No categories added yet. Type a name above and click <strong>+ Add Category</strong>.</div>';
        return;
    }
    function renderIds(ids, depth) {
        ids.forEach(function(id) {
            var node = bccBuildNodes[id];

            // Main row — name + two small buttons only
            var row = document.createElement('div');
            row.style.cssText = 'display:flex;align-items:center;gap:6px;padding:5px 8px 5px '+(8+depth*22)+'px;border-bottom:1px solid #f0f0f0;';

            var icon = document.createElement('span');
            icon.textContent = node.childIds.length > 0 ? '📁' : '📄';
            icon.style.flexShrink = '0';
            row.appendChild(icon);

            var lbl = document.createElement('span');
            lbl.textContent = node.name;
            lbl.style.cssText = 'flex:1;font-size:.9em;';
            row.appendChild(lbl);

            var siblings = node.parentId === null ? bccBuildRootIds : bccBuildNodes[node.parentId].childIds;
            var idx = siblings.indexOf(id);
            var btnStyle = 'font-size:.78em;padding:1px 5px;border:1px solid #ccc;background:none;color:#555;border-radius:3px;cursor:pointer;flex-shrink:0;';

            var upBtn = document.createElement('button');
            upBtn.type = 'button'; upBtn.textContent = '↑'; upBtn.title = 'Move up';
            upBtn.style.cssText = btnStyle;
            upBtn.disabled = idx === 0;
            upBtn.onclick = (function(nid){ return function(){ bccBuildMoveNode(nid, -1); }; })(id);

            var dnBtn = document.createElement('button');
            dnBtn.type = 'button'; dnBtn.textContent = '↓'; dnBtn.title = 'Move down';
            dnBtn.style.cssText = btnStyle;
            dnBtn.disabled = idx === siblings.length - 1;
            dnBtn.onclick = (function(nid){ return function(){ bccBuildMoveNode(nid, 1); }; })(id);

            var childBtn = document.createElement('button');
            childBtn.type = 'button';
            childBtn.textContent = '+ Subcategory';
            childBtn.style.cssText = 'font-size:.76em;padding:2px 8px;border:1px solid #0f6cbf;background:none;color:#0f6cbf;border-radius:3px;cursor:pointer;white-space:nowrap;flex-shrink:0;';

            var delBtn = document.createElement('button');
            delBtn.type = 'button';
            delBtn.innerHTML = '&#10005;';
            delBtn.title = 'Delete this and all children';
            delBtn.style.cssText = 'font-size:.8em;padding:2px 7px;border:1px solid #dc3545;background:none;color:#dc3545;border-radius:3px;cursor:pointer;flex-shrink:0;';
            delBtn.onclick = (function(nid){ return function(){
                bccBuildDeleteNode(nid);
            }; })(id);

            row.appendChild(upBtn);
            row.appendChild(dnBtn);
            row.appendChild(childBtn);
            row.appendChild(delBtn);
            wrap.appendChild(row);

            // Inline input row — hidden until "+ Child" clicked
            var inputRow = document.createElement('div');
            inputRow.style.cssText = 'display:none;align-items:center;gap:6px;padding:4px 8px 4px '+(8+depth*22+22)+'px;background:#f0f6ff;border-bottom:1px solid #d0e3ff;';

            var childInp = document.createElement('input');
            childInp.type = 'text';
            childInp.placeholder = 'Sub-category name…';
            childInp.style.cssText = 'flex:1;border:1px solid #b0c8f0;border-radius:3px;padding:3px 8px;font-size:.84em;min-width:0;';

            var addBtn = document.createElement('button');
            addBtn.type = 'button';
            addBtn.textContent = 'Add';
            addBtn.style.cssText = 'font-size:.82em;padding:3px 12px;border:none;background:#0f6cbf;color:#fff;border-radius:3px;cursor:pointer;white-space:nowrap;flex-shrink:0;';

            var cancelBtn = document.createElement('button');
            cancelBtn.type = 'button';
            cancelBtn.textContent = 'Cancel';
            cancelBtn.style.cssText = 'font-size:.82em;padding:3px 8px;border:1px solid #aaa;background:none;color:#666;border-radius:3px;cursor:pointer;flex-shrink:0;';

            inputRow.appendChild(childInp);
            inputRow.appendChild(addBtn);
            inputRow.appendChild(cancelBtn);
            wrap.appendChild(inputRow);

            // Wire up events
            childBtn.onclick = function() {
                inputRow.style.display = 'flex';
                childBtn.style.display = 'none';
                childInp.focus();
            };
            cancelBtn.onclick = function() {
                inputRow.style.display = 'none';
                childBtn.style.display = '';
                childInp.value = '';
            };
            addBtn.onclick = (function(nid, inp, irow, cbtn){ return function(){
                var n = inp.value.trim(); if (!n) { inp.focus(); return; }
                bccBuildAddNode(n, nid);
            }; })(id, childInp, inputRow, childBtn);
            childInp.onkeydown = (function(btn, cbtn){ return function(e){
                if (e.key === 'Enter') { e.preventDefault(); btn.click(); }
                if (e.key === 'Escape') { cbtn.click(); }
            }; })(addBtn, cancelBtn);

            if (node.childIds.length > 0) renderIds(node.childIds, depth + 1);
        });
    }
    renderIds(bccBuildRootIds, 0);
}

// Restore build tree from sessionStorage (survives Back button from preview)
(function() {
    try {
        var saved = sessionStorage.getItem('bccBuildTree');
        if (saved) {
            var arr = JSON.parse(saved);
            if (arr && arr.length) {
                bccBuildRestoreFromArray(arr, null);
                bccBuildRender();
                bccSwitchTab('build');
            }
        }
    } catch(e) {}
})();

// =======================================================================
// CSV MODE TOGGLE (categories vs courses)
// =======================================================================
var bccCsvCourseMode = false;

function bccCsvModeToggle(mode) {
    bccCsvCourseMode = (mode === 'course');
    document.getElementById('bcc-csv-cat-section').style.display    = bccCsvCourseMode ? 'none' : '';
    document.getElementById('bcc-csv-course-section').style.display = bccCsvCourseMode ? ''     : 'none';
    var form  = document.getElementById('bcc-main-form');
    var phase = document.getElementById('bcc-course-phase');
    if (bccCsvCourseMode) {
        form.action = '<?php echo addslashes($coursesUrl); ?>';
        phase.value = '2';
        phase.removeAttribute('disabled');
    } else {
        form.action = '<?php echo (new moodle_url('/local/bulkcategory/index.php'))->out(false); ?>';
        phase.value = '';
        phase.setAttribute('disabled', 'disabled');
    }
}

function bccDownloadCourseCsvTemplate() {
    var csv = [
        'Faculty,Department,Program,Session,Shift,Semester,Section,Course Full Name,Course Short Name,Teacher Email',
        'Faculty of Computing,Computer Science,BSCS,Fall-2026,Morning,Semester 1,Section A,Introduction to Programming,CS101-F26-M-1-A,teacher@university.edu',
        'Faculty of Computing,Computer Science,BSCS,Fall-2026,Morning,Semester 1,Section B,Introduction to Programming,CS101-F26-M-1-B,',
        'Faculty of Computing,Computer Science,BSCS,Fall-2026,Afternoon,Semester 2,Section A,Data Structures,DS201-F26-A-2-A,teacher2@university.edu',
        'Faculty of Arts & Social Sciences,English,BA English,Fall-2026,Morning,Semester 1,Section A,English Literature I,ENG101-F26-M-1-A,',
    ].join('\r\n');
    var blob = new Blob([csv], {type:'text/csv'});
    var a = document.createElement('a');
    a.href = URL.createObjectURL(blob);
    a.download = 'course_creator_template.csv';
    a.click();
}

// =======================================================================
// FORM VALIDATION
// =======================================================================
function bccValidateSubmit() {
    var mode = document.getElementById('bcc-input-mode').value;
    if (mode === 'build') {
        bccBuildSerialize();
        if (bccBuildRootIds.length === 0) {
            alert('Please add at least one category in the tree builder.');
            return false;
        }
        return true;
    }
    // Courses-from-CSV mode: skip program selection, just need CSV text
    if (mode === 'csv' && bccCsvCourseMode) {
        if (!document.getElementById('bcc-csv-text').value.trim()) {
            alert('Please paste CSV content or upload a CSV file.');
            return false;
        }
        return true;
    }
    if (Object.keys(bccSelected).length === 0) {
        alert('Please select at least one parent program from the category tree.');
        return false;
    }
    if (mode === 'form') {
        var hasLevel = Array.from(document.querySelectorAll('input[name="level_values[]"]'))
                           .some(function(i){ return i.value.trim() !== ''; });
        if (!hasLevel) { alert('Please add values to at least one level.'); return false; }
    } else {
        if (!document.getElementById('bcc-csv-text').value.trim()) {
            alert('Please paste CSV content or upload a CSV file.'); return false;
        }
    }
    return true;
}

// =======================================================================
// CSV TEMPLATE DOWNLOAD
// =======================================================================
function bccDownloadCsvTemplate() {
    // Headers = your level names. Values = one complete path per row.
    // The parent program is selected in Step 1 — only list sub-levels here.
    var csv = [
        'Session,Shift,Semester,Section',
        'Fall-2026,Morning,Semester 1,Section A',
        'Fall-2026,Morning,Semester 1,Section B',
        'Fall-2026,Morning,Semester 2,Section A',
        'Fall-2026,Morning,Semester 2,Section B',
        'Fall-2026,Afternoon,Semester 1,Section A',
        'Fall-2026,Afternoon,Semester 2,Section A',
        'Spring-2027,Morning,Semester 1,Section A',
        'Spring-2027,Morning,Semester 1,Section B',
    ].join('\r\n');
    var blob = new Blob([csv], {type: 'text/csv'});
    var a = document.createElement('a');
    a.href = URL.createObjectURL(blob);
    a.download = 'bulk_category_template.csv';
    a.click();
}
</script>

<?php
echo $OUTPUT->footer();
