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
};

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
 * Initialise the view page button handlers.
 */
export const init = () => {
    bindOpenButtons(Selectors.openButton);
    bindOpenButtons(Selectors.recreateButton);
};
