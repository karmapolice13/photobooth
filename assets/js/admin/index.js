/* eslint n/no-unsupported-features/node-builtins: "off" */
/* globals photoboothTools openToast */
$(function () {
    initHelp();
    adminChanges.init();
    initStartpageTextPositionConstraint();

    // adminRangeInput. A loaded theme only sends "change".
    $(document).on('input change', '.adminRangeInput', function () {
        document.querySelector('#' + this.name.replace('[', '\\[').replace(']', '\\]') + '-value span').innerHTML =
            this.value;
    });

    // Localization of toggle button text
    $('.adminCheckbox input[type="checkbox"]').on('change', function () {
        const $wrapper = $(this).closest('.adminCheckbox');
        $wrapper.find('.adminCheckbox-true').toggleClass('hidden', !this.checked);
        $wrapper.find('.adminCheckbox-false').toggleClass('hidden', this.checked);
    });
    initCollageLayoutOptions().finally(() => document.dispatchEvent(new Event('adminFormReady')));
});

/** The help texts of the settings: "More", and the switch for all of them, remembered in this browser */
function initHelp() {
    const button = document.getElementById('admin-help-switch');
    if (!button) {
        return;
    }
    const storageKey = 'photoboothAdminHelp';
    const show = function (isOn) {
        button.setAttribute('aria-checked', String(isOn));
        document.querySelector('.adminSettings').classList.toggle('adminSettings--short', !isOn);
    };

    try {
        show(window.localStorage.getItem(storageKey) !== 'off');
    } catch {
        show(true);
    }
    button.addEventListener('click', function () {
        const isOn = button.getAttribute('aria-checked') !== 'true';
        show(isOn);
        try {
            window.localStorage.setItem(storageKey, isOn ? 'on' : 'off');
        } catch {
            // The browser keeps nothing. The switch still works until the page is closed.
        }
    });

    document.addEventListener('click', function (event) {
        const more = event.target.closest('.adminSettingCard-more');
        if (!more) {
            return;
        }
        const rest = document.getElementById(more.getAttribute('aria-controls'));
        rest.hidden = !rest.hidden;
        more.setAttribute('aria-expanded', String(!rest.hidden));
        [more.textContent, more.dataset.other] = [more.dataset.other, more.textContent];
    });
}

// The browser opens, closes, and stacks the help texts of the layout generator (popover). This keeps them inside the window.
(function () {
    const GAP = 8;
    let openText = null;

    const findButton = (text) => document.querySelector(`[aria-controls="${text.id}"]`);

    const place = function () {
        const button = findButton(openText).getBoundingClientRect();
        const { clientWidth, clientHeight } = document.documentElement;
        if (button.bottom < 0 || button.top > clientHeight) {
            openText.hidePopover();
            return;
        }
        const { offsetWidth, offsetHeight } = openText;
        const below = button.bottom;
        const top = below + offsetHeight + GAP <= clientHeight ? below : button.top - offsetHeight;
        const clamp = (value, size, space) => Math.max(GAP, Math.min(value, space - size - GAP));
        openText.style.left = clamp(button.right - offsetWidth, offsetWidth, clientWidth) + 'px';
        openText.style.top = clamp(top, offsetHeight, clientHeight) + 'px';
    };

    const follow = function (event) {
        if (openText && event.target !== openText) {
            place();
        }
    };

    // These events do not bubble
    document.addEventListener(
        'toggle',
        function (event) {
            const text = event.target;
            if (!text.matches?.('.adminHelp-text')) {
                return;
            }
            const isOpen = text.matches(':popover-open');
            findButton(text).setAttribute('aria-expanded', String(isOpen));
            if (isOpen) {
                openText = text;
                place();
                text.classList.add('isPlaced');
            } else {
                text.classList.remove('isPlaced');
                openText = openText === text ? null : openText;
            }
        },
        true
    );
    document.addEventListener('scroll', follow, true);
    window.addEventListener('resize', follow);
})();

function initStartpageTextPositionConstraint() {
    const $logoEnabled = $('input[type="checkbox"][name="logo[enabled]"]');
    const $logoPosition = $('select[name="logo[position]"]');
    const $textPosition = $('select[name="ui[startpage_text_position]"]');

    if ($logoEnabled.length === 0 || $logoPosition.length === 0 || $textPosition.length === 0) {
        return;
    }

    const sync = function () {
        const isCenteredLogo = $logoEnabled.is(':checked') && $logoPosition.val() === 'center';

        $textPosition.find('option').each(function () {
            const shouldDisable = isCenteredLogo && this.value !== 'bottom';
            $(this).prop('disabled', shouldDisable);
        });

        if (isCenteredLogo && $textPosition.val() !== 'bottom') {
            $textPosition.val('bottom').trigger('change');
        }
    };

    $logoEnabled.on('change', sync);
    $logoPosition.on('change', sync);
    $textPosition.on('change', sync);
    sync();
}

let collageLayoutRequest = 0;

async function initCollageLayoutOptions(orientation, selectedLayout, selectedLayouts) {
    if (typeof environment === 'undefined' || !environment.publicFolders || !environment.publicFolders.api) {
        return;
    }
    const layoutSelect = document.querySelector('select[name="collage[layout]"]');
    const layoutGrid = document.querySelector('[data-setting-name="collage[layouts_enabled]"]');
    if (!layoutSelect && !layoutGrid) {
        return;
    }
    const request = ++collageLayoutRequest;
    orientation ??= document.querySelector('select[name="collage[orientation]"]')?.value || 'landscape';
    const layouts = await fetchCollageLayouts(orientation);
    if (request !== collageLayoutRequest || (!layouts && selectedLayout === undefined)) {
        return;
    }
    if (layoutSelect) {
        updateCollageLayoutSelect(layoutSelect, layouts ?? [], selectedLayout);
    }
    if (layoutGrid) {
        updateCollageLayoutsEnabled(layoutGrid, layouts ?? [], selectedLayouts);
    }
}

function fetchCollageLayouts(orientation) {
    const url = environment.publicFolders.api + '/getCollageLayouts.php?orientation=' + encodeURIComponent(orientation);
    return new Promise(function (resolve) {
        $.ajax({
            url: url,
            method: 'GET',
            cache: false,
            dataType: 'json',
            timeout: 30000
        })
            .done(function (data) {
                resolve(Array.isArray(data) ? data : []);
            })
            .fail(function () {
                resolve(null);
            });
    });
}

function updateCollageLayoutSelect(selectEl, layouts, currentValue = selectEl.value) {
    const ordered = [];
    const seen = {};
    layouts.forEach(function (layout) {
        if (!layout || !layout.id) {
            return;
        }
        const id = String(layout.id);
        if (seen[id]) {
            return;
        }
        seen[id] = true;
        ordered.push({
            id: id,
            label: layout.label ? String(layout.label) : id
        });
    });
    if (currentValue && !seen[currentValue]) {
        ordered.push({
            id: currentValue,
            label: currentValue
        });
    }
    selectEl.innerHTML = '';
    ordered.forEach(function (layout) {
        const option = document.createElement('option');
        option.value = layout.id;
        option.textContent = layout.label;
        if (layout.id === currentValue) {
            option.selected = true;
        }
        selectEl.appendChild(option);
    });
}

function updateCollageLayoutsEnabled(gridEl, layouts, selected = readSelectedLayouts()) {
    const ordered = [];
    const seen = {};
    layouts.forEach(function (layout) {
        if (!layout || !layout.id) {
            return;
        }
        const id = String(layout.id);
        if (seen[id]) {
            return;
        }
        seen[id] = true;
        ordered.push({
            id: id,
            label: layout.label ? String(layout.label) : id,
            preview: layout.preview ? String(layout.preview) : ''
        });
    });
    selected.forEach(function (id) {
        if (!seen[id]) {
            ordered.push({
                id: id,
                label: id,
                preview: ''
            });
        }
    });
    gridEl.innerHTML = '';
    ordered.forEach(function (layout) {
        const isSelected = selected.indexOf(layout.id) !== -1;
        gridEl.appendChild(buildLayoutToggleOption(layout.id, layout.label, isSelected, layout.preview));
    });
    bindToggleButtons(gridEl);
    setupAllowSelectionGuard(gridEl);
}

function readSelectedLayouts() {
    const selected = [];
    document.querySelectorAll('input[name="collage[layouts_enabled][]"]:checked').forEach(function (checkbox) {
        selected.push(checkbox.value);
    });
    return selected;
}

function buildLayoutToggleOption(layoutId, label, isSelected, previewSvg) {
    const wrapper = document.createElement('label');
    wrapper.className = 'relative cursor-pointer';
    const input = document.createElement('input');
    input.type = 'checkbox';
    input.name = 'collage[layouts_enabled][]';
    input.value = layoutId;
    input.className = 'hidden toggle-checkbox';
    if (isSelected) {
        input.checked = true;
    }
    const activeClass = isSelected
        ? 'bg-brand-1 text-white border-brand-1'
        : 'bg-white text-gray-700 border-gray-300 hover:border-brand-1';
    const button = document.createElement('div');
    button.className = 'toggle-button px-3 py-2 border text-sm rounded-md text-center transition-all ' + activeClass;
    button.style.display = 'flex';
    button.style.flexDirection = 'column';
    button.style.alignItems = 'center';
    button.style.gap = '0.5rem';
    if (previewSvg) {
        const preview = document.createElement('div');
        preview.className = 'bg-white border border-gray-200 rounded overflow-hidden';
        preview.style.display = 'flex';
        preview.style.alignItems = 'center';
        preview.style.justifyContent = 'center';
        preview.style.width = '112px';
        preview.style.height = '80px';
        preview.innerHTML = previewSvg;
        const previewSvgNode = preview.querySelector('svg');
        if (previewSvgNode) {
            previewSvgNode.setAttribute('width', '112');
            previewSvgNode.setAttribute('height', '80');
        }
        button.appendChild(preview);
    }
    const labelEl = document.createElement('div');
    labelEl.className = 'text-sm font-medium';
    labelEl.textContent = label;
    button.appendChild(labelEl);
    wrapper.appendChild(input);
    wrapper.appendChild(button);
    return wrapper;
}

function bindToggleButtons(container) {
    container.querySelectorAll('.toggle-checkbox').forEach(function (checkbox) {
        checkbox.addEventListener('change', function () {
            const button = this.nextElementSibling;
            if (!button) {
                return;
            }
            if (this.checked) {
                button.classList.remove('bg-white', 'text-gray-700', 'border-gray-300', 'hover:border-brand-1');
                button.classList.add('bg-brand-1', 'text-white', 'border-brand-1');
            } else {
                button.classList.remove('bg-brand-1', 'text-white', 'border-brand-1');
                button.classList.add('bg-white', 'text-gray-700', 'border-gray-300', 'hover:border-brand-1');
            }
        });
        const button = checkbox.nextElementSibling;
        if (button) {
            button.addEventListener('click', function (event) {
                event.preventDefault();
                checkbox.click();
            });
        }
    });
}

function setupAllowSelectionGuard(container) {
    const allowSelection = document.querySelector('input[type="checkbox"][name="collage[allow_selection]"]');
    if (!allowSelection) {
        return;
    }
    const allowWrapper = allowSelection.closest('.adminCheckbox');
    const warningId = 'collage-allow-selection-warning';
    let warning = document.getElementById(warningId);
    if (!warning && allowWrapper) {
        warning = document.createElement('div');
        warning.id = warningId;
        warning.className = 'text-sm text-(--bad)';
        warning.style.display = 'none';
        if (typeof photoboothTools !== 'undefined' && photoboothTools.getTranslation) {
            warning.textContent = photoboothTools.getTranslation('collage_select_min_two_layouts');
        } else {
            warning.textContent = 'Select at least two layouts to enable selection.';
        }
        allowWrapper.insertAdjacentElement('afterend', warning);
    }
    const syncAllowToggleText = function (isChecked) {
        if (!allowWrapper) {
            return;
        }
        const onLabel = allowWrapper.querySelector('.adminCheckbox-true');
        const offLabel = allowWrapper.querySelector('.adminCheckbox-false');
        if (onLabel && offLabel) {
            if (isChecked) {
                onLabel.classList.remove('hidden');
                offLabel.classList.add('hidden');
            } else {
                onLabel.classList.add('hidden');
                offLabel.classList.remove('hidden');
            }
        }
    };
    const getUniqueSelectedLayoutCount = function () {
        const checked = container.querySelectorAll('input[type="checkbox"][name="collage[layouts_enabled][]"]:checked');
        const values = new Set();
        checked.forEach((checkbox) => values.add(checkbox.value));
        return values.size;
    };
    const guardAllowSelection = function () {
        const count = getUniqueSelectedLayoutCount();
        if (warning) {
            warning.style.display = count < 2 ? 'block' : 'none';
        }
        if (allowSelection.checked && count < 2) {
            allowSelection.checked = false;
        }
        syncAllowToggleText(allowSelection.checked);
    };
    $(allowSelection).off('change.collageLayouts').on('change.collageLayouts', guardAllowSelection);
    container.querySelectorAll('.toggle-checkbox').forEach((checkbox) => {
        checkbox.addEventListener('change', guardAllowSelection);
    });
    guardAllowSelection();
}

// eslint-disable-next-line no-unused-vars
const shellCommand = function ($mode, $filename = '') {
    const command = {
        mode: $mode,
        filename: $filename
    };

    photoboothTools.console.log('Run' + $mode);

    photoboothTools
        .ajaxWithCsrf({
            url: '../api/shellCommand.php',
            method: 'POST',
            data: command
        })
        .done(function (result) {
            photoboothTools.console.log($mode, 'result: ', result);
            if (result?.success === true) {
                openToast(photoboothTools.getTranslation($mode + '_started'), 'isSuccess', 10000);
            } else {
                openToast(photoboothTools.getTranslation('command_failed'), 'isError', 8000);
            }
        })
        .fail(function (xhr, status, errorThrown) {
            if (photoboothTools.isCsrfErrorResponse(xhr)) {
                photoboothTools.handleCsrfMismatch('../api/shellCommand.php');
                return;
            }
            photoboothTools.console.log($mode, 'result: ', errorThrown);
            openToast(photoboothTools.getTranslation('command_failed'), 'isError', 8000);
        });
};

/** The eye next to a password or PIN */
document.addEventListener('click', function (event) {
    const button = event.target.closest('.adminPassword-toggle');
    if (!button) {
        return;
    }
    const field = document.getElementById(button.getAttribute('aria-controls'));
    field.type = field.type === 'password' ? 'text' : 'password';
    const label = button.dataset.otherLabel;
    button.dataset.otherLabel = button.getAttribute('aria-label');
    button.setAttribute('aria-label', label);
    button.title = label;
    button.dataset.icons
        .split(' ')
        .filter(Boolean)
        .forEach((icon) => button.firstElementChild.classList.toggle(icon));
});

// A shown password would be kept as normal text by the browser
document.addEventListener('submit', function (event) {
    event.target.querySelectorAll('.adminPassword input').forEach((field) => (field.type = 'password'));
});

/**
 * The settings that differ from the saved ones. buttons.js asks before the page is left, and the bar at the bottom
 * says how many they are.
 */
const adminChanges = (function () {
    // For each card, and for the fields without one, the names and values that would be sent
    let saved = new Map();
    const pictures = new Map();

    const read = function () {
        const cards = new Map();
        const form = document.querySelector('form');
        for (const field of form?.elements ?? []) {
            const isSent = field.name && !field.disabled && !['button', 'submit', 'file'].includes(field.type);
            if (!isSent || (['checkbox', 'radio'].includes(field.type) && !field.checked)) {
                continue;
            }
            const card = field.closest('.adminSettingCard');
            const values = field.multiple ? Array.from(field.selectedOptions, (option) => option.value) : [field.value];
            cards.set(card, (cards.get(card) ?? []).concat(values.map((value) => [field.name, value])));
        }
        return cards;
    };

    /** The changed cards. A changed field without a card adds null. */
    const find = function () {
        const current = read();
        return Array.from(new Set([...saved.keys(), ...current.keys()])).filter(
            (card) => JSON.stringify(saved.get(card)) !== JSON.stringify(current.get(card))
        );
    };

    const addRevertButton = function (card, label) {
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'adminSettingCard-revert';
        button.title = label;
        const name = card.querySelector('.adminSettingCard-header label')?.textContent.trim();
        button.setAttribute('aria-label', name ? label + ': ' + name : label);
        button.innerHTML = '<span><i class="fa fa-undo" aria-hidden="true"></i></span>';
        card.append(button);
    };

    const show = function () {
        const changed = find();
        const cards = changed.filter(Boolean);
        document.querySelectorAll('.adminSettingCard.isChanged').forEach(function (card) {
            if (!cards.includes(card)) {
                card.classList.remove('isChanged');
                card.querySelector('.adminSettingCard-revert')?.remove();
            }
        });
        cards.forEach(function (card) {
            card.classList.add('isChanged');
            // Going back to another theme needs its button "Load", because it changes many settings.
            if (!card.querySelector('.adminSettingCard-revert, .adminTheme')) {
                addRevertButton(card, document.querySelector('form').dataset.revert ?? 'Revert');
            }
        });

        const status = document.getElementById('admin-changes');
        if (status) {
            const { changedOne, changedMany } = status.closest('form').dataset;
            const text = cards.length > 1 ? changedMany.replace('%s', cards.length) : changedOne;
            const message = changed.length > 0 ? text : '';
            // Read out only when it changes
            if (status.textContent !== message) {
                status.textContent = message;
            }
        }
        return changed.length > 0;
    };

    const revert = function (card) {
        const values = saved.get(card) ?? [];
        const list = card.querySelector('.adminList');
        if (list) {
            list.querySelectorAll('.adminList-item').forEach((item) => item.remove());
            values.forEach(() => window.adminListAdd(list.querySelector('.adminList-add')));
        }

        const left = [...values];
        const fields = Array.from(card.querySelectorAll('[name]')).filter((field) => field.type !== 'hidden');
        fields.forEach(function (field) {
            const isSaved = (value) => values.some(([name, other]) => name === field.name && other === value);
            if (field.type === 'checkbox') {
                field.checked = isSaved(field.value);
            } else if (field.tagName === 'SELECT') {
                Array.from(field.options).forEach((option) => (option.selected = isSaved(option.value)));
            } else {
                const place = left.findIndex(([name]) => name === field.name);
                field.value = place < 0 ? '' : left.splice(place, 1)[0][1];
            }
        });
        const picture = card.querySelector('.adminPicker');
        if (picture && pictures.has(card)) {
            picture.innerHTML = pictures.get(card);
        }
        fields.forEach(function (field) {
            field.dispatchEvent(new Event('input', { bubbles: true }));
            field.dispatchEvent(new Event('change', { bubbles: true }));
        });
        // An emptied list has no field that could tell it
        card.dispatchEvent(new Event('change', { bubbles: true }));
    };

    const save = function () {
        saved = read();
        document.querySelectorAll('.adminSettingCard').forEach(function (card) {
            const picture = card.querySelector('.adminPicker');
            if (picture) {
                pictures.set(card, picture.innerHTML);
            }
        });
        show();
    };

    return {
        /** The values of now are the saved ones */
        save,
        show,
        hasAny: () => find().length > 0,
        init: function () {
            save();
            document.addEventListener('click', function (event) {
                const card = event.target.closest('.adminSettingCard-revert')?.closest('.adminSettingCard');
                if (card) {
                    event.preventDefault();
                    revert(card);
                    // The button is gone now
                    card.tabIndex = -1;
                    card.focus({ preventScroll: true });
                }
            });
        }
    };
})();
