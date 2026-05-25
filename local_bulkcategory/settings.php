<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

/**
 * Bulk Category Creator - admin settings
 *
 * Adds a settings page under Site Administration > Local plugins.
 * The key setting is "Allow Category Managers" which, when turned ON,
 * grants the local/bulkcategory:create capability to the manager role.
 *
 * @package    local_bulkcategory
 * @copyright  2026 SA Shirani
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

if ($hassiteconfig) {

    $settings = new admin_settingpage(
        'local_bulkcategory',
        get_string('pluginname', 'local_bulkcategory')
    );

    // ---------------------------------------------------------------
    // Section heading
    // ---------------------------------------------------------------
    $settings->add(new admin_setting_heading(
        'local_bulkcategory/settingsheading',
        get_string('settingsheading', 'local_bulkcategory'),
        get_string('pluginname_desc', 'local_bulkcategory')
    ));

    // ---------------------------------------------------------------
    // Toggle: Allow Category Managers to use the plugin
    // ---------------------------------------------------------------
    $settings->add(new admin_setting_configcheckbox(
        'local_bulkcategory/enablemanagers',
        get_string('enablemanagers', 'local_bulkcategory'),
        get_string('enablemanagers_desc', 'local_bulkcategory'),
        0   // Default: disabled (only admins can use it)
    ));

    // Register the settings page under "Local plugins"
    $ADMIN->add('localplugins', $settings);

    // ---------------------------------------------------------------
    // Quick-access links in the admin nav (Courses section)
    // ---------------------------------------------------------------
    $ADMIN->add('courses', new admin_externalpage(
        'local_bulkcategory_index',
        get_string('pluginname', 'local_bulkcategory'),
        new moodle_url('/local/bulkcategory/index.php'),
        'local/bulkcategory:create'
    ));

    $ADMIN->add('courses', new admin_externalpage(
        'local_bulkcategory_manage',
        get_string('managetitle', 'local_bulkcategory'),
        new moodle_url('/local/bulkcategory/manage.php'),
        'local/bulkcategory:create'
    ));

    $ADMIN->add('courses', new admin_externalpage(
        'local_bulkcategory_templates',
        'Bulk Category Templates',
        new moodle_url('/local/bulkcategory/templates.php'),
        'local/bulkcategory:create'
    ));
}
