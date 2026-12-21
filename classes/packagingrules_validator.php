<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * RTO Compliance plugin — packagingrules_validator.php.
 *
 * @package    local_rtocompliance
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_rtocompliance;

defined('MOODLE_INTERNAL') || die();

/**
 * Packaging rules validator.
 *
 * Fetches authoritative packaging rules from the TGA qualbuilder API, then
 * cross-checks the selected units against those rules.  Falls back to the
 * values stored in the qualification product record when the API is
 * unavailable.
 */
class packagingrules_validator {
    // ── TGA API helpers ──────────────────────────────────────────────────────

    /**
     * Fetch packaging rules from the Node.js TGA qualbuilder API.
     *
     * Returns an associative array with keys:
     *   totalUnits, coreRequired, electiveRequired,
     *   groupRequirements, pointsRequired, pointsSystem,
     *   rulesText, tgaUnits
     *
     * Returns null if the API is unreachable or returns an error.
     *
     * @param  string $qualcode  e.g. 'BSB30120'
     * @return array|null
     */
    private static function fetch_tga_rules(string $qualcode): ?array {
        global $CFG;

        // Allow including the aiconfig helper if it is installed.
        $aiconfiglib = $CFG->dirroot . '/local/aiconfig/lib.php';
        if (file_exists($aiconfiglib)) {
            require_once($aiconfiglib);
        }

        $apiurl = get_config('local_rtocompliance', 'apiurl') ?: 'https://lms-labs.com';
        if (function_exists('local_aiconfig_get_apikey')) {
            $apikey = local_aiconfig_get_apikey();
        } else {
            $apikey = get_config('local_rtocompliance', 'apikey');
        }

        if (empty($apikey)) {
            return null;
        }

        // Always request fresh data for validation — the 30-day server-side cache would
        // otherwise serve stale groupRequirements (e.g. {min:1} for all groups) long
        // after the parsing code has been fixed. ?refresh=1 clears the cache key first.
        $url = rtrim($apiurl, '/') . '/api/tga/qualbuilder/' . urlencode(strtoupper(trim($qualcode))) . '?refresh=1';

        \core\session\manager::write_close();
        // curl lives in lib/filelib.php and is NOT autoloaded.
        require_once($CFG->libdir . '/filelib.php');
        $curl = new \curl();
        $curl->setopt(['CURLOPT_TIMEOUT' => 20]);
        $curl->setHeader(['X-API-Key: ' . $apikey, 'Content-Type: application/json']);
        $response = $curl->get($url);
        $httpcode = $curl->info['http_code'];
        $curlerr  = $curl->error;

        if ($curlerr || $httpcode !== 200) {
            return null;
        }

        $data = json_decode($response, true);
        if (empty($data['success']) || empty($data['packagingRules'])) {
            return null;
        }

        $pkg = $data['packagingRules'];
        return [
            'totalUnits'        => (int)($pkg['totalUnits'] ?? 0),
            'coreRequired'      => (int)($pkg['coreRequired'] ?? 0),
            'electiveRequired'  => (int)($pkg['electiveRequired'] ?? 0),
            'groupRequirements' => $pkg['groupRequirements'] ?? [],
            'pointsRequired'    => (int)($pkg['pointsRequired'] ?? 0),
            'pointsSystem'      => !empty($pkg['pointsSystem']),
            'rulesText'         => $pkg['rulesText'] ?? [],
            'tgaUnits'          => $data['units'] ?? [],
        ];
    }

    // ── Main validate method ─────────────────────────────────────────────────

    public static function validate($product, $units): array {
        $checks   = [];
        $errors   = [];
        $warnings = [];
        $tgaunavailable = false;

        // ── Determine packaging requirements ─────────────────────────────────
        // Priority 1: live TGA API (authoritative).
        // Priority 2: values stored in the product record (may be stale).

        $tgasource = false;
        $tgarules  = self::fetch_tga_rules($product->qualificationcode);

        if ($tgarules !== null) {
            $tgasource       = true;
            $totalrequired   = $tgarules['totalUnits'];
            $corerequired    = $tgarules['coreRequired'];
            $electiverequired = $tgarules['electiveRequired'];
            $grouprules      = $tgarules['groupRequirements'];  // E.g. ['A' => ['min'=>2,'max'=>3], …]
            $pointssystem    = $tgarules['pointsSystem'];
            $pointsrequired  = $tgarules['pointsRequired'];
            $rulestext       = $tgarules['rulesText'];
            $tgaunits        = $tgarules['tgaUnits'];

            // If TGA returned no group rules (text parsing missed them), fall back to
            // the group rules stored in the product record — they were saved when the
            // qualification was last built from TGA via the qualbuilder.
            if (empty($grouprules) && !empty($product->electiverules)) {
                $storedrules = json_decode($product->electiverules, true);
                if (!empty($storedrules['requiredGroups'])) {
                    $grouprules = $storedrules['requiredGroups'];
                }
            }
        } else {
            // Fallback: use DB product record.
            $warnings[] = get_string('dqb_pv_tga_unavailable', 'local_rtocompliance');
            $tgaunavailable = true;
            $totalrequired   = (int)($product->totalunits ?? 0);
            $corerequired    = (int)($product->coreunitcount ?? 0);
            $electiverequired = (int)($product->electivecount ?? 0);
            // Derive electiveRequired when DB also stored 0 (the v3.8.71 bug).
            if ($electiverequired === 0 && $totalrequired > $corerequired) {
                $electiverequired = $totalrequired - $corerequired;
            }
            $grouprules     = [];
            $pointssystem   = false;
            $pointsrequired = 0;
            $rulestext      = [];
            $tgaunits       = [];

            // Pull any stored electiverules JSON for group-based / points-based quals.
            $electiverules = !empty($product->electiverules) ? json_decode($product->electiverules, true) : [];
            if (!empty($electiverules['pointsSystem'])) {
                $pointssystem   = true;
                $pointsrequired = (int)($electiverules['pointsRequired'] ?? 0);
            }
            if (!empty($electiverules['requiredGroups'])) {
                $grouprules = $electiverules['requiredGroups'];
            }
        }

        // ── Last-resort group inference from unit data ───────────────────────
        // If groupRules is still empty but units have electivegroup values, infer
        // the groups from the unit data so they at least appear in the checks table.
        // Uses min:0 (optional) since we can't derive the minimum from unit data alone.
        if (empty($grouprules)) {
            foreach ($units as $u) {
                $grp = strtoupper(trim($u->electivegroup ?? ''));
                if ($grp !== '' && ($u->unittype === 'elective' || $u->unittype === 'imported')) {
                    if (!isset($grouprules[$grp])) {
                        $grouprules[$grp] = ['min' => 0, 'max' => 999];
                    }
                }
            }
        }

        // ── Classify selected units ──────────────────────────────────────────
        $coreunits     = array_filter($units, fn($u) => $u->unittype === 'core');
        $electiveunits = array_filter($units, fn($u) => $u->unittype === 'elective');
        $importedunits = array_filter($units, fn($u) => $u->unittype === 'imported');

        $totalcount    = count($units);
        $corecount     = count($coreunits);
        $electivecount = count($electiveunits);
        $importedcount = count($importedunits);
        $actualelectives = $electivecount + $importedcount;

        // Show data source in a header note.
        if ($tgasource) {
            $warnings[] = get_string('dqb_pv_tga_sourced', 'local_rtocompliance');
        }

        // ── Total units ──────────────────────────────────────────────────────
        if (!$pointssystem && $totalrequired > 0) {
            $passed = $totalcount >= $totalrequired;
            $checks[] = [
                'name'     => get_string('check_total_units', 'local_rtocompliance'),
                'expected' => '>= ' . $totalrequired,
                'actual'   => $totalcount,
                'passed'   => $passed,
            ];
            if (!$passed) {
                $errors[] = get_string(
                    'error_total_units',
                    'local_rtocompliance',
                    [
                        'expected' => $totalrequired,
                        'actual'   => $totalcount,
                    ]
                );
            }
        }

        // ── Core units ───────────────────────────────────────────────────────
        if ($product->producttype === 'qualification' && !$pointssystem && $corerequired > 0) {
            $passed = $corecount >= $corerequired;
            $checks[] = [
                'name'     => get_string('check_core_units', 'local_rtocompliance'),
                'expected' => $corerequired,
                'actual'   => $corecount,
                'passed'   => $passed,
            ];
            if (!$passed) {
                $errors[] = get_string(
                    'error_core_units',
                    'local_rtocompliance',
                    [
                        'expected' => $corerequired,
                        'actual'   => $corecount,
                    ]
                );
            }
        }

        // ── Elective units ───────────────────────────────────────────────────
        // Always show this check when the qualification requires electives, even
        // if electiveRequired is 0 in the DB (that's precisely the bug this fixes).
        if ($product->producttype === 'qualification' && !$pointssystem) {
            // If we have TGA units available, also check whether the selected electives
            // actually come from the TGA elective pool (unit-level validation).
            $tgaelecpool = [];
            foreach ($tgaunits as $tu) {
                if (empty($tu['isCore']) && !empty($tu['code'])) {
                    $tgaelecpool[] = strtoupper(trim($tu['code']));
                }
            }
            $tgaelecpoolsize = count($tgaelecpool);

            // Group-based elective requirements (e.g. MEM, UEE quals with Group A/B/C).
            if (!empty($grouprules)) {
                foreach ($grouprules as $grp => $rule) {
                    $min = (int)($rule['min'] ?? 0);
                    $max = isset($rule['max']) ? (int)$rule['max'] : 999;

                    $groupunits = array_filter($units, fn($u) => strtoupper(trim($u->electivegroup ?? '')) === strtoupper($grp));
                    $groupcount = count($groupunits);

                    $passed   = ($min === 0 || $groupcount >= $min) && ($max >= 999 || $groupcount <= $max);
                    if ($min > 0 && $min === $max && $max < 999) {
                        $expected = get_string($min === 1 ? 'dqb_pv_exactly_one' : 'dqb_pv_exactly', 'local_rtocompliance', $min);
                    } else if ($min > 0) {
                        $expected = $max < 999
                            ? get_string('dqb_pv_minmax', 'local_rtocompliance', (object) ['min' => $min, 'max' => $max])
                            : get_string('dqb_pv_min', 'local_rtocompliance', $min);
                    } else {
                        $expected = get_string('dqb_pv_optional', 'local_rtocompliance');
                    }

                    $checks[] = [
                        'name'     => get_string('dqb_pv_group_electives', 'local_rtocompliance', $grp),
                        'expected' => $expected,
                        'actual'   => $groupcount,
                        'passed'   => $passed,
                    ];
                    if (!$passed) {
                        if ($groupcount < $min) {
                            $errors[] = get_string(
                                'error_group_minimum',
                                'local_rtocompliance',
                                [
                                    'group'   => $grp,
                                    'minimum' => $min,
                                    'actual'  => $groupcount,
                                ]
                            );
                        } else {
                            $errors[] = get_string(
                                'error_group_maximum',
                                'local_rtocompliance',
                                [
                                    'group'   => $grp,
                                    'maximum' => $max,
                                    'actual'  => $groupcount,
                                ]
                            );
                        }
                    }
                }
            } else {
                // Simple elective count check (no groups).
                // When electiveRequired > 0 OR TGA has elective units in pool but none selected.
                $showcheck = $electiverequired > 0 || ($tgaelecpoolsize > 0 && $actualelectives === 0);

                if ($showcheck) {
                    $reqlabel = $electiverequired > 0
                        ? '>= ' . $electiverequired
                        : get_string('dqb_pv_pool', 'local_rtocompliance', $tgaelecpoolsize);
                    $minneeded = $electiverequired > 0 ? $electiverequired : 1;
                    $passed    = $actualelectives >= $minneeded;

                    $checks[] = [
                        'name'     => get_string('check_elective_units', 'local_rtocompliance'),
                        'expected' => $reqlabel,
                        'actual'   => $actualelectives,
                        'passed'   => $passed,
                    ];
                    if (!$passed) {
                        $errors[] = get_string(
                            'error_elective_units',
                            'local_rtocompliance',
                            [
                                'expected' => $electiverequired > 0 ? $electiverequired : 1,
                                'actual'   => $actualelectives,
                            ]
                        );
                    }
                }

                // Validate that selected electives are actually from the TGA elective pool
                // (only when we have TGA data to cross-check against).
                if ($tgasource && !empty($tgaelecpool)) {
                    $nonpoolunits = [];
                    foreach ($electiveunits as $eu) {
                        if (!in_array(strtoupper(trim($eu->unitcode)), $tgaelecpool)) {
                            $nonpoolunits[] = $eu->unitcode;
                        }
                    }
                    if (!empty($nonpoolunits)) {
                        $warnings[] = get_string('dqb_pv_notinpool', 'local_rtocompliance', (object) [
                            'code' => $product->qualificationcode,
                            'units' => implode(', ', $nonpoolunits),
                        ]);
                    }
                }

                // If TGA has a packaging rules text, surface it as informational.
                if ($tgasource && !empty($rulestext)) {
                    // Surfaced below via warnings if useful.
                }
            }

            // ── Imported unit limit ──────────────────────────────────────────
            // Typically max 2 imported (non-TGA-pool) units are permitted.
            // Only apply this when TGA gives us a pool to compare against.
            if ($tgasource && !empty($tgaelecpool) && $importedcount > 0) {
                $maximported = 2; // Standard ASQA rule — max 2 units from outside the listed pool.
                $passed      = $importedcount <= $maximported;
                $checks[] = [
                    'name'     => get_string('check_imported_limit', 'local_rtocompliance'),
                    'expected' => '<= ' . $maximported,
                    'actual'   => $importedcount,
                    'passed'   => $passed,
                ];
                if (!$passed) {
                    $errors[] = get_string(
                        'error_imported_limit',
                        'local_rtocompliance',
                        [
                            'maximum' => $maximported,
                            'actual'  => $importedcount,
                        ]
                    );
                }
            }
        }

        // ── Credit points (MEM/UEE points-based qualifications) ──────────────
        if ($pointssystem && $pointsrequired > 0) {
            $corepointsrequired = 0;
            $elecpointsrequired = 0;
            if (!$tgasource) {
                // Pull from stored electiverules JSON.
                $electiverules = !empty($product->electiverules) ? json_decode($product->electiverules, true) : [];
                $corepointsrequired = (int)($electiverules['corePointsRequired'] ?? 0);
                $elecpointsrequired = (int)($electiverules['electivePointsRequired'] ?? 0);
            }

            $totalpoints = array_sum(array_map(fn($u) => (int)($u->creditpoints ?? 0), $units));
            $corepoints  = array_sum(array_map(fn($u) => (int)($u->creditpoints ?? 0), $coreunits));
            $elecpoints  = $totalpoints - $corepoints;

            $passed = $totalpoints >= $pointsrequired;
            $checks[] = [
                'name'     => get_string('dqb_pv_total_points', 'local_rtocompliance'),
                'expected' => get_string('dqb_pv_pts', 'local_rtocompliance', $pointsrequired),
                'actual'   => get_string('dqb_pv_pts', 'local_rtocompliance', $totalpoints),
                'passed'   => $passed,
            ];
            if (!$passed) {
                $errors[] = get_string('dqb_pv_total_low', 'local_rtocompliance', (object) [
                    'have' => $totalpoints,
                    'need' => $pointsrequired,
                ]);
            }

            if ($corepointsrequired > 0) {
                $passed = $corepoints >= $corepointsrequired;
                $checks[] = [
                    'name'     => get_string('dqb_pv_core_points', 'local_rtocompliance'),
                    'expected' => '>= ' . get_string('dqb_pv_pts', 'local_rtocompliance', $corepointsrequired),
                    'actual'   => get_string('dqb_pv_pts', 'local_rtocompliance', $corepoints),
                    'passed'   => $passed,
                ];
                if (!$passed) {
                    $errors[] = get_string('dqb_pv_core_low', 'local_rtocompliance', (object) [
                        'have' => $corepoints,
                        'need' => $corepointsrequired,
                    ]);
                }
            }

            if ($elecpointsrequired > 0) {
                $passed = $elecpoints >= $elecpointsrequired;
                $checks[] = [
                    'name'     => get_string('dqb_pv_elec_points', 'local_rtocompliance'),
                    'expected' => '>= ' . get_string('dqb_pv_pts', 'local_rtocompliance', $elecpointsrequired),
                    'actual'   => get_string('dqb_pv_pts', 'local_rtocompliance', $elecpoints),
                    'passed'   => $passed,
                ];
                if (!$passed) {
                    $errors[] = get_string('dqb_pv_elec_low', 'local_rtocompliance', (object) [
                        'have' => $elecpoints,
                        'need' => $elecpointsrequired,
                    ]);
                }
            }
        }

        // ── Moodle course link check ─────────────────────────────────────────
        $totalcountselected = count($units);
        $linkedcount   = 0;
        $unlinkedunits = [];
        foreach ($units as $unit) {
            if (!empty($unit->courseid)) {
                $linkedcount++;
            } else {
                $unlinkedunits[] = $unit->unitcode;
            }
        }

        $checks[] = [
            'name'     => get_string('check_courses_linked', 'local_rtocompliance'),
            'expected' => $totalcountselected,
            'actual'   => $linkedcount,
            'passed'   => $linkedcount === $totalcountselected,
        ];
        if ($linkedcount < $totalcountselected) {
            $warnings[] = get_string(
                'warning_unlinked_units',
                'local_rtocompliance',
                [
                    'count' => count($unlinkedunits),
                    'units' => implode(', ', array_slice($unlinkedunits, 0, 5)) . (count($unlinkedunits) > 5 ? '…' : ''),
                ]
            );
        }

        // ── Duplicate unit check ─────────────────────────────────────────────
        $seen       = [];
        $duplicates = [];
        foreach ($units as $unit) {
            $uc = strtoupper(trim($unit->unitcode));
            if (in_array($uc, $seen)) {
                $duplicates[] = $unit->unitcode;
            } else {
                $seen[] = $uc;
            }
        }

        if (!empty($duplicates)) {
            $checks[] = [
                'name'     => get_string('check_no_duplicates', 'local_rtocompliance'),
                'expected' => get_string('no_duplicates', 'local_rtocompliance'),
                'actual'   => count($duplicates) . ' ' . get_string('duplicates_found', 'local_rtocompliance'),
                'passed'   => false,
            ];
            $errors[] = get_string('error_duplicate_units', 'local_rtocompliance', implode(', ', array_unique($duplicates)));
        } else {
            $checks[] = [
                'name'     => get_string('check_no_duplicates', 'local_rtocompliance'),
                'expected' => get_string('no_duplicates', 'local_rtocompliance'),
                'actual'   => get_string('no_duplicates', 'local_rtocompliance'),
                'passed'   => true,
            ];
        }

        return [
            'passed'   => empty($errors),
            'checks'   => $checks,
            'errors'   => $errors,
            'warnings' => $warnings,
            // Machine-readable source flags, so callers need not match on translated text.
            'tgasource'      => (bool) $tgasource,
            'tgaunavailable' => $tgaunavailable,
        ];
    }
}
