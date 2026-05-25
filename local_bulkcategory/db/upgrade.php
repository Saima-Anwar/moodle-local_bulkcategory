<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

/**
 * Upgrade script for local_bulkcategory.
 * Add new upgrade steps here for future versions.
 *
 * @package    local_bulkcategory
 * @copyright  2026 SA Shirani
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

function xmldb_local_bulkcategory_upgrade($oldversion) {
    // No upgrades yet — this is version 1.0.0.
    // Future versions: add if ($oldversion < YYYYMMDDXX) { ... } blocks here.
    return true;
}
