<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

/**
 * Bulk Category Creator - capability definitions
 *
 * @package    local_bulkcategory
 * @copyright  2026 SA Shirani
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$capabilities = [

    /*
     * local/bulkcategory:create
     *
     * Who can bulk-create categories.
     * - Site administrators always have this via the admin override.
     * - The 'manager' archetype is set to CAP_PREVENT by default so that
     *   Category Managers cannot use it until the admin enables the
     *   "Allow Category Managers" setting in Site Administration.
     */
    'local/bulkcategory:create' => [
        'riskbitmask'  => RISK_CONFIG | RISK_DATALOSS,
        'captype'      => 'write',
        'contextlevel' => CONTEXT_SYSTEM,
        'archetypes'   => [
            'manager'       => CAP_PREVENT,   // Off by default; admin can enable.
            'coursecreator' => CAP_PREVENT,
            'editingteacher'=> CAP_PREVENT,
            'teacher'       => CAP_PREVENT,
            'student'       => CAP_PREVENT,
            'guest'         => CAP_PREVENT,
            'user'          => CAP_PREVENT,
            'frontpage'     => CAP_PREVENT,
        ],
    ],

];
