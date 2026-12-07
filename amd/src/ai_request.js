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
 * Send AI requests through the local_rtocompliance_ai_request web service.
 *
 * post() resolves to a small response object with ok, status, json() and text(), so callers
 * that were written for fetch() keep working unchanged.
 *
 * @module     local_rtocompliance/ai_request
 * @copyright  2026 LMS Hosting Services
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import Ajax from 'core/ajax';

/**
 * Send one AI request.
 *
 * @param {string} route Service route, for example /api/rto/ai-suggest.
 * @param {Object} body Request body.
 * @returns {Promise<Object>} Response with ok, status, json() and text().
 */
export const post = (route, body) => Ajax.call([{
    methodname: 'local_rtocompliance_ai_request',
    args: {route: route, body: JSON.stringify(body || {})},
}])[0].then((result) => ({
    ok: result.status >= 200 && result.status < 300,
    status: result.status,
    text: () => Promise.resolve(result.response),
    json: () => Promise.resolve(JSON.parse(result.response || 'null')),
}));
