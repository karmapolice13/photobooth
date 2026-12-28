/* globals photoboothTools openToast */
$(function () {
    initDirtyTracking();
    initStartpageTextPositionConstraint();

    // adminRangeInput
    $(document).on('input', '.adminRangeInput', function () {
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

// The browser opens, closes, and stacks the help texts (popover). This keeps them inside the window.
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
    labelEl.className = 'text-xs font-medium';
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

function initDirtyTracking() {
    const $fields = $('.adminSection').find('input, select, textarea').not('[type="hidden"]');

    $fields.each(function () {
        const $el = $(this);
        $el.data('initial', readFieldValue($el));
    });

    $(document).on('change input', '.adminSection input, .adminSection select, .adminSection textarea', function () {
        updateDirtyState($(this));
    });

    $(document).on('click', '.adminSettingCard-revert', function (e) {
        e.preventDefault();
        const $card = $(this).closest('.adminSettingCard');
        revertCard($card);
    });
}

function readFieldValue($el) {
    const el = $el[0];
    if (el.tagName === 'SELECT' && el.multiple) {
        return ($el.val() || []).slice().sort().join('|');
    }
    if (el.type === 'checkbox') {
        return $el.is(':checked') ? '1' : '0';
    }
    return $el.val();
}

function updateDirtyState($el) {
    const initial = $el.data('initial');
    const current = readFieldValue($el);
    const isDirty = initial !== current;
    const $card = $el.closest('.adminSettingCard');

    if ($card.length === 0) {
        return;
    }

    if (isDirty) {
        $card.addClass('isChanged');
        $el.data('dirty', true);
        ensureRevertButton($card);
    } else {
        $el.data('dirty', false);
        if (
            !$card.find('input,select,textarea').filter(function () {
                return $(this).data('dirty');
            }).length
        ) {
            $card.removeClass('isChanged');
            removeRevertButton($card);
        }
    }
}

function ensureRevertButton($card) {
    if ($card.find('.adminSettingCard-revert').length) {
        return;
    }
    const btn = $(
        '<button type="button" class="adminSettingCard-revert" title="Revert" aria-label="Revert">' +
            '<span><i class="fa fa-undo" aria-hidden="true"></i></span>' +
            '</button>'
    );
    $card.append(btn);
}

function removeRevertButton($card) {
    $card.find('.adminSettingCard-revert').remove();
}

function revertCard($card) {
    // The hidden input of a switch has no first value to go back to.
    $card
        .find('input,select,textarea')
        .not('[type="hidden"]')
        .each(function () {
            const $el = $(this);
            const initial = $el.data('initial');
            restoreFieldValue($el, initial);
            $el.data('dirty', false);
        });
    $card.removeClass('isChanged');
    removeRevertButton($card);
}

function restoreFieldValue($el, value) {
    const el = $el[0];
    if (el.tagName === 'SELECT' && el.multiple) {
        const list = (value || '').split('|').filter((v) => v !== '');
        $el.val(list);
    } else if (el.type === 'checkbox') {
        $el.prop('checked', value === '1');
    } else {
        $el.val(value);
    }
    $el.trigger('change');

    // Keep range labels in sync after revert
    if ($el.hasClass('adminRangeInput')) {
        const labelId = '#' + el.name.replace('[', '\\[').replace(']', '\\]') + '-value span';
        const labelEl = document.querySelector(labelId);
        if (labelEl) {
            labelEl.innerHTML = $el.val();
        }
    }
}
