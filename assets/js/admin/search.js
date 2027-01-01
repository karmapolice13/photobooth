/**
 * Search of the admin panel. It reads the names and help texts from the page and never asks the server.
 *
 * Other words for a setting: add a line, or a word to a line. The words are lowercase and without accents or hyphens.
 * The first target is the most useful one and is shown first when names match equally well.
 * The targets are "section:setting" as in lib/configsetup.inc.php, a section, or "page/<name>" for a page of its own.
 */
const ADMIN_SEARCH_WORDS = [
    [
        'wifi wlan wireless hotspot internet network router',
        ['qr:webserver_wifi_qr', 'qr:webserver_ssid', 'qr:webserver_wifi_password', 'qr:qr_address', 'page/download']
    ],
    [
        'cloudflare r2 cloud mobile data phone online storage bucket account',
        ['page/download', 'qr:qr_download', 'qr:qr_status']
    ],
    ['download share send', ['page/download', 'qr:qr_enabled', 'general:download_enabled']],
    [
        'countdown timer seconds wait delay',
        ['collage:collage_first_cntdwn_time', 'collage:collage_cntdwn_time', 'pictures:picture_cntdwn_time']
    ],
    [
        'copies copy amount number quantity',
        ['print:max_multiple_prints', 'print:print_session_limit', 'print:print_limit']
    ],
    ['paper size 4x6 2x6 format sheet', ['print:print_format', 'print:printer', 'print:printer_strips']],
    [
        'white border edge cut off crop align alignment calibration shift bleed margin test sheet',
        [
            'page/print',
            'print:print_alignment',
            'print:print_offset_x',
            'print:print_offset_y',
            'print:print_bleed_scale',
            'print:print_edge_fill',
            'print:print_page_size'
        ]
    ],
    ['printer cups dnp canon epson', ['print:printer', 'print:print_method', 'print:printer_strips']],
    [
        'password pin login lock security code',
        [
            'authentication:login_password',
            'authentication:login_pin',
            'authentication:login_staff_pin',
            'authentication:protect_admin',
            'qr:webserver_wifi_password'
        ]
    ],
    ['staff employee crew worker', ['authentication:login_staff_panel', 'authentication:login_staff_pin']],
    [
        'logo brand branding',
        ['frontpage:logo_enabled', 'frontpage:logo_path', 'frontpage:logo_position', 'page/strips', 'page/screens']
    ],
    ['date day', ['page/strips', 'gallery:gallery_show_date', 'gallery:gallery_date_format']],
    ['time clock hour', ['general:local_timezone']],
    ['strip strips collage collages', ['collage']],
    ['blank create draw editor layer layers text fonts template templates', ['page/templates']],
    [
        'strip strips template templates design designs layout layouts border frame canva',
        [
            'page/strips',
            'collage:strip_designs',
            'collage:collage_layout',
            'collage:collage_frame',
            'pictures:picture_frame'
        ]
    ],
    [
        'season seasonal christmas halloween summer holiday theme look screen screens background wallpaper animation snow canva own random randomize mix',
        ['page/screens', 'userinterface:booth_screens', 'general:theme_manager']
    ],
    [
        'start startpage page button buttons switch single photo gallery lock hide show camera background behind',
        [
            'page/screens',
            'collage:collage_enabled',
            'pictures:picture_enabled',
            'gallery:gallery_enabled',
            'frontpage:ui_start_lock',
            'preview:preview_asBackground'
        ]
    ],
    [
        'cash money pay payment price prices bill bills coin coins peso pesos machine slot credit paid free',
        ['page/cash', 'page/summary']
    ],
    ['sales report total money count statistics excel', ['page/summary', 'print:daily_summary', 'print:print_count']],
    [
        'delete remove clean cleanup old photos days privacy storage space',
        ['page/cleanup', 'delete', 'reset:reset_remove_media']
    ],
    ['backup back up copy usb stick drive restore safe save lost broken disk', ['page/backup', 'synctodrive']],
    ['retake again repeat redo', ['collage:collage_review', 'collage:collage_review_time']],
    [
        'camera webcam mirror live dslr',
        ['preview:preview_mode', 'preview:preview_flip', 'pictures:picture_flip', 'commands:take_picture_cmd']
    ],
    [
        'animation animations effect motion move countdown flash confetti stars bubbles hearts petals bounce glow',
        ['page/screens']
    ],
    ['cheese smile message words text while taking photo', ['pictures:picture_cheese_text', 'video:video_cheese']],
    ['shutter animation circle flash', ['userinterface:ui_shutter_animation', 'userinterface:ui_shutter_cheese_img']],
    ['sound music voice mute volume noise audio', ['sound:sound_enabled', 'sound:sound_voice']],
    ['language english tagalog filipino translation', ['general:ui_language', 'general:translate']],
    [
        'start screen text title name welcome greeting',
        ['general:start_screen_title', 'general:start_screen_subtitle', 'frontpage:event_textLeft']
    ],
    [
        'color colour',
        [
            'userinterface:colors_primary',
            'userinterface:colors_secondary',
            'collage:collage_background_color',
            'page/screens'
        ]
    ],
    ['space disk memory full storage utilization usage', ['general:diskusage_button']],
    ['activity log history record records who changed when audit privacy', ['page/activity']],
    ['log logs loglevel error problem debug support', ['general:dev_debugpanel', 'general:dev_loglevel']],
    ['demo test sample picture image', ['general:dev_demo_images']],
    ['open photobooth upload uploader add picture file', ['general:files_upload']],
    ['update upgrade version release', ['version:check_version']],
    ['restart reboot shutdown off power', ['power:reboot_button', 'power:shutdown_button']],
    [
        'delete erase clean clear remove reset',
        ['reset:reset_remove_media', 'reset:reset_button', 'print:print_reset_count', 'pictures:picture_allow_delete']
    ],
    ['gif moving picture animation', ['page/download']],
    ['crash power cut continue unfinished resume', ['collage:collage_resume_minutes']],
    [
        'event events wedding debut baptism christening birthday party celebration host hosts guest limit',
        ['page/events']
    ],
    [
        'usb stick drive backup copy',
        ['page/events', 'synctodrive:synctodrive_enabled', 'synctodrive:synctodrive_target']
    ],
    ['advanced expert basic hidden more', ['general:adminpanel_view']]
];

(function () {
    const box = document.getElementById('admin-search');
    if (!box) {
        return;
    }
    const field = box.querySelector('input');
    const clearButton = box.querySelector('button');
    const status = document.getElementById('admin-search-status');
    const list = document.getElementById('admin-search-results');
    const empty = document.getElementById('admin-search-empty');
    const menu = document.getElementById('admin-menu');
    const text = box.dataset;
    let entries = null;
    let results = [];
    let active = -1;
    let announcement = 0;
    let marking = 0;

    // "Wi-Fi" is found with "wifi", and "Talâ" with "tala"
    const simplify = (value) =>
        value
            .normalize('NFD')
            .replace(/[\u0300-\u036f]/g, '')
            .toLowerCase()
            .replace(/(\w)[-'’](?=\w)/g, '$1');
    const splitWords = (value) => simplify(value).match(/[\p{L}\p{N}]+/gu) ?? [];
    const readText = (element) => element?.textContent.replace(/\s+/g, ' ').trim() ?? '';

    const readEntries = function () {
        const words = {};
        ADMIN_SEARCH_WORDS.forEach(([line, targets]) =>
            targets.forEach(function (target, place) {
                words[target] = (words[target] ?? []).concat(line.split(' ').map((word) => ({ word, place })));
            })
        );
        const all = [];
        const add = (id, name, section, help, rest) =>
            all.push({
                name,
                section,
                help,
                needs: '',
                nameWords: splitWords(name),
                sectionWords: splitWords(section),
                helpWords: splitWords(help),
                otherWords: words[id] ?? [],
                ...rest
            });

        document
            .querySelectorAll('[data-admin-page]')
            .forEach((link) =>
                add('page/' + link.dataset.adminPage, readText(link), text.page, '', { link: link.href })
            );

        document.querySelectorAll('.adminSection').forEach(function (section) {
            const title = readText(section.querySelector('h2'));
            if (section.matches('.visible')) {
                add(section.id, title, text.section, '', { target: section });
            }
            section.querySelectorAll('.adminSettingCard').forEach(function (card) {
                const isHidden = card.matches('.hidden') || section.matches('.hidden');
                const needs = card.dataset.needs ?? '';
                const name = readText(card.querySelector('.adminSettingCard-header label'));
                if (name && (!isHidden || needs)) {
                    const help = Array.from(card.querySelectorAll('.adminSettingCard-help > span'), readText).join(' ');
                    add(card.id, name, title, help, { target: card, needs });
                }
            });
        });
        return all;
    };

    /** The name counts more than other words for it, then the section, then the help text. */
    const rateWord = function (entry, word) {
        const starts = (other) => other.startsWith(word);
        const places = entry.otherWords.filter((other) => starts(other.word)).map((other) => other.place);
        const isOther = word.length > 1 && places.length > 0;
        // Of names that match equally well, those listed for the word come first, in the order of the list
        const listed = isOther ? 3 - Math.min(...places) / 10 : 0;
        if (entry.nameWords.includes(word) || (word.length > 2 && entry.nameWords.includes(word + 's'))) {
            return 100 + listed;
        }
        if (entry.nameWords.some(starts)) {
            return 90 + listed;
        }
        if (isOther) {
            return 80 + listed;
        }
        if (word.length > 2 && entry.nameWords.some((other) => other.includes(word))) {
            return 70;
        }
        if (entry.sectionWords.some(starts)) {
            return 40;
        }
        return word.length > 1 && entry.helpWords.some(starts) ? 10 : 0;
    };

    const rate = function (entry, words) {
        const rates = words.map((word) =>
            // "prints" finds "print" too
            Math.max(
                rateWord(entry, word),
                word.length > 3 && word.endsWith('s') ? rateWord(entry, word.slice(0, -1)) : 0
            )
        );
        if (rates.includes(0)) {
            return 0;
        }
        const isWholeName = entry.nameWords.join(' ') === words.join(' ');
        const average = rates.reduce((sum, value) => sum + value, 0) / rates.length;
        return average + (isWholeName ? 20 : 0) + (entry.link ? 5 : 0) - (entry.needs ? 8 : 0);
    };

    const findPart = function (help, words) {
        const at = Math.max(0, help.toLowerCase().search(new RegExp(words[0].slice(0, 4), 'i')));
        const start = at < 30 ? 0 : help.lastIndexOf(' ', at - 20) + 1;
        const part = help.slice(start, start + 90);
        return (start ? '… ' : '') + part + (start + 90 < help.length ? ' …' : '');
    };

    const explainView = function (needs) {
        if (needs.includes('experimental')) {
            return text.experimental;
        }
        const option = document.querySelector(`select[name="adminpanel[view]"] option[value="${needs}"]`);
        return text.view.replace('%s', readText(option) || needs);
    };

    const setActive = function (index) {
        list.children[active]?.setAttribute('aria-selected', 'false');
        active = index;
        const option = list.children[active];
        if (option) {
            option.setAttribute('aria-selected', 'true');
            option.scrollIntoView({ block: 'nearest' });
            field.setAttribute('aria-activedescendant', option.id);
        } else {
            field.removeAttribute('aria-activedescendant');
        }
    };

    const show = function () {
        const words = splitWords(field.value);
        const isSearching = words.length > 0;
        entries ??= readEntries();
        results = isSearching
            ? entries
                  .map((entry) => ({ entry, value: rate(entry, words) }))
                  .filter(({ value }) => value > 0)
                  .sort((a, b) => b.value - a.value)
                  .map(({ entry, value }) => ({ ...entry, isInHelp: value <= 40 }))
            : [];

        active = -1;
        field.removeAttribute('aria-activedescendant');
        list.replaceChildren(
            ...results.map(function (entry, index) {
                const option = document.createElement('li');
                option.id = 'admin-search-result-' + index;
                option.className = 'adminSearch-result';
                option.setAttribute('role', 'option');
                option.setAttribute('aria-selected', 'false');
                const addLine = function (tag, content) {
                    const line = document.createElement(tag);
                    line.textContent = content;
                    option.append(line);
                };
                addLine('strong', entry.name);
                addLine('span', entry.section);
                if (entry.isInHelp && entry.help) {
                    addLine('span', findPart(entry.help, words));
                }
                if (entry.needs) {
                    addLine('em', explainView(entry.needs));
                }
                return option;
            })
        );
        list.scrollTop = 0;
        list.hidden = results.length === 0;
        menu.hidden = isSearching;
        empty.hidden = !isSearching || results.length > 0;
        clearButton.hidden = field.value === '';
        field.setAttribute('aria-expanded', String(results.length > 0));

        // Read out after the typing
        clearTimeout(announcement);
        status.textContent = '';
        if (isSearching) {
            const count = results.length;
            announcement = setTimeout(function () {
                status.textContent =
                    count === 0 ? readText(empty) : count === 1 ? text.one : text.many.replace('%s', count);
            }, 500);
        }
    };

    const clear = function () {
        field.value = '';
        show();
    };

    const markCard = function (card) {
        clearTimeout(marking);
        document.querySelector('.adminSettingCard.isFound')?.classList.remove('isFound');
        card.classList.add('isFound');
        marking = setTimeout(() => card.classList.remove('isFound'), 3000);
        card.tabIndex = -1;
        card.focus({ preventScroll: true });
    };

    const open = function (entry) {
        if (entry.link) {
            window.location.assign(entry.link);
            return;
        }
        // A hidden setting leads to the setting that shows it
        const findVisible = (id) => document.querySelector(`.adminSettingCard:not(.hidden)[id="general:${id}"]`);
        const target = !entry.needs
            ? entry.target
            : (entry.needs.includes('experimental') && findVisible('adminpanel_experimental_settings')) ||
              findVisible('adminpanel_view');
        if (!target) {
            return;
        }
        clear();
        if (document.querySelector('.adminNavi.isActive')) {
            window.toggleAdminNavi();
        }
        window.openAdminSetting(target);
        if (target.matches('.adminSettingCard')) {
            markCard(target);
        } else {
            field.blur();
        }
    };

    const start = function () {
        // In a narrow window the field is in the closed menu
        if (!field.checkVisibility()) {
            window.toggleAdminNavi();
        }
        field.focus();
        field.select();
    };

    field.addEventListener('input', show);
    field.addEventListener('keydown', function (event) {
        if (event.isComposing) {
            return;
        }
        const last = results.length - 1;
        if (event.key === 'ArrowDown' && last >= 0) {
            setActive(active >= last ? 0 : active + 1);
        } else if (event.key === 'ArrowUp' && last >= 0) {
            setActive(active <= 0 ? last : active - 1);
        } else if (event.key === 'Enter' && last >= 0) {
            open(results[Math.max(0, active)]);
        } else if (event.key === 'Escape' && field.value) {
            clear();
        } else if (event.key === 'Escape') {
            field.blur();
            return;
        } else {
            return;
        }
        event.preventDefault();
    });
    clearButton.addEventListener('click', function () {
        clear();
        field.focus();
    });
    // The field keeps the focus while a result is tapped
    list.addEventListener('mousedown', (event) => event.preventDefault());
    list.addEventListener('click', function (event) {
        const index = Array.from(list.children).indexOf(event.target.closest('li'));
        if (index >= 0) {
            open(results[index]);
        }
    });
    document.getElementById('admin-search-open')?.addEventListener('click', start);
    document.addEventListener('keydown', function (event) {
        const isShortcut =
            (event.ctrlKey || event.metaKey) && !event.altKey && !event.shiftKey && event.key.toLowerCase() === 'k';
        const isTyping = event.target.closest?.('input, select, textarea, [contenteditable]');
        const isSlash = event.key === '/' && !event.ctrlKey && !event.metaKey && !event.altKey && !isTyping;
        if (isShortcut || isSlash) {
            event.preventDefault();
            start();
        }
    });
    // The browser can keep the text when the page is opened again with its back button
    window.addEventListener('pageshow', () => field.value && show());
})();
