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
 * View page behaviour for the guacamole activity.
 *
 * @module     mod_guacamole/view
 * @copyright  2026 Sergio Comerón Sánchez-Paniagua <sergiocomeron@icloud.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

const Selectors = {
    openButton: '.button',
    recreateButton: '.button2',
    notice: '#guacamole-view-open-notice',
    regionMain: '#region-main',
    statusPoll: '#guacamole-view-status-poll',
};

const DEFAULT_POLL_INTERVAL_MS = 5000;

/**
 * Replace the main region with the "opened in a new tab" notice and open the VM URL.
 *
 * @param {string} url The start URL stored on the clicked button.
 */
const openVirtualMachine = (url) => {
    if (!url) {
        return;
    }

    const regionMain = document.querySelector(Selectors.regionMain);
    const notice = document.querySelector(Selectors.notice);
    if (regionMain && notice) {
        regionMain.innerHTML = notice.innerHTML;
    }

    window.open(url, '_blank');
};

/**
 * Bind a click handler that opens the URL from the button data-url attribute.
 *
 * @param {string} selector CSS selector for the buttons to bind.
 */
const bindOpenButtons = (selector) => {
    document.querySelectorAll(selector).forEach((button) => {
        button.addEventListener('click', () => {
            openVirtualMachine(button.getAttribute('data-url'));
        });
    });
};

/**
 * Reload the activity view so the student sees the updated VM state.
 */
const reloadPage = () => {
    window.location.reload();
};

/**
 * Read poll settings rendered on the creating/loading view page.
 *
 * @returns {Object|null} Poll configuration, or null when polling is not needed.
 */
const readPollConfig = () => {
    const node = document.querySelector(Selectors.statusPoll);
    if (!node) {
        return null;
    }

    const statusurl = node.getAttribute('data-statusurl');
    if (!statusurl) {
        return null;
    }

    return {
        statusurl: statusurl,
        cmid: node.getAttribute('data-cmid'),
        imageid: node.getAttribute('data-imageid'),
        userid: node.getAttribute('data-userid'),
        sesskey: node.getAttribute('data-sesskey'),
        intervalms: Number(node.getAttribute('data-intervalms')) || DEFAULT_POLL_INTERVAL_MS,
        timeoutms: Number(node.getAttribute('data-timeoutms')) || 0,
    };
};

/**
 * Poll instances/status.php until the VM is ready, fails, or the client cap is reached.
 *
 * @param {Object} config Poll configuration from the view page.
 */
const pollStatus = (config) => {
    const started = Date.now();

    /**
     * Whether the client-side wait has exceeded the configured cap.
     *
     * @returns {boolean}
     */
    const timedOut = () => config.timeoutms > 0 && (Date.now() - started) > config.timeoutms;

    /**
     * Request the current VM status and reload or schedule the next poll.
     */
    const tick = () => {
        if (timedOut()) {
            reloadPage();
            return;
        }

        const body = new URLSearchParams({
            id: config.cmid,
            img: config.imageid,
            usr: config.userid,
            sesskey: config.sesskey,
        });

        fetch(config.statusurl, {
            method: 'POST',
            body: body,
        })
            .then((response) => response.json())
            .then((data) => {
                if (data.ready || data.error) {
                    reloadPage();
                    return;
                }
                if (timedOut()) {
                    reloadPage();
                    return;
                }
                window.setTimeout(tick, config.intervalms);
            })
            .catch(() => {
                if (timedOut()) {
                    reloadPage();
                    return;
                }
                window.setTimeout(tick, config.intervalms);
            });
    };

    window.setTimeout(tick, config.intervalms);
};

/**
 * Initialise the view page button handlers and status polling.
 */
export const init = () => {
    bindOpenButtons(Selectors.openButton);
    bindOpenButtons(Selectors.recreateButton);

    const poll = readPollConfig();
    if (poll) {
        pollStatus(poll);
    }
};
