<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

/**
 * Bulk Category Manager — edit / delete / rename existing categories in bulk.
 *
 * Phase 1 (action=browse)  : Select a parent category to browse.
 * Phase 2 (action=select)  : Checkbox tree; pick action (delete / rename).
 * Phase 3 (action=confirm) : Preview the action — show what will change.
 * Phase 4 (action=execute) : Run the action and show results.
 *
 * @package    local_bulkcategory
 * @copyright  2026 SA Shirani
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once('../../config.php');
require_once($CFG->libdir . '/adminlib.php');

// -----------------------------------------------------------------------
// Bootstrap
// -----------------------------------------------------------------------
require_login();

$syscontext = context_system::instance();
$PAGE->set_context($syscontext);
$PAGE->set_url(new moodle_url('/local/bulkcategory/manage.php'));
$PAGE->set_title(get_string('managetitle', 'local_bulkcategory'));
$PAGE->set_heading(get_string('managetitle', 'local_bulkcategory'));
$PAGE->set_pagelayout('admin');

// -----------------------------------------------------------------------
// Permission check
// -----------------------------------------------------------------------
$isadmin        = is_siteadmin($USER);
$enablemanagers = (bool) get_config('local_bulkcategory', 'enablemanagers');
$ismanager      = has_capability('moodle/category:manage', $syscontext);

if (!$isadmin && !($enablemanagers && $ismanager)) {
    throw new moodle_exception('nopermission', 'error');
}

// =======================================================================
// HELPER FUNCTIONS
// =======================================================================

/**
 * Recursively build a flat list of all descendants.
 * Returns array of ['id'=>int, 'name'=>string, 'depth'=>int, 'path'=>string]
 */
function bcc_get_descendants(int $parentid, int $depth = 0, string $parentpath = ''): array {
    global $DB;
    $children = $DB->get_records(
        'course_categories', ['parent' => $parentid], 'sortorder ASC', 'id,name,parent'
    );
    $list = [];
    foreach ($children as $cat) {
        $path   = $parentpath === '' ? $cat->name : $parentpath . ' / ' . $cat->name;
        $list[] = ['id' => (int)$cat->id, 'name' => $cat->name, 'depth' => $depth, 'path' => $path];
        $list   = array_merge($list, bcc_get_descendants((int)$cat->id, $depth + 1, $path));
    }
    return $list;
}

/**
 * Render a recursive checkbox tree for category selection.
 */
function bcc_render_checkbox_tree(int $parentid, array &$allSelected, int $depth = 0): string {
    global $DB;
    $children = $DB->get_records(
        'course_categories', ['parent' => $parentid], 'sortorder ASC', 'id,name'
    );
    if (empty($children)) {
        return '';
    }
    $indent = $depth * 24;
    $html   = '<ul style="list-style:none;padding-left:' . $indent . 'px;margin:0;">';
    foreach ($children as $cat) {
        $checked = in_array($cat->id, $allSelected) ? ' checked' : '';
        $sub     = bcc_render_checkbox_tree((int)$cat->id, $allSelected, $depth + 1);
        $hasKids = $sub !== '';
        $icon    = $hasKids ? '&#128193;' : '&#128196;';
        $html   .= '<li style="padding:3px 0;">'
                 . '<label style="cursor:pointer;">'
                 . '<input type="checkbox" name="catids[]" value="' . (int)$cat->id . '"' . $checked
                 . ' style="margin-right:6px;" class="bcc-cat-chk">'
                 . $icon . ' ' . s($cat->name)
                 . '</label>';
        if ($hasKids) {
            $html .= '<button type="button" class="bcc-expand-btn" '
                   . 'onclick="bccToggle(this)" style="background:none;border:none;cursor:pointer;'
                   . 'color:#0f6cbf;font-size:.8em;padding:0 4px;">&#9660;</button>';
            $html .= '<div class="bcc-subtree">' . $sub . '</div>';
        }
        $html .= '</li>';
    }
    $html .= '</ul>';
    return $html;
}

/**
 * Count direct + recursive course/subcategory contents for warning display.
 */
function bcc_count_contents(int $catid): array {
    global $DB;
    $cats    = $DB->count_records('course_categories', ['parent' => $catid]);
    $courses = $DB->count_records('course', ['category' => $catid]);
    return ['subcats' => $cats, 'courses' => $courses];
}

/**
 * Recursively count ALL sub-categories and courses under a category.
 */
function bcc_count_all_recursive(int $catid): array {
    global $DB;
    $subcats = 0;
    $courses = 0;
    $children = $DB->get_records('course_categories', ['parent' => $catid], '', 'id');
    foreach ($children as $child) {
        $subcats++;
        $courses += $DB->count_records('course', ['category' => $child->id]);
        $sub = bcc_count_all_recursive($child->id);
        $subcats += $sub['subcats'];
        $courses += $sub['courses'];
    }
    $courses += $DB->count_records('course', ['category' => $catid]);
    return ['subcats' => $subcats, 'courses' => $courses];
}

// =======================================================================
// Determine action
// =======================================================================
$action = optional_param('action', 'browse', PARAM_ALPHA);

// =======================================================================
// PHASE 4: EXECUTE
// =======================================================================
if ($action === 'execute') {
    require_sesskey();

    $bulkaction  = required_param('bulk_action',  PARAM_ALPHA);
    $catids      = json_decode(required_param('catids_json', PARAM_TEXT), true) ?: [];
    $findtext    = optional_param('find_text',    '', PARAM_TEXT);
    $replacetext = optional_param('replace_text', '', PARAM_TEXT);
    $deletemode  = optional_param('delete_mode',  'delete_all', PARAM_ALPHA);
    $movetocatid = optional_param('move_to_catid', 0, PARAM_INT);

    $done    = 0;
    $skipped = 0;
    $errors  = 0;
    $log     = [];

    foreach ($catids as $catid) {
        $catid = (int) $catid;
        try {
            $cat = core_course_category::get($catid, IGNORE_MISSING);
            if (!$cat) {
                $skipped++;
                $log[] = ['type' => 'skipped', 'msg' => "ID $catid not found"];
                continue;
            }

            if ($bulkaction === 'delete') {
                $catname = $cat->name;
                if ($deletemode === 'move' && $movetocatid > 0) {
                    $cat->delete_move($movetocatid);
                    $log[] = ['type' => 'deleted', 'msg' => 'Deleted (contents moved): ' . $catname];
                } else {
                    $cat->delete_full(null);
                    $log[] = ['type' => 'deleted', 'msg' => 'Deleted (all contents removed): ' . $catname];
                }
                $done++;

            } elseif ($bulkaction === 'rename') {
                $oldname = $cat->name;
                if ($findtext === '') {
                    $skipped++;
                    $log[] = ['type' => 'skipped', 'msg' => 'Skipped (no find text): ' . $oldname];
                    continue;
                }
                $newname = str_replace($findtext, $replacetext, $oldname);
                if ($newname === $oldname) {
                    $skipped++;
                    $log[] = ['type' => 'skipped', 'msg' => 'No match: ' . $oldname];
                    continue;
                }
                $cat->update(['name' => $newname]);
                $done++;
                $log[] = ['type' => 'renamed', 'msg' => s($oldname) . ' &rarr; ' . s($newname)];

            } elseif ($bulkaction === 'visibility') {
                $catname   = $cat->name;
                $nowvisible = (bool)$cat->visible;
                if ($nowvisible) {
                    $cat->hide();
                    $done++;
                    $log[] = ['type' => 'hidden', 'msg' => s($catname) . ' — now hidden'];
                } else {
                    $cat->show();
                    $done++;
                    $log[] = ['type' => 'shown', 'msg' => s($catname) . ' — now visible'];
                }
            }
        } catch (Throwable $e) {
            $errors++;
            $log[] = ['type' => 'error', 'msg' => "ID $catid: " . $e->getMessage()];
        }
    }

    echo $OUTPUT->header();
    echo $OUTPUT->heading(get_string('managetitle', 'local_bulkcategory'));
    echo '<p class="alert alert-success"><strong>'
       . get_string('execute_done', 'local_bulkcategory') . '</strong> '
       . get_string('execute_summary', 'local_bulkcategory',
           ['done' => $done, 'skipped' => $skipped, 'errors' => $errors])
       . '</p>';

    echo '<details><summary style="cursor:pointer;font-weight:600;padding:8px 12px;'
       . 'background:#f8f9fa;border:1px solid #dee2e6;border-radius:4px;">'
       . 'Show Log (' . count($log) . ' entries)</summary>';
    echo '<div style="max-height:400px;overflow-y:auto;border:1px solid #dee2e6;'
       . 'border-top:none;padding:12px;"><table class="generaltable" style="width:100%;font-size:.9em;">'
       . '<thead><tr><th>Status</th><th>Detail</th></tr></thead><tbody>';
    foreach ($log as $entry) {
        $colors = ['deleted' => '#dc3545', 'renamed' => '#28a745', 'hidden' => '#6c757d',
                   'shown' => '#0f6cbf', 'skipped' => '#856404'];
        $color = isset($colors[$entry['type']]) ? $colors[$entry['type']] : '#721c24';
        $badge = '<span style="background:' . $color . ';color:#fff;padding:2px 8px;border-radius:3px;">'
               . strtoupper($entry['type']) . '</span>';
        echo '<tr><td>' . $badge . '</td><td>' . $entry['msg'] . '</td></tr>';
    }
    echo '</tbody></table></div></details>';

    echo '<div style="margin-top:20px;display:flex;gap:12px;">';
    echo '<a href="' . (new moodle_url('/local/bulkcategory/manage.php'))->out(false)
       . '" class="btn btn-primary">' . get_string('backtoManage', 'local_bulkcategory') . '</a>';
    echo '<a href="' . (new moodle_url('/local/bulkcategory/index.php'))->out(false)
       . '" class="btn btn-outline-secondary">' . get_string('backtoCreate', 'local_bulkcategory') . '</a>';
    echo '<a href="' . (new moodle_url('/local/bulkcategory/courses.php'))->out(false)
       . '" class="btn btn-outline-secondary">' . get_string('coursecreator_nav', 'local_bulkcategory') . '</a>';
    echo '</div>';
    echo $OUTPUT->footer();
    exit;
}

// =======================================================================
// PHASE 3: CONFIRM (preview the action before executing)
// =======================================================================
if ($action === 'confirm') {
    require_sesskey();

    $bulkaction  = required_param('bulk_action', PARAM_ALPHA);
    $catids      = optional_param_array('catids', [], PARAM_INT);
    $findtext    = optional_param('find_text',    '', PARAM_TEXT);
    $replacetext = optional_param('replace_text', '', PARAM_TEXT);

    if (empty($catids)) {
        redirect(new moodle_url('/local/bulkcategory/manage.php'),
            get_string('err_nocats', 'local_bulkcategory'), null, \core\output\notification::NOTIFY_WARNING);
    }

    global $DB;
    $catnames = [];
    foreach ($catids as $cid) {
        $rec = $DB->get_record('course_categories', ['id' => (int)$cid], 'id,name', IGNORE_MISSING);
        if ($rec) {
            $catnames[(int)$cid] = $rec->name;
        }
    }

    echo $OUTPUT->header();
    echo $OUTPUT->heading(get_string('confirmtitle', 'local_bulkcategory'));

    if ($bulkaction === 'delete') {
        $grandSubcats = 0;
        $grandCourses = 0;
        foreach ($catnames as $cid => $cname) {
            $totals = bcc_count_all_recursive($cid);
            $grandSubcats += $totals['subcats'];
            $grandCourses += $totals['courses'];
        }

        echo '<div class="alert alert-danger" style="font-size:.95em;">';
        echo '<strong>&#9888; WARNING</strong> — You are deleting <strong>' . count($catnames) . ' categor' . (count($catnames) === 1 ? 'y' : 'ies') . '</strong>';
        if ($grandSubcats > 0 || $grandCourses > 0) {
            echo ' which contains <strong>' . $grandSubcats . ' sub-categor' . ($grandSubcats === 1 ? 'y' : 'ies') . '</strong>';
            if ($grandCourses > 0) echo ' and <strong>' . $grandCourses . ' course' . ($grandCourses === 1 ? '' : 's') . '</strong>';
            echo '.';
        }
        echo '</div>';

        echo '<table class="generaltable" style="width:100%;font-size:.9em;margin-bottom:20px;">';
        echo '<thead><tr><th>Category</th><th>Sub-categories inside</th><th>Courses inside</th></tr></thead><tbody>';
        foreach ($catnames as $cid => $cname) {
            $totals = bcc_count_all_recursive($cid);
            $subcol = $totals['subcats'] > 0 ? '<span style="color:#dc3545;font-weight:600;">' . $totals['subcats'] . '</span>' : '0';
            $coucol = $totals['courses'] > 0 ? '<span style="color:#dc3545;font-weight:600;">' . $totals['courses'] . '</span>' : '0';
            echo '<tr><td>' . s($cname) . '</td><td>' . $subcol . '</td><td>' . $coucol . '</td></tr>';
        }
        echo '</tbody></table>';

        // What to do with contents
        $allcats = core_course_category::make_categories_list();
        $deletingIds = array_keys($catnames);
        echo '<div style="border:1px solid #dee2e6;border-radius:6px;padding:16px;background:#fff;margin-bottom:16px;">';
        echo '<strong>What to do with the contents inside?</strong>';
        echo '<div style="margin-top:12px;display:flex;flex-direction:column;gap:10px;">';
        echo '<label style="cursor:pointer;display:flex;align-items:center;gap:8px;">'
           . '<input type="radio" name="delete_mode" value="delete_all" checked onchange="bccToggleMove(this.value)"> '
           . '<span><strong>Delete all</strong> — permanently remove everything inside (cannot be undone)</span></label>';
        echo '<label style="cursor:pointer;display:flex;align-items:center;gap:8px;">'
           . '<input type="radio" name="delete_mode" value="move" onchange="bccToggleMove(this.value)"> '
           . '<span><strong>Move contents</strong> — move all sub-categories and courses to another category first</span></label>';
        echo '</div>';
        echo '<div id="bcc-move-target" style="display:none;margin-top:12px;">';
        echo '<label style="font-weight:600;display:block;margin-bottom:4px;">Move contents into:</label>';
        echo '<select name="move_to_catid" class="form-control" style="max-width:480px;">';
        echo '<option value="">— Select destination category —</option>';
        foreach ($allcats as $cid => $cpath) {
            if (!in_array((int)$cid, $deletingIds)) {
                echo '<option value="' . (int)$cid . '">' . s($cpath) . '</option>';
            }
        }
        echo '</select></div></div>';
        echo '<script>function bccToggleMove(v){ document.getElementById("bcc-move-target").style.display = v==="move"?"block":"none"; }</script>';

    } elseif ($bulkaction === 'visibility') {
        global $DB;
        echo '<p>The following categories will have their visibility toggled:</p>';
        echo '<table class="generaltable" style="width:100%;font-size:.9em;">';
        echo '<thead><tr><th>Category</th><th>Current</th><th>Will become</th></tr></thead><tbody>';
        foreach ($catnames as $cid => $cname) {
            $rec = $DB->get_record('course_categories', ['id' => $cid], 'visible', IGNORE_MISSING);
            $vis = $rec ? (int)$rec->visible : 1;
            $current = $vis ? '<span style="color:#28a745;">&#128065; Visible</span>' : '<span style="color:#6c757d;">&#128683; Hidden</span>';
            $after   = $vis ? '<span style="color:#6c757d;">&#128683; Hidden</span>' : '<span style="color:#28a745;">&#128065; Visible</span>';
            echo '<tr><td>' . s($cname) . '</td><td>' . $current . '</td><td>' . $after . '</td></tr>';
        }
        echo '</tbody></table>';

    } elseif ($bulkaction === 'rename') {
        echo '<p>' . get_string('confirm_rename_info', 'local_bulkcategory',
               ['find' => s($findtext), 'replace' => s($replacetext)]) . '</p>';
        echo '<table class="generaltable" style="width:100%;">';
        echo '<thead><tr><th>' . get_string('current_name', 'local_bulkcategory')
           . '</th><th>' . get_string('new_name', 'local_bulkcategory') . '</th></tr></thead><tbody>';
        foreach ($catnames as $cid => $cname) {
            $newname = $findtext !== '' ? str_replace($findtext, $replacetext, $cname) : $cname;
            $changed = $newname !== $cname;
            $row     = $changed
                ? '<tr><td>' . s($cname) . '</td><td style="color:#28a745;font-weight:600;">' . s($newname) . '</td></tr>'
                : '<tr style="color:#adb5bd;"><td>' . s($cname) . '</td><td><em>no change</em></td></tr>';
            echo $row;
        }
        echo '</tbody></table>';
    }

    // Confirm form
    echo '<form method="post" action="' . (new moodle_url('/local/bulkcategory/manage.php'))->out(false) . '">';
    echo '<input type="hidden" name="action"      value="execute">';
    echo '<input type="hidden" name="sesskey"     value="' . sesskey() . '">';
    echo '<input type="hidden" name="bulk_action" value="' . s($bulkaction) . '">';
    echo '<input type="hidden" name="catids_json" value="' . s(json_encode(array_keys($catnames))) . '">';
    echo '<input type="hidden" name="find_text"    value="' . s($findtext) . '">';
    echo '<input type="hidden" name="replace_text" value="' . s($replacetext) . '">';
    // delete_mode and move_to_catid are submitted as real form inputs from the confirm page

    echo '<div style="margin-top:20px;display:flex;gap:12px;">';
    echo '<a href="' . (new moodle_url('/local/bulkcategory/manage.php'))->out(false)
       . '" class="btn btn-outline-secondary">' . get_string('btnback', 'local_bulkcategory') . '</a>';

    if ($bulkaction === 'delete') {
        echo '<button type="submit" class="btn btn-danger">'
           . get_string('confirm_delete_btn', 'local_bulkcategory') . '</button>';
    } elseif ($bulkaction === 'visibility') {
        echo '<button type="submit" class="btn btn-secondary">&#128065; Confirm — Toggle Visibility</button>';
    } else {
        echo '<button type="submit" class="btn btn-warning">'
           . get_string('confirm_rename_btn', 'local_bulkcategory') . '</button>';
    }
    echo '</div></form>';
    echo $OUTPUT->footer();
    exit;
}

// =======================================================================
// PHASE 2: SELECT (browse categories + pick action)
// =======================================================================
if ($action === 'select') {

    $parentid = required_param('parentid', PARAM_INT);
    global $DB;
    $parentcat = $DB->get_record('course_categories', ['id' => $parentid], 'id,name', IGNORE_MISSING);
    if (!$parentcat) {
        redirect(new moodle_url('/local/bulkcategory/manage.php'),
            get_string('err_invalidcat', 'local_bulkcategory'), null, \core\output\notification::NOTIFY_WARNING);
    }

    $selected = [];   // no pre-selected

    echo $OUTPUT->header();
    echo $OUTPUT->heading(get_string('managetitle', 'local_bulkcategory'));
    echo '<p style="color:#6c757d;">'
       . get_string('browsing_under', 'local_bulkcategory') . ' <strong>' . s($parentcat->name) . '</strong></p>';

    echo '<form method="post" action="' . (new moodle_url('/local/bulkcategory/manage.php'))->out(false) . '" id="bcc-manage-form">';
    echo '<input type="hidden" name="action"   value="confirm">';
    echo '<input type="hidden" name="sesskey"  value="' . sesskey() . '">';

    // Category tree with checkboxes
    echo '<div style="border:1px solid #dee2e6;border-radius:6px;padding:16px;max-height:500px;'
       . 'overflow-y:auto;margin-bottom:18px;background:#fff;">';

    // Select all / none
    echo '<div style="margin-bottom:10px;display:flex;gap:10px;align-items:center;">';
    echo '<button type="button" class="btn btn-sm btn-outline-secondary" onclick="bccSelectAll(true)">'
       . get_string('selectall', 'local_bulkcategory') . '</button>';
    echo '<button type="button" class="btn btn-sm btn-outline-secondary" onclick="bccSelectAll(false)">'
       . get_string('selectnone', 'local_bulkcategory') . '</button>';
    echo '<span id="bcc-selected-count" style="font-size:.85em;color:#6c757d;"></span>';
    echo '</div>';

    echo bcc_render_checkbox_tree($parentid, $selected);
    echo '</div>';

    // Action chooser
    echo '<div style="border:1px solid #dee2e6;border-radius:6px;padding:20px;background:#fff;">';
    echo '<div style="font-weight:700;margin-bottom:14px;">' . get_string('choose_action', 'local_bulkcategory') . '</div>';

    // Tab-like radio buttons
    echo '<div style="display:flex;gap:10px;margin-bottom:16px;">';
    echo '<label style="display:flex;align-items:center;gap:6px;cursor:pointer;padding:8px 16px;'
       . 'border:1px solid #dee2e6;border-radius:4px;" id="lbl-delete">'
       . '<input type="radio" name="bulk_action" value="delete" onchange="bccToggleAction()">'
       . ' &#128465; ' . get_string('action_delete', 'local_bulkcategory') . '</label>';
    echo '<label style="display:flex;align-items:center;gap:6px;cursor:pointer;padding:8px 16px;'
       . 'border:1px solid #dee2e6;border-radius:4px;" id="lbl-rename">'
       . '<input type="radio" name="bulk_action" value="rename" onchange="bccToggleAction()">'
       . ' &#9998; ' . get_string('action_rename', 'local_bulkcategory') . '</label>';
    echo '<label style="display:flex;align-items:center;gap:6px;cursor:pointer;padding:8px 16px;'
       . 'border:1px solid #dee2e6;border-radius:4px;" id="lbl-visibility">'
       . '<input type="radio" name="bulk_action" value="visibility" onchange="bccToggleAction()">'
       . ' &#128065; Hide / Show</label>';
    echo '</div>';

    // Rename fields (hidden until rename selected)
    echo '<div id="bcc-rename-fields" style="display:none;">';
    echo '<div style="display:grid;grid-template-columns:1fr 1fr;gap:14px;">';
    echo '<div><label style="display:block;font-weight:600;margin-bottom:4px;">'
       . get_string('find_text', 'local_bulkcategory') . '</label>'
       . '<input type="text" name="find_text" class="form-control"'
       . ' placeholder="' . get_string('find_text_placeholder', 'local_bulkcategory') . '"></div>';
    echo '<div><label style="display:block;font-weight:600;margin-bottom:4px;">'
       . get_string('replace_text', 'local_bulkcategory') . '</label>'
       . '<input type="text" name="replace_text" class="form-control"'
       . ' placeholder="' . get_string('replace_text_placeholder', 'local_bulkcategory') . '"></div>';
    echo '</div>';
    echo '<div style="font-size:.82em;color:#6c757d;margin-top:6px;">'
       . get_string('rename_help', 'local_bulkcategory') . '</div>';
    echo '</div>'; // rename fields

    echo '<div style="margin-top:18px;display:flex;gap:12px;">';
    echo '<a href="' . (new moodle_url('/local/bulkcategory/manage.php'))->out(false)
       . '" class="btn btn-outline-secondary">' . get_string('btnback', 'local_bulkcategory') . '</a>';
    echo '<button type="submit" class="btn btn-primary" onclick="return bccValidateManage()">'
       . get_string('btnnext', 'local_bulkcategory') . '</button>';
    echo '</div>';

    echo '</div>'; // action chooser
    echo '</form>';

    echo <<<JS
<script>
function bccSelectAll(check) {
    document.querySelectorAll('.bcc-cat-chk').forEach(function(c){ c.checked = check; });
    bccUpdateCount();
}
function bccToggle(btn) {
    var sub = btn.nextElementSibling;
    var open = sub.style.display !== 'none';
    sub.style.display = open ? 'none' : 'block';
    btn.innerHTML = open ? '&#9654;' : '&#9660;';
}
function bccUpdateCount() {
    var n = document.querySelectorAll('.bcc-cat-chk:checked').length;
    document.getElementById('bcc-selected-count').textContent = n + ' selected';
}
function bccToggleAction() {
    var val = document.querySelector('input[name="bulk_action"]:checked')?.value;
    document.getElementById('bcc-rename-fields').style.display = (val === 'rename') ? 'block' : 'none';
    document.getElementById('lbl-delete').style.background     = (val === 'delete')     ? '#f8d7da' : '';
    document.getElementById('lbl-rename').style.background     = (val === 'rename')     ? '#fff3cd' : '';
    document.getElementById('lbl-visibility').style.background = (val === 'visibility') ? '#e2e3e5' : '';
}
function bccValidateManage() {
    var checked = document.querySelectorAll('.bcc-cat-chk:checked').length;
    if (checked === 0) { alert('Please select at least one category.'); return false; }
    var action  = document.querySelector('input[name="bulk_action"]:checked');
    if (!action) { alert('Please select an action (Delete or Rename).'); return false; }
    if (action.value === 'delete') {
        return confirm('Delete ' + checked + ' category/categories? This cannot be undone!');
    }
    return true;
}
document.addEventListener('change', function(e){
    if (e.target.classList.contains('bcc-cat-chk')) bccUpdateCount();
});
bccUpdateCount();
</script>
JS;

    echo $OUTPUT->footer();
    exit;
}

// =======================================================================
// PHASE 1: BROWSE (select parent category)
// =======================================================================
$allcats = core_course_category::make_categories_list();

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('managetitle', 'local_bulkcategory'));

echo '<div style="display:flex;gap:10px;margin-bottom:18px;flex-wrap:wrap;">';
echo '<a href="' . (new moodle_url('/local/bulkcategory/index.php'))->out(false)
   . '" class="btn btn-sm btn-outline-secondary">&#8592; ' . get_string('backtoCreate', 'local_bulkcategory') . '</a>';
echo '<a href="' . (new moodle_url('/local/bulkcategory/courses.php'))->out(false)
   . '" class="btn btn-sm btn-outline-secondary">&#127979; ' . get_string('coursecreator_nav', 'local_bulkcategory') . '</a>';
echo '</div>';

echo '<div style="max-width:700px;background:#fff;border:1px solid #dee2e6;border-radius:8px;padding:24px;">';
echo '<div style="font-weight:700;font-size:1.05em;color:#0f6cbf;border-bottom:2px solid #0f6cbf;'
   . 'padding-bottom:6px;margin-bottom:18px;">'
   . get_string('select_parent_to_browse', 'local_bulkcategory') . '</div>';

echo '<form method="get" action="' . (new moodle_url('/local/bulkcategory/manage.php'))->out(false) . '">';
echo '<input type="hidden" name="action" value="select">';

echo '<div style="margin-bottom:16px;">';
echo '<label for="bcc-parent-select" style="display:block;font-weight:600;margin-bottom:6px;">'
   . get_string('parentcategory', 'local_bulkcategory') . '</label>';
echo '<select id="bcc-parent-select" name="parentid" class="form-control">';
echo '<option value="">— ' . get_string('choose', 'local_bulkcategory') . ' —</option>';
foreach ($allcats as $catid => $catpath) {
    echo '<option value="' . (int)$catid . '">' . s($catpath) . '</option>';
}
echo '</select>';
echo '<div style="font-size:.83em;color:#6c757d;margin-top:4px;">'
   . get_string('select_parent_help', 'local_bulkcategory') . '</div>';
echo '</div>';

echo '<button type="submit" class="btn btn-primary" onclick="if(!this.form.parentid.value){alert(\'Please select a category.\');return false;}">'
   . get_string('btnbrowse', 'local_bulkcategory') . '</button>';
echo '</form>';
echo '</div>';

echo $OUTPUT->footer();
