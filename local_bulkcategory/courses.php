<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

/**
 * Course Creator — bulk-create Moodle courses from a CSV file.
 *
 * CSV column layout:
 *   [Cat1], [Cat2], ..., [CatN], Course Full Name, Course Short Name, Teacher Email
 *
 * All columns except the last three are treated as a category hierarchy
 * (find-or-create at each level).  The last three are always:
 *   Course Full Name  — required
 *   Course Short Name — required, must be globally unique
 *   Teacher Email     — optional; if present, user is enrolled as editingteacher
 *
 * Phases:
 *   1  Input form   (GET or POST with errors)
 *   2  Preview      (parse CSV, flag issues, show table before confirming)
 *   3  Execute      (require_sesskey, create categories + courses + enrol)
 *
 * @package    local_bulkcategory
 * @copyright  2026 SA Shirani
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once('../../config.php');
require_once($CFG->dirroot . '/course/lib.php');
require_once($CFG->libdir  . '/enrollib.php');

require_login();

$syscontext     = context_system::instance();
$isadmin        = is_siteadmin($USER);
$enablemanagers = (bool) get_config('local_bulkcategory', 'enablemanagers');
$ismanager      = has_capability('moodle/category:manage', $syscontext);

if (!$isadmin && !($enablemanagers && $ismanager)) {
    throw new moodle_exception('nopermission', 'error');
}

// =======================================================================
// TEMPLATE DOWNLOAD  (must come before any output)
// =======================================================================
if (optional_param('download', '', PARAM_ALPHA) === 'template') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="course_creator_template.csv"');
    $fp = fopen('php://output', 'w');
    fputcsv($fp, [
        'Faculty', 'Department', 'Program', 'Session', 'Shift',
        'Semester', 'Section', 'Course Full Name', 'Course Short Name', 'Teacher Email',
    ]);
    fputcsv($fp, ['Faculty of Computing', 'Computer Science', 'BSCS', 'Fall-2026', 'Morning',
                  'Semester 1', 'Section A', 'Introduction to Programming', 'CS101-F26-M-1-A', 'teacher@university.edu']);
    fputcsv($fp, ['Faculty of Computing', 'Computer Science', 'BSCS', 'Fall-2026', 'Morning',
                  'Semester 1', 'Section B', 'Introduction to Programming', 'CS101-F26-M-1-B', '']);
    fputcsv($fp, ['Faculty of Computing', 'Computer Science', 'BSCS', 'Fall-2026', 'Afternoon',
                  'Semester 2', 'Section A', 'Data Structures', 'DS201-F26-A-2-A', 'teacher2@university.edu']);
    fputcsv($fp, ['Faculty of Arts & Social Sciences', 'English', 'BA English', 'Fall-2026', 'Morning',
                  'Semester 1', 'Section A', 'English Literature I', 'ENG101-F26-M-1-A', '']);
    fclose($fp);
    exit;
}

// =======================================================================
// PAGE SETUP
// =======================================================================
$PAGE->set_context($syscontext);
$PAGE->set_url(new moodle_url('/local/bulkcategory/courses.php'));
$PAGE->set_title(get_string('coursecreator_title', 'local_bulkcategory'));
$PAGE->set_heading(get_string('coursecreator_title', 'local_bulkcategory'));
$PAGE->set_pagelayout('admin');

// =======================================================================
// HELPERS
// =======================================================================

/**
 * Parse CSV text.
 * Returns array ['headers'=>[...], 'catcols'=>N, 'rows'=>[[...],...]]
 * or a plain error string on failure.
 */
function bcc_cc_parse_csv(string $text) {
    $text  = str_replace(["\r\n", "\r"], "\n", $text);
    $lines = array_values(array_filter(array_map('trim', explode("\n", $text))));

    if (count($lines) < 2) {
        return 'CSV must have a header row and at least one data row.';
    }
    if (count($lines) > 501) {
        return 'Maximum 500 data rows per upload.';
    }

    $headers = array_map('trim', str_getcsv($lines[0]));
    if (count($headers) < 4) {
        return 'CSV must have at least 4 columns: one or more category columns, '
             . '"Course Full Name", "Course Short Name", and "Teacher Email".';
    }

    // Last 3 cols are always course fields; everything before = category levels.
    $catcols = count($headers) - 3;
    $rows    = [];

    for ($i = 1; $i < count($lines); $i++) {
        if (trim($lines[$i]) === '') {
            continue;
        }
        $cols = array_map('trim', str_getcsv($lines[$i]));
        while (count($cols) < count($headers)) {
            $cols[] = '';
        }
        $rows[] = array_slice($cols, 0, count($headers));
    }

    if (empty($rows)) {
        return 'No data rows found after the header.';
    }

    return ['headers' => $headers, 'catcols' => $catcols, 'rows' => $rows];
}

/**
 * Find a category by exact name (case-insensitive) under $parentid.
 * Returns category ID or 0 if not found.
 */
function bcc_cc_find_cat(string $name, int $parentid): int {
    global $DB;
    $sql = "SELECT id FROM {course_categories}
             WHERE parent = :p AND " . $DB->sql_like('name', ':n', false, false);
    $r = $DB->get_record_sql($sql, ['p' => $parentid, 'n' => trim($name)], IGNORE_MISSING);
    return $r ? (int) $r->id : 0;
}

/**
 * Find-or-create a category; uses an in-memory cache to avoid repeated DB
 * lookups for the same (parent, name) pair within one request.
 *
 * Returns ['id' => int, 'action' => 'found'|'created'|'error', 'msg' => string].
 */
function bcc_cc_find_or_create_cat(string $name, int $parentid, array &$cache): array {
    $name = mb_substr(trim($name), 0, 255);
    if ($name === '') {
        return ['id' => 0, 'action' => 'error', 'msg' => 'Category name is empty'];
    }

    $ckey = $parentid . ':' . mb_strtolower($name);
    if (isset($cache[$ckey])) {
        return ['id' => $cache[$ckey], 'action' => 'found'];
    }

    $existing = bcc_cc_find_cat($name, $parentid);
    if ($existing) {
        $cache[$ckey] = $existing;
        return ['id' => $existing, 'action' => 'found'];
    }

    try {
        $cat = core_course_category::create((object) [
            'name'              => $name,
            'parent'            => $parentid,
            'idnumber'          => '',
            'description'       => '',
            'descriptionformat' => FORMAT_HTML,
            'visible'           => 1,
        ]);
        $cache[$ckey] = (int) $cat->id;
        return ['id' => (int) $cat->id, 'action' => 'created'];
    } catch (Throwable $e) {
        return ['id' => 0, 'action' => 'error', 'msg' => $e->getMessage()];
    }
}

/**
 * Return the manual-enrolment instance for a course, creating it if absent.
 */
function bcc_cc_get_manual_enrol(int $courseid): ?stdClass {
    global $DB;
    $inst = $DB->get_record('enrol', ['courseid' => $courseid, 'enrol' => 'manual']);
    if (!$inst) {
        $plugin = enrol_get_plugin('manual');
        $course = $DB->get_record('course', ['id' => $courseid], '*', MUST_EXIST);
        $iid    = $plugin->add_instance($course);
        $inst   = $DB->get_record('enrol', ['id' => $iid]);
    }
    return $inst ?: null;
}

// =======================================================================
// INPUT COLLECTION
// =======================================================================
$phase    = optional_param('phase', 1, PARAM_INT);
$rootcat  = optional_param('root_catid', 0, PARAM_INT);
$csvtext  = '';
$csv_error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // File upload takes priority over pasted text.
    if (!empty($_FILES['csv_file']['tmp_name']) && $_FILES['csv_file']['error'] === UPLOAD_ERR_OK) {
        $raw = file_get_contents($_FILES['csv_file']['tmp_name']);
        if (mb_strlen($raw) > 524288) {
            $csv_error = 'Uploaded file is too large. Maximum 512 KB.';
            $phase     = 1;
        } else {
            $csvtext = $raw;
        }
    } else {
        $csvtext = optional_param('csv_text', '', PARAM_RAW);
    }
}

// Validate root category.
if ($rootcat !== 0 && !$DB->record_exists('course_categories', ['id' => $rootcat])) {
    $rootcat = 0;
}

// Top-level categories for root dropdown.
$toplevelcats = $DB->get_records('course_categories', ['parent' => 0], 'sortorder ASC', 'id, name');

// =======================================================================
// PHASE 3 — EXECUTE
// =======================================================================
$exec_results = null;
$exec_summary = null;

if ($phase === 3) {
    require_sesskey();

    $parsed = bcc_cc_parse_csv($csvtext);
    if (is_string($parsed)) {
        $csv_error = $parsed;
        $phase     = 1;
    } else {
        ['headers' => $headers, 'catcols' => $catcols, 'rows' => $rows] = $parsed;

        $catcache    = [];
        $exec_results = [];

        $totcatcr    = 0;
        $totcatfnd   = 0;
        $totcoursecr = 0;
        $totcourseskip = 0;
        $toteroll    = 0;
        $toterr      = 0;

        $teacher_roleid = $DB->get_field('role', 'id', ['shortname' => 'editingteacher']);

        foreach ($rows as $ri => $row) {
            $res = [
                'row'    => $ri + 1,
                'cats'   => [],
                'course' => null,
                'enrol'  => null,
                'errors' => [],
            ];

            // ── Build category path ──────────────────────────────────────
            $parent  = $rootcat;
            $caterr  = false;

            for ($ci = 0; $ci < $catcols; $ci++) {
                $catname = trim($row[$ci]);
                if ($catname === '') {
                    $res['errors'][] = 'Column "' . s($headers[$ci]) . '" is empty';
                    $caterr = true;
                    break;
                }
                $r = bcc_cc_find_or_create_cat($catname, $parent, $catcache);
                if ($r['action'] === 'error') {
                    $res['errors'][] = 'Category "' . s($catname) . '": ' . s($r['msg']);
                    $caterr = true;
                    break;
                }
                $res['cats'][] = ['name' => $catname, 'action' => $r['action']];
                if ($r['action'] === 'created') {
                    $totcatcr++;
                } else {
                    $totcatfnd++;
                }
                $parent = $r['id'];
            }

            if ($caterr) {
                $toterr++;
                $exec_results[] = $res;
                continue;
            }

            $finalcatid  = $parent;
            $coursefull  = trim($row[$catcols]);
            $courseshort = trim($row[$catcols + 1]);
            $teachermail = trim($row[$catcols + 2] ?? '');

            if ($coursefull === '' || $courseshort === '') {
                $res['errors'][] = 'Course Full Name and Short Name are required.';
                $toterr++;
                $exec_results[] = $res;
                continue;
            }

            // ── Course: find or create ───────────────────────────────────
            $existing = $DB->get_record('course', ['shortname' => $courseshort], 'id, fullname', IGNORE_MISSING);
            if ($existing) {
                $res['course'] = [
                    'id'        => (int) $existing->id,
                    'fullname'  => $coursefull,
                    'shortname' => $courseshort,
                    'action'    => 'skipped',
                    'msg'       => 'Short name already exists',
                ];
                $totcourseskip++;
            } else {
                try {
                    $obj = (object) [
                        'fullname'    => mb_substr($coursefull,  0, 254),
                        'shortname'   => mb_substr($courseshort, 0, 255),
                        'category'    => $finalcatid,
                        'format'      => 'topics',
                        'visible'     => 1,
                        'numsections' => 6,
                    ];
                    $newcourse = create_course($obj);
                    $res['course'] = [
                        'id'        => (int) $newcourse->id,
                        'fullname'  => $coursefull,
                        'shortname' => $courseshort,
                        'action'    => 'created',
                    ];
                    $totcoursecr++;
                } catch (Throwable $e) {
                    $res['errors'][] = 'Course creation failed: ' . s($e->getMessage());
                    $toterr++;
                    $exec_results[] = $res;
                    continue;
                }
            }

            // ── Teacher enrolment ────────────────────────────────────────
            if ($teachermail !== '' && !empty($res['course']['id'])) {
                $teacher = $DB->get_record(
                    'user',
                    ['email' => $teachermail, 'deleted' => 0, 'suspended' => 0],
                    'id, firstname, lastname, email',
                    IGNORE_MISSING
                );
                if (!$teacher) {
                    $res['enrol'] = ['action' => 'warn', 'msg' => 'User not found: ' . s($teachermail)];
                } elseif (!$teacher_roleid) {
                    $res['enrol'] = ['action' => 'warn', 'msg' => 'editingteacher role not found in this Moodle'];
                } else {
                    try {
                        $inst = bcc_cc_get_manual_enrol($res['course']['id']);
                        if ($inst) {
                            $plugin = enrol_get_plugin('manual');
                            $plugin->enrol_user($inst, $teacher->id, $teacher_roleid);
                            $res['enrol'] = ['action' => 'enrolled', 'name' => fullname($teacher)];
                            $toteroll++;
                        } else {
                            $res['enrol'] = ['action' => 'warn', 'msg' => 'Manual enrolment not available'];
                        }
                    } catch (Throwable $e) {
                        $res['enrol'] = ['action' => 'warn', 'msg' => 'Enrolment error: ' . s($e->getMessage())];
                    }
                }
            }

            $exec_results[] = $res;
        }

        $exec_summary = compact('totcatcr', 'totcatfnd', 'totcoursecr', 'totcourseskip', 'toteroll', 'toterr');
    }
}

// =======================================================================
// PHASE 2 — PREVIEW  (parse + validate, no DB writes)
// =======================================================================
$preview      = null;
$preview_sum  = null;

if ($phase === 2) {
    $parsed = bcc_cc_parse_csv($csvtext);
    if (is_string($parsed)) {
        $csv_error = $parsed;
        $phase     = 1;
    } else {
        ['headers' => $headers, 'catcols' => $catcols, 'rows' => $rows] = $parsed;

        $preview   = [];
        $prerrors  = 0;
        $prwarns   = 0;

        foreach ($rows as $ri => $row) {
            $catpath     = array_slice($row, 0, $catcols);
            $coursefull  = $row[$catcols];
            $courseshort = $row[$catcols + 1];
            $teachermail = $row[$catcols + 2] ?? '';
            $issues      = [];
            $status      = 'ok';

            foreach ($catpath as $ci => $cn) {
                if (trim($cn) === '') {
                    $issues[] = 'Column "' . s($headers[$ci]) . '" is empty';
                    $status   = 'error';
                }
            }
            if (trim($coursefull) === '') {
                $issues[] = 'Course Full Name is empty';
                $status   = 'error';
            }
            if (trim($courseshort) === '') {
                $issues[] = 'Course Short Name is empty';
                $status   = 'error';
            } elseif ($DB->record_exists('course', ['shortname' => trim($courseshort)])) {
                $issues[] = 'Short name "' . s($courseshort) . '" already exists — course will be skipped';
                if ($status === 'ok') $status = 'warn';
            }
            if (trim($teachermail) !== '') {
                if (!$DB->record_exists('user', ['email' => trim($teachermail), 'deleted' => 0])) {
                    $issues[] = 'Teacher "' . s($teachermail) . '" not found — enrolment will be skipped';
                    if ($status === 'ok') $status = 'warn';
                }
            }

            if ($status === 'error') $prerrors++;
            if ($status === 'warn')  $prwarns++;

            $preview[] = [
                'row'        => $ri + 1,
                'catpath'    => implode(' › ', array_map('s', $catpath)),
                'coursefull' => s($coursefull),
                'shortname'  => s($courseshort),
                'teacher'    => s($teachermail),
                'issues'     => $issues,
                'status'     => $status,
            ];
        }
        $preview_sum = ['total' => count($rows), 'errors' => $prerrors, 'warns' => $prwarns];
    }
}

// =======================================================================
// OUTPUT
// =======================================================================
echo $OUTPUT->header();
?>
<style>
.bcc-nav{background:#f8f9fa;border:1px solid #dee2e6;border-radius:6px;padding:10px 16px;margin-bottom:24px;font-size:.95em;}
.bcc-nav a{color:#0f6cbf;text-decoration:none;}
.bcc-nav a:hover{text-decoration:underline;}
.bcc-badge{display:inline-block;padding:2px 9px;border-radius:4px;font-size:.8em;font-weight:600;color:#fff;white-space:nowrap;}
.bcc-badge-created{background:#28a745;}
.bcc-badge-found{background:#0f6cbf;}
.bcc-badge-skipped{background:#856404;color:#fff;}
.bcc-badge-enrolled{background:#17a2b8;}
.bcc-badge-warn{background:#e0a800;color:#212529;}
.bcc-badge-error{background:#dc3545;}
.bcc-preview-ok td{background:#f6fff8;}
.bcc-preview-warn td{background:#fffbea;}
.bcc-preview-error td{background:#fff5f5;}
.bcc-issues{font-size:.82em;color:#721c24;margin:0;padding-left:18px;}
.bcc-issues.warn{color:#856404;}
</style>

<!-- Navigation bar -->
<div class="bcc-nav">
    <a href="<?php echo (new moodle_url('/local/bulkcategory/index.php'))->out(false); ?>">
        <?php echo get_string('pluginname', 'local_bulkcategory'); ?>
    </a>
    &nbsp;|&nbsp;
    <a href="<?php echo (new moodle_url('/local/bulkcategory/manage.php'))->out(false); ?>">
        <?php echo get_string('managetitle', 'local_bulkcategory'); ?>
    </a>
    &nbsp;|&nbsp;
    <strong><?php echo get_string('coursecreator_title', 'local_bulkcategory'); ?></strong>
    &nbsp;&nbsp;
    <a href="<?php echo (new moodle_url('/course/management.php'))->out(false); ?>" target="_blank" style="font-size:.9em;">
        <?php echo get_string('viewcategories', 'local_bulkcategory'); ?> ↗
    </a>
</div>

<?php

// -----------------------------------------------------------------------
// PHASE 1 — INPUT FORM
// -----------------------------------------------------------------------
if ($phase === 1):

    if ($csv_error !== ''):
        echo '<div class="alert alert-danger">' . s($csv_error) . '</div>';
    endif;

?>
<div class="card mb-4">
    <div class="card-header">
        <h4 class="mb-0"><?php echo get_string('coursecreator_title', 'local_bulkcategory'); ?></h4>
    </div>
    <div class="card-body">

        <!-- Column format visual guide -->
        <div class="card mb-4 border-info">
            <div class="card-header bg-info text-white py-2">
                <strong>&#128196; CSV Column Format</strong>
            </div>
            <div class="card-body pb-2">
                <p style="font-size:.9em;margin-bottom:10px;">
                    Your CSV can have <strong>any number of category columns</strong>.
                    The <strong>last 3 columns are always</strong> Course Full Name, Course Short Name, Teacher Email.
                    Everything before them defines the category path (find-or-create at each level).
                    Teacher Email can be left blank.
                </p>

                <!-- Scrollable example table -->
                <div class="table-responsive mb-3">
                    <table class="table table-sm table-bordered mb-0" style="font-size:.8em;white-space:nowrap;">
                        <thead>
                            <tr>
                                <th colspan="7" class="text-center table-warning" style="letter-spacing:.04em;">
                                    &#8592; Category Columns (any number, any names) &#8594;
                                </th>
                                <th colspan="3" class="text-center table-success">
                                    Fixed: last 3 columns (always required)
                                </th>
                            </tr>
                            <tr class="thead-dark">
                                <th>Faculty</th>
                                <th>Department</th>
                                <th>Program</th>
                                <th>Session</th>
                                <th>Shift</th>
                                <th>Semester</th>
                                <th>Section</th>
                                <th class="table-success">Course Full Name</th>
                                <th class="table-success">Course Short Name</th>
                                <th class="table-success">Teacher Email</th>
                            </tr>
                        </thead>
                        <tbody style="font-family:monospace;font-size:.9em;">
                            <tr>
                                <td>Faculty of Computing</td>
                                <td>Computer Science</td>
                                <td>BSCS</td>
                                <td>Fall-2026</td>
                                <td>Morning</td>
                                <td>Semester 1</td>
                                <td>Section A</td>
                                <td class="table-success">Introduction to Programming</td>
                                <td class="table-success">CS101-F26-M-1-A</td>
                                <td class="table-success">teacher@university.edu</td>
                            </tr>
                            <tr>
                                <td>Faculty of Computing</td>
                                <td>Computer Science</td>
                                <td>BSCS</td>
                                <td>Fall-2026</td>
                                <td>Morning</td>
                                <td>Semester 1</td>
                                <td>Section B</td>
                                <td class="table-success">Introduction to Programming</td>
                                <td class="table-success">CS101-F26-M-1-B</td>
                                <td class="table-success"><em style="color:#6c757d;">(blank = skip enrolment)</em></td>
                            </tr>
                            <tr>
                                <td>Faculty of Arts</td>
                                <td>English</td>
                                <td>BA English</td>
                                <td>Fall-2026</td>
                                <td>Morning</td>
                                <td>Semester 1</td>
                                <td>Section A</td>
                                <td class="table-success">English Literature I</td>
                                <td class="table-success">ENG101-F26-M-1-A</td>
                                <td class="table-success">eng.teacher@university.edu</td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <div style="display:flex;gap:12px;align-items:center;flex-wrap:wrap;">
                    <a href="<?php echo (new moodle_url('/local/bulkcategory/courses.php', ['download' => 'template']))->out(false); ?>"
                       class="btn btn-success">
                        &#8595; <?php echo get_string('coursecreator_download', 'local_bulkcategory'); ?>
                    </a>
                    <span style="font-size:.85em;color:#6c757d;">
                        Downloads a ready-made CSV with the correct columns — open in Excel or Google Sheets, fill in your data, save as CSV, then upload below.
                    </span>
                </div>
            </div>
        </div>

        <form method="post" enctype="multipart/form-data" action="courses.php">
            <input type="hidden" name="phase" value="2">

            <!-- Root category -->
            <div class="form-group mb-3">
                <label for="bcc_rootcat"><strong><?php echo get_string('coursecreator_rootcat', 'local_bulkcategory'); ?></strong></label>
                <select name="root_catid" id="bcc_rootcat" class="form-control custom-select">
                    <option value="0">— <?php echo get_string('coursecreator_rootcat_none', 'local_bulkcategory'); ?> —</option>
                    <?php foreach ($toplevelcats as $cat): ?>
                    <option value="<?php echo (int)$cat->id; ?>"<?php echo $rootcat === (int)$cat->id ? ' selected' : ''; ?>>
                        <?php echo s($cat->name); ?>
                    </option>
                    <?php endforeach; ?>
                </select>
                <small class="form-text text-muted"><?php echo get_string('coursecreator_rootcat_help', 'local_bulkcategory'); ?></small>
            </div>

            <!-- File upload -->
            <div class="form-group mb-3">
                <label><strong><?php echo get_string('csv_upload', 'local_bulkcategory'); ?></strong></label>
                <input type="file" name="csv_file" accept=".csv,.txt" class="form-control-file d-block">
                <small class="form-text text-muted"><?php echo get_string('csv_upload_help', 'local_bulkcategory'); ?></small>
            </div>

            <!-- Paste area -->
            <div class="form-group mb-4">
                <label for="bcc_csvtext"><strong><?php echo get_string('csv_paste', 'local_bulkcategory'); ?></strong></label>
                <textarea id="bcc_csvtext" name="csv_text" class="form-control" rows="10"
                    placeholder="Faculty,Department,Program,Session,Shift,Semester,Section,Course Full Name,Course Short Name,Teacher Email"
                    style="font-family:monospace;font-size:.87em;"><?php echo s($csvtext); ?></textarea>
                <small class="form-text text-muted"><?php echo get_string('coursecreator_paste_help', 'local_bulkcategory'); ?></small>
            </div>

            <button type="submit" class="btn btn-primary btn-lg">
                &#8594; <?php echo get_string('coursecreator_preview_btn', 'local_bulkcategory'); ?>
            </button>
        </form>
    </div>
</div>
<?php

// -----------------------------------------------------------------------
// PHASE 2 — PREVIEW
// -----------------------------------------------------------------------
elseif ($phase === 2 && $preview !== null):

    $alertclass = $preview_sum['errors'] > 0 ? 'alert-danger'
                : ($preview_sum['warns']  > 0 ? 'alert-warning' : 'alert-success');

    echo '<div class="alert ' . $alertclass . '">';
    echo '<strong>' . (int)$preview_sum['total'] . ' row(s) parsed.</strong>';
    if ($preview_sum['errors'] > 0) {
        echo ' &nbsp;<span class="bcc-badge bcc-badge-error">' . (int)$preview_sum['errors'] . ' error(s)</span>';
        echo ' &nbsp;Rows with errors will be skipped.';
    }
    if ($preview_sum['warns'] > 0) {
        echo ' &nbsp;<span class="bcc-badge bcc-badge-warn">' . (int)$preview_sum['warns'] . ' warning(s)</span>';
        echo ' &nbsp;Warnings are non-fatal; those rows will still run.';
    }
    if ($preview_sum['errors'] === 0 && $preview_sum['warns'] === 0) {
        echo ' All rows look good.';
    }
    echo '</div>';

?>
<div class="card mb-4">
    <div class="card-header"><h5 class="mb-0"><?php echo get_string('previewtitle', 'local_bulkcategory'); ?></h5></div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-sm table-bordered mb-0" style="font-size:.88em;">
                <thead class="thead-light">
                    <tr>
                        <th style="width:40px;">#</th>
                        <th><?php echo get_string('coursecreator_col_catpath', 'local_bulkcategory'); ?></th>
                        <th><?php echo get_string('coursecreator_col_fullname', 'local_bulkcategory'); ?></th>
                        <th><?php echo get_string('coursecreator_col_shortname', 'local_bulkcategory'); ?></th>
                        <th><?php echo get_string('coursecreator_col_teacher', 'local_bulkcategory'); ?></th>
                        <th><?php echo get_string('coursecreator_col_status', 'local_bulkcategory'); ?></th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($preview as $p): ?>
                    <tr class="bcc-preview-<?php echo $p['status']; ?>">
                        <td class="text-center"><?php echo (int)$p['row']; ?></td>
                        <td style="font-family:monospace;"><?php echo $p['catpath']; ?></td>
                        <td><?php echo $p['coursefull']; ?></td>
                        <td><code><?php echo $p['shortname']; ?></code></td>
                        <td><?php echo $p['teacher'] ?: '<span class="text-muted">—</span>'; ?></td>
                        <td>
                            <?php if ($p['status'] === 'ok'): ?>
                                <span class="bcc-badge bcc-badge-created">OK</span>
                            <?php elseif ($p['status'] === 'warn'): ?>
                                <span class="bcc-badge bcc-badge-warn">WARN</span>
                                <ul class="bcc-issues warn">
                                    <?php foreach ($p['issues'] as $iss): ?><li><?php echo $iss; ?></li><?php endforeach; ?>
                                </ul>
                            <?php else: ?>
                                <span class="bcc-badge bcc-badge-error">ERROR</span>
                                <ul class="bcc-issues">
                                    <?php foreach ($p['issues'] as $iss): ?><li><?php echo $iss; ?></li><?php endforeach; ?>
                                </ul>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<form method="post" action="courses.php">
    <input type="hidden" name="phase"     value="3">
    <input type="hidden" name="root_catid" value="<?php echo (int)$rootcat; ?>">
    <input type="hidden" name="sesskey"   value="<?php echo sesskey(); ?>">
    <textarea name="csv_text" style="display:none;" aria-hidden="true"><?php echo s($csvtext); ?></textarea>

    <div style="display:flex;gap:12px;flex-wrap:wrap;margin-top:8px;">
        <a href="courses.php" class="btn btn-outline-secondary">&#8592; <?php echo get_string('btnback', 'local_bulkcategory'); ?></a>

        <?php if ($preview_sum['errors'] < $preview_sum['total']): ?>
        <button type="submit" class="btn btn-success btn-lg">
            &#10003; <?php echo get_string('coursecreator_confirm_btn', 'local_bulkcategory'); ?>
        </button>
        <?php else: ?>
        <button type="submit" class="btn btn-success btn-lg" disabled title="All rows have errors — fix the CSV and try again.">
            &#10003; <?php echo get_string('coursecreator_confirm_btn', 'local_bulkcategory'); ?>
        </button>
        <small class="text-muted align-self-center">All rows have errors — fix the CSV and try again.</small>
        <?php endif; ?>
    </div>
</form>
<?php

// -----------------------------------------------------------------------
// PHASE 3 — RESULTS
// -----------------------------------------------------------------------
elseif ($phase === 3 && $exec_results !== null):
?>
<div class="card mb-4">
    <div class="card-header bg-success text-white">
        <h5 class="mb-0"><?php echo get_string('resulthead', 'local_bulkcategory'); ?></h5>
    </div>
    <div class="card-body">
        <div style="display:flex;gap:24px;flex-wrap:wrap;font-size:1.05em;">
            <span>
                <strong><?php echo get_string('coursecreator_stat_catcr', 'local_bulkcategory'); ?>:</strong>
                <span class="bcc-badge bcc-badge-created"><?php echo (int)$exec_summary['totcatcr']; ?></span>
            </span>
            <span>
                <strong><?php echo get_string('coursecreator_stat_catfnd', 'local_bulkcategory'); ?>:</strong>
                <span class="bcc-badge bcc-badge-found"><?php echo (int)$exec_summary['totcatfnd']; ?></span>
            </span>
            <span>
                <strong><?php echo get_string('totalcreated', 'local_bulkcategory'); ?> (<?php echo get_string('coursecreator_courses', 'local_bulkcategory'); ?>):</strong>
                <span class="bcc-badge bcc-badge-created"><?php echo (int)$exec_summary['totcoursecr']; ?></span>
            </span>
            <span>
                <strong><?php echo get_string('totalskipped', 'local_bulkcategory'); ?>:</strong>
                <span class="bcc-badge bcc-badge-skipped"><?php echo (int)$exec_summary['totcourseskip']; ?></span>
            </span>
            <span>
                <strong><?php echo get_string('coursecreator_stat_enrolled', 'local_bulkcategory'); ?>:</strong>
                <span class="bcc-badge bcc-badge-enrolled"><?php echo (int)$exec_summary['toteroll']; ?></span>
            </span>
            <?php if ($exec_summary['toterr'] > 0): ?>
            <span>
                <strong><?php echo get_string('totalerrors', 'local_bulkcategory'); ?>:</strong>
                <span class="bcc-badge bcc-badge-error"><?php echo (int)$exec_summary['toterr']; ?></span>
            </span>
            <?php endif; ?>
        </div>
    </div>
</div>

<div class="card mb-4">
    <div class="card-header"><h6 class="mb-0"><?php echo get_string('coursecreator_detail', 'local_bulkcategory'); ?></h6></div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-sm table-bordered mb-0" style="font-size:.86em;">
                <thead class="thead-light">
                    <tr>
                        <th style="width:40px;">#</th>
                        <th><?php echo get_string('coursecreator_col_catpath', 'local_bulkcategory'); ?></th>
                        <th><?php echo get_string('coursecreator_col_fullname', 'local_bulkcategory'); ?></th>
                        <th><?php echo get_string('coursecreator_col_shortname', 'local_bulkcategory'); ?></th>
                        <th><?php echo get_string('coursecreator_col_teacher', 'local_bulkcategory'); ?></th>
                        <th><?php echo get_string('coursecreator_col_result', 'local_bulkcategory'); ?></th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($exec_results as $res):
                    $hasErr = !empty($res['errors']);
                    $rowbg  = $hasErr ? 'bcc-preview-error' : '';
                ?>
                    <tr class="<?php echo $rowbg; ?>">
                        <td class="text-center"><?php echo (int)$res['row']; ?></td>

                        <!-- Category path -->
                        <td style="font-family:monospace;">
                            <?php foreach ($res['cats'] as $cat):
                                $badge = $cat['action'] === 'created' ? 'bcc-badge-created' : 'bcc-badge-found';
                                echo '<span class="bcc-badge ' . $badge . '" style="margin-right:2px;font-size:.75em;">'
                                   . ($cat['action'] === 'created' ? 'NEW' : 'OK') . '</span> '
                                   . s($cat['name']) . '<br>';
                            endforeach; ?>
                        </td>

                        <!-- Course name -->
                        <td><?php echo $res['course'] ? s($res['course']['fullname']) : '—'; ?></td>

                        <!-- Short name -->
                        <td>
                            <?php if ($res['course']): ?>
                                <code><?php echo s($res['course']['shortname']); ?></code>
                                <?php if ($res['course']['action'] === 'created'): ?>
                                    &nbsp;<span class="bcc-badge bcc-badge-created">CREATED</span>
                                <?php else: ?>
                                    &nbsp;<span class="bcc-badge bcc-badge-skipped">SKIPPED</span>
                                    <br><small class="text-muted"><?php echo s($res['course']['msg']); ?></small>
                                <?php endif; ?>
                            <?php else: ?>—<?php endif; ?>
                        </td>

                        <!-- Teacher / enrolment -->
                        <td>
                            <?php if (!empty($res['enrol'])): ?>
                                <?php $enr = $res['enrol']; ?>
                                <?php if ($enr['action'] === 'enrolled'): ?>
                                    <span class="bcc-badge bcc-badge-enrolled">ENROLLED</span>
                                    <br><small><?php echo s($enr['name']); ?></small>
                                <?php else: ?>
                                    <span class="bcc-badge bcc-badge-warn">SKIPPED</span>
                                    <br><small class="text-muted"><?php echo s($enr['msg']); ?></small>
                                <?php endif; ?>
                            <?php else: ?>
                                <span class="text-muted">—</span>
                            <?php endif; ?>
                        </td>

                        <!-- Result / errors -->
                        <td>
                            <?php if ($hasErr): ?>
                                <span class="bcc-badge bcc-badge-error">ERROR</span>
                                <ul class="bcc-issues">
                                    <?php foreach ($res['errors'] as $e): ?><li><?php echo $e; ?></li><?php endforeach; ?>
                                </ul>
                            <?php else: ?>
                                <span class="bcc-badge bcc-badge-created">&#10003; Done</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<div style="display:flex;gap:12px;flex-wrap:wrap;margin-top:8px;">
    <a href="courses.php" class="btn btn-primary"><?php echo get_string('coursecreator_again', 'local_bulkcategory'); ?></a>
    <a href="<?php echo (new moodle_url('/local/bulkcategory/index.php'))->out(false); ?>" class="btn btn-outline-secondary">
        <?php echo get_string('backtoCreate', 'local_bulkcategory'); ?>
    </a>
    <a href="<?php echo (new moodle_url('/course/management.php'))->out(false); ?>" class="btn btn-outline-secondary" target="_blank">
        <?php echo get_string('viewcategories', 'local_bulkcategory'); ?> ↗
    </a>
</div>

<?php
endif; // phase switch

echo $OUTPUT->footer();
