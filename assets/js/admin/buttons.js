/* eslint n/no-unsupported-features/node-builtins: "off" */
/* globals photoboothTools shellCommand csrf */
$(function () {
    // Highlight save button on form changes
    const $saveButton = $('#save-admin-btn');
    const $pageLoader = $('.pageLoader');
    const initialSerialized = $('form').serialize();

    $(document).on('change input', 'form :input', function () {
        const currentSerialized = $('form').serialize();

        if (currentSerialized !== initialSerialized) {
            $saveButton.addClass('isDirty');
        } else {
            $saveButton.removeClass('isDirty');
        }
    });

    $('#discard-admin-btn').on('click', function () {
        if ($saveButton.prop('disabled') || $pageLoader.is('.isActive, [data-loading-config]')) {
            return;
        }
        $pageLoader.addClass('isActive').find('label').text(this.form.dataset.loading);
        window.location.reload();
    });

    $('#reset-btn').on('click', function (e) {
        e.preventDefault();
        const msg = photoboothTools.getTranslation('really_delete');
        const really = confirm(msg);
        const elem = $(this);
        elem.addClass('saving');
        if (really) {
            // show loader
            $('.pageLoader').addClass('isActive');
            $('.pageLoader').find('label').html(photoboothTools.getTranslation('saving'));

            const data = new FormData(document.querySelector('form'));
            data.append('type', 'reset');
            if (typeof csrf !== 'undefined') {
                data.append(csrf.key, csrf.token);
            }

            fetch('../api/admin.php', {
                method: 'POST',
                body: data
            })
                .then((response) => response.json())
                .then((data) => {
                    if (data.status === 'success') {
                        window.location.reload();
                    } else {
                        photoboothTools.console.logDev(data.message);
                        window.location.reload();
                    }
                })
                .catch((error) => {
                    photoboothTools.console.logDev('Error:', error);
                });
        } else {
            elem.removeClass('saving');
        }
    });

    $saveButton.on('click', async function (e) {
        e.preventDefault();

        if ($pageLoader.is('.isActive, [data-loading-config]')) {
            return;
        }

        const form = this.form;
        $pageLoader.addClass('isActive').find('label').text(form.dataset.saving);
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
                window.location.reload();
                return;
            }
        } catch (error) {
            photoboothTools.console.logDev('Error:', error);
        } finally {
            window.clearTimeout(timeout);
        }

        $pageLoader.removeClass('isActive');
        this.disabled = false;
        alert(result?.message || form.dataset.saveError);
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

    $('#layout-generator').on('click', function (ev) {
        ev.preventDefault();
        window.open('../admin/generator');

        return false;
    });

    $('#diskusage-btn').on('click', function (e) {
        e.preventDefault();
        location.assign('../admin/diskusage');

        return false;
    });

    $('#databaserebuild-btn').on('click', function (e) {
        e.preventDefault();
        const elem = $(this);

        // show loader
        $('.pageLoader').addClass('isActive');
        $('.pageLoader').find('label').html(photoboothTools.getTranslation('busy'));

        $.ajax({
            url: '../api/rebuildImageDB.php',
            data: { [csrf.key]: csrf.token },
            // eslint-disable-next-line no-unused-vars
            success: function (resp) {
                $('.pageLoader').removeClass('isActive');
                $('.adminToast').addClass('isActive isSuccess');
                const msg = elem.find('.success span').html();
                $('.adminToast').find('.headline').html(msg);

                setTimeout(function () {
                    $('.adminToast').removeClass('isActive');
                }, 3000);
            }
        });
    });

    $('#checkversion-btn').on('click', function (ev) {
        ev.preventDefault();
        const elem = $(this);

        // show loader
        $('.pageLoader').addClass('isActive');
        $('.pageLoader').find('label').html(photoboothTools.getTranslation('checking'));

        $.ajax({
            url: '../api/checkVersion.php',
            method: 'GET',
            data: { [csrf.key]: csrf.token },
            success: (data) => {
                $('#checkVersion').empty();
                photoboothTools.console.log('data', data);
                if (!data.checked) {
                    $('#current_version_text').text(photoboothTools.getTranslation('update_check_failed'));
                } else if (!data.updateAvailable) {
                    $('#current_version_text').text(photoboothTools.getTranslation('using_latest_version'));
                } else if (/^\d+\.\d+\.\d+$/u.test(data.availableVersion)) {
                    $('#current_version_text').text(photoboothTools.getTranslation('current_version'));
                    $('#current_version').text(data.currentVersion);
                    $('#available_version_text').text(photoboothTools.getTranslation('available_version'));
                    $('#available_version').text(data.availableVersion);
                    if (data.canUpdate) {
                        $('#available_version').append(
                            $('<div>').text(photoboothTools.getTranslation('update_available_howto'))
                        );
                    }
                } else {
                    $('#current_version_text').text(photoboothTools.getTranslation('test_update_available'));
                }

                $('.pageLoader').removeClass('isActive');
                $('.adminToast').addClass('isActive isSuccess');
                const msg = elem.find('.success span').html();
                $('.adminToast').find('.headline').html(msg);

                setTimeout(function () {
                    $('.adminToast').removeClass('isActive');
                }, 2000);
            },

            error: (jqXHR) => {
                photoboothTools.console.log('Error checking Version: ', jqXHR.responseText);

                $('.pageLoader').removeClass('isActive');
                $('.adminToast').addClass('isActive isError');
                const msg = elem.find('.error span').html();
                $('.adminToast').find('.headline').html(msg);

                setTimeout(function () {
                    $('.adminToast').removeClass('isActive');
                }, 2000);
            }
        });
    });

    $('#reset-print-lock-btn').on('click', function (e) {
        e.preventDefault();
        const elem = $(this);

        // show loader
        $('.pageLoader').addClass('isActive');
        $('.pageLoader').find('label').html(photoboothTools.getTranslation('busy'));

        $.ajax({
            method: 'POST',
            url: '../api/admin.php',
            data: {
                type: 'unlockPrint',
                [csrf.key]: csrf.token
            },
            success: (data) => {
                $('.pageLoader').removeClass('isActive');
                if (data.success) {
                    $('.adminToast').addClass('isActive isSuccess');
                    const msg = elem.find('.success span').html();
                    $('.adminToast').find('.headline').html(msg);
                } else {
                    $('.adminToast').addClass('isActive isError');
                    const msg = elem.find('.error span').html();
                    $('.adminToast').find('.headline').html(msg);
                }
                setTimeout(function () {
                    $('.adminToast').removeClass('isActive');
                }, 2000);
            },
            error: () => {
                $('.pageLoader').removeClass('isActive');
                $('.adminToast').addClass('isActive isError').find('.headline').html(elem.find('.error span').html());
                setTimeout(() => $('.adminToast').removeClass('isActive'), 2000);
            }
        });
    });

    $('#reset-print-count-btn').on('click', async function (e) {
        e.preventDefault();
        if (!confirm(photoboothTools.getTranslation('print:reset_count_confirm'))) {
            return;
        }
        const elem = $(this);
        $('.pageLoader').addClass('isActive').find('label').html(photoboothTools.getTranslation('busy'));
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
        $('.pageLoader').removeClass('isActive');
        const toast = $('.adminToast').addClass('isActive ' + (success ? 'isSuccess' : 'isError'));
        if (success) {
            $(document.getElementById('print:print_count')).find('.adminInfoValue').text('0');
            toast.find('.headline').html(elem.find('.success span').html());
        } else {
            toast.find('.headline').text(photoboothTools.getTranslation('print:reset_count_failed'));
        }
        setTimeout(() => toast.removeClass('isActive'), success ? 2000 : 6000);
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
        shellCommand('reboot');

        return false;
    });

    $('#shutdown-btn').on('click', function (ev) {
        ev.preventDefault();
        shellCommand('shutdown');

        return false;
    });
});
