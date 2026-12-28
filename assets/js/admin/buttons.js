/* eslint n/no-unsupported-features/node-builtins: "off" */
/* globals photoboothTools shellCommand csrf openToast adminChanges */
$(function () {
    // Highlight save button on form changes
    const $saveButton = $('#save-admin-btn');
    const $pageLoader = $('.pageLoader');
    const $message = $('#admin-message');
    const noticesKey = 'photoboothAdminNotices';
    let isEdited = false;
    let isLeaving = false;

    // On the form itself, so a click on a button that removes itself counts, too
    $('form').on('change input click', function (event) {
        isEdited ||= event.type !== 'click' && event.originalEvent?.isTrusted === true;
        $saveButton.toggleClass('isDirty', adminChanges.show());
    });

    // The page fills in the collage layouts by itself after it was opened.
    document.addEventListener('adminFormReady', function () {
        if (!isEdited) {
            adminChanges.save();
        }
    });

    // Home, links in the menu, the back button, and closing the tab
    window.addEventListener('beforeunload', function (event) {
        if ($saveButton.length && !isLeaving && adminChanges.hasAny()) {
            event.preventDefault();
            event.returnValue = true;
        }
    });

    const reload = function () {
        isLeaving = true;
        window.location.reload();
    };

    const showMessage = function (text, isWarning = false) {
        $message.toggleClass('adminMessage--warning', isWarning).prop('hidden', false).find('p').text(text);
        $message.trigger('focus');
    };
    const hideMessage = function () {
        $message.prop('hidden', true);
        $('.adminSettingCard.isRefused').removeClass('isRefused');
    };
    $message.find('button').on('click', hideMessage);

    const showSetting = function (name) {
        const card = Array.from(document.querySelectorAll('.adminSettingCard [name]'))
            .find((field) => field.name === name)
            ?.closest('.adminSettingCard');
        if (card?.offsetParent) {
            card.classList.add('isRefused');
            card.scrollIntoView({ block: 'center' });
        }
    };

    const showLoader = (text) => $pageLoader.addClass('isActive').find('label').text(text);
    const hideLoader = () => $pageLoader.removeClass('isActive');

    // Written before the page was loaded again after saving
    try {
        const notices = JSON.parse(window.sessionStorage.getItem(noticesKey));
        window.sessionStorage.removeItem(noticesKey);
        if ($message.length && Array.isArray(notices) && notices.length > 0) {
            showMessage(notices.join('\n\n'), true);
        }
    } catch (error) {
        photoboothTools.console.logDev('Error:', error);
    }

    $('#discard-admin-btn').on('click', function () {
        if ($saveButton.prop('disabled') || $pageLoader.is('.isActive, [data-loading-config]')) {
            return;
        }
        showLoader(this.form.dataset.loading);
        reload();
    });

    $('#reset-btn').on('click', async function (e) {
        e.preventDefault();
        if (!confirm(photoboothTools.getTranslation('really_delete'))) {
            return;
        }
        showLoader(photoboothTools.getTranslation('saving'));

        const data = new FormData(document.querySelector('form'));
        data.append('type', 'reset');
        if (typeof csrf !== 'undefined') {
            data.append(csrf.key, csrf.token);
        }
        try {
            const response = await fetch('../api/admin.php', { method: 'POST', body: data });
            const result = await response.json();
            if (response.ok && result.status === 'success') {
                reload();
                return;
            }
            photoboothTools.console.logDev(result.message);
        } catch (error) {
            photoboothTools.console.logDev('Error:', error);
        }
        hideLoader();
        openToast(photoboothTools.getTranslation('reset_failed'), 'isError', 8000);
    });

    $saveButton.on('click', async function (e) {
        e.preventDefault();

        if ($pageLoader.is('.isActive, [data-loading-config]')) {
            return;
        }

        const form = this.form;
        hideMessage();
        showLoader(form.dataset.saving);
        this.disabled = true;

        const request = new AbortController();
        const timeout = window.setTimeout(() => request.abort(), 30000);
        let result;
        try {
            const data = new FormData(form);
            data.append('type', 'config');
            if (typeof csrf !== 'undefined') {
                data.append(csrf.key, csrf.token);
            }

            const response = await fetch(environment.publicFolders.api + '/admin.php', {
                method: 'POST',
                body: data,
                signal: request.signal
            });
            result = await response.json();
            if (response.ok && result?.status === 'success') {
                if (result.turnedOff?.length > 0) {
                    window.sessionStorage.setItem(noticesKey, JSON.stringify(result.turnedOff));
                }
                reload();
                return;
            }
        } catch (error) {
            photoboothTools.console.logDev('Error:', error);
        } finally {
            window.clearTimeout(timeout);
        }

        hideLoader();
        this.disabled = false;
        showMessage(result?.message || form.dataset.saveError);
        if (result?.setting) {
            showSetting(result.setting);
        }
    });

    $('#screensaver-preview-btn').on('click', function (e) {
        e.preventDefault();
        window.open('../?screensaverPreview=1', '_blank');
        return false;
    });

    $('#strip-designs').on('click', function (ev) {
        ev.preventDefault();
        window.open('../admin/strips');

        return false;
    });

    $('#booth-screens').on('click', function (ev) {
        ev.preventDefault();
        window.open('../admin/screens');

        return false;
    });

    $('#daily-summary').on('click', function (ev) {
        ev.preventDefault();
        window.open('../admin/summary');

        return false;
    });

    $('#print-alignment').on('click', function (ev) {
        ev.preventDefault();
        window.open('../admin/print');

        return false;
    });

    $('#qr-download').on('click', function (ev) {
        ev.preventDefault();
        window.open('../admin/download');

        return false;
    });

    $('#layout-generator').on('click', function (ev) {
        ev.preventDefault();
        window.open('../admin/generator');

        return false;
    });

    $('#test-connection').on('click', function (e) {
        e.preventDefault();
        showLoader(photoboothTools.getTranslation('checking'));

        $.ajax({
            url: '../api/testFtpConnection.php',
            dataType: 'json',
            data: (function () {
                const formData = $('form').serializeArray();
                if (typeof csrf !== 'undefined') {
                    formData.push({ name: csrf.key, value: csrf.token });
                }
                return formData;
            })(),
            type: 'post',
            success: (resp) => {
                photoboothTools.console.log('resp', resp);

                resp.missing.forEach((el) => {
                    photoboothTools.console.log(el);
                    $('#ftp\\:' + el).addClass('required');
                });
                alert(photoboothTools.getTranslation(resp.message));
            },

            error: (jqXHR) => {
                photoboothTools.console.log('Error checking FTP connection: ', jqXHR.responseText);
            },

            complete: (jqXHR) => {
                hideLoader();
                if (jqXHR.responseJSON?.response === 'success') {
                    openToast(photoboothTools.getTranslation('success'));
                } else {
                    openToast(photoboothTools.getTranslation('saveerror'), 'isError', 6000);
                }
            }
        });
    });

    $('#diskusage-btn').on('click', function (e) {
        e.preventDefault();
        location.assign('../admin/diskusage');

        return false;
    });

    const showFailure = function (key) {
        openToast(photoboothTools.getTranslation(key), 'isError', 8000);
    };

    $('#databaserebuild-btn').on('click', function (e) {
        e.preventDefault();
        showLoader(photoboothTools.getTranslation('busy'));

        $.ajax({ url: '../api/rebuildImageDB.php', data: { [csrf.key]: csrf.token }, dataType: 'json' })
            .done((result) => {
                if (result === 'success') {
                    openToast(photoboothTools.getTranslation('success'));
                } else {
                    showFailure('rebuild_failed');
                }
            })
            .fail(() => showFailure('rebuild_failed'))
            .always(hideLoader);
    });

    const showVersion = function (data) {
        const $current = $('#current_version_text');
        const $available = $('#available_version_text, #available_version').empty();
        if (!data?.checked) {
            const text = photoboothTools.getTranslation('update_check_failed');
            $current.text(text);
            openToast(text, 'isWarning', 6000);
            return;
        }

        let text = photoboothTools.getTranslation('update_available');
        if (!data.updateAvailable) {
            text = photoboothTools.getTranslation('using_latest_version');
            $current.text(text);
        } else if (/^\d+\.\d+\.\d+$/u.test(data.availableVersion)) {
            $current.text(photoboothTools.getTranslation('current_version'));
            $('#current_version').text(data.currentVersion);
            $available.first().text(photoboothTools.getTranslation('available_version'));
            $available.last().text(data.availableVersion);
            if (data.canUpdate) {
                $available.last().append($('<div>').text(photoboothTools.getTranslation('update_available_howto')));
            }
        } else {
            text = photoboothTools.getTranslation('test_update_available');
            $current.text(text);
        }
        openToast(text, 'isSuccess', 4000);
    };

    $('#checkversion-btn').on('click', function (ev) {
        ev.preventDefault();
        showLoader(photoboothTools.getTranslation('checking'));

        $.ajax({ url: '../api/checkVersion.php', data: { [csrf.key]: csrf.token }, dataType: 'json' })
            .done(showVersion)
            .fail((jqXHR) => {
                photoboothTools.console.log('Error checking Version: ', jqXHR.responseText);
                showVersion(null);
            })
            .always(hideLoader);
    });

    $('#reset-print-lock-btn').on('click', function (e) {
        e.preventDefault();
        showLoader(photoboothTools.getTranslation('busy'));

        $.ajax({
            method: 'POST',
            url: '../api/admin.php',
            dataType: 'json',
            data: { type: 'unlockPrint', [csrf.key]: csrf.token }
        })
            .done((data) => {
                if (data.success === true) {
                    openToast(photoboothTools.getTranslation('print:unlocked'), 'isSuccess', 4000);
                } else {
                    showFailure('print:unlock_failed');
                }
            })
            .fail(() => showFailure('print:unlock_failed'))
            .always(hideLoader);
    });

    $('#reset-print-count-btn').on('click', async function (e) {
        e.preventDefault();
        if (!confirm(photoboothTools.getTranslation('print:reset_count_confirm'))) {
            return;
        }
        showLoader(photoboothTools.getTranslation('busy'));
        let success = false;
        try {
            const data = await $.ajax({
                method: 'POST',
                url: '../api/admin.php',
                dataType: 'json',
                data: { type: 'resetPrintCount', [csrf.key]: csrf.token }
            });
            success = data.success === true;
        } catch {
            // Shown below
        }
        hideLoader();
        if (success) {
            $(document.getElementById('print:print_count')).find('.adminInfoValue').text('0');
            openToast(photoboothTools.getTranslation('success'));
        } else {
            showFailure('print:reset_count_failed');
        }
    });

    $('#soundtest-btn').on('click', function (ev) {
        ev.preventDefault();

        let audioElement = document.getElementById('testaudio');
        if (audioElement === null) {
            audioElement = document.createElement('audio');
            audioElement.id = 'testaudio';
            document.body.append(audioElement);
        }

        let soundfile;
        if ($('[name="sound[voice]"]').val() === 'custom') {
            soundfile =
                '/private/sounds/' +
                $('[name="sound[voice]"]').val() +
                '/counter-' +
                Math.floor(Math.random() * 10 + 1) +
                '.mp3';
        } else {
            soundfile =
                '/resources/sounds/' +
                $('[name="sound[voice]"]').val() +
                '/' +
                $('[name="ui[language]"]').val() +
                '/counter-' +
                Math.floor(Math.random() * 10 + 1) +
                '.mp3';
        }
        audioElement.src = soundfile;
        audioElement.play().catch((error) => {
            photoboothTools.console.log('Error with audio.play: ' + error);
        });
        return false;
    });

    $('#debugpanel-btn').on('click', function (ev) {
        ev.preventDefault();
        window.open('../admin/debug');

        return false;
    });

    $('#translate-btn').on('click', function (ev) {
        ev.preventDefault();
        window.open('https://crowdin.com/project/photobooth');

        return false;
    });

    $('#filesupload-btn').on('click', function (ev) {
        ev.preventDefault();
        window.open('../admin/upload');

        return false;
    });

    $('#reboot-btn').on('click', function (ev) {
        ev.preventDefault();
        if (confirm(photoboothTools.getTranslation('reboot_confirm'))) {
            shellCommand('reboot');
        }

        return false;
    });

    $('#shutdown-btn').on('click', function (ev) {
        ev.preventDefault();
        if (confirm(photoboothTools.getTranslation('shutdown_confirm'))) {
            shellCommand('shutdown');
        }

        return false;
    });
});
