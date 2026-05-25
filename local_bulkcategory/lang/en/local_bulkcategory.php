<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

/**
 * Bulk Category Creator — English language strings
 *
 * @package    local_bulkcategory
 * @copyright  2026 SA Shirani
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

// -----------------------------------------------------------------------
// Plugin identity
// -----------------------------------------------------------------------
$string['pluginname']      = 'Bulk Category Creator';
$string['pluginname_desc'] = 'Create and manage multiple nested course categories in one operation. Supports a fully dynamic level builder (any number of levels, any names) and CSV import.';

// -----------------------------------------------------------------------
// Capabilities
// -----------------------------------------------------------------------
$string['bulkcategory:create'] = 'Create bulk course categories';

// -----------------------------------------------------------------------
// Page titles / headings
// -----------------------------------------------------------------------
$string['pagetitle']    = 'Bulk Category Creator';
$string['pageheading']  = 'Bulk Category Creator';
$string['managetitle']  = 'Bulk Category Manager';
$string['managelink']   = 'Manage / Edit / Delete Categories';
$string['backtoCreate'] = 'Back to Bulk Creator';
$string['backtoManage'] = 'Back to Category Manager';
$string['viewcategories'] = 'View Course Categories';

// -----------------------------------------------------------------------
// Step labels
// -----------------------------------------------------------------------
$string['step1']       = 'Step 1 — Select Parent Program(s)';
$string['step2_form']  = 'Step 2 — Define Hierarchy Levels';
$string['step2_csv']   = 'Step 2 — Import via CSV';

// -----------------------------------------------------------------------
// Program selector
// -----------------------------------------------------------------------
$string['selectprograms']      = 'Parent Program(s)';
$string['selectprograms_help'] = 'Select one or more existing categories under which all levels will be created. Hold <kbd>Ctrl</kbd> or <kbd>Cmd</kbd> to select multiple.';

// -----------------------------------------------------------------------
// Tabs
// -----------------------------------------------------------------------
$string['tab_form'] = 'Create by Form';
$string['tab_csv']  = 'Import by CSV';

// -----------------------------------------------------------------------
// Dynamic level builder (form mode)
// -----------------------------------------------------------------------
$string['levels_hint']           = 'Add as many levels as you need. Each level generates one tier of sub-categories under the previous. Drag the ↕ handle to reorder. Values are comma-separated — any text is accepted.';
$string['level_name']            = 'Level Name';
$string['level_name_placeholder']= 'e.g. Session';
$string['level_values']          = 'Values (comma-separated)';
$string['level_values_placeholder'] = 'e.g. Fall-2026, Spring-2027';
$string['level_prefix']          = 'Prefix (optional)';
$string['level_prefix_placeholder'] = 'e.g. Semester ';
$string['addlevel']              = 'Add Another Level';

// -----------------------------------------------------------------------
// CSV mode
// -----------------------------------------------------------------------
$string['csv_format_hint'] = '
<strong>CSV Format:</strong> The first row is the header (column names = level names).
Each subsequent row defines one explicit path from the first level to the last.
Example:<br>
<code style="font-size:.85em;">
Session,Shift,Semester,Section<br>
Fall-2026,Morning,1,A<br>
Fall-2026,Morning,1,B<br>
Fall-2026,Afternoon,3,C<br>
</code>
Only the exact paths listed will be created (no extra combinations).';

$string['csv_upload']         = 'Upload CSV File';
$string['csv_upload_help']    = 'Uploading a file will automatically populate the text area below. Accepted: .csv or .txt';
$string['csv_paste']          = 'Paste CSV Content';
$string['csv_paste_placeholder'] = "Session,Shift,Semester,Section\nFall-2026,Morning,1,A\nFall-2026,Morning,1,B";
$string['csv_prefixes']       = 'Column Prefixes (optional, comma-separated)';
$string['csv_prefixes_help']  = 'Enter one prefix per column, comma-separated. Leave a position empty for no prefix. Example: <strong>,, Semester , Section </strong> adds prefixes only to columns 3 and 4.';
$string['csv_prefixes_placeholder'] = 'e.g.  ,  ,  Semester ,  Section ';

// -----------------------------------------------------------------------
// Preview
// -----------------------------------------------------------------------
$string['previewtitle']   = 'Preview: Categories to be Created';
$string['previewnotice']  = 'Review the structure below. Existing categories will be skipped automatically. Total to create:';
$string['previewcount']   = '{$a} categories';
$string['previewunder']   = 'Under: ';
$string['btnpreview']     = 'Preview Categories';
$string['btnback']        = '&#8592; Back';
$string['btncreate']      = 'Confirm — Create All';
$string['btnagain']       = 'Create More Categories';

// -----------------------------------------------------------------------
// Results
// -----------------------------------------------------------------------
$string['resulthead']   = 'Operation Complete';
$string['totalcreated'] = 'Created';
$string['totalskipped'] = 'Skipped (already existed)';
$string['totalerrors']  = 'Errors';

// -----------------------------------------------------------------------
// Validation errors (index.php)
// -----------------------------------------------------------------------
$string['err_noprograms']  = 'Please select at least one parent program.';
$string['err_nolevels']    = 'Please define at least one level with values.';
$string['err_nocsv']       = 'Please paste CSV content or upload a CSV file.';
$string['err_minonerow']   = 'At least one level row is required.';

// -----------------------------------------------------------------------
// Manage page — browse / select
// -----------------------------------------------------------------------
$string['select_parent_to_browse'] = 'Select a Category to Browse';
$string['parentcategory']          = 'Parent Category';
$string['select_parent_help']      = 'Select the category whose immediate children you want to manage. The full sub-tree will be shown with checkboxes.';
$string['choose']                  = 'Choose a category';
$string['btnbrowse']               = 'Browse Sub-categories';
$string['browsing_under']          = 'Browsing under:';
$string['selectall']               = 'Select All';
$string['selectnone']              = 'Select None';
$string['choose_action']           = 'Choose an Action for Selected Categories';
$string['action_delete']           = 'Delete';
$string['action_rename']           = 'Rename (Find & Replace)';
$string['find_text']               = 'Find Text';
$string['find_text_placeholder']   = 'e.g. Fall-2020';
$string['replace_text']            = 'Replace With';
$string['replace_text_placeholder']= 'e.g. Fall-2026';
$string['rename_help']             = 'Applies a simple find-and-replace to the name of every selected category. Only categories whose names contain the Find Text will be changed. Case-sensitive.';
$string['btnnext']                 = 'Review & Confirm &#8594;';

// -----------------------------------------------------------------------
// Manage page — confirm
// -----------------------------------------------------------------------
$string['confirmtitle']        = 'Confirm Action';
$string['confirm_delete_warn'] = 'You are about to <strong>permanently delete</strong> {$a} category/categories and all their contents (sub-categories and courses). This cannot be undone.';
$string['confirm_delete_btn']  = 'Yes, Delete Permanently';
$string['confirm_rename_info'] = 'All selected categories containing "<strong>{$a->find}</strong>" in their name will be renamed — replacing it with "<strong>{$a->replace}</strong>".';
$string['confirm_rename_btn']  = 'Yes, Rename';
$string['current_name']        = 'Current Name';
$string['new_name']            = 'New Name';

// -----------------------------------------------------------------------
// Manage page — execute / results
// -----------------------------------------------------------------------
$string['execute_done']    = 'Action Completed.';
$string['execute_summary'] = 'Done: {$a->done} &nbsp;|&nbsp; Skipped: {$a->skipped} &nbsp;|&nbsp; Errors: {$a->errors}';

// -----------------------------------------------------------------------
// Manage page — errors
// -----------------------------------------------------------------------
$string['err_nocats']      = 'Please select at least one category.';
$string['err_invalidcat']  = 'Invalid or non-existent category.';

// -----------------------------------------------------------------------
// Course Creator page (courses.php)
// -----------------------------------------------------------------------
$string['coursecreator_title']       = 'Course Creator';
$string['coursecreator_csvformat']   = 'CSV Column Format';
$string['coursecreator_csvhint']     = 'The <strong>last three columns</strong> must always be: <code>Course Full Name</code>, <code>Course Short Name</code>, <code>Teacher Email</code>. All columns before them define the category hierarchy — the plugin will find or create each level automatically. Teacher Email is optional; leave it blank to skip enrolment.';
$string['coursecreator_download']    = 'Download Sample Template';
$string['coursecreator_rootcat']     = 'Root Category (optional)';
$string['coursecreator_rootcat_none']= 'Top level — no root category';
$string['coursecreator_rootcat_help']= 'If selected, all categories from your CSV will be created inside this category (e.g. select "Main Campus" so Faculty goes under it). Leave blank to create at Moodle\'s top level.';
$string['coursecreator_paste_help']  = 'If you upload a file above, this area will be ignored.';
$string['coursecreator_preview_btn'] = 'Preview';
$string['coursecreator_confirm_btn'] = 'Confirm — Create All';
$string['coursecreator_again']       = 'Create More Courses';
$string['coursecreator_col_catpath'] = 'Category Path';
$string['coursecreator_col_fullname']= 'Course Full Name';
$string['coursecreator_col_shortname']= 'Short Name';
$string['coursecreator_col_teacher'] = 'Teacher Email';
$string['coursecreator_col_status']  = 'Status';
$string['coursecreator_col_result']  = 'Result';
$string['coursecreator_stat_catcr']  = 'Categories Created';
$string['coursecreator_stat_catfnd'] = 'Categories Found';
$string['coursecreator_stat_enrolled']= 'Teachers Enrolled';
$string['coursecreator_courses']     = 'Courses';
$string['coursecreator_detail']      = 'Row-by-row detail';
$string['coursecreator_nav']         = 'Create Courses';

// -----------------------------------------------------------------------
// Admin settings
// -----------------------------------------------------------------------
$string['settingsheading']       = 'Bulk Category Creator Settings';
$string['enablemanagers']        = 'Allow Category Managers';
$string['enablemanagers_desc']   = 'When enabled, users with the <em>Category Manager</em> role (moodle/category:manage) can access both the Bulk Creator and the Category Manager. By default only Site Administrators have access.';
