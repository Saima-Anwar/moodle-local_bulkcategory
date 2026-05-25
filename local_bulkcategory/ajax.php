<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

/**
 * AJAX endpoint for local_bulkcategory.
 *
 * SECURITY MODEL:
 *   - Every request requires an authenticated Moodle session (require_login).
 *   - Every write request (save_template, delete_template) requires sesskey.
 *   - Rate-limiting: max 120 AJAX calls per user per minute.
 *   - All inputs are typed via Moodle's PARAM_* constants.
 *   - Category IDs are verified to exist before returning data.
 *   - Search results are cached; zero raw DB hits on repeated queries.
 *   - Output is JSON only; no HTML is emitted.
 *
 * Actions (GET unless noted):
 *   get_children   parentid=INT          — children of a node
 *   search         q=TEXT                — name search (min 3 chars)
 *   save_template  POST + sesskey        — persist a template to DB
 *   delete_template POST + sesskey tpl_id — remove a template
 *   load_template  tpl_id=INT            — return a template's config
 *   list_templates                       — all templates (newest first)
 *
 * @package    local_bulkcategory
 * @copyright  2026 SA Shirani
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// Must be defined before config.php so Moodle knows this is an AJAX call
// and suppresses the HTML error page wrapper.
define('AJAX_SCRIPT', true);

require_once('../../config.php');

// -----------------------------------------------------------------------
// 1. Authentication
// -----------------------------------------------------------------------
require_login(null, false);     // false = do not redirect, throw exception

// -----------------------------------------------------------------------
// 2. Authorisation
// -----------------------------------------------------------------------
$syscontext     = context_system::instance();
$isadmin        = is_siteadmin($USER);
$enablemanagers = (bool) get_config('local_bulkcategory', 'enablemanagers');
$ismanager      = has_capability('moodle/category:manage', $syscontext);

if (!$isadmin && !($enablemanagers && $ismanager)) {
    http_response_code(403);
    echo json_encode(['error' => 'Permission denied']);
    exit;
}

// -----------------------------------------------------------------------
// 3. Rate limiting  (max 120 requests / user / 60-second window)
// -----------------------------------------------------------------------
$rl_key    = 'bcc_rl_' . $USER->id;
$rl_window = 'bcc_rl_win_' . $USER->id;
$now       = time();

if (!isset($SESSION->$rl_window) || ($now - $SESSION->$rl_window) > 60) {
    $SESSION->$rl_key    = 0;
    $SESSION->$rl_window = $now;
}
$SESSION->$rl_key++;

if ($SESSION->$rl_key > 120) {
    http_response_code(429);
    header('Retry-After: 60');
    echo json_encode(['error' => 'Too many requests. Please wait a moment.']);
    exit;
}

// -----------------------------------------------------------------------
// 4. Response headers — JSON only, no caching on the client side
// -----------------------------------------------------------------------
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

// -----------------------------------------------------------------------
// 5. Dispatch
// -----------------------------------------------------------------------
$action = required_param('action', PARAM_ALPHANUMEXT);

// ============================= get_children =============================
if ($action === 'get_children') {

    $parentid = optional_param('parentid', 0, PARAM_INT);

    // Validate: parent must be 0 (top level) or a real existing category
    if ($parentid !== 0) {
        $exists = $DB->record_exists('course_categories', ['id' => $parentid]);
        if (!$exists) {
            echo json_encode(['error' => 'Invalid category ID']);
            exit;
        }
    }

    // Check cache first
    $treecache = cache::make('local_bulkcategory', 'categorytree');
    $cachekey  = 'children_' . $parentid;
    $cached    = $treecache->get($cachekey);
    if ($cached !== false) {
        echo json_encode(['categories' => $cached, 'cached' => true]);
        exit;
    }

    // Fetch from DB using Moodle's parameterised API (no SQL injection possible)
    $children = $DB->get_records(
        'course_categories',
        ['parent' => $parentid],
        'sortorder ASC',
        'id, name'
    );

    $result = [];
    foreach ($children as $cat) {
        // Check for children existence using COUNT — cheaper than fetching records
        $childcount = $DB->count_records('course_categories', ['parent' => $cat->id]);
        $result[] = [
            'id'          => (int) $cat->id,
            'name'        => $cat->name,         // will be JSON-encoded safely
            'haschildren' => $childcount > 0,
        ];
    }

    $treecache->set($cachekey, $result);
    echo json_encode(['categories' => $result]);
    exit;
}

// ============================= search ===================================
if ($action === 'search') {

    $q = optional_param('q', '', PARAM_TEXT);
    $q = trim($q);

    // Enforce minimum length to prevent full-table mega-scans
    if (mb_strlen($q) < 3) {
        echo json_encode(['categories' => [], 'error' => 'min3chars']);
        exit;
    }

    // Enforce maximum length
    if (mb_strlen($q) > 100) {
        $q = mb_substr($q, 0, 100);
    }

    // Cache key based on normalised query
    $searchcache = cache::make('local_bulkcategory', 'categorysearch');
    $cachekey    = 'q_' . md5(mb_strtolower($q));
    $cached      = $searchcache->get($cachekey);
    if ($cached !== false) {
        echo json_encode(['categories' => $cached, 'cached' => true]);
        exit;
    }

    /*
     * Two-phase search strategy for large databases:
     *
     *  Phase 1 — prefix search  ("Arabic%"):  uses the name index if present,
     *             very fast even on large tables.
     *
     *  Phase 2 — contains search ("%Arabic%"): full table scan, only used
     *             when phase 1 returns fewer than 5 results.
     *
     * Both phases use Moodle's DB API which parameterises all values,
     * preventing SQL injection entirely.
     */
    $escaped = $DB->sql_like_escape($q);

    // Phase 1: prefix
    $sql1  = "SELECT id, name, path FROM {course_categories}
              WHERE " . $DB->sql_like('name', ':q1', false) . "
              ORDER BY sortorder ASC LIMIT 20";
    $rows1 = $DB->get_records_sql($sql1, ['q1' => $escaped . '%']);

    $rows = $rows1;

    // Phase 2: contains — only if prefix gave < 5 hits
    if (count($rows1) < 5) {
        $sql2  = "SELECT id, name, path FROM {course_categories}
                  WHERE " . $DB->sql_like('name', ':q2', false) . "
                  AND id NOT IN (
                      SELECT id FROM {course_categories}
                      WHERE " . $DB->sql_like('name', ':q3', false) . "
                  )
                  ORDER BY sortorder ASC LIMIT 20";
        $rows2 = $DB->get_records_sql($sql2, [
            'q2' => '%' . $escaped . '%',
            'q3' => $escaped . '%',
        ]);
        $rows = array_merge($rows1, $rows2);
    }

    // Resolve full paths using Moodle's cached category list
    $allcats = core_course_category::make_categories_list();

    $result = [];
    foreach ($rows as $row) {
        $result[] = [
            'id'   => (int) $row->id,
            'name' => $row->name,
            'path' => $allcats[(int) $row->id] ?? $row->name,
        ];
    }

    $searchcache->set($cachekey, $result);
    echo json_encode(['categories' => $result]);
    exit;
}

// ============================= save_template ============================
if ($action === 'save_template') {

    // Write operation: require sesskey to prevent CSRF
    require_sesskey();

    $name      = trim(required_param('tpl_name',    PARAM_TEXT));
    $desc      = trim(optional_param('tpl_desc',    '', PARAM_TEXT));
    $inputmode = optional_param('input_mode',       'form', PARAM_ALPHA);
    $levelsjson = required_param('levels_json',     PARAM_RAW);

    // Validate name
    if ($name === '' || mb_strlen($name) > 255) {
        echo json_encode(['error' => 'Template name must be 1–255 characters']);
        exit;
    }

    // Validate input mode
    if (!in_array($inputmode, ['form', 'csv'], true)) {
        echo json_encode(['error' => 'Invalid input mode']);
        exit;
    }

    // Validate JSON — decode, check structure, re-encode (prevents stored XSS via JSON)
    $decoded = json_decode($levelsjson, true);
    if (!is_array($decoded)) {
        echo json_encode(['error' => 'Invalid levels data']);
        exit;
    }

    // Sanitise each level entry
    $cleanlevels = [];
    foreach (array_slice($decoded, 0, 15) as $lv) {  // max 15 levels
        if (!is_array($lv)) continue;
        $cleanlevels[] = [
            'label'  => mb_substr(trim((string)($lv['label']  ?? '')), 0, 100),
            'values' => mb_substr(trim((string)($lv['values'] ?? '')), 0, 2000),
            'prefix' => mb_substr(trim((string)($lv['prefix'] ?? '')), 0, 50),
        ];
    }

    $record = (object) [
        'name'         => $name,
        'description'  => mb_substr($desc, 0, 1000),
        'input_mode'   => $inputmode,
        'levels_json'  => json_encode($cleanlevels),   // clean re-encoded JSON
        'timecreated'  => time(),
        'timemodified' => time(),
        'createdby'    => (int) $USER->id,
    ];

    $id = $DB->insert_record('local_bulkcategory_template', $record);
    echo json_encode(['id' => (int)$id, 'name' => $record->name]);
    exit;
}

// ============================= delete_template ==========================
if ($action === 'delete_template') {

    require_sesskey();

    $tplid = required_param('tpl_id', PARAM_INT);
    if ($tplid < 1) {
        echo json_encode(['error' => 'Invalid template ID']);
        exit;
    }

    // Only admin or the original creator can delete
    $record = $DB->get_record('local_bulkcategory_template', ['id' => $tplid],
                              'id, createdby', IGNORE_MISSING);
    if (!$record) {
        echo json_encode(['error' => 'Template not found']);
        exit;
    }
    if (!$isadmin && (int)$record->createdby !== (int)$USER->id) {
        echo json_encode(['error' => 'You can only delete your own templates']);
        exit;
    }

    $DB->delete_records('local_bulkcategory_template', ['id' => $tplid]);
    echo json_encode(['ok' => true]);
    exit;
}

// ============================= load_template ============================
if ($action === 'load_template') {

    $tplid  = required_param('tpl_id', PARAM_INT);
    if ($tplid < 1) {
        echo json_encode(['error' => 'Invalid template ID']);
        exit;
    }

    $record = $DB->get_record('local_bulkcategory_template', ['id' => $tplid],
                              'id,name,description,input_mode,levels_json', IGNORE_MISSING);
    if (!$record) {
        echo json_encode(['error' => 'Template not found']);
        exit;
    }

    $levels = json_decode($record->levels_json, true);
    if (!is_array($levels)) {
        echo json_encode(['error' => 'Corrupted template data']);
        exit;
    }

    echo json_encode([
        'id'          => (int) $record->id,
        'name'        => $record->name,
        'description' => $record->description,
        'input_mode'  => $record->input_mode,
        'levels'      => $levels,
    ]);
    exit;
}

// ============================= list_templates ===========================
if ($action === 'list_templates') {

    $records = $DB->get_records(
        'local_bulkcategory_template', [],
        'timecreated DESC',
        'id, name, description, input_mode, timecreated'
    );

    $result = [];
    foreach ($records as $r) {
        $result[] = [
            'id'          => (int) $r->id,
            'name'        => $r->name,
            'description' => $r->description,
            'input_mode'  => $r->input_mode,
            'timecreated' => userdate($r->timecreated),
        ];
    }

    echo json_encode(['templates' => $result]);
    exit;
}

// -----------------------------------------------------------------------
// Unknown action
// -----------------------------------------------------------------------
http_response_code(400);
echo json_encode(['error' => 'Unknown action']);
exit;
