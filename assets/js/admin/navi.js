/* eslint n/no-unsupported-features/node-builtins: "off" */

$(function () {
    document.querySelectorAll('.adminMenu-toggle').forEach(function (button) {
        const list = document.getElementById(button.getAttribute('aria-controls'));
        const storageKey = 'admin.menu.' + list.id;
        const show = function (isOpen) {
            button.setAttribute('aria-expanded', String(isOpen));
            list.hidden = !isOpen;
        };
        try {
            show(window.localStorage.getItem(storageKey) !== 'closed');
        } catch {
            // Without storage, the menu starts open.
        }
        button.addEventListener('click', function () {
            const isOpen = list.hidden;
            show(isOpen);
            if (isOpen) {
                list.querySelector('.isActive')?.scrollIntoView({ block: 'nearest' });
            }
            try {
                window.localStorage.setItem(storageKey, isOpen ? 'open' : 'closed');
            } catch {
                // It counts until the page is closed.
            }
        });
    });
});

$(function () {
    const content = document.querySelector('.adminContent');
    if (!content || !document.querySelector('.navItem')) {
        return;
    }

    // The section chosen in the menu stays marked until the page is scrolled, even if a short one cannot reach the top.
    let chosenPosition = null;

    const mark = function (id) {
        // Not added to the history, so the back button of the browser leaves the page.
        window.history.replaceState(null, '', '#' + id);
        setNaviItem(id);
    };

    const choose = function (id) {
        document.getElementById(id).scrollIntoView();
        chosenPosition = content.scrollTop;
        mark(id);
    };

    // For the search: a section, or one setting in the middle of the window
    window.openAdminSetting = function (target) {
        const section = target.closest('.adminSection');
        if (target === section) {
            choose(section.id);
            return;
        }
        target.scrollIntoView({ block: 'center' });
        chosenPosition = content.scrollTop;
        mark(section.id);
    };

    $('.navItem').on('click', function (event) {
        event.preventDefault();
        choose(this.id.replace('nav-', ''));
    });

    content.addEventListener('scroll', function () {
        if (content.scrollTop === chosenPosition) {
            return;
        }
        chosenPosition = null;
        const id = findSectionOnScreen(content)?.id;
        if (id && window.location.hash !== '#' + id) {
            mark(id);
        }
    });

    // "#print" opens a section, and "#print:print_format" one setting of it
    const setting = document.getElementById(window.location.hash.slice(1));
    if (setting?.matches('.adminSettingCard:not(.hidden)') && setting.closest('.adminSection.visible')) {
        window.openAdminSetting(setting);
        return;
    }
    const id = window.location.hash.slice(1).split(':')[0];
    if (document.getElementById(id)?.matches('.adminSection.visible') && document.getElementById('nav-' + id)) {
        choose(id);
    } else {
        setNaviItem(document.querySelector('.navItem').id.replace('nav-', ''));
    }
});

/**
 * The section in the middle of the window. Near the start and the end the line moves to the edge,
 * so short sections get their turn there too.
 */
function findSectionOnScreen(content) {
    const { top, height } = content.getBoundingClientRect();
    const above = content.scrollTop;
    const below = content.scrollHeight - content.clientHeight - above;
    const half = height / 2;
    const line = top + (above < half ? above : height - Math.min(half, below));
    const sections = Array.from(document.querySelectorAll('.adminSection.visible'));

    return sections.find((section) => section.getBoundingClientRect().bottom > line) ?? sections.at(-1);
}

function setNaviItem(item) {
    $('.navItem').removeClass('isActive');
    const active = document.getElementById('nav-' + item);
    if (!active) {
        return;
    }
    active.classList.add('isActive');
    $('#activeTabLabel').text(active.querySelector('.naviLabel').textContent);
    active.scrollIntoView({ block: 'nearest' });
}

function toggleAdminNavi() {
    if ($('.adminNavi').hasClass('isActive')) {
        $('.adminNavi').removeClass('isActive');
    } else {
        $('.adminNavi').addClass('isActive');
    }
}

window.toggleAdminNavi = toggleAdminNavi;
