<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

/**
 * Cache definitions for local_bulkcategory.
 *
 * @package    local_bulkcategory
 * @copyright  2026 SA Shirani
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$definitions = [

    /*
     * categorysearch
     * Caches category search results for 5 minutes.
     * Prevents repeated full-table-scan LIKE queries when multiple admins
     * search for the same term on a large database.
     */
    'categorysearch' => [
        'mode'                   => cache_store::MODE_APPLICATION,
        'ttl'                    => 300,        // 5 minutes
        'staticacceleration'     => true,
        'staticaccelerationsize' => 50,         // keep up to 50 recent queries hot
        'canuselocalstore'       => true,
    ],

    /*
     * categorytree
     * Caches the children list for each parent category node.
     * TTL is short (60s) so newly created categories appear quickly.
     */
    'categorytree' => [
        'mode'                   => cache_store::MODE_APPLICATION,
        'ttl'                    => 60,         // 1 minute
        'staticacceleration'     => true,
        'staticaccelerationsize' => 200,        // keep top 200 nodes hot
        'canuselocalstore'       => true,
    ],

];
