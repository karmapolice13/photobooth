/* eslint n/no-unsupported-features/node-builtins: "off" */
/* globals boothCash initPhotoSwipeFromDOM initRemoteBuzzerFromDOM remoteBuzzerClient rotaryController globalGalleryHandle photoboothTools photoboothPreview csrf */

/* global createScreensaver staffPanel */
const photoBooth = (function () {
    const PhotoStyle = {
            PHOTO: 'photo',
            COLLAGE: 'collage',
            VIDEO: 'video',
            CUSTOM: 'custom'
        },
        CameraDisplayMode = {
            INIT: 1,
            BACKGROUND: 2,
            COUNTDOWN: 3,
            TEST: 4
        },
        PreviewMode = {
            NONE: 'none',
            DEVICE: 'device_cam',
            URL: 'url'
        },
        PreviewStyle = {
            FILL: 'fill',
            CONTAIN: 'contain',
            COVER: 'cover',
            NONE: 'none',
            SCALE_DOWN: 'scale-down'
        },
        CollageFrameMode = {
            OFF: 'off',
            ALWAYS: 'always',
            ONCE: 'once'
        };

    const pendingGalleryImages = new Map();
    const api = {},
        startPage = $('.stage[data-stage="start"]'),
        loader = $('.stage[data-stage="loader"]'),
        loaderButtonBar = loader.find('.buttonbar'),
        loaderMessage = loader.find('.stage-message'),
        loaderImage = loader.find('.stage-image'),
        resultPage = $('.stage[data-stage="result"]'),
        designsPage = $('.stage[data-stage="designs"]'),
        // Not on the page if staff turned it off
        readyPage = $('.stage[data-stage="ready"]'),
        thanksPage = $('.stage[data-stage="thanks"]'),
        screensaverOverlay = $('#screensaver-overlay'),
        screensaverVideo = $('#screensaver-video'),
        screensaverImage = $('#screensaver-image'),
        screensaverTextTop = $('#screensaver-text-top'),
        screensaverTextCenter = $('#screensaver-text-center'),
        screensaverTextBottom = $('#screensaver-text-bottom'),
        previewIpcam = $('#preview--ipcam'),
        previewVideo = $('#preview--video'),
        previewFramePicture = $('#previewframe--picture'),
        previewFrameCollage = $('#previewframe--collage'),
        videoBackground = $('#video-background'),
        videoSensor = $('#video--sensor'),
        buttonDelete = $('[data-command="deletebtn"]'),
        buttonPrint = $('[data-command="printbtn"]'),
        gallery = $('#gallery'),
        filternav = $('#filternav'),
        galimages = $('#galimages'),
        videoAnimation = $('#videoAnimation'),
        resultVideo = $('#resultVideo'),
        resultVideoQR = $('#resultVideoQR'),
        usesBackgroundPreview =
            config.preview.asBackground &&
            config.preview.mode === PreviewMode.DEVICE.valueOf() &&
            ((config.commands.preview && !config.preview.bsm) || !config.commands.preview),
        timeToLive = parseInt(config.picture.time_to_live, 10) * 1000,
        continuousCollageTime = config.collage.continuous_time * 1000,
        retryTimeout = config.picture.retry_timeout * 1000,
        // Seconds after which a returning camera leads to the start page instead of the next countdown.
        cameraPatience = 60,
        // The first number waits this long for a starting camera, then the waiting message is shown.
        cameraStartTime = 2500,
        notificationTimeout = config.ui.notification_timeout * 1000,
        screensaverMode = config.screensaver.mode,
        screensaverEnabled =
            config.screensaver.enabled &&
            config.screensaver.timeout_minutes > 0 &&
            (screensaverMode === 'gallery' ||
                screensaverMode === 'folder' ||
                (screensaverMode === 'video' ? !!config.screensaver.video_source : !!config.screensaver.image_source)),
        screensaverTimeoutMs = (config.screensaver.timeout_minutes || 0) * 60000,
        screensaverSwitchMs = (config.screensaver.switch_seconds || 60) * 1000,
        urlSafe = (src) => (src ? encodeURI(src) : '');

    let timeOut,
        captureId = '',
        // The time of each collage photo is part of its address, so it is only loaded again after a retake.
        collagePhotoVersions = {},
        // Files of the current collage by their place in it
        collagePhotos = [],
        currentCollageFile = '',
        // Numbers of the photos that were taken before a crash
        keptNumbers = [],
        imgFilter = config.filters.defaults,
        isProcessingEffects = false,
        // The finished picture is printed by itself only once, also after a filter or a deletion.
        autoPrint = { done: false, deleted: null },
        command,
        startTime,
        endTime,
        totalTime;

    api.takingPic = false;
    api.nextCollageNumber = 0;
    api.filename = '';
    api.photoStyle = '';
    api.collageLayout = config.collage.layout;
    api.collageLimit = config.collage.limit;
    // Strip designs from the server. The ID goes with every photo, and the server decides what it means.
    api.stripDesigns = config.strip_designs ?? [];
    // Only those with a design of today, in the order of the owner
    api.stripFolders = config.strip_folders ?? [];
    api.stripDesign = '';
    // True from the choice in the menu until the photos of this strip are complete
    api.isStripDesignChosen = false;

    /*
     * Use a design for the next strip. An empty ID leaves the choice to the server: the only
     * design, or collage.layout. Call it before the first photo.
     */
    api.selectStripDesign = function (id = '') {
        const design =
            api.stripDesigns.find((item) => item.id === id) ??
            (api.stripDesigns.length === 1 ? api.stripDesigns[0] : null);
        api.stripDesign = design?.id ?? '';
        api.collageLimit = design?.shotCount ?? config.collage.limit;
        api.isStripDesignChosen = Boolean(design);
    };
    api.selectStripDesign();

    const collagePhotoUrl = (file) =>
        environment.publicFolders.tmp + '/' + file + '?v=' + (collagePhotoVersions[file] ?? 0);

    // The next photo to take. After a crash, one in the middle can be missing.
    const getNextNumber = (number) => {
        do {
            number += 1;
        } while (keptNumbers.includes(number));

        return number;
    };

    const saveCollagePhoto = (result) => {
        currentCollageFile = result.file;
        collagePhotos[result.current] = result.collage_file;
        collagePhotoVersions[result.collage_file] = Date.now();
    };

    api.isTimeOutPending = function () {
        return typeof timeOut !== 'undefined';
    };

    // Back to the start page for the next guest, whose prints are counted from 0.
    api.leave = function () {
        photoboothTools.navigate('./', { endPrintSession: true });
    };

    api.resetTimeOut = function () {
        if (timeToLive === 0) {
            return;
        }
        clearTimeout(timeOut);

        photoboothTools.console.log('Timeout for auto reload cleared.');

        if (!api.takingPic) {
            photoboothTools.console.logDev('Timeout for auto reload set to ' + timeToLive + ' milliseconds.');
            timeOut = setTimeout(function () {
                photoboothTools.reloadPage(false, { endPrintSession: true });
            }, timeToLive);
        }
    };

    /*
     * Restart when guests leave while a collage waits for the next step. The last seconds
     * are shown, and any touch or key starts the time again.
     */
    api.collageIdle = {
        timer: null,
        message: null,
        start: function () {
            this.stop();
            const seconds = parseInt(config.collage.idle_timeout, 10) || 0;
            if (seconds <= 0) {
                return;
            }
            const warningSeconds = Math.min(15, Math.floor(seconds / 2));
            const end = performance.now() + seconds * 1000;
            this.timer = setInterval(() => {
                const remaining = Math.ceil((end - performance.now()) / 1000);
                if (remaining <= 0) {
                    photoboothTools.console.log('Collage abandoned, restarting.');
                    this.stop();
                    photoboothTools.reloadPage(false, { endPrintSession: true });
                } else if (remaining <= warningSeconds) {
                    this.message =
                        this.message ??
                        $('<p class="collageIdleWarning">').appendTo(
                            api.stripMenu.isOpen ? api.stripMenu.message : loaderMessage
                        );
                    this.message.text(photoboothTools.getTranslation('collage_idle_warning') + ' ' + remaining);
                }
            }, 1000);
        },
        stop: function () {
            clearInterval(this.timer);
            this.timer = null;
            this.message?.remove();
            this.message = null;
        }
    };

    // A page that goes on by itself. Each touch or key starts the time again with page.restart().
    const startReviewTimer = (page, element, done) => {
        page.restart = () => {
            clearInterval(page.timer);
            const end = performance.now() + config.collage.review_time * 1000;
            const update = () => {
                const remaining = Math.ceil((end - performance.now()) / 1000);
                if (remaining <= 0) {
                    done();
                } else {
                    element.text(photoboothTools.getTranslation('collage_review_timer') + ' ' + remaining);
                }
            };
            page.timer = setInterval(update, 250);
            update();
        };
        page.restart();
    };

    /*
     * All photos of a collage before it is made. Guests can take single photos again. Without
     * a touch the collage is made with these photos, so nothing is lost.
     */
    api.collageReview = {
        timer: null,
        element: null,
        restart: null,
        retaking: false,
        result: null,
        show: function (result) {
            this.stop();
            this.result = result;
            api.shot.hideCancel();
            api.filmstrip.hide();
            const photos = $('<div class="collage-review__photos">');
            const timer = $('<p class="collage-review__hint">');
            const columns = api.collageLimit > 4 ? Math.ceil(api.collageLimit / 2) : api.collageLimit;
            photos.css('--collage-review-columns', columns);
            this.element = $('<div class="collage-review">').append(
                $('<h2 class="collage-review__title">').text(photoboothTools.getTranslation('collage_review_title')),
                $('<p class="collage-review__hint">').text(photoboothTools.getTranslation('collage_review_hint')),
                photos,
                timer
            );
            for (let number = 0; number < api.collageLimit; number++) {
                const file = result.file.replace(/\.jpg$/, '') + '-' + number + '.jpg';
                $('<button type="button" class="collage-review__photo rotaryfocus">')
                    .attr('aria-label', photoboothTools.getTranslation('retakePhoto') + ' ' + (number + 1))
                    .append(
                        $('<img alt="">').addClass(config.picture.flip).attr('src', collagePhotoUrl(file)),
                        $('<span class="collage-review__label">').append(
                            $('<i>').addClass(config.icons.refresh),
                            document.createTextNode(' ' + (number + 1))
                        )
                    )
                    .on('click', (event) => {
                        event.stopPropagation();
                        this.stop();
                        this.retaking = true;
                        photoboothPreview.initializeMedia();
                        api.nextCollageNumber = number;
                        api.takingPic = false;
                        api.thrill(PhotoStyle.COLLAGE);
                    })
                    .appendTo(photos);
            }

            const done = () => {
                this.stop();
                loaderButtonBar.empty();
                api.looks.show(result);
            };
            $('<button type="button" class="button button--primary collageProcess rotaryfocus" id="btnCollageProcess">')
                .append(
                    $('<span class="button--icon">').append($('<i class="fa fa-check">')),
                    $('<span class="button--label">').text(photoboothTools.getTranslation('collage_review_done'))
                )
                .on('click', (event) => {
                    event.stopPropagation();
                    done();
                })
                .appendTo(loaderButtonBar);
            $('<button type="button" class="button button--secondary collageAbort rotaryfocus">')
                .append(
                    $('<span class="button--icon">').append($('<i>').addClass(config.icons.refresh)),
                    $('<span class="button--label">').text(photoboothTools.getTranslation('start_over'))
                )
                .on('click', () => {
                    this.stop();
                    api.leave();
                })
                .appendTo(loaderButtonBar);

            startReviewTimer(this, timer, done);
            loaderButtonBar.before(this.element);
            // They are ready when the guests go on, if no photo is taken again.
            api.looks.prepare(result);
            // A buzzer or key uses the photos.
            api.nextCollageNumber = api.collageLimit;
            remoteBuzzerClient.collageWaitForProcessing();
            rotaryController.focusSet(loader);
        },
        stop: function () {
            clearInterval(this.timer);
            this.timer = null;
            this.restart = null;
            this.retaking = false;
            this.element?.remove();
            this.element = null;
        }
    };

    /*
     * Guests choose a look for their photos before the picture is made. The server makes the previews with the same
     * filters as the print. Without them, for example after an error, guests still choose by name.
     */
    api.looks = {
        timer: null,
        element: null,
        restart: null,
        request: null,
        requested: null,
        // The menu on the result page has the same looks.
        getChoices: () =>
            filternav
                .find('[data-filter]')
                .get()
                .map((item) => ({ value: item.dataset.filter, label: item.textContent.trim() })),
        isOn: function () {
            return Boolean(config.filters.page) && this.getChoices().length > 1;
        },
        prepare: function (result) {
            if (!this.isOn()) {
                return;
            }
            this.requested = result;
            this.request = photoboothTools
                .ajaxWithCsrf({
                    method: 'POST',
                    url: environment.publicFolders.api + '/looks.php',
                    data: {
                        file: result.file,
                        style: api.photoStyle,
                        collageLayout: api.collageLayout,
                        stripDesign: api.stripDesign
                    },
                    timeout: 20000
                })
                .then((data) => data.looks);
        },
        show: async function (result, animation = Promise.resolve()) {
            const isCollage = api.photoStyle === PhotoStyle.COLLAGE;
            const finish = () => {
                this.stop();
                currentCollageFile = '';
                api.nextCollageNumber = 0;
                loaderButtonBar.empty();
                api.processPic(result, animation);
            };
            if (!this.isOn()) {
                finish();
                return;
            }
            if (this.requested !== result) {
                this.prepare(result);
            }
            const { request } = this;
            this.requested = null;
            api.collageIdle.stop();
            await animation;

            this.stop();
            api.shot.hideCancel();
            api.filmstrip.hide();
            api.clearLoaderImage();
            loaderMessage.empty();
            loaderButtonBar.empty();
            videoSensor.hide();
            previewVideo.hide();
            loader.addClass('stage--active').css('--stage-background', 'var(--background-countdown-color)');

            const photos = $('<div class="collage-review__photos looks__photos" aria-hidden="true">');
            const list = $('<div class="looks__list" role="group">').attr(
                'aria-label',
                photoboothTools.getTranslation('looks_title')
            );
            const timer = $('<p class="collage-review__hint">');
            const count = isCollage ? api.collageLimit : 1;
            const files = Array.from({ length: count }, (_, number) =>
                isCollage ? result.file.replace(/\.jpg$/, '') + '-' + number + '.jpg' : result.file
            );
            files.forEach((file) =>
                $('<img alt="">').addClass(config.picture.flip).attr('src', collagePhotoUrl(file)).appendTo(photos)
            );
            photos.css('--looks-photos', count);

            let looks = null;
            const choose = (value) => {
                imgFilter = value;
                filternav.find('[data-filter]').each((_, item) => {
                    item.classList.toggle('sidenav-list-item--active', item.dataset.filter === value);
                });
                list.children().each((_, item) => {
                    item.setAttribute('aria-pressed', String(item.dataset.look === value));
                });
                if (looks?.[value]) {
                    // They are turned and cropped as on the strip.
                    photos
                        .addClass('looks__photos--ready')
                        .children()
                        .each((number, image) => {
                            image.className = '';
                            image.src = looks[value][number];
                        });
                }
            };
            this.getChoices().forEach(({ value, label }) => {
                $('<button type="button" class="looks__item rotaryfocus">')
                    .attr('data-look', value)
                    .append($('<span class="looks__picture">'), $('<span class="looks__name">').text(label))
                    .on('click', (event) => {
                        event.stopPropagation();
                        choose(value);
                    })
                    .appendTo(list);
            });
            // Two rows of about the same length
            const { length } = list.children();
            list.css('--looks-columns', length > 7 ? Math.ceil(length / 2) : length);
            choose(config.filters.defaults);

            this.element = $('<div class="collage-review looks">').append(
                $('<h2 class="collage-review__title">').text(photoboothTools.getTranslation('looks_title')),
                $('<p class="collage-review__hint">').text(
                    photoboothTools.getTranslation(count > 1 ? 'looks_hint' : 'looks_hint_photo')
                ),
                photos,
                list,
                timer
            );
            $('<button type="button" class="button button--primary collageProcess rotaryfocus" id="btnCollageProcess">')
                .append(
                    $('<span class="button--icon">').append($('<i class="fa fa-check">')),
                    $('<span class="button--label">').text(
                        photoboothTools.getTranslation(isCollage ? 'looks_done' : 'looks_done_photo')
                    )
                )
                .on('click', (event) => {
                    event.stopPropagation();
                    finish();
                })
                .appendTo(loaderButtonBar);
            if (isCollage && config.collage.review) {
                $('<button type="button" class="button button--secondary looks__back rotaryfocus">')
                    .append(
                        $('<span class="button--icon">').append($('<i class="fa fa-arrow-left">')),
                        $('<span class="button--label">').text(photoboothTools.getTranslation('looks_back'))
                    )
                    .on('click', (event) => {
                        event.stopPropagation();
                        this.stop();
                        loaderButtonBar.empty();
                        api.collageReview.show(result);
                    })
                    .appendTo(loaderButtonBar);
            }
            startReviewTimer(this, timer, finish);
            loaderButtonBar.before(this.element);
            // A buzzer or key goes on with the chosen look.
            api.nextCollageNumber = count;
            remoteBuzzerClient.collageWaitForProcessing();
            rotaryController.focusSet(loader);

            const { element } = this;
            try {
                const pictures = await request;
                if (this.element !== element) {
                    return;
                }
                looks = pictures;
                list.children().each((_, item) => {
                    const [picture] = looks[item.dataset.look] ?? [];
                    if (picture) {
                        $('<img alt="">').attr('src', picture).appendTo($(item).children('.looks__picture'));
                    }
                });
                choose(imgFilter);
            } catch (error) {
                photoboothTools.console.log('The looks have no pictures:', error?.responseText ?? error);
                element.addClass('looks--names');
            }
        },
        stop: function () {
            clearInterval(this.timer);
            this.timer = null;
            this.restart = null;
            this.element?.remove();
            this.element = null;
        }
    };

    $(document).on('pointerdown touchstart keydown', () => {
        api.collageReview.restart?.();
        api.looks.restart?.();
    });

    /*
     * The strip that was not finished before a crash or a reload. The server keeps it and says how many photos
     * it has. The question is part of the start page, so staff still reach their lock.
     */
    api.unfinishedStrip = {
        SECONDS: 30,
        element: null,
        timer: null,
        restart: null,
        // While the booth asks its server, nothing can be tapped or run out.
        isWaiting: false,
        isOpen: function () {
            return this.element !== null;
        },
        request: (action, data = {}) =>
            photoboothTools.ajaxWithCsrf({
                method: 'POST',
                url: environment.publicFolders.api + '/unfinishedStrip.php',
                dataType: 'json',
                timeout: 30000,
                data: { action, ...data }
            }),
        ask: async function () {
            const isBooth = typeof onStandaloneGalleryView === 'undefined' && startPage.length && loader.length;
            if (!isBooth || !config.collage.enabled || !(config.collage.resume_minutes > 0)) {
                return;
            }
            let strip;
            try {
                [{ strip }] = await Promise.all([this.request('status'), photoboothTools.ready]);
            } catch {
                photoboothTools.console.log('ERROR: The booth does not know if a strip is unfinished.');

                return;
            }
            // A guest who was faster has begun a new strip.
            if (strip && startPage.hasClass('stage--active') && !api.takingPic && !photoboothTools.isNavigating) {
                this.show(strip);
            }
        },
        show: function ({ file, taken, shots, seconds }) {
            const translate = (key) => photoboothTools.getTranslation(key);
            const shownAt = performance.now();
            const offerEnd = shownAt + seconds * 1000;
            const createButton = (label, icon, severity, onClick) => {
                const button = photoboothTools.button.create(label, icon, severity, 'dialog-');
                button.type = 'button';
                button.addEventListener('click', () => {
                    // It appears where the start button was, so a tap for that button must not count.
                    if (performance.now() - shownAt >= 600 && !photoboothTools.isNavigating) {
                        onClick();
                    }
                });

                return button;
            };
            const timer = $('<p class="unfinished-strip__timer">');
            photoboothTools.hasUnfinishedStrip = true;
            this.element = $('<section class="unfinished-strip" aria-labelledby="unfinishedStripTitle">').append(
                $('<h2 class="unfinished-strip__title" id="unfinishedStripTitle">').text(
                    translate('strip_resume_title')
                ),
                $('<p class="unfinished-strip__count">').text(
                    translate(taken === 1 ? 'strip_resume_count_one' : 'strip_resume_count')
                        .replace('%taken', taken)
                        .replace('%shots', shots)
                ),
                $('<div class="dialog-buttonbar">').append(
                    createButton('strip_resume_continue', 'fa fa-play', 'default', () => this.continue(file)),
                    createButton('strip_resume_discard', config.icons.refresh, 'secondary', () => this.discard(file))
                ),
                timer
            );
            startPage.find('.stage-start__actions').append(this.element);
            api.screensaver.resetTimer();
            rotaryController.focusSet(this.element);

            this.restart = () => {
                clearInterval(this.timer);
                let end = performance.now() + this.SECONDS * 1000;
                const update = () => {
                    const now = performance.now();
                    if (typeof staffPanel !== 'undefined' && staffPanel.isOpen()) {
                        // Guests cannot answer now.
                        end = now + this.SECONDS * 1000;
                    }
                    const remaining = Math.ceil((Math.min(end, offerEnd) - now) / 1000);
                    if (remaining <= 0) {
                        this.discard(file);
                    } else {
                        timer.text(translate('strip_resume_timer') + ' ' + remaining);
                    }
                };
                this.timer = setInterval(update, 250);
                update();
            };
            this.restart();
        },
        setWaiting: function (isWaiting) {
            this.isWaiting = isWaiting;
            this.element.find('button').prop('disabled', isWaiting);
            clearInterval(this.timer);
            if (!isWaiting) {
                this.restart();
            }
        },
        hide: function () {
            clearInterval(this.timer);
            this.element.remove();
            this.element = null;
            this.restart = null;
            this.isWaiting = false;
        },
        continue: async function (file) {
            this.setWaiting(true);
            let strip;
            try {
                ({ strip } = await this.request('continue', { file }));
            } catch {
                photoboothTools.console.log('ERROR: The strip could not be continued.');
                // The photos are still there, so guests can try again.
                this.setWaiting(false);

                return;
            }
            this.hide();
            if (!strip) {
                photoboothTools.hasUnfinishedStrip = false;
                rotaryController.focusSet(startPage);

                return;
            }
            const start = () => this.start(strip);
            if (api.stripMenu.isUpdating) {
                // The new list would take the design of this strip away.
                api.stripMenu.waitingJob = start;
            } else {
                start();
            }
        },
        start: function ({ file, shots, photos, design, layout }) {
            // The design may not be in the menu any more, for example after midnight.
            api.stripDesign = design;
            api.isStripDesignChosen = true;
            api.collageLimit = shots;
            api.collageLayout = layout;
            api.photoStyle = PhotoStyle.COLLAGE;
            collagePhotos = [];
            keptNumbers = photos;
            photos.forEach((number) => {
                const photo = file.replace(/\.jpg$/, '') + '-' + number + '.jpg';
                collagePhotos[number] = photo;
                collagePhotoVersions[photo] = Date.now();
            });
            currentCollageFile = file;
            api.nextCollageNumber = getNextNumber(-1);
            if (api.nextCollageNumber < shots) {
                api.thrill(PhotoStyle.COLLAGE);

                return;
            }
            // As after the last photo
            api.takingPic = true;
            remoteBuzzerClient.inProgress(PhotoStyle.COLLAGE);
            api.screensaver.hide();
            videoBackground.hide();
            photoboothPreview.pausePreview();
            startPage.removeClass('stage--active');
            loader.css('--stage-background', 'var(--background-countdown-color)').addClass('stage--active');
            api.collageReview.show({ file });
        },
        discard: async function (file) {
            this.setWaiting(true);
            try {
                await this.request('discard', { file });
            } catch {
                // The server deletes them before the first photo of the next strip.
                photoboothTools.console.log('ERROR: The photos of the unfinished strip could not be deleted.');
            }
            photoboothTools.hasUnfinishedStrip = false;
            await photoboothTools.endPrintSession();
            this.hide();
            rotaryController.focusSet(startPage);
        }
    };

    $(document).on('pointerdown touchstart keydown', () => {
        if (!api.unfinishedStrip.isWaiting) {
            api.unfinishedStrip.restart?.();
        }
    });

    // The photos of the running collage. A retake replaces only its own place.
    api.filmstrip = {
        element: null,
        // arriving is the number of a photo that was just taken and is still shown large.
        show: function (current, arriving = null) {
            this.hide();
            this.element = $('<ol class="filmstrip" aria-hidden="true">');
            this.setRatio(previewVideo.get(0)?.videoWidth, previewVideo.get(0)?.videoHeight);
            for (let number = 0; number < api.collageLimit; number++) {
                const file = collagePhotos[number];
                const slot = $('<li class="filmstrip__slot">')
                    .text(number + 1)
                    .appendTo(this.element);
                slot.toggleClass('filmstrip__slot--current', number === current);
                if (file) {
                    const photo = $('<span class="filmstrip__photo">').append(
                        $('<img alt="">')
                            .addClass(config.picture.flip)
                            .on('load', ({ target }) => {
                                this.setRatio(target.naturalWidth, target.naturalHeight);
                                if (number === arriving) {
                                    this.glide(photo.get(0), target);
                                }
                            })
                            .attr('src', collagePhotoUrl(file))
                    );
                    slot.addClass('filmstrip__slot--done').prepend(photo);
                }
            }
            loaderButtonBar.after(this.element);
        },
        // The photo starts with the size and place of the large one, see _motion.scss.
        glide: (photo, { naturalWidth, naturalHeight }) => {
            const page = loader.get(0).getBoundingClientRect();
            const place = photo.getBoundingClientRect();
            if (!place.width || !naturalHeight) {
                return;
            }
            const width = Math.min(page.width, (page.height * naturalWidth) / naturalHeight);
            const move = (start, size, placeStart, placeSize) => start + size / 2 - placeStart - placeSize / 2 + 'px';
            photo.style.setProperty('--from-x', move(page.left, page.width, place.left, place.width));
            photo.style.setProperty('--from-y', move(page.top, page.height, place.top, place.height));
            photo.style.setProperty('--from-scale', width / place.width);
            photo.classList.add('filmstrip__photo--arriving');
        },
        // The places have the shape of the camera picture. A very tall picture must not cover the guests.
        setRatio: function (width, height) {
            if (width > 0 && height > 0) {
                this.element?.css('--filmstrip-ratio', String(Math.max(width / height, 2 / 3)));
            }
        },
        hide: function () {
            this.element?.remove();
            this.element = null;
        }
    };

    /*
     * The running shot, and leaving it. Every shot has its own number, so a cancelled one
     * stops at its next step and can never take a photo later.
     */
    api.shot = {
        number: 0,
        timer: null,
        // Starts the interrupted shot again
        resume: null,
        uploading: false,
        // True once this photo may have reached the server
        sent: false,
        // The open question, or null
        question: null,
        leaving: false,
        cancelButton: null,
        showCancel: function () {
            this.hideCancel();
            const label = photoboothTools.getTranslation('cancel');
            this.cancelButton = $('<button type="button" class="capture-cancel rotaryfocus" id="btnCaptureCancel">')
                .attr({ 'aria-label': label, title: label })
                .append($('<i class="fa fa-times" aria-hidden="true">'))
                .on('click', (event) => {
                    event.stopPropagation();
                    this.cancel();
                })
                .appendTo(loader);
        },
        hideCancel: function () {
            this.cancelButton?.remove();
            this.cancelButton = null;
        },
        // Runs the next step after a pause, unless guests are asked whether they want to leave.
        later: function (callback, ms) {
            this.resume = callback;
            clearTimeout(this.timer);
            if (!this.question && !this.leaving) {
                this.timer = setTimeout(callback, ms);
            }
        },
        stop: function () {
            this.number += 1;
            clearTimeout(this.timer);
            api.countdown.cancel?.();
            api.cheese.destroy();
            api.camera.cancel?.();
        },
        cancel: async function () {
            if (this.question || this.leaving) {
                return;
            }
            if (api.collageReview.retaking) {
                this.stop();
                this.returnToReview();

                return;
            }

            if (api.photoStyle === PhotoStyle.COLLAGE && (currentCollageFile || this.uploading)) {
                if (!this.uploading) {
                    this.stop();
                }
                // Nobody may answer.
                const wasIdle = api.collageIdle.timer !== null;
                api.collageIdle.start();
                this.question = photoboothTools.confirm(
                    photoboothTools.getTranslation('capture_cancel_question'),
                    'capture_cancel_confirm',
                    'capture_cancel_continue'
                );
                const isLeaving = await this.question;
                this.question = null;
                if (!wasIdle || isLeaving) {
                    api.collageIdle.stop();
                }
                if (!isLeaving) {
                    if (!this.uploading) {
                        this.resume?.();
                    }

                    return;
                }
            }

            this.leaving = true;
            this.hideCancel();
            if (this.uploading) {
                loaderMessage.text(photoboothTools.getTranslation('wait_message'));
            } else {
                this.stop();
                this.leave();
            }
        },
        // The page is loaded again, so nothing of this session is left.
        leave: function () {
            loaderButtonBar.empty();
            photoboothPreview.pausePreview();
            remoteBuzzerClient.inProgress(false);
            api.leave();
        },
        // Resolves with true if guests left while the photo was saved.
        finishUpload: async function () {
            this.resume = null;
            await this.question;
            this.uploading = false;
            if (this.leaving) {
                this.leave();
            }

            return this.leaving;
        },
        // The first photo stays unless the new one was already sent.
        returnToReview: function () {
            const { result } = api.collageReview;
            const file = collagePhotos[api.nextCollageNumber];
            if (this.sent && file) {
                collagePhotoVersions[file] = Date.now();
            }
            api.camera.needed = false;
            loaderMessage.empty();
            loaderButtonBar.empty();
            photoboothPreview.pausePreview();
            loader.css('--stage-background', 'var(--background-countdown-color)');
            previewFrameCollage.hide();
            // As after the last shot
            api.takingPic = true;
            api.collageReview.show(result);
        }
    };

    // Space between the two strips of a sheet, in pixels of the template
    const SHEET_GAP = 40;
    // Width of the preview of a folder in strips, see .strip-card__fan
    const FAN_UNITS = 2.2;

    const createSvg = (name, attributes) => {
        const element = document.createElementNS('http://www.w3.org/2000/svg', name);
        Object.entries(attributes).forEach(([key, value]) => element.setAttribute(key, value));

        return element;
    };

    /*
     * Animations and transitions, see _motion.scss. The server writes the setting as data-animations at <html>.
     */
    api.motion = {
        // Without guests, the start page stops moving after this time. The screensaver comes at about the same time.
        REST_MS: 3 * 60 * 1000,
        timer: null,
        isReduced: () =>
            document.documentElement.dataset.animations === 'off' ||
            window.matchMedia('(prefers-reduced-motion: reduce)').matches,
        // Staff changed the setting or the choices of the animation menu while the start page is open.
        use: function (isOn, choices = {}) {
            if (!startPage.hasClass('stage--active')) {
                return;
            }
            const { dataset } = document.documentElement;
            if (typeof isOn === 'boolean') {
                dataset.animations = isOn ? 'on' : 'off';
            }
            Object.entries(choices).forEach(([moment, value]) => {
                dataset['motion' + moment.charAt(0).toUpperCase() + moment.slice(1)] = value;
            });
            const background = startPage.find('.motion-scene').get(0);
            background?.querySelectorAll('use').forEach((shape, index) => {
                shape.setAttribute(
                    'href',
                    background.dataset.shapes + '#' + dataset.motionScene + '-' + ((index % 3) + 1)
                );
            });
        },
        wake: function () {
            clearTimeout(this.timer);
            if (document.documentElement.dataset.motion) {
                delete document.documentElement.dataset.motion;
            }
            this.timer = setTimeout(() => {
                document.documentElement.dataset.motion = 'rest';
            }, this.REST_MS);
        },
        // The strip makes room for the code. distance is where it was before, in pixels to the right.
        moveStrip: function (distance) {
            if (document.documentElement.dataset.animations !== 'on' || this.isReduced()) {
                return;
            }
            const style = getComputedStyle(document.documentElement);
            resultPage
                .find('.stage-result__image')
                .get(0)
                ?.animate([{ translate: distance + 'px' }, { translate: '0px' }], {
                    duration: parseFloat(style.getPropertyValue('--motion-screen')) || 0,
                    easing: style.getPropertyValue('--motion-glide').trim() || 'ease'
                });
        },
        // Shows a code once the strip has arrived, so nothing moves around a code that can be scanned.
        showAfterStrip: (code) => {
            const animations = resultPage.find('.stage-result__image').get(0)?.getAnimations({ subtree: true }) ?? [];
            if (animations.length) {
                code.classList.add('is-waiting-for-strip');
                Promise.allSettled(animations.map(({ finished }) => finished)).then(() =>
                    code.classList.remove('is-waiting-for-strip')
                );
            }
        }
    };

    /*
     * Staff turned a button, the lock, or the camera picture of the start page on or off. The page then loads again,
     * which also closes the camera and changes the keys. It never does so while someone uses the booth.
     */
    api.startPage = {
        shown: document.body.dataset.startPage,
        // Returns true if the page loads again
        follow: function (next) {
            const isWaiting =
                startPage.hasClass('stage--active') &&
                api.stripMenu.isBeforeStrip() &&
                !(typeof staffPanel !== 'undefined' && staffPanel.isOpen()) &&
                !document.querySelector('dialog[open], .gallery--open, .modal:not(.hidden)');
            if (next === undefined || this.shown === undefined || next === this.shown || !isWaiting) {
                return false;
            }
            photoboothTools.console.log('The start page changed from "' + this.shown + '" to "' + next + '".');
            photoboothTools.reloadPage();

            return true;
        }
    };

    /*
     * The seasonal look of the screens. The page comes with the look of its day. It only changes while guests see
     * the start page: after midnight, and when staff choose another one on the Booth Screens page.
     */
    api.season = {
        // Undefined if nothing has to change, null for the normal screens
        next: undefined,
        isLoading: false,
        // Asks for the look of now. Without an answer, the look stays.
        refresh: function () {
            if (document.hidden || !startPage.hasClass('stage--active')) {
                return;
            }
            // Only while nobody uses the page, the next screen of a random theme may come.
            fetch(environment.publicFolders.api + '/stripMenu.php' + (isWaitingForGuest() ? '?waiting=1' : ''), {
                cache: 'no-store',
                signal: AbortSignal.timeout(3000)
            })
                .then((response) => (response.ok ? response.json() : {}))
                .then(({ season, animations, motion, start }) => {
                    if (api.startPage.follow(start)) {
                        return;
                    }
                    api.motion.use(animations, motion);
                    if (season !== undefined) {
                        this.use(season);
                    }
                })
                .catch((error) => photoboothTools.console.log('ERROR: The look of the screens is missing: ' + error));
        },
        use: function (next) {
            this.next = next;
            this.apply();
        },
        apply: function () {
            const root = document.documentElement;
            const next = this.next;
            if (next === undefined || this.isLoading || !isWaitingForGuest()) {
                return;
            }
            const oldStyle = document.querySelector('[data-season-style]');
            if (next === null || next.look === root.dataset.season) {
                this.next = undefined;
                if (next === null) {
                    delete root.dataset.season;
                    oldStyle?.remove();
                }

                return;
            }
            const style = Object.assign(document.createElement('link'), { rel: 'stylesheet', href: next.stylesheet });
            style.dataset.seasonStyle = '';
            this.isLoading = true;
            style.addEventListener('load', () => {
                this.isLoading = false;
                if (this.next !== next || !isWaitingForGuest()) {
                    style.remove();
                    return;
                }
                this.next = undefined;
                root.dataset.season = next.look;
                oldStyle?.remove();
            });
            style.addEventListener('error', () => {
                this.isLoading = false;
                style.remove();
            });
            (oldStyle ?? document.querySelector('link[href*="framework.css"]')).after(style);
        }
    };

    /*
     * The privacy notice behind the button on the start page. Its texts come with the page, and the page loads again
     * when they change (api.startPage).
     */
    api.privacy = {
        SECONDS: 60,
        dialog: null,
        open: function () {
            const template = document.getElementById('privacyNotice');
            if (this.dialog || !template || photoboothTools.isNavigating || !isWaitingForGuest()) {
                return;
            }
            const openedAt = performance.now();
            const dialog = document.createElement('dialog');
            dialog.className = 'dialog rotarygroup privacy-dialog';
            dialog.setAttribute('aria-labelledby', 'privacyTitle');
            const button = photoboothTools.button.create('close', 'fa fa-times', 'default', 'dialog-');
            button.type = 'button';
            button.addEventListener('click', () => dialog.close());
            const buttons = document.createElement('div');
            buttons.className = 'dialog-buttonbar';
            buttons.append(button);
            dialog.append(template.content.cloneNode(true), buttons);
            dialog.addEventListener('click', (event) => {
                // The second tap of a double tap lands beside the window, too.
                if (event.target === dialog && performance.now() - openedAt >= 400) {
                    dialog.close();
                }
            });
            // No key reaches the page while a window is open, see tools.js. So a key for photos closes this one, and its
            // next press starts the photo.
            dialog.addEventListener('keydown', ({ keyCode }) => {
                if (
                    [config.picture.key, config.collage.key, config.custom.key].some((key) => Number(key) === keyCode)
                ) {
                    dialog.close();
                }
            });
            const timer = setTimeout(() => dialog.close(), this.SECONDS * 1000);
            dialog.addEventListener('close', () => {
                clearTimeout(timer);
                dialog.remove();
                if (this.dialog === dialog) {
                    this.dialog = null;
                }
                // The next press of a key for photos must start a photo, not open the notice again.
                document.getElementById('btnPrivacy')?.blur();
            });
            document.body.append(dialog);
            this.dialog = dialog;
            dialog.showModal();
        },
        close: function () {
            this.dialog?.close();
        }
    };
    $(document).on('click', '#btnPrivacy', () => api.privacy.open());

    // Before a page between the start and the first photo
    const leaveOtherPages = () => {
        api.navbar.close();
        api.reset();
        api.closeGallery();
        api.clearLoaderImage();
        // The last result must not end the next strip.
        clearTimeout(timeOut);
        timeOut = undefined;
        startPage.removeClass('stage--active');
        api.screensaver.hide();
    };

    /*
     * The menu of the strip designs, shown before the first photo when there is more than one.
     * Designs of the same group share a card, which then asks for the number of photos. If the owner made folders,
     * guests choose one of them first.
     */
    api.stripMenu = {
        isOpen: false,
        // Goes one step up, null in the first step
        back: null,
        shownAt: 0,
        sizeObserver: null,
        title: designsPage.find('.strip-menu__title'),
        view: designsPage.find('.strip-menu__view'),
        message: designsPage.find('.strip-menu__message'),
        // The pictures stay in memory, so the menu opens complete.
        pictures: [],
        // Designs can have dates, so the list counts until midnight at the booth. The server knows when that is.
        validUntil: Date.now() + (config.strip_designs_seconds ?? Infinity) * 1000,
        isUpdating: false,
        waitingJob: null,
        /*
         * Gets the designs of today if the page stayed open over midnight, and then runs the job. Returns
         * false if the list is still valid. Without an answer the old list is used, so guests can always start.
         */
        update: function (job = null) {
            if (Date.now() < this.validUntil) {
                return false;
            }
            this.waitingJob = job ?? this.waitingJob;
            if (this.isUpdating) {
                return true;
            }
            this.isUpdating = true;
            fetch(environment.publicFolders.api + '/stripMenu.php', {
                cache: 'no-store',
                signal: AbortSignal.timeout(3000)
            })
                .then((response) => {
                    if (!response.ok) {
                        throw new Error('HTTP ' + response.status);
                    }

                    return response.json();
                })
                .then(({ designs, folders = [], seconds, season = null, animations, motion }) => {
                    this.validUntil = Date.now() + seconds * 1000;
                    api.motion.use(animations, motion);
                    api.season.use(season);
                    api.stripDesigns = designs;
                    api.stripFolders = folders;
                    api.selectStripDesign();
                    this.preload();
                    photoboothTools.console.log('Strip designs of today: ' + designs.length);
                })
                .catch((error) => {
                    this.validUntil = Date.now() + 30 * 1000;
                    photoboothTools.console.log('ERROR: Strip designs of today are missing: ' + error);
                })
                .finally(() => {
                    const waitingJob = this.waitingJob;
                    this.isUpdating = false;
                    this.waitingJob = null;
                    waitingJob?.();
                });

            return true;
        },
        // Before the first photo, so a strip that has begun keeps its design
        isBeforeStrip: function () {
            return (
                !this.isOpen && !api.readyPage.isOpen && !api.takingPic && !currentCollageFile && !api.nextCollageNumber
            );
        },
        preload: function () {
            if (api.stripDesigns.length > 1 && designsPage.length) {
                this.pictures = api.stripDesigns
                    .filter(({ templateUrl }) => templateUrl)
                    .map(({ templateUrl }) => Object.assign(new Image(), { src: templateUrl }));
            }
        },
        /*
         * Every start of a photo or strip asks here first, also keys and remote buzzers. While the
         * menu is open, nothing else starts, because only guests can choose their design.
         */
        intercept: function (photoStyle, retry) {
            if (!this.isOpen && api.readyPage.isDone) {
                // The strip has begun, so its design stays, also after midnight.
                return false;
            }
            if (!this.isOpen) {
                const isNewStrip = photoStyle === PhotoStyle.COLLAGE && !currentCollageFile && !api.nextCollageNumber;
                const isChosenInMenu = api.isStripDesignChosen && api.stripDesigns.length > 1;
                if (isNewStrip && !isChosenInMenu && this.update(() => api.thrill(photoStyle, retry))) {
                    remoteBuzzerClient.inProgress(false);

                    return true;
                }
                if (!isNewStrip || api.isStripDesignChosen || api.stripDesigns.length < 2 || designsPage.length === 0) {
                    return false;
                }
                this.open();
            }
            // The remote buzzer server waits for the end of what it has started.
            remoteBuzzerClient.inProgress(false);

            return true;
        },
        // With the design that guests had chosen, they come back to its folder.
        open: function (lastDesign = '') {
            leaveOtherPages();
            api.selectStripDesign();
            this.isOpen = true;
            designsPage.addClass('stage--active');
            const folders = this.getFolders();
            const lastFolder = folders.find(({ designs }) => designs.some(({ id }) => id === lastDesign));
            if (folders.length === 0 || lastFolder?.designs.length > 1) {
                this.showDesigns(lastFolder);
            } else {
                this.showFolders(lastFolder);
            }
            api.collageIdle.start();
        },
        close: function () {
            this.isOpen = false;
            this.back = null;
            api.collageIdle.stop();
            designsPage.removeClass('stage--active');
            this.view.empty();
        },
        leave: function () {
            api.collageIdle.stop();
            api.leave();
        },
        // A second tap of a double tap would hit what has just appeared.
        isTooEarly: function () {
            return !this.isOpen || photoboothTools.isNavigating || performance.now() - this.shownAt < 400;
        },
        choose: function (id) {
            if (this.isTooEarly()) {
                return;
            }
            this.close();
            api.selectStripDesign(id);
            api.thrill(PhotoStyle.COLLAGE);
        },
        // The folders with their designs, and one more for all other designs. Empty if there is nothing to choose.
        getFolders: () => {
            const isIn = (id) => (design) => design.folder === id;
            const folders = api.stripFolders.map(({ id, name }) => ({
                id,
                name,
                designs: api.stripDesigns.filter(isIn(id))
            }));
            folders.push({
                id: '',
                name: photoboothTools.getTranslation('strip_folder_more'),
                designs: api.stripDesigns.filter((design) => !api.stripFolders.some(({ id }) => isIn(id)(design)))
            });
            const filled = folders.filter(({ designs }) => designs.length > 0);

            return filled.length > 1 ? filled : [];
        },
        // One entry per card: a list of designs with different numbers of photos
        getCards: (stripDesigns) => {
            const groups = new Map();
            stripDesigns.forEach((design) => {
                const key = design.group ?? design;
                groups.set(key, [...(groups.get(key) ?? []), design]);
            });

            return [...groups.values()].map((designs) => designs.sort((a, b) => a.shotCount - b.shotCount));
        },
        // "3 photos" or "3 or 4 photos"
        getCountText: (designs) => {
            const counts = designs.map(({ shotCount }) => shotCount);
            const last = counts.pop();
            if (counts.length === 0 && last === 1) {
                return photoboothTools.getTranslation('strip_design_photo');
            }
            const or = ' ' + photoboothTools.getTranslation('strip_design_or') + ' ';

            return photoboothTools
                .getTranslation('strip_design_photos')
                .replace('%s', counts.length ? counts.join(', ') + or + last : last);
        },
        showFolders: function (lastFolder = null) {
            this.show(
                'strip_folder_title',
                this.getFolders().map((folder) => {
                    const cards = this.getCards(folder.designs);
                    const count =
                        cards.length === 1
                            ? photoboothTools.getTranslation('strip_folder_strip')
                            : photoboothTools.getTranslation('strip_folder_strips').replace('%s', cards.length);

                    return this.createButton(this.createFan(cards), FAN_UNITS, folder.name, count, () => {
                        if (folder.designs.length === 1) {
                            this.choose(folder.designs[0].id);
                        } else if (!this.isTooEarly()) {
                            this.showDesigns(folder);
                        }
                    })
                        .attr('data-folder', folder.id)
                        .addClass('strip-card--folder');
                })
            );
            if (lastFolder) {
                this.view
                    .find('.strip-card')
                    .filter((_, card) => card.dataset.folder === lastFolder.id)
                    .get(0)
                    ?.scrollIntoView({ block: 'nearest', inline: 'center' });
            }
        },
        // All designs, or those of a folder
        showDesigns: function (folder = null) {
            const cards = this.getCards(folder?.designs ?? api.stripDesigns);
            const back = folder ? () => this.showFolders(folder) : null;
            if (cards.length === 1) {
                // Only the number of photos is open.
                this.showCounts(cards[0], back);

                return;
            }
            this.show(
                'strip_design_title',
                cards.map((designs) =>
                    this.createCard(designs[0], designs[0].name, this.getCountText(designs), () => {
                        if (designs.length === 1) {
                            this.choose(designs[0].id);
                        } else if (!this.isTooEarly()) {
                            this.showCounts(designs, () => this.showDesigns(folder));
                        }
                    })
                ),
                back,
                folder?.name
            );
        },
        showCounts: function (designs, back) {
            const hasOneName = designs.every(({ name }) => name === designs[0].name);
            this.show(
                'strip_design_count_title',
                designs.map((design) =>
                    this.createCard(design, hasOneName ? '' : design.name, this.getCountText([design]), () =>
                        this.choose(design.id)
                    ).addClass('strip-card--count')
                ),
                back
            );
        },
        show: function (title, cards, back = null, folderName = '') {
            const scroller = $('<div class="strip-menu__cards">').append(cards);
            const buttons = [-1, 1].map((direction) =>
                // Keys and the rotary encoder move from card to card instead.
                $('<button type="button" class="strip-menu__scroll" tabindex="-1" aria-hidden="true">')
                    .addClass(direction < 0 ? 'strip-menu__scroll--back' : 'strip-menu__scroll--next')
                    .append($('<i class="fa">').addClass(direction < 0 ? 'fa-chevron-left' : 'fa-chevron-right'))
                    .on('click', () =>
                        scroller.get(0).scrollBy({
                            left: direction * scroller.get(0).clientWidth * 0.8,
                            behavior: api.motion.isReduced() ? 'auto' : 'smooth'
                        })
                    )
            );
            const update = () => {
                const { scrollLeft, scrollWidth, clientWidth } = scroller.get(0);
                buttons[0].toggleClass('strip-menu__scroll--visible', scrollLeft > 4);
                buttons[1].toggleClass('strip-menu__scroll--visible', scrollLeft + clientWidth < scrollWidth - 4);
            };
            const wide = this.getColumns(cards, 1, 6, 10);
            const tall = this.getColumns(cards, 2, 3, 4.5);
            scroller.css({
                '--strip-menu-wide-columns': wide.columns,
                '--strip-menu-wide-units': wide.units,
                '--strip-menu-tall-columns': tall.columns,
                '--strip-menu-tall-units': tall.units
            });
            this.title.text(photoboothTools.getTranslation(title));
            if (folderName) {
                this.title
                    .wrapInner('<span class="strip-menu__step">')
                    .append(' ', $('<span class="strip-menu__folder">').text(folderName));
            }
            this.view.empty().append($('<div class="strip-menu__row">').append(scroller, buttons));
            this.back = back;
            if (back) {
                const backButton = photoboothTools.button.create('back', 'fa fa-arrow-left');
                backButton.className = 'button button--secondary strip-menu__back rotaryfocus';
                // The second tap of a double tap on a card or on Back must not go back, too.
                backButton.addEventListener('click', () => !this.isTooEarly() && back());
                this.view.append(backButton);
            }
            this.shownAt = performance.now();
            // Not on a card, because a key that is still held down would choose it.
            this.title.trigger('focus');
            rotaryController.focusSet(this.view);
            this.sizeObserver?.disconnect();
            this.sizeObserver = new ResizeObserver(update);
            this.sizeObserver.observe(scroller.get(0));
            scroller.on('scroll', update);
        },
        // Width of the preview in strips: 1 for a strip, a bit more than 2 for a sheet
        getUnits: function (design) {
            const { width, height } = this.getPreviewSize(design);

            return (3 * width) / height;
        },
        /*
         * What is visible without scrolling: columns, and the width of their previews in strips.
         * If not everything fits, part of the next card looks out at the edge.
         */
        getColumns: (cards, rows, maxColumns, maxUnits) => {
            const widths = [];
            cards.forEach((card, index) => {
                const column = Math.floor(index / rows);
                const width = Number(card.get(0).style.getPropertyValue('--strip-card-units'));
                widths[column] = Math.max(widths[column] ?? 0, width);
            });
            const units = widths.reduce((sum, width) => sum + width, 0);
            let visible = widths.length > maxColumns ? (maxColumns + 0.4) / widths.length : 1;
            if (units * visible > maxUnits + 0.5) {
                visible = (maxUnits * 0.85) / units;
            }

            return { columns: widths.length * visible, units: units * visible };
        },
        createCard: function (design, name, count, onClick) {
            return this.createButton(this.createPreview(design), this.getUnits(design), name, count, onClick).attr(
                'data-design',
                design.id
            );
        },
        createButton: function (preview, units, name, count, onClick) {
            const text = $('<span class="strip-card__text">');
            if (name) {
                text.append($('<span class="strip-card__name">').text(name), ' ');
            }
            text.append($('<span class="strip-card__count">').text(count));

            return $('<button type="button" class="strip-card rotaryfocus">')
                .css('--strip-card-units', units)
                .append(preview, text)
                .on('focus', ({ currentTarget }) => {
                    // Keys and the rotary encoder show the whole card. It must not move under a finger.
                    if (currentTarget.matches(':focus-visible, .focused')) {
                        currentTarget.scrollIntoView({ block: 'nearest', inline: 'nearest' });
                    }
                })
                .on('click', onClick);
        },
        // The first strips of a folder, like prints in a hand. The first one is in front.
        createFan: function (cards) {
            return $('<span class="strip-card__fan" aria-hidden="true">').append(
                cards.slice(0, 3).map(([design]) => this.createPreview(design, 1))
            );
        },
        /*
         * Sample areas in the places of the photos, and the unchanged artwork above or below them.
         * A sheet shows its halves with a gap, because guests get two strips.
         */
        createPreview: function (design, strips = this.getStrips(design)) {
            const { width, height } = this.getPreviewSize(design, strips);
            const svg = createSvg('svg', {
                class: 'strip-card__preview',
                viewBox: `0 0 ${width} ${height}`,
                preserveAspectRatio: 'xMidYMin',
                'aria-hidden': 'true'
            });
            for (let index = 0; index < strips; index++) {
                const stripWidth = design.canvas.width / this.getStrips(design);
                const strip = createSvg('svg', {
                    class: 'strip-card__strip',
                    x: index * (stripWidth + SHEET_GAP),
                    width: stripWidth,
                    height,
                    viewBox: `${index * stripWidth} 0 ${stripWidth} ${height}`
                });
                this.drawDesign(strip, design);
                svg.append(strip);
            }

            return svg;
        },
        getStrips: ({ sheetMode }) => (sheetMode === 'two-up-sheet' ? 2 : 1),
        getPreviewSize: function (design, strips = this.getStrips(design)) {
            const { width, height } = design.canvas;

            return { width: (width / this.getStrips(design)) * strips + (strips - 1) * SHEET_GAP, height };
        },
        drawDesign: (strip, { canvas, slots, renderLayer, templateUrl }) => {
            const { width, height } = canvas;
            strip.append(createSvg('rect', { class: 'strip-card__paper', width, height }));
            (slots ?? []).forEach(({ index, x, y, w, h }) => {
                const number = createSvg('text', {
                    x: x + w / 2,
                    y: y + h / 2,
                    'font-size': Math.min(72, w * 0.6, h * 0.6)
                });
                number.textContent = index;
                strip.append(createSvg('rect', { class: 'strip-card__photo', x, y, width: w, height: h }), number);
            });
            if (templateUrl) {
                const picture = createSvg('image', { href: templateUrl, width, height });
                picture.addEventListener('error', () => {
                    photoboothTools.console.log('Picture of a strip design is missing: ' + templateUrl);
                    picture.remove();
                });
                if (renderLayer === 'underlay') {
                    strip.firstChild.after(picture);
                } else {
                    strip.append(picture);
                }
            }
        }
    };

    // Long texts get smaller until they fit. Before that, the drawing makes room.
    const fitText = (page, setScale, isTooLarge) => {
        for (const [isWithout, smallest] of [
            [false, 80],
            [true, 30]
        ]) {
            page.classList.toggle('is-without-props', isWithout);
            for (let percent = 100; percent >= smallest; percent -= 5) {
                setScale(percent / 100);
                if (!isTooLarge()) {
                    return;
                }
            }
        }
    };

    /*
     * Asks guests to get ready and to take props, before the first photo of a strip. They see themselves, and the
     * photos start after some seconds or with a tap, a key, or a buzzer. The server writes the texts, see
     * stage.ready.php.
     */
    api.readyPage = {
        // 0 waits for a tap
        SECONDS: parseInt(config.collage.ready_seconds, 10) || 0,
        // Without a tap, back to the start page. Only the last seconds are shown.
        IDLE_SECONDS: 60,
        WARNING_SECONDS: 10,
        // The seconds start with the camera picture, or after this time without one.
        CAMERA_SECONDS: 5,
        isOpen: false,
        // True from the start of the photos until they are complete
        isDone: false,
        timer: null,
        lastTick: 0,
        remaining: 0,
        cameraRemaining: 0,
        shownAt: 0,
        // A key only counts if it was also pressed here, not only released
        pressedKey: null,
        sizeObserver: null,
        inner: readyPage.find('.ready'),
        video: readyPage.find('.ready__video').get(0),
        frame: readyPage.find('.ready__frame'),
        cameraMessage: readyPage.find('.ready__camera-message'),
        text: readyPage.find('.ready__timer-text'),
        number: readyPage.find('.ready__seconds'),
        // Every start asks here after the strip menu. Returns true if nothing else has to happen.
        intercept: function (photoStyle, retry) {
            const isFirstPhoto =
                photoStyle === PhotoStyle.COLLAGE && retry === 0 && !currentCollageFile && !api.nextCollageNumber;
            if (this.isOpen) {
                if (photoStyle === PhotoStyle.COLLAGE) {
                    this.start();
                } else {
                    remoteBuzzerClient.inProgress(false);
                }

                return true;
            }
            if (!isFirstPhoto || this.isDone || readyPage.length === 0) {
                return false;
            }
            this.open();
            // The remote buzzer server waits for the end of what it has started.
            remoteBuzzerClient.inProgress(false);

            return true;
        },
        open: function () {
            leaveOtherPages();
            this.isOpen = true;
            this.pressedKey = null;
            this.shownAt = performance.now();
            readyPage.addClass('stage--active');
            // The camera has its own size for strips.
            api.photoStyle = PhotoStyle.COLLAGE;
            const hasCamera = photoboothPreview.prepare();
            this.inner.toggleClass('is-without-camera', !hasCamera).toggleClass('is-waiting', this.SECONDS === 0);
            this.cameraRemaining = hasCamera ? this.CAMERA_SECONDS * 1000 : 0;
            this.showCamera();
            this.restart();
            this.show();
            this.fit();
            this.sizeObserver = new ResizeObserver(() => this.fit());
            this.sizeObserver.observe(readyPage.get(0));
            document.fonts.ready.then(() => this.fit());
            // Not on the button, because a key that is still held down would press it.
            readyPage.find('#readyTitle').trigger('focus');
            rotaryController.focusSet(readyPage);
            this.lastTick = performance.now();
            this.timer = setInterval(() => this.tick(), 100);
        },
        close: function () {
            this.isOpen = false;
            clearInterval(this.timer);
            this.sizeObserver?.disconnect();
            readyPage.removeClass('stage--active');
            // Only this view of the camera ends.
            this.video.srcObject = null;
        },
        // The stream changes when the camera comes back after a problem.
        showCamera: function () {
            if (!this.isOpen) {
                return;
            }
            const { stream = null, state } = photoboothPreview;
            if (this.video.srcObject !== stream) {
                this.video.srcObject = stream;
            }
            this.cameraMessage.text(
                state?.error
                    ? photoboothTools.getTranslation('camera_error_' + state.error)
                    : stream
                      ? ''
                      : photoboothTools.getTranslation('camera_waiting')
            );
        },
        // The frame has the shape of the picture, also of a turned one.
        setRatio: function () {
            const { videoWidth, videoHeight } = this.video;
            if (videoWidth > 0 && videoHeight > 0) {
                const ratio = videoWidth / videoHeight;
                readyPage
                    .get(0)
                    .style.setProperty(
                        '--ready-ratio',
                        this.video.classList.contains('ready__video--turned') ? 1 / ratio : ratio
                    );
            }
        },
        restart: function () {
            this.remaining = (this.SECONDS || this.IDLE_SECONDS) * 1000;
        },
        // Guests answer a question or staff are here. A hidden page must not take photos either.
        isPaused: () =>
            document.hidden ||
            Boolean(document.querySelector('dialog[open], .modal:not(.hidden)')) ||
            (typeof staffPanel !== 'undefined' && staffPanel.isOpen()),
        tick: function () {
            const now = performance.now();
            const passed = now - this.lastTick;
            this.lastTick = now;
            if (this.isPaused() || photoboothTools.isNavigating) {
                return;
            }
            const isPictureVisible = this.video.srcObject !== null && this.video.readyState >= 2;
            if (this.SECONDS > 0 && this.cameraRemaining > 0 && !isPictureVisible) {
                this.cameraRemaining -= passed;

                return;
            }
            this.cameraRemaining = 0;
            this.remaining -= passed;
            if (this.remaining > 0) {
                this.show();
            } else if (this.SECONDS > 0) {
                this.start();
            } else {
                photoboothTools.console.log('Nobody started the photos.');
                this.leave();
            }
        },
        show: function () {
            const seconds = Math.ceil(this.remaining / 1000);
            const isShown = this.SECONDS > 0 || seconds <= this.WARNING_SECONDS;
            const text = isShown
                ? photoboothTools.getTranslation(this.SECONDS > 0 ? 'ready_starts_in' : 'ready_back_in')
                : '';
            // Only a change, so a screen reader says it once
            if (this.text.text() !== text) {
                this.text.text(text);
            }
            this.number.text(isShown ? seconds : '');
        },
        // The second tap of a double tap would hit what has just appeared.
        isTooEarly: function () {
            return (
                !this.isOpen ||
                photoboothTools.isNavigating ||
                (typeof staffPanel !== 'undefined' && staffPanel.isOpen()) ||
                performance.now() - this.shownAt < 600
            );
        },
        start: function () {
            if (this.isTooEarly()) {
                remoteBuzzerClient.inProgress(false);

                return;
            }
            this.close();
            this.isDone = true;
            api.thrill(PhotoStyle.COLLAGE);
        },
        back: function () {
            if (this.isTooEarly()) {
                return;
            }
            if (api.stripDesigns.length > 1 && designsPage.length) {
                const lastDesign = api.stripDesign;
                this.close();
                this.closeCamera();
                api.stripMenu.open(lastDesign);
            } else {
                this.leave();
            }
        },
        // The page stays until the start page is loaded, but nothing on it works any more.
        leave: function () {
            clearInterval(this.timer);
            this.closeCamera();
            api.leave();
        },
        // The camera picture behind the start page stays, as in the strip menu.
        closeCamera: function () {
            if (!usesBackgroundPreview) {
                photoboothPreview.stopVideo();
            }
        },
        // Long texts get smaller until they fit. Before that, the drawing makes room, and the picture keeps its part.
        fit: function () {
            const page = this.inner.get(0);
            const content = page.querySelector('.ready__content');
            const isTooLarge = () => {
                const { paddingTop, paddingBottom } = getComputedStyle(page);
                const height = page.clientHeight - parseFloat(paddingTop) - parseFloat(paddingBottom);
                const isBelow = content.offsetTop > page.querySelector('.ready__camera').offsetTop + height / 4;
                const hasCamera = !page.classList.contains('is-without-camera');

                return (
                    content.offsetHeight > height * (hasCamera && isBelow ? 0.48 : 1) ||
                    content.scrollWidth > content.clientWidth
                );
            };
            const setScale = (scale) => readyPage.get(0).style.setProperty('--ready-scale', scale);
            fitText(page, setScale, isTooLarge);
        },
        onKeyDown: function (event) {
            if (!this.isOpen || event.originalEvent?.repeat || document.querySelector('dialog[open]')) {
                return;
            }
            this.pressedKey = event.keyCode;
            if (event.key === 'Escape') {
                event.preventDefault();
                this.back();
            } else if (event.key === 'Enter' && !this.isButton(event.target)) {
                event.preventDefault();
                this.start();
            }
        },
        // The key for a strip starts it, like on the start page.
        onKeyUp: function ({ keyCode, target }) {
            const isPressed = this.pressedKey === keyCode;
            this.pressedKey = null;
            // Enter and the space bar press the button that has the focus.
            const isForButton = [13, 32].includes(keyCode) && this.isButton(target);
            if (isPressed && !isForButton && parseInt(config.collage.key, 10) === keyCode) {
                this.start();
            }
        },
        isButton: (target) => target instanceof HTMLButtonElement
    };

    /*
     * Thanks guests after a print and then goes back to the start page. The result stays behind it, so guests can
     * return to it. The server writes the texts, see stage.thanks.php.
     */
    api.thanksPage = {
        SECONDS: parseInt(config.print?.thanks_seconds, 10) || 15,
        // Long enough to scan the code of the download
        CODE_SECONDS: 30,
        isOpen: false,
        // The picture that was printed since the page was last shown
        printed: null,
        timer: null,
        lastTick: 0,
        remaining: 0,
        shownAt: 0,
        pressedKey: null,
        sizeObserver: null,
        card: null,
        inner: thanksPage.find('.thanks'),
        number: thanksPage.find('.thanks__seconds'),
        forget: function () {
            this.printed = null;
        },
        // A print that failed or was refused is no reason to say goodbye.
        onPrint: function ({ status, remaining }) {
            // Guests have paid more prints.
            const isMore = api.cash.isOn() && remaining > 0;
            if (['ok', 'locking', 'queued'].includes(status) && !isMore) {
                this.printed = api.filename;
            }
        },
        // Returns true if the page is shown. Never while guests do something else.
        openAfterPrint: function (filename) {
            if (
                thanksPage.length === 0 ||
                this.isOpen ||
                this.printed === null ||
                this.printed !== filename ||
                api.filename !== filename ||
                api.takingPic ||
                photoboothTools.isNavigating ||
                !resultPage.hasClass('stage--active') ||
                gallery.hasClass('gallery--open') ||
                filternav.hasClass('sidenav--open') ||
                document.querySelector('dialog[open], .modal:not(.hidden)') ||
                (typeof staffPanel !== 'undefined' && staffPanel.isOpen())
            ) {
                return false;
            }
            this.open();

            return true;
        },
        open: function () {
            this.forget();
            this.isOpen = true;
            this.pressedKey = null;
            this.shownAt = performance.now();
            clearTimeout(timeOut);
            timeOut = undefined;
            resultPage.prop('inert', true);
            thanksPage.addClass('stage--active');
            this.card = api.onlineDownload.createCopy(() => this.fit());
            if (this.card) {
                this.inner.append(this.card.element);
            }
            this.inner.toggleClass('thanks--code', this.card !== null);
            this.restart();
            this.show();
            this.fit();
            this.sizeObserver = new ResizeObserver(() => this.fit());
            this.sizeObserver.observe(thanksPage.get(0));
            document.fonts.ready.then(() => this.fit());
            // Not on the button, because a key that is still held down would press it.
            thanksPage.find('#thanksTitle').trigger('focus');
            rotaryController.focusSet(thanksPage);
            this.lastTick = performance.now();
            this.timer = setInterval(() => this.tick(), 100);
        },
        stop: function () {
            clearInterval(this.timer);
            this.sizeObserver?.disconnect();
        },
        restart: function () {
            this.remaining = (this.card ? Math.max(this.SECONDS, this.CODE_SECONDS) : this.SECONDS) * 1000;
        },
        tick: function () {
            const now = performance.now();
            const passed = now - this.lastTick;
            this.lastTick = now;
            if (api.readyPage.isPaused() || photoboothTools.isNavigating) {
                return;
            }
            this.remaining -= passed;
            if (this.remaining > 0) {
                this.show();
            } else {
                this.leave();
            }
        },
        show: function () {
            this.number.text(Math.max(1, Math.ceil(this.remaining / 1000)));
        },
        fit: function () {
            if (!this.isOpen) {
                return;
            }
            const page = this.inner.get(0);
            const content = page.querySelector('.ready__content');
            const { paddingTop, paddingBottom, paddingLeft, paddingRight, rowGap } = getComputedStyle(page);
            const height = page.clientHeight - parseFloat(paddingTop) - parseFloat(paddingBottom);
            let space = height;
            if (this.card?.image.naturalWidth) {
                const { element, image } = this.card;
                const isBeside = window.innerWidth > window.innerHeight;
                const width = page.clientWidth - parseFloat(paddingLeft) - parseFloat(paddingRight);
                const texts = element.offsetHeight - image.offsetHeight;
                api.onlineDownload.resize(
                    image,
                    Math.min(width * (isBeside ? 0.42 : 1), (isBeside ? height : height * 0.55) - texts)
                );
                space = isBeside ? height : height - element.offsetHeight - (parseFloat(rowGap) || 0);
            }
            fitText(
                page,
                (scale) => thanksPage.get(0).style.setProperty('--ready-scale', scale),
                () => content.offsetHeight > space || content.scrollWidth > content.clientWidth
            );
        },
        // The second tap of a double tap would hit what has just appeared.
        isTooEarly: function () {
            return !this.isOpen || photoboothTools.isNavigating || performance.now() - this.shownAt < 600;
        },
        done: function () {
            if (!this.isTooEarly()) {
                this.leave();
            }
        },
        // The page stays until the start page is loaded.
        leave: function () {
            this.stop();
            api.leave();
        },
        back: function () {
            if (this.isTooEarly()) {
                return;
            }
            this.stop();
            this.isOpen = false;
            this.card?.stop();
            this.card?.element.remove();
            this.card = null;
            thanksPage.removeClass('stage--active');
            resultPage.prop('inert', false);
            api.resetTimeOut();
            rotaryController.focusSet(resultPage);
        },
        // A key or a buzzer that starts photos ends the page. The next guests start on the start page.
        intercept: function (retry) {
            if (!this.isOpen || retry !== 0) {
                return false;
            }
            remoteBuzzerClient.inProgress(false);
            this.done();

            return true;
        },
        onKeyDown: function (event) {
            if (!this.isOpen || event.originalEvent?.repeat || document.querySelector('dialog[open]')) {
                return;
            }
            this.pressedKey = event.keyCode;
            if (event.key === 'Escape') {
                event.preventDefault();
                this.back();
            } else if (event.key === 'Enter' && !api.readyPage.isButton(event.target)) {
                event.preventDefault();
                this.done();
            }
        },
        onKeyUp: function ({ keyCode, target }) {
            const isPressed = this.pressedKey === keyCode;
            this.pressedKey = null;
            const isForButton = [13, 32].includes(keyCode) && api.readyPage.isButton(target);
            const keys = [config.picture.key, config.collage.key, config.custom.key].map((key) => parseInt(key, 10));
            if (isPressed && !isForButton && keys.includes(keyCode)) {
                this.done();
            }
        }
    };

    thanksPage.find('#btnThanksDone').on('click', () => api.thanksPage.done());
    thanksPage.find('#btnThanksBack').on('click', () => api.thanksPage.back());
    $(document).on('keydown', (event) => api.thanksPage.onKeyDown(event));
    $(document).on('pointerdown touchstart keydown', () => {
        if (api.thanksPage.isOpen) {
            api.thanksPage.restart();
            api.thanksPage.show();
        }
    });
    document.addEventListener('photobooth:print', ({ detail }) => api.thanksPage.onPrint(detail));

    readyPage.find('#btnReadyStart').on('click', () => api.readyPage.start());
    readyPage.find('#btnReadyBack').on('click', () => api.readyPage.back());
    $(document).on('keydown', (event) => api.readyPage.onKeyDown(event));
    $(document).on('pointerdown touchstart keydown focusin', () => {
        if (api.readyPage.isOpen && api.readyPage.SECONDS === 0) {
            api.readyPage.restart();
            api.readyPage.show();
        }
    });
    readyPage.find('.ready__video').on('loadedmetadata resize', () => api.readyPage.setRatio());
    document.addEventListener('photobooth:camera', () => api.readyPage.showCamera());

    ['pointerdown', 'pointermove', 'touchstart', 'keydown'].forEach((name) => {
        document.addEventListener(name, () => api.motion.wake(), { capture: true, passive: true });
    });

    $('#btnStripMenuCancel').on('click', () => api.stripMenu.leave());

    $(document).on('keydown', (event) => {
        if (
            event.key === 'Escape' &&
            !event.repeat &&
            api.stripMenu.isOpen &&
            !document.querySelector('dialog[open]')
        ) {
            event.preventDefault();
            if (api.stripMenu.back) {
                api.stripMenu.back();
            } else {
                api.stripMenu.leave();
            }
        }
    });

    $(document).on('keydown', (event) => {
        if (
            event.key === 'Escape' &&
            api.shot.cancelButton &&
            !document.querySelector('dialog[open], .modal:not(.hidden)')
        ) {
            event.preventDefault();
            api.shot.cancel();
        }
    });

    $(document).on('pointerdown touchstart keydown focusin', function () {
        if (api.collageIdle.timer) {
            api.collageIdle.start();
        }
    });

    let galleryCloseTimeout;
    let outboxTimer = null;
    const galleryAutoCloseEvents = ['click', 'touchstart', 'pointerdown', 'keydown', 'input', 'wheel', 'scroll'];
    const maxGalleryAutoCloseSeconds = 2147483;

    const getGalleryAutoCloseMs = function () {
        const seconds = parseInt(config.gallery?.auto_close_time, 10) || 0;
        return seconds > 0 ? Math.min(seconds, maxGalleryAutoCloseSeconds) * 1000 : 0;
    };

    const isGalleryBusy = function () {
        return (
            Boolean(photoboothTools.isPrinting) ||
            Boolean(typeof globalGalleryHandle !== 'undefined' && globalGalleryHandle?.isSlideshowRunning?.()) ||
            photoboothTools.overlay?.element?.dataset?.type === 'progress'
        );
    };

    const resetGalleryCloseTimeout = function () {
        clearTimeout(galleryCloseTimeout);
        const autoCloseMs = getGalleryAutoCloseMs();
        if (typeof onStandaloneGalleryView !== 'undefined' || autoCloseMs <= 0 || !gallery.hasClass('gallery--open')) {
            return;
        }
        galleryCloseTimeout = setTimeout(() => {
            if (isGalleryBusy()) {
                resetGalleryCloseTimeout();
                return;
            }
            api.closeGallery();
        }, autoCloseMs);
    };

    api.resetGalleryCloseTimeout = resetGalleryCloseTimeout;

    const stopGalleryAutoClose = function () {
        clearTimeout(galleryCloseTimeout);
        galleryAutoCloseEvents.forEach((eventName) => {
            document.removeEventListener(eventName, resetGalleryCloseTimeout, { capture: true });
        });
    };

    const startGalleryAutoClose = function () {
        stopGalleryAutoClose();
        if (typeof onStandaloneGalleryView !== 'undefined' || getGalleryAutoCloseMs() <= 0) {
            return;
        }
        galleryAutoCloseEvents.forEach((eventName) => {
            document.addEventListener(eventName, resetGalleryCloseTimeout, { capture: true, passive: true });
        });
        resetGalleryCloseTimeout();
    };

    api.reset = function () {
        loader.css('--stage-background', 'var(--background-countdown-color)');
        loader.removeClass('stage--active');
        loaderButtonBar.empty();
        loaderMessage.empty();
        loaderMessage.removeClass('stage-message--error');
        api.shot.hideCancel();
        api.filmstrip.hide();
        resultPage.removeAttr('style data-img');
        resultPage.removeClass('stage--active');
        api.onlineDownload.stop();
        stopGalleryAutoClose();
        gallery.removeClass('gallery--open');
        gallery.find('.gallery__inner').hide();
        previewVideo.hide();
        previewFrameCollage.hide();
        previewFramePicture.hide();
        previewVideo.css('z-index', 0);
        videoSensor.hide();
        previewIpcam.hide();

        photoboothTools.overlay.close();
        photoboothTools.modal.close();
    };

    // The server sends uploads and deletes old photos while this request runs, so guests never wait for it.
    api.sendOutbox = function () {
        clearTimeout(outboxTimer);

        return photoboothTools
            .ajaxWithCsrf({
                method: 'POST',
                url: environment.publicFolders.api + '/outbox.php',
                data: { waiting: isWaitingForGuest() ? '1' : '0' },
                dataType: 'json'
            })
            .always((data) => {
                const { more = false, deleted = [] } = data?.cleanup ?? {};
                removeOldPhotos(deleted);
                clearTimeout(outboxTimer);
                const seconds = data?.pending === 0 && !more ? 300 : 30;
                // A backup goes on right away while no guest is here.
                outboxTimer = setTimeout(api.sendOutbox, (data?.backup ? 1 : seconds) * 1000);
            });
    };

    // The photo cleanup only works during this time, and the look of the screens only changes then.
    const isWaitingForGuest = () =>
        startPage.hasClass('stage--active') &&
        api.stripMenu.isBeforeStrip() &&
        !gallery.hasClass('gallery--open') &&
        !document.querySelector('dialog[open]');

    const removeOldPhotos = (names) => {
        const isOld = (tile) => names.includes(decodeURIComponent(new URL(tile.href).pathname.split('/').pop()));
        if (names.length > 0) {
            galimages
                .children('a')
                .filter((_, tile) => isOld(tile))
                .remove();
        }
    };

    api.init = function () {
        api.reset();
        api.sendOutbox();
        startPage.addClass('stage--active');
        api.motion.wake();
        api.stripMenu.preload();
        // Normally this is done long before the next guest comes.
        setInterval(() => {
            api.season.apply();
            if (api.stripMenu.isBeforeStrip() && !api.stripMenu.update()) {
                api.season.refresh();
            }
        }, 30 * 1000);
        if (usesBackgroundPreview) {
            photoboothPreview.startVideo(CameraDisplayMode.BACKGROUND);
            photoboothTools.console.logDev('Preview: core: start video (BACKGROUND) from api.init.');
        } else if (config.commands.preview && !config.preview.bsm) {
            photoboothTools.console.logDev('Preview: core: start video (INIT) from api.init.');
            photoboothPreview.startVideo(CameraDisplayMode.INIT);
        }

        initRemoteBuzzerFromDOM();
        rotaryController.focusSet(startPage);

        // Not loaded while the gallery is off
        if (typeof initPhotoSwipeFromDOM === 'function') {
            initPhotoSwipeFromDOM('#galimages');
        }

        api.screensaver.resetTimer();
        api.unfinishedStrip.ask();
        api.cash.start();

        const params = new URLSearchParams(window.location.search);
        if (params.has('screensaverPreview')) {
            api.screensaver.show(true);
        }
    };

    api.screensaver = createScreensaver({
        config,
        environment,
        startPage,
        overlay: screensaverOverlay,
        videoEl: screensaverVideo,
        imageEl: screensaverImage,
        textTop: screensaverTextTop,
        textCenter: screensaverTextCenter,
        textBottom: screensaverTextBottom,
        screensaverEnabled,
        screensaverMode,
        screensaverTimeoutMs,
        screensaverSwitchMs,
        urlSafe,
        photoboothTools
    });

    api.navbar = {
        open: function () {
            filternav.addClass('sidenav--open');
            rotaryController.focusSet(filternav);
        },
        close: function () {
            filternav.removeClass('sidenav--open');
        },
        toggle: function () {
            filternav.toggleClass('sidenav--open');

            if (filternav.hasClass('sidenav--open')) {
                rotaryController.focusSet(filternav);
            }
        }
    };

    const setFiltersEnabled = (enabled) => {
        isProcessingEffects = !enabled;
        filternav.css('pointer-events', enabled ? '' : 'none');
        filternav.toggleClass('filters--disabled', !enabled);
    };

    api.stopPreviewAndCaptureFromVideo = () => {
        if (config.preview.camTakesPic) {
            if (photoboothPreview.stream) {
                videoSensor.get(0).width = previewVideo.get(0).videoWidth;
                videoSensor.get(0).height = previewVideo.get(0).videoHeight;
                videoSensor.get(0).getContext('2d').drawImage(previewVideo.get(0), 0, 0);
            }
        }
        if (!config.commands.preview_kill || config.preview.camTakesPic) {
            photoboothTools.console.logDev('Preview: core: pausing preview from stopPreviewAndCaptureFromVideo.');
            photoboothPreview.pausePreview();
        }
    };

    api.countdown = {
        element: null,
        audioElement: null,
        create: () => {
            if (api.countdown.element === null) {
                const element = document.createElement('div');
                element.classList.add('countdown');
                element.innerHTML = '<div class="countdown-dial"></div>';
                document.body.append(element);
                api.countdown.element = element;
            }

            if (api.countdown.audioElement === null) {
                const audioElement = document.createElement('audio');
                document.body.append(audioElement);
                api.countdown.audioElement = audioElement;
            }
        },
        destroy: () => {
            if (api.countdown.element !== null) {
                api.countdown.element.remove();
                api.countdown.element = null;
            }
            if (api.countdown.audioElement !== null) {
                api.countdown.audioElement.remove();
                api.countdown.audioElement = null;
            }
        },
        // New elements for every second, so the ring is full again and runs down in CSS, see _motion.scss.
        showNumber: (number) => {
            api.countdown.element.querySelector('.countdown-dial').innerHTML =
                '<div class="countdown-track"></div><div class="countdown-ring">' +
                '<span class="countdown-half countdown-half--left"></span>' +
                '<span class="countdown-half countdown-half--right"></span></div>' +
                `<div class="countdown-number"><span>${Number(number)}</span></div>`;
        },
        // Ends a running countdown, which then resolves with false.
        cancel: null,
        // Resolves with false if the camera is not ready soon. Then only the first number was shown.
        start: (seconds, isCameraReady = () => true) => {
            photoboothTools.console.log('Countdown started. Set to ' + seconds + ' seconds.');
            api.countdown.create();

            return new Promise((resolve) => {
                let isCancelled = false;
                const finish = (isDone) => {
                    api.countdown.cancel = null;
                    api.countdown.destroy();
                    resolve(isDone);
                };
                api.countdown.cancel = () => {
                    isCancelled = true;
                    finish(false);
                };
                const stop =
                    parseInt(config.preview.stop_time, 10) > seconds ? 0 : parseInt(config.preview.stop_time, 10);
                photoboothTools.console.logDev('Preview: core: stop at ' + stop);
                const startTime = performance.now();
                let targetTime = startTime + seconds * 1000;
                let lastSecondShown = null;
                let isReady = false;

                const tick = () => {
                    if (isCancelled) {
                        return;
                    }
                    const now = performance.now();
                    isReady = isReady || isCameraReady();
                    if (!isReady && seconds > 0) {
                        if (now - startTime > cameraStartTime) {
                            finish(false);

                            return;
                        }
                        // Stay in the first second. A camera that is ready before it ends changes nothing.
                        targetTime = Math.max(targetTime, now + (seconds - 1) * 1000 + 1);
                    }
                    const remainingSeconds = Math.ceil((targetTime - now) / 1000);

                    // Only update when we moved to the next integer second
                    if (remainingSeconds !== lastSecondShown) {
                        lastSecondShown = remainingSeconds;
                        photoboothTools.console.logDev('Preview: core: countdown seconds ' + remainingSeconds);
                        // dont show the 0 as countdown number
                        api.countdown.element.hidden = remainingSeconds <= 0;
                        if (remainingSeconds > 0) {
                            api.countdown.showNumber(remainingSeconds);
                        }
                        if (config.sound.enabled && config.sound.countdown_enabled) {
                            const soundfile = photoboothTools.getSound(
                                'counter-' + Number(remainingSeconds).toString()
                            );
                            if (soundfile !== null) {
                                api.countdown.audioElement.src = soundfile;
                                api.countdown.audioElement.play().catch((error) => {
                                    photoboothTools.console.log('Error with audio.play: ' + error);
                                });
                            }
                        }

                        // stop second hit
                        if (remainingSeconds === stop && !config.preview.camTakesPic) {
                            photoboothTools.console.logDev('Preview: core: stopping preview at countdown.');
                            photoboothPreview.stopPreview();
                        }

                        // after 1 is faded out, on second 0
                        if (remainingSeconds <= 0) {
                            photoboothTools.console.log('Countdown finished.');
                            finish(true);

                            return;
                        }
                    }

                    if (remainingSeconds > 0) {
                        if (typeof window.requestAnimationFrame === 'function') {
                            window.requestAnimationFrame(tick);
                        } else {
                            setTimeout(tick, 50);
                        }
                    }
                };

                tick();
            });
        }
    };

    api.cheese = {
        element: null,
        audioElement: null,
        getText: () => config.picture.cheese_text || photoboothTools.getTranslation('cheese'),
        create: () => {
            if (api.cheese.audioElement === null) {
                const audioElement = document.createElement('audio');
                document.body.append(audioElement);
                api.cheese.audioElement = audioElement;
            }

            if (api.cheese.element === null) {
                const element = document.createElement('div');
                element.classList.add('cheese');

                if (config.ui.shutter_cheese_img != null && config.ui.shutter_cheese_img !== '') {
                    const image = document.createElement('img');
                    image.src = config.ui.shutter_cheese_img;
                    const imageElement = document.createElement('div');
                    imageElement.classList.add('cheese-image');
                    imageElement.appendChild(image);
                    element.appendChild(imageElement);
                } else if (api.photoStyle === PhotoStyle.VIDEO) {
                    const labelElement = document.createElement('div');
                    labelElement.classList.add('cheese-label');
                    labelElement.textContent = config.video.cheese;
                    element.appendChild(labelElement);
                } else if (api.photoStyle === PhotoStyle.COLLAGE) {
                    const labelElement = document.createElement('div');
                    labelElement.classList.add('cheese-label');
                    const countElement = document.createElement('span');
                    countElement.classList.add('cheese-count');
                    countElement.textContent = api.nextCollageNumber + 1 + ' / ' + api.collageLimit;
                    labelElement.append(api.cheese.getText(), countElement);
                    element.appendChild(labelElement);
                } else {
                    const labelElement = document.createElement('div');
                    labelElement.classList.add('cheese-label');
                    labelElement.textContent = api.cheese.getText();
                    element.appendChild(labelElement);
                }

                document.body.append(element);
                api.cheese.element = element;
            }
        },
        destroy: () => {
            if (api.cheese.audioElement !== null) {
                api.cheese.audioElement.remove();
                api.cheese.audioElement = null;
            }
            if (api.cheese.element !== null) {
                api.cheese.element.remove();
                api.cheese.element = null;
            }
        },
        start: () => {
            photoboothTools.console.log('Cheese: Start');
            api.cheese.create();

            return new Promise((resolve) => {
                if (config.sound.enabled && config.sound.cheese_enabled) {
                    const soundfile = photoboothTools.getSound('cheese');
                    if (soundfile !== null) {
                        api.cheese.audioElement.src = soundfile;
                        api.cheese.audioElement.play().catch((error) => {
                            photoboothTools.console.log('Error with audio.play: ' + error);
                        });
                    }
                }
                setTimeout(() => {
                    photoboothTools.console.log('Cheese: End');
                    resolve();
                }, config.picture.cheese_time);
            });
        }
    };

    // A short, soft light when a photo was taken. Staff choose it, and _shutter.scss has its animation.
    api.shutter = {
        element: null,
        destroy: () => {
            if (api.shutter.element !== null) {
                api.shutter.element.remove();
                api.shutter.element = null;
            }
        },
        play: () => {
            if (api.motion.isReduced()) {
                return Promise.resolve();
            }
            api.shutter.destroy();
            const element = document.createElement('div');
            element.classList.add('shutter');
            const light = document.createElement('div');
            light.classList.add('shutter__light');
            element.append(light);
            document.body.append(element);
            const [flash] = light.getAnimations();
            if (!flash) {
                element.remove();

                return Promise.resolve();
            }
            api.shutter.element = element;
            photoboothTools.console.log('Shutter: ' + (document.documentElement.dataset.motionPhoto ?? 'flash'));

            return new Promise((resolve) => {
                // Removing the element cancels the flash. Processing waits for it, so it must end in any case.
                flash.onfinish = flash.oncancel = () => {
                    if (api.shutter.element === element) {
                        api.shutter.destroy();
                    }
                    resolve();
                };
            });
        }
    };

    api.clearLoaderImage = () => {
        loaderImage.css({ display: 'none', 'background-image': '' });
        loaderImage.removeAttr('data-img');
    };

    api.shellCommand = function (cmd, file = '') {
        command = {
            mode: cmd,
            filename: file
        };
        photoboothTools.console.log('Run', cmd);

        photoboothTools
            .ajaxWithCsrf({
                url: environment.publicFolders.api + '/shellCommand.php',
                method: 'POST',
                data: command
            })
            .done(function (result) {
                photoboothTools.console.log(cmd, 'result: ', result);
            })
            .fail(function (xhr, status, errorThrown) {
                if (photoboothTools.isCsrfErrorResponse(xhr)) {
                    photoboothTools.handleCsrfMismatch(environment.publicFolders.api + '/shellCommand.php');
                    return;
                }
                photoboothTools.console.log(cmd, 'result: ', errorThrown);
            });
    };

    api.thrill = async (photoStyle, retry = 0) => {
        if (api.takingPic) {
            photoboothTools.console.logDev('ERROR: Taking picture in progress already!');

            return;
        }

        if (config.selfie_mode) {
            photoboothTools.console.logDev('ERROR: Taking picture unsupported on selfie mode!');

            return;
        }

        if (photoboothTools.isNavigating) {
            photoboothTools.console.logDev('ERROR: Page is about to reload!');

            return;
        }

        // A remote buzzer or key must not start a new session behind the staff panel.
        if (retry === 0 && !api.nextCollageNumber && typeof staffPanel !== 'undefined' && staffPanel.isOpen()) {
            photoboothTools.console.logDev('ERROR: The staff panel is open!');

            return;
        }

        // Only a tap answers the question, never a key or a remote buzzer.
        if (api.unfinishedStrip.isOpen()) {
            remoteBuzzerClient.inProgress(false);

            return;
        }

        // The guest used a remote button instead of closing the notice.
        api.privacy.close();

        if (api.cash.intercept(retry)) {
            return;
        }

        if (api.thanksPage.intercept(retry)) {
            return;
        }

        if (api.stripMenu.intercept(photoStyle, retry) || api.readyPage.intercept(photoStyle, retry)) {
            return;
        }

        api.collageIdle.stop();
        api.shot.number += 1;
        const shotNumber = api.shot.number;
        autoPrint = { done: false, deleted: null };
        api.thanksPage.forget();
        const isCancelled = () => shotNumber !== api.shot.number;

        try {
            api.navbar.close();
            api.reset();
            api.closeGallery();
            api.clearLoaderImage();

            remoteBuzzerClient.inProgress(photoStyle);
            api.takingPic = true;
            photoboothTools.console.logDev('Taking picture in progress: ' + api.takingPic);
            api.camera.needed = false;
            api.shot.sent = retry > 0;
            api.shot.resume = () => {
                api.takingPic = false;
                api.thrill(photoStyle, retry);
            };

            if (api.isTimeOutPending()) {
                api.resetTimeOut();
            }

            if (config.commands.pre_photo) {
                api.shellCommand('pre-command');
            }

            if (currentCollageFile && api.nextCollageNumber) {
                photoStyle = PhotoStyle.COLLAGE;
            }

            api.photoStyle = photoStyle;
            photoboothTools.console.log('PhotoStyle: ' + api.photoStyle);

            let countdownTime;
            switch (api.photoStyle) {
                case PhotoStyle.COLLAGE:
                    // Guests need more time before the first photo, but not when they take it again.
                    countdownTime =
                        (!currentCollageFile && config.collage.first_cntdwn_time) || config.collage.cntdwn_time;
                    break;
                case PhotoStyle.VIDEO:
                    countdownTime = config.video.cntdwn_time;
                    break;
                case PhotoStyle.CUSTOM:
                    countdownTime = config.custom.cntdwn_time;
                    break;
                case PhotoStyle.PHOTO:
                default:
                    countdownTime = config.picture.cntdwn_time;
                    break;
            }

            photoboothPreview.startVideo(CameraDisplayMode.COUNTDOWN, retry);
            api.camera.needed = config.preview.camTakesPic && !config.dev.demo_images;
            api.camera.showState();

            if (
                config.preview.mode !== PreviewMode.NONE.valueOf() &&
                (config.preview.style === PreviewStyle.CONTAIN.valueOf() ||
                    config.preview.style === PreviewStyle.SCALE_DOWN.valueOf()) &&
                config.preview.showFrame
            ) {
                if (
                    (api.photoStyle === PhotoStyle.PHOTO || api.photoStyle === PhotoStyle.CUSTOM) &&
                    config.picture.take_frame
                ) {
                    previewFramePicture.show();
                } else if (
                    api.photoStyle === PhotoStyle.COLLAGE &&
                    config.collage.take_frame === CollageFrameMode.ALWAYS.valueOf() &&
                    !api.stripDesign
                ) {
                    previewFrameCollage.show();
                }
            }

            videoBackground.hide();
            startPage.removeClass('stage--active');
            loader.toggleClass('stage--next-photo', Boolean(currentCollageFile) && !api.collageReview.retaking);
            loader.addClass('stage--active');
            if (api.photoStyle === PhotoStyle.COLLAGE) {
                if (!currentCollageFile) {
                    collagePhotos = [];
                    keptNumbers = [];
                }
                api.filmstrip.show(api.nextCollageNumber);
            }
            api.shot.showCancel();
            rotaryController.focusSet(loader);
            api.screensaver.hide();

            if (config.get_request.countdown) {
                let getMode;
                switch (api.photoStyle) {
                    case PhotoStyle.COLLAGE:
                        getMode = config.get_request.collage;
                        break;
                    case PhotoStyle.VIDEO:
                        getMode = config.get_request.video;
                        break;
                    case PhotoStyle.CUSTOM:
                        getMode = config.get_request.custom;
                        break;
                    case PhotoStyle.PHOTO:
                    default:
                        getMode = config.get_request.picture;
                        break;
                }
                const getUrl = config.get_request.server + '/' + getMode;
                photoboothTools.getRequest(getUrl);
            }

            const isCameraReady = () =>
                !api.camera.needed ||
                config.preview.mode !== PreviewMode.DEVICE.valueOf() ||
                photoboothPreview.hasPicture();
            while (!(await api.countdown.start(countdownTime, isCameraReady))) {
                if (isCancelled() || !(await api.camera.wait())) {
                    return;
                }
            }
            if (isCancelled()) {
                return;
            }
            await api.cheese.start();
            if (isCancelled()) {
                return;
            }

            if (api.camera.needed && config.preview.mode !== PreviewMode.DEVICE.valueOf()) {
                api.errorPic({
                    error: 'No preview by device cam available!'
                });
            } else if (api.camera.needed && !photoboothPreview.hasPicture()) {
                // Keep the collage and take this shot again instead of saving a black picture.
                if (await api.camera.wait()) {
                    api.takingPic = false;
                    api.thrill(api.photoStyle, retry);
                }
            } else {
                api.camera.needed = false;
                api.camera.showState();
                if (api.photoStyle === PhotoStyle.VIDEO) {
                    api.takeVideo(retry);
                } else {
                    api.takePic(retry);
                }
            }
        } catch (error) {
            photoboothTools.console.log('thrill: unexpected error:', error);
            api.errorPic({ error: error.message || 'Unexpected error in thrill' });
        }
    };

    api.camera = {
        needed: false,
        waiting: false,
        showState: () => {
            loaderMessage.find('.cameraMessage').remove();
            if (!api.camera.needed) {
                return;
            }
            const error = photoboothPreview.state?.error;
            if (error || api.camera.waiting) {
                $('<p class="cameraMessage">')
                    .text(photoboothTools.getTranslation(error ? 'camera_error_' + error : 'camera_waiting'))
                    .appendTo(loaderMessage);
            }
        },
        // Resolves with true once the camera is back and with false when the guest leaves.
        wait: () => {
            const startedAt = performance.now();
            const idleSeconds = parseInt(config.collage.idle_timeout, 10) || 0;
            const patience =
                api.photoStyle === PhotoStyle.COLLAGE ? (idleSeconds > 0 ? idleSeconds : Infinity) : cameraPatience;

            photoboothTools.console.log('Waiting for the camera.');
            api.cheese.destroy();
            loaderButtonBar.empty();
            api.camera.waiting = true;
            api.camera.showState();

            return new Promise((resolve) => {
                const finish = (isBack) => {
                    api.camera.cancel = null;
                    clearInterval(timer);
                    api.camera.waiting = false;
                    loaderButtonBar.empty();
                    api.camera.showState();
                    resolve(isBack);
                };
                const timer = setInterval(() => {
                    if (!photoboothPreview.hasPicture()) {
                        return;
                    }
                    if ((performance.now() - startedAt) / 1000 > patience) {
                        // Nobody may be in front of the booth anymore.
                        finish(false);
                        photoboothTools.reloadPage(false, { endPrintSession: true });
                    } else {
                        finish(true);
                    }
                }, 250);

                api.camera.cancel = () => finish(false);

                const retryButton = photoboothTools.button.create('camera_retry', config.icons.refresh);
                retryButton.addEventListener('click', () => photoboothPreview.retry());
                const homeButton = photoboothTools.button.create('home', config.icons.home);
                homeButton.addEventListener('click', () => {
                    finish(false);
                    api.leave();
                });
                loaderButtonBar.append(retryButton, homeButton);
                rotaryController.focusSet(loader);
            });
        }
    };

    document.addEventListener('photobooth:camera', () => api.camera.showState());

    api.takeVideo = function (retry) {
        api.shot.hideCancel();
        remoteBuzzerClient.inProgress('in-progress');
        const data = {
            style: api.photoStyle
        };
        api.callTakeVideoApi(data, retry);
    };

    api.takePic = function (retry) {
        try {
            remoteBuzzerClient.inProgress('in-progress');

            api.stopPreviewAndCaptureFromVideo();

            // Retries reuse the ID, so the server returns the first photo if only its response got lost.
            if (retry === 0 || !captureId) {
                captureId = Array.from(crypto.getRandomValues(new Uint8Array(16)), (byte) =>
                    byte.toString(16).padStart(2, '0')
                ).join('');
            }

            const data = {
                captureId: captureId,
                filter: imgFilter,
                style: api.photoStyle,
                canvasimg: videoSensor.get(0).toDataURL('image/jpeg')
            };

            if (api.photoStyle === PhotoStyle.COLLAGE) {
                data.file = currentCollageFile;
                data.collageNumber = api.nextCollageNumber;
                data.collageLimit = api.collageLimit;
                data.stripDesign = api.stripDesign;
                data.collageLayout = api.collageLayout;
                photoboothTools.hasUnfinishedStrip = config.collage.resume_minutes > 0;
            }

            loader.css('--stage-background', 'var(--background-countdown-color)');

            api.shot.uploading = true;
            api.shot.sent = true;
            if (api.collageReview.retaking) {
                // The new photo replaces the old one now.
                api.shot.hideCancel();
            }
            api.callTakePicApi(data, retry);
        } catch (error) {
            photoboothTools.console.log('takePic: unexpected error:', error);
            api.errorPic({ error: error.message || 'Unexpected error in takePic' });
        }
    };

    api.retryTakePic = function (retry) {
        api.takingPic = false;
        retry += 1;
        loaderMessage.text(
            photoboothTools.getTranslation('retry_message') + ' ' + retry + '/' + config.picture.retry_on_error
        );
        photoboothTools.console.logDev('Retry to capture image: ' + retry);
        api.shot.showCancel();
        api.shot.later(() => {
            api.takingPic = false;
            api.thrill(api.photoStyle, retry);
        }, retryTimeout);
    };

    api.callTakePicApi = async (data, retry = 0) => {
        startTime = new Date().getTime();
        photoboothTools.console.logDev('Capture image.');
        photoboothTools
            .ajaxWithCsrf({
                url: environment.publicFolders.api + '/capture.php',
                method: 'POST',
                data: data,
                timeout: 25000
            })
            .done(async (result) => {
                try {
                    api.cheese.destroy();
                    if (result.success === PhotoStyle.COLLAGE && result.stripDesign !== undefined) {
                        // The design may have changed since this page was loaded.
                        api.collageLimit = parseInt(result.limit, 10);
                    }
                    const isLastShot = getNextNumber(result.current) >= api.collageLimit;
                    const needsReview =
                        result.success === PhotoStyle.COLLAGE &&
                        (api.collageReview.retaking || (config.collage.review && isLastShot));
                    const isLastContinuousShot = config.collage.continuous && !needsReview && isLastShot;
                    const shutter = config.ui.shutter_animation ? api.shutter.play() : Promise.resolve();
                    // Finished pictures are processed behind the animation.
                    if (result.error || (result.success === PhotoStyle.COLLAGE && !isLastContinuousShot)) {
                        await shutter;
                    }
                    if (await api.shot.finishUpload()) {
                        return;
                    }
                    endTime = new Date().getTime();
                    totalTime = endTime - startTime;
                    photoboothTools.console.log('Took ' + data.style, result);
                    photoboothTools.console.logDev('Taking picture took ' + totalTime + 'ms');
                    imgFilter = config.filters.defaults;
                    $('#filternav .sidenav-list-item--active').removeClass('sidenav-list-item--active');
                    $('.sidenav-list-item[data-filter="' + imgFilter + '"]').addClass('sidenav-list-item--active');
                    previewFrameCollage.hide();
                    previewFramePicture.hide();
                    if (result.error) {
                        photoboothTools.console.logDev('Error while taking picture.');
                        if (config.picture.retry_on_error > 0 && retry < config.picture.retry_on_error) {
                            api.retryTakePic(retry);
                        } else {
                            api.errorPic(result);
                        }
                    } else if (needsReview) {
                        saveCollagePhoto(result);
                        loaderButtonBar.empty();
                        loaderMessage.empty();
                        videoSensor.hide();
                        previewVideo.hide();
                        api.collageReview.show(result);
                    } else if (result.success === PhotoStyle.COLLAGE) {
                        saveCollagePhoto(result);
                        api.nextCollageNumber = getNextNumber(result.current);

                        loaderButtonBar.empty();
                        loaderMessage.empty();
                        videoSensor.hide();
                        previewVideo.hide();

                        let imageUrl = collagePhotoUrl(result.collage_file);
                        const preloadImage = new Image();
                        preloadImage.onload = () => {
                            loaderImage.attr('data-img', result.collage_file);
                            loaderImage.css('background-image', `url(${imageUrl})`);
                        };
                        preloadImage.src = imageUrl;

                        loaderImage.show();

                        photoboothTools.console.logDev(
                            'Taken collage photo number: ' + (result.current + 1) + ' / ' + api.collageLimit
                        );

                        api.filmstrip.show(api.nextCollageNumber, result.current);

                        if (!isLastShot) {
                            photoboothTools.console.logDev('core: initialize Media.');
                            photoboothPreview.initializeMedia();
                            api.takingPic = false;
                        }

                        if (isLastContinuousShot) {
                            api.looks.show(result, shutter);
                        } else if (config.collage.continuous) {
                            loaderMessage.append($('<p>').text(photoboothTools.getTranslation('wait_message')));
                            api.shot.later(() => {
                                api.clearLoaderImage();
                                imageUrl = '';
                                api.takingPic = false;
                                api.thrill(PhotoStyle.COLLAGE);
                            }, continuousCollageTime);
                        } else {
                            // collage with interruption
                            if (!isLastShot) {
                                const takePictureButton = $(
                                    '<button type="button" class="button button--primary collageNext rotaryfocus" id="btnCollageNext">'
                                );
                                takePictureButton.append(
                                    '<span class="button--icon"><i class="' +
                                        config.icons.take_picture +
                                        '"></i></span>'
                                );
                                takePictureButton.append(
                                    '<span class="button--label">' +
                                        photoboothTools.getTranslation('nextPhoto') +
                                        '</span>'
                                );
                                takePictureButton.appendTo(loaderButtonBar).on('click', (event) => {
                                    event.stopPropagation();
                                    event.preventDefault();
                                    imageUrl = '';
                                    api.thrill(PhotoStyle.COLLAGE);
                                });
                                remoteBuzzerClient.collageWaitForNext();
                            } else {
                                const collageProcessButton = $(
                                    '<button type="button" class="button button--primary collageProcess rotaryfocus" id="btnCollageProcess">'
                                );
                                collageProcessButton.append(
                                    '<span class="button--icon"><i class="' + config.icons.save + '"></i></span>'
                                );
                                collageProcessButton.append(
                                    '<span class="button--label">' +
                                        photoboothTools.getTranslation('processPhoto') +
                                        '</span>'
                                );
                                collageProcessButton.appendTo(loaderButtonBar).on('click', (event) => {
                                    event.stopPropagation();
                                    event.preventDefault();
                                    imageUrl = '';
                                    api.looks.show(result);
                                });
                                remoteBuzzerClient.collageWaitForProcessing();
                            }

                            const retakeButton = $(
                                '<button type="button" class="button button--secondary collageRetake rotaryfocus">'
                            );
                            retakeButton.append(
                                '<span class="button--icon"><i class="' + config.icons.refresh + '"></i></span>'
                            );
                            retakeButton.append(
                                '<span class="button--label">' +
                                    photoboothTools.getTranslation('retakePhoto') +
                                    '</span>'
                            );
                            retakeButton.appendTo(loaderButtonBar).on('click', (event) => {
                                event.stopPropagation();
                                event.preventDefault();
                                imageUrl = '';
                                api.collageIdle.stop();
                                api.deleteImage(result.collage_file, () => {
                                    api.shot.later(function () {
                                        api.nextCollageNumber = result.current;
                                        // Still set after the last photo, which would block the retake.
                                        api.takingPic = false;
                                        api.thrill(PhotoStyle.COLLAGE);
                                    }, notificationTimeout);
                                });
                            });

                            const abortButton = $(
                                '<button type="button" class="button button--secondary collageAbort rotaryfocus">'
                            );
                            abortButton.append(
                                '<span class="button--icon"><i class="' + config.icons.delete + '"></i></span>'
                            );
                            abortButton.append(
                                '<span class="button--label">' + photoboothTools.getTranslation('abort') + '</span>'
                            );
                            abortButton.appendTo(loaderButtonBar).on('click', () => {
                                api.collageIdle.stop();
                                api.leave();
                            });

                            rotaryController.focusSet(loader);
                            api.collageIdle.start();
                        }
                    } else {
                        api.looks.show(result, shutter);
                    }
                } catch (error) {
                    photoboothTools.console.log('callTakePicApi.done: unexpected error:', error);
                    api.errorPic({ error: error.message || 'Unexpected error processing capture result' });
                }
            })
            .fail(async (xhr, status, result) => {
                try {
                    if (photoboothTools.isCsrfErrorResponse(xhr)) {
                        photoboothTools.handleCsrfMismatch(environment.publicFolders.api + '/capture.php');
                        return;
                    }
                    endTime = new Date().getTime();
                    totalTime = endTime - startTime;
                    api.cheese.destroy();
                    if (await api.shot.finishUpload()) {
                        return;
                    }
                    if (result === null || result === undefined || typeof result === 'string') {
                        result = { error: result || 'Unexpected error: result is null or undefined' };
                    } else if (!result.error) {
                        result.error = 'Unknown error occurred';
                    }
                    photoboothTools.console.log('Took ' + data.style, result);
                    photoboothTools.console.logDev('Failed after ' + totalTime + 'ms');
                    if (config.picture.retry_on_error > 0 && retry < config.picture.retry_on_error) {
                        photoboothTools.console.logDev(
                            'ERROR: Taking picture failed. Retrying. Retry: ' +
                                retry +
                                ' / ' +
                                config.picture.retry_on_error
                        );
                        api.retryTakePic(retry);
                    } else {
                        api.errorPic(result);
                    }
                } catch (error) {
                    photoboothTools.console.log('Unexpected error in .fail block', error);
                    api.errorPic({ error: error.message || 'An unexpected error occurred during failure handling' });
                }
            });
    };

    api.callTakeVideoApi = function (data) {
        if (config.video.animation) {
            videoAnimation.show();
        }
        startTime = new Date().getTime();
        photoboothTools
            .ajaxWithCsrf({
                url: environment.publicFolders.api + '/capture.php',
                method: 'POST',
                data: data,
                timeout: 25000
            })
            .done(async (result) => {
                try {
                    api.cheese.destroy();
                    if (config.video.animation) {
                        videoAnimation.hide();
                    }
                    endTime = new Date().getTime();
                    totalTime = endTime - startTime;
                    photoboothTools.console.log('Took ' + data.style, result);
                    photoboothTools.console.logDev('Taking video took ' + totalTime + 'ms');
                    imgFilter = config.filters.defaults;
                    $('#filternav .sidenav-list-item--active').removeClass('sidenav-list-item--active');
                    $('.sidenav-list-item[data-filter="' + imgFilter + '"]').addClass('sidenav-list-item--active');

                    if (result.error) {
                        api.errorPic(result);
                    } else {
                        api.processVideo(result);
                    }
                } catch (error) {
                    photoboothTools.console.log('callTakeVideoApi.done: unexpected error:', error);
                    api.errorPic({ error: error.message || 'Unexpected error processing video result' });
                }
            })
            .fail(function (xhr, status, result) {
                try {
                    if (photoboothTools.isCsrfErrorResponse(xhr)) {
                        photoboothTools.handleCsrfMismatch(environment.publicFolders.api + '/capture.php');
                        return;
                    }
                    api.cheese.destroy();
                    if (result === null || result === undefined || typeof result === 'string') {
                        result = { error: result || 'Unexpected error: result is null or undefined' };
                    } else if (!result.error) {
                        result.error = 'Unknown error occurred';
                    }
                    api.errorPic(result);
                } catch (error) {
                    photoboothTools.console.log('Unexpected error in .fail block', error);
                    api.errorPic({ error: error.message || 'An unexpected error occurred during failure handling' });
                }
            });
    };

    api.errorPic = function (data) {
        api.shot.hideCancel();
        api.filmstrip.hide();
        if (!currentCollageFile) {
            // Nothing of this strip is left, and the next guest chooses again.
            api.selectStripDesign();
            api.readyPage.isDone = false;
        }
        setTimeout(function () {
            try {
                api.cheese.destroy();
                api.shutter.destroy();
                setFiltersEnabled(true);

                loaderMessage.empty();
                loaderButtonBar.empty();
                previewVideo.hide();
                videoSensor.hide();
                previewFrameCollage.hide();
                previewFramePicture.hide();
                if (config.video.animation) {
                    videoAnimation.hide();
                }
                loaderMessage.addClass('stage-message--error');
                loaderMessage.append(
                    $('<p>').text(
                        photoboothTools.getTranslation(
                            { disk_full: 'error_disk_full', payment: 'cash_error' }[data.reason] ?? 'error'
                        )
                    )
                );
                photoboothTools.console.log('An error occurred:', data.error);
                if (config.dev.loglevel > 1) {
                    loaderMessage.append($('<p>').text(data.error));
                }
                api.takingPic = false;
                remoteBuzzerClient.inProgress(false);
                photoboothTools.console.logDev('Taking picture in progress: ' + api.takingPic);
            } catch (e) {
                photoboothTools.console.log('errorPic: exception during cleanup:', e);
                api.takingPic = false;
            }

            if (config.dev.reload_on_error) {
                try {
                    loaderMessage.append($('<p>').text(photoboothTools.getTranslation('auto_reload')));
                } catch {
                    // ignore UI update failure
                }
                setTimeout(function () {
                    photoboothTools.reloadPage();
                }, notificationTimeout || 5000);
            } else {
                const reloadButton = $('<button type="button" class="button rotaryfocus">');
                reloadButton.append('<span class="button--icon"><i class="' + config.icons.refresh + '"></i></span>');
                reloadButton.append(
                    '<span class="button--label">' + photoboothTools.getTranslation('reload') + '</span>'
                );
                reloadButton.appendTo(loaderButtonBar).on('click', () => {
                    photoboothTools.reloadPage();
                });
            }
        }, 500);
    };

    // The result is shown once the animation has finished.
    api.processPic = function (result, animation = Promise.resolve()) {
        api.collageIdle.stop();
        api.shot.hideCancel();
        api.filmstrip.hide();
        const collageLayout = api.collageLayout;
        // The ID is still needed for filters, but the next strip starts with a new choice.
        api.isStripDesignChosen = false;
        api.readyPage.isDone = false;
        startTime = new Date().getTime();
        loader.addClass('stage--active');
        startPage.removeClass('stage--active');
        resultPage.removeClass('stage--active');
        api.onlineDownload.stop();
        setFiltersEnabled(false);
        loaderMessage.html(
            '<i class="' +
                config.icons.spinner +
                '"></i><br>' +
                (api.photoStyle === PhotoStyle.COLLAGE
                    ? photoboothTools.getTranslation('busyCollage')
                    : photoboothTools.getTranslation('busy'))
        );

        if (
            (api.photoStyle === PhotoStyle.PHOTO || api.photoStyle === PhotoStyle.CUSTOM) &&
            config.picture.preview_before_processing
        ) {
            const tempImageUrl = environment.publicFolders.tmp + '/' + result.file;
            const preloadImage = new Image();
            preloadImage.onload = () => {
                loader.css('background-image', `url(${tempImageUrl})`);
                loader.addClass('showBackgroundImage');
            };
            preloadImage.src = tempImageUrl;
        }

        const request = {
            method: 'POST',
            url: environment.publicFolders.api + '/applyEffects.php',
            data: {
                file: result.file,
                filter: imgFilter,
                style: api.photoStyle,
                collageLayout,
                collageLimit: api.collageLimit,
                stripDesign: api.stripDesign
            }
        };
        const retries = 2;
        // After a lost connection the same request returns the first result, so it is safe to send it again.
        const send = (attempt = 0) =>
            photoboothTools.ajaxWithCsrf(request).catch((jqXHR, textStatus) => {
                if (jqXHR?.status !== 0 || attempt >= retries) {
                    return $.Deferred().reject(jqXHR, textStatus);
                }
                photoboothTools.console.log('Connection lost while processing. Trying again.');
                const pause = $.Deferred();
                setTimeout(pause.resolve, 1000 + attempt * 2000);

                return pause.then(() => send(attempt + 1));
            });

        send()
            .done(async (data) => {
                api.sendOutbox();
                try {
                    await animation;
                    api.clearLoaderImage();
                    setFiltersEnabled(true);
                    photoboothTools.console.log(api.photoStyle + ' processed', data);
                    endTime = new Date().getTime();
                    totalTime = endTime - startTime;
                    photoboothTools.console.logDev(
                        'Processing ' + api.photoStyle + ' took ' + totalTime + 'ms for filter `' + imgFilter + '`'
                    );
                    photoboothTools.console.logDev('Images:', data.images);

                    if (config.get_request.processed) {
                        const getUrl = config.get_request.server + '/' + api.photoStyle;
                        photoboothTools.getRequest(getUrl);
                    }

                    if (data.error) {
                        api.errorPic(data);
                    } else {
                        photoboothTools.hasUnfinishedStrip = false;
                        api.renderPic(data.file, data.images);
                    }
                } catch (error) {
                    photoboothTools.console.log('processPic.success: unexpected error:', error);
                    api.errorPic({ error: error.message || 'Unexpected error processing picture' });
                }
            })
            .fail(async (jqXHR, textStatus) => {
                if (photoboothTools.isCsrfErrorResponse(jqXHR)) {
                    photoboothTools.handleCsrfMismatch(environment.publicFolders.api + '/applyEffects.php');
                    return;
                }
                await animation;
                api.clearLoaderImage();
                setFiltersEnabled(true);
                api.errorPic({
                    error: 'Request failed: ' + textStatus
                });
            });
    };

    api.processVideo = function (result) {
        startTime = new Date().getTime();

        videoSensor.hide();
        previewVideo.hide();
        videoBackground.hide();
        loader.css('--stage-background', 'var(--background-countdown-color)');
        loaderMessage.html(
            '<i class="' + config.icons.spinner + '"></i><br>' + photoboothTools.getTranslation('busyVideo')
        );

        photoboothTools
            .ajaxWithCsrf({
                method: 'POST',
                url: environment.publicFolders.api + '/applyVideoEffects.php',
                data: {
                    file: result.file
                }
            })
            .done((data) => {
                try {
                    photoboothTools.console.log('video processed', data);
                    endTime = new Date().getTime();
                    totalTime = endTime - startTime;
                    photoboothTools.console.logDev('Processing video took ' + totalTime + 'ms');
                    photoboothTools.console.logDev('Video:', data.file);

                    if (config.get_request.processed) {
                        const getUrl = config.get_request.server + '/video';
                        photoboothTools.getRequest(getUrl);
                    }

                    if (data.error) {
                        api.errorPic(data);
                    } else {
                        // if collage exists: render the result for the collage image and overlay the video over the image
                        const collage = data.file + '-collage.jpg';
                        const filename = data.images.includes(collage) ? collage : data.file;
                        api.renderPic(filename, data.images);
                        const file = environment.publicFolders.images + '/' + data.file;
                        if (!config.video.collage_only) {
                            if (config.video.gif) {
                                resultVideo.attr('src', file);
                            } else {
                                const source = document.createElement('source');
                                source.setAttribute('src', file);
                                source.setAttribute('type', 'video/mp4');
                                resultVideo.append(source);
                                resultVideo.get(0).play();
                            }
                            resultVideo.show();
                            if (config.video.qr) {
                                resultVideoQR.attr(
                                    'src',
                                    environment.publicFolders.api + '/qrcode.php?filename=' + data.file
                                );
                                resultVideoQR.show();
                            }
                        }
                    }
                } catch (error) {
                    photoboothTools.console.log('processVideo.success: unexpected error:', error);
                    api.errorPic({ error: error.message || 'Unexpected error processing video' });
                }
            })
            .fail((jqXHR, textStatus) => {
                if (photoboothTools.isCsrfErrorResponse(jqXHR)) {
                    photoboothTools.handleCsrfMismatch(environment.publicFolders.api + '/applyVideoEffects.php');
                    return;
                }
                api.errorPic({
                    error: 'Request failed: ' + textStatus
                });
            });
    };

    /*
     * QR download with mobile data. The server owns the state and the link, see api/downloadStatus.php.
     * Pages show the code from the start, because it works as soon as the upload is done.
     */
    api.onlineDownload = {
        CHECK_MS: 3000,
        // A code with fewer pixels per module is hard to read for phones, and more does not help on a small screen.
        MIN_MODULE: 5,
        MAX_MODULE: 8,
        // api/qrcode.php draws a long link with this many pixels per module, and the quiet zone belongs to the picture.
        PICTURE_MODULE: 8,
        active: null,
        isOnline: (state) => ['queued', 'uploading', 'delayed', 'synced'].includes(state),
        /**
         * @returns {Promise<{state: string, ends: ?number}>}
         */
        fetchStatus: async function (filename, timeout = 10000) {
            const response = await fetch(
                environment.publicFolders.api + '/downloadStatus.php?file=' + encodeURIComponent(filename),
                { cache: 'no-store', credentials: 'same-origin', signal: AbortSignal.timeout(timeout) }
            );
            if (!response.ok) {
                throw new Error('HTTP ' + response.status);
            }

            return response.json();
        },
        /**
         * Asks for the state until the strip is online or has no download.
         *
         * @param {Function} isLeft True when nobody looks at this strip any more
         * @param {Function} onChange Gets the answer, or null if the booth did not answer
         * @returns {Function} Stops it
         */
        watch: function (filename, isLeft, onChange) {
            let timer;
            let isStopped = false;
            const check = async () => {
                if (isStopped || isLeft()) {
                    return;
                }
                let status = null;
                try {
                    status = await this.fetchStatus(filename);
                } catch (error) {
                    photoboothTools.console.log('The state of the download is unknown.', String(error));
                }
                if (isStopped || isLeft()) {
                    return;
                }
                onChange(status);
                if (status === null || (this.isOnline(status.state) && status.state !== 'synced')) {
                    timer = setTimeout(check, this.CHECK_MS);
                }
            };
            check();

            return () => {
                isStopped = true;
                clearTimeout(timer);
            };
        },
        /**
         * The code with its texts. onLoad is called when the picture of the code is there.
         */
        createCard: function (filename, onLoad) {
            const translate = (key) => photoboothTools.getTranslation(key);
            const create = (tag, name, text = '') => {
                const element = document.createElement(tag);
                element.className = 'download-code__' + name;
                element.textContent = text;

                return element;
            };
            const element = document.createElement('section');
            element.className = 'download-code';
            const title = create('h2', 'title', translate('qr_online_title'));
            const image = create('img', 'image');
            image.alt = translate('qr_online_alt');
            const state = create('p', 'state');
            state.setAttribute('role', 'status');
            const texts = create('div', 'texts');
            texts.append(title, create('p', 'hint', translate('qr_online_hint')), state);
            element.append(texts, image);

            let retry;
            const load = () => {
                image.src =
                    environment.publicFolders.api +
                    '/qrcode.php?filename=' +
                    encodeURIComponent(filename) +
                    '&t=' +
                    Date.now();
            };
            image.addEventListener('load', () => onLoad());
            image.addEventListener('error', () => {
                retry = setTimeout(load, this.CHECK_MS);
            });
            load();

            return {
                element,
                texts,
                image,
                show: (status) => {
                    const date = new Date((status.ends ?? 0) * 1000);
                    const text = {
                        synced: translate('qr_online_until').replace(
                            '%s',
                            date.toLocaleDateString([], { month: 'long', day: 'numeric' })
                        ),
                        delayed: translate('qr_online_later')
                    }[status.state];
                    const message = text ?? translate('qr_online_soon');
                    element.dataset.state = status.state;
                    // Screen readers read only real changes.
                    if (state.textContent !== message) {
                        state.textContent = message;
                    }
                },
                stop: () => clearTimeout(retry)
            };
        },
        /**
         * Gives every module of the code the same whole number of screen pixels, also with display scaling.
         *
         * @param {number} space Free CSS pixels for the code with its quiet zone
         * @returns {boolean} False if the code would be too small
         */
        resize: function (image, space) {
            const modules = image.naturalWidth / this.PICTURE_MODULE;
            const ratio = window.devicePixelRatio || 1;
            const largest = Math.min(this.MAX_MODULE, Math.max(6, window.innerHeight / 140));
            const pixels = Math.max(1, Math.floor(Math.min(largest, space / modules) * ratio + 0.001));
            image.style.width = (modules * pixels) / ratio + 'px';

            return pixels / ratio >= this.MIN_MODULE - 0.001;
        },
        // On the result page, next to the strip. Without enough space, a button opens it.
        start: function (filename, picture, onOff) {
            this.stop();
            const inner = resultPage.find('.stage-result').get(0);
            if (!inner) {
                return;
            }
            const panel = inner.querySelector('.stage-result__panel');
            const pictureArea = inner.querySelector('.stage-result__picture');
            let wasShown = false;
            let status = null;
            let card = null;
            let button = null;
            let copy = null;

            const layout = () => {
                if (!card?.image.naturalWidth || !resultPage.hasClass('stage--active')) {
                    return;
                }
                const { element, image } = card;
                const style = getComputedStyle(inner);
                const gap = parseFloat(style.columnGap) || 0;
                const width = inner.clientWidth - parseFloat(style.paddingLeft) - parseFloat(style.paddingRight);
                const height = inner.clientHeight - parseFloat(style.paddingTop) - parseFloat(style.paddingBottom);
                const isWide = window.innerWidth > window.innerHeight;
                const getStripX = () => pictureArea.offsetLeft + pictureArea.offsetWidth / 2;
                const isNew = !element.isConnected;
                const stripX = getStripX();
                resultPage.attr('data-download', 'code');
                pictureArea.after(element);
                image.style.width = (image.naturalWidth / this.PICTURE_MODULE) * this.MIN_MODULE + 'px';
                const panelStyle = panel ? getComputedStyle(panel) : null;
                const panelWidth = panel
                    ? panel.offsetWidth + parseFloat(panelStyle.marginLeft) + parseFloat(panelStyle.marginRight) + gap
                    : 0;
                // A strip keeps its full height. Wider pictures get smaller.
                const pictureWidth = Math.min((height * picture.width) / picture.height, width * 0.24);
                const space = Math.min(
                    width - panelWidth - pictureWidth - gap,
                    height - (element.offsetHeight - image.offsetHeight)
                );
                if (isWide && this.resize(image, space)) {
                    button?.remove();
                    button = null;
                    if (isNew) {
                        api.motion.moveStrip(stripX - getStripX());
                        api.motion.showAfterStrip(element);
                    }

                    return;
                }
                element.remove();
                resultPage.attr('data-download', 'button');
                if (!button) {
                    button = photoboothTools.button.create('qr_online_button', config.icons.qr ?? 'fa fa-qrcode');
                    button.type = 'button';
                    button.classList.add('button--secondary', 'download-code-button');
                    button.addEventListener('click', () => this.open(filename, status));
                    const main = inner.querySelector('.stage-result__main');
                    const more = main?.querySelector('.stage-result__more');
                    if (more) {
                        more.before(button);
                    } else {
                        (main ?? inner).append(button);
                    }
                }
            };
            const removeCode = () => {
                card?.stop();
                card?.element.remove();
                card = null;
                button?.remove();
                button = null;
                resultPage.removeAttr('data-download');
            };
            const stopWatching = this.watch(
                filename,
                () => {
                    const isShown = resultPage.hasClass('stage--active');
                    wasShown ||= isShown;

                    return api.filename !== filename || (wasShown && !isShown);
                },
                (answer) => {
                    // Without an answer, the last known state stays.
                    if (answer === null) {
                        return;
                    }
                    status = answer;
                    if (!this.isOnline(status.state)) {
                        removeCode();
                        this.closeDialog();
                        if (status.state === 'off') {
                            onOff();
                        } else {
                            resultPage.attr('data-download', 'none');
                        }

                        return;
                    }
                    document.getElementById('resultQR')?.remove();
                    card ??= this.createCard(filename, layout);
                    card.show(status);
                    copy?.show(status);
                }
            );
            window.addEventListener('resize', layout);
            this.active = {
                layout,
                createCopy: (onLoad) => {
                    if (!card) {
                        return null;
                    }
                    copy = this.createCard(filename, onLoad);
                    copy.show(status);

                    return copy;
                },
                stop: () => {
                    stopWatching();
                    window.removeEventListener('resize', layout);
                    removeCode();
                }
            };
        },
        // The page is on the screen now, so sizes can be measured.
        layout: function () {
            this.active?.layout();
        },
        // The same code for another page. Null if this picture has none.
        createCopy: function (onLoad) {
            return this.active?.createCopy(onLoad) ?? null;
        },
        stop: function () {
            this.active?.stop();
            this.active = null;
            resultPage.removeAttr('data-download');
            this.closeDialog();
        },
        dialog: null,
        closeDialog: function () {
            this.dialog?.close();
        },
        // The code as large as the screen allows
        open: function (filename, status) {
            this.closeDialog();
            const dialog = document.createElement('dialog');
            dialog.className = 'dialog rotarygroup download-dialog';
            dialog.setAttribute('aria-label', photoboothTools.getTranslation('qr_online_title'));
            const layout = () => {
                const isWide = window.innerWidth > window.innerHeight;
                dialog.classList.toggle('download-dialog--wide', isWide);
                const margin = 32;
                this.resize(
                    card.image,
                    isWide
                        ? Math.min(window.innerHeight - margin, window.innerWidth - margin - 320)
                        : Math.min(window.innerWidth - margin, window.innerHeight - margin - 260)
                );
            };
            const card = this.createCard(filename, layout);
            card.show(status);
            const closeButton = photoboothTools.button.create('close', 'fa fa-times', 'default', 'dialog-');
            closeButton.type = 'button';
            closeButton.addEventListener('click', () => dialog.close());
            card.texts.append(closeButton);
            dialog.append(card.element);
            document.body.append(dialog);
            window.addEventListener('resize', layout);
            dialog.addEventListener('close', () => {
                stopWatching();
                card.stop();
                window.removeEventListener('resize', layout);
                dialog.remove();
                if (this.dialog === dialog) {
                    this.dialog = null;
                }
            });
            // A tap next to the window closes it, like the filter menu.
            dialog.addEventListener('click', (event) => {
                if (event.target === dialog) {
                    dialog.close();
                }
            });
            this.dialog = dialog;
            dialog.showModal();
            const stopWatching = this.watch(
                filename,
                () => !dialog.open,
                (answer) => {
                    if (answer && this.isOnline(answer.state)) {
                        card.show(answer);
                    } else if (answer) {
                        dialog.close();
                    }
                }
            );
        }
    };

    let qrRequest = 0;

    api.showQrCode = async function (filename) {
        if (!config.qr.enabled) {
            return;
        }

        // A second tap must not open a second code.
        const request = ++qrRequest;
        const status = await api.onlineDownload.fetchStatus(filename, 3000).catch(() => ({ state: 'off' }));
        if (request !== qrRequest || status.state === 'canceled') {
            return;
        }
        if (api.onlineDownload.isOnline(status.state)) {
            api.onlineDownload.open(filename, status);

            return;
        }

        photoboothTools.modal.open();
        const body = photoboothTools.modal.element.querySelector('.modal-body');

        const addWarning = () => {
            if (config.qr.local_only) {
                const warning = document.createElement('p');
                warning.className = 'qr-warning';
                warning.textContent = photoboothTools.getTranslation('qr_local_only');
                body.appendChild(warning);
            }
        };

        if (config.webserver.wifi_qr && config.webserver.ssid) {
            const codes = document.createElement('div');
            codes.className = 'qr-codes';
            [
                ['type=wifi', 'qr_join_wifi', config.webserver.ssid],
                ['filename=' + filename, 'qr_open_photo', '']
            ].forEach(([query, label, detail]) => {
                const code = document.createElement('figure');
                const caption = document.createElement('figcaption');
                caption.textContent = photoboothTools.getTranslation(label);
                const image = document.createElement('img');
                image.src = environment.publicFolders.api + '/qrcode.php?' + query;
                image.alt = caption.textContent;
                const name = document.createElement('b');
                name.textContent = detail;
                code.append(caption, image, name);
                codes.append(code);
            });
            body.appendChild(codes);
            addWarning();
            if (config.qr.custom_text) {
                const text = document.createElement('p');
                text.innerHTML = config.qr.text;
                body.appendChild(text);
            }

            return;
        }

        const image = document.createElement('img');
        image.src = environment.publicFolders.api + '/qrcode.php?filename=' + filename;
        body.appendChild(image);

        const qrHelpText = config.qr.custom_text
            ? config.qr.text
            : photoboothTools.getTranslation('qrHelp') + '<br><b>' + config.webserver.ssid + '</b>';
        const text = document.createElement('p');
        text.innerHTML = qrHelpText;
        body.appendChild(text);
        addWarning();
    };

    // Guests pay before the first photo and can buy more prints on the result page, see cash.js.
    api.cash = {
        isUsedUp: false,
        isOn: () => typeof boothCash !== 'undefined',
        getPage: () => {
            let page = 'photos';
            if (api.unfinishedStrip.isOpen()) {
                page = 'question';
            } else if (resultPage.hasClass('stage--active') && !api.takingPic && !api.thanksPage.isOpen) {
                page = 'result';
            } else if (startPage.hasClass('stage--active') && api.stripMenu.isBeforeStrip()) {
                page = 'start';
            }

            return { page, camera: !photoboothPreview.state?.error };
        },
        start: function () {
            if (!this.isOn()) {
                return;
            }
            boothCash.start(this.getPage, () => {
                api.screensaver.hide();
                api.screensaver.resetTimer();
                if (resultPage.hasClass('stage--active')) {
                    api.resetTimeOut();
                    api.printLimit.update();
                }
            });
        },
        // Returns true if guests have to pay first. The server checks it again before the first photo.
        intercept: function (retry) {
            if (!this.isOn() || retry > 0 || currentCollageFile || api.nextCollageNumber) {
                return false;
            }
            const isLeaving = resultPage.hasClass('stage--active') && this.isUsedUp;
            if (!isLeaving && (!startPage.hasClass('stage--active') || boothCash.isPaid())) {
                return false;
            }
            remoteBuzzerClient.inProgress(false);
            if (isLeaving) {
                photoboothTools.reloadPage(false, { endPrintSession: true });
            } else {
                api.screensaver.hide();
                boothCash.attention();
            }

            return true;
        }
    };

    // Turns the print button off and says why once the guest has made all prints.
    api.printLimit = {
        show: ({ remaining, reason }) => {
            const isReached = reason === 'session_limit' && remaining === 0;
            if (api.cash.isOn()) {
                boothCash.setRemaining(remaining);
                // For Retake, which needs a new payment then
                api.cash.isUsedUp = isReached;
            }
            buttonPrint.prop('disabled', isReached);
            resultPage.find('.print-limit').prop('hidden', !isReached);
        },
        update: async function () {
            if (config.print.session_limit > 0 || api.cash.isOn()) {
                const usage = await photoboothTools.getPrintUsage();
                if (usage) {
                    this.show(usage);
                }
            }
        }
    };

    document.addEventListener('photobooth:print', ({ detail }) => api.printLimit.show(detail));

    api.renderPic = function (filename, files) {
        api.filename = filename;

        const shouldAutoPrint = config.print.auto && !photoboothTools.isVideoFile(filename);
        const currentAutoPrint = autoPrint;
        const printResult = () => {
            if (currentAutoPrint.done) {
                return;
            }
            currentAutoPrint.done = true;
            // Leaving the page waits for this job.
            photoboothTools.printJob = new Promise((resolve) => {
                setTimeout(() => {
                    if (currentAutoPrint.deleted === filename) {
                        resolve();

                        return;
                    }
                    const isLeft = api.filename !== filename;
                    resolve(
                        photoboothTools.printImage(filename, 1, () => remoteBuzzerClient.inProgress(false), {
                            // Guests may already be posing for the next strip.
                            quiet: api.takingPic || isLeft
                        })
                    );
                }, config.print.auto_delay);
            });
        };
        if (shouldAutoPrint) {
            printResult();
        }

        buttonPrint.off('click').on('click', async (event) => {
            event.preventDefault();
            event.stopPropagation();

            if (buttonPrint.prop('disabled') || photoboothTools.isPrinting) {
                return;
            }
            const copies = await photoboothTools.chooseCopies();

            if (copies && !isNaN(copies)) {
                photoboothTools.printImage(filename, copies, () => {
                    remoteBuzzerClient.inProgress(false);
                    buttonPrint.trigger('blur');
                    api.thanksPage.openAfterPrint(filename);
                });
            }
        });

        resultPage
            .find('[data-command="qrbtn"]')
            .off('click')
            .on('click', (event) => {
                event.preventDefault();
                api.showQrCode(filename);
            });

        let deletePending = false;
        resultPage
            .find('.deletebtn')
            .off('click')
            .on('click', async (ev) => {
                ev.preventDefault();
                if (deletePending) {
                    return;
                }
                deletePending = true;

                const really = config.delete.no_request
                    ? true
                    : await photoboothTools.confirm(
                          filename + ' ' + photoboothTools.getTranslation('really_delete_image')
                      );
                if (!really || api.filename !== filename || resultPage.attr('data-img') !== filename) {
                    deletePending = false;
                    buttonDelete.trigger('blur');
                    return;
                }
                autoPrint.deleted = filename;
                api.onlineDownload.stop();
                resultPage.attr('data-download', 'none');
                files.forEach(function (file, index, array) {
                    photoboothTools.console.logDev('Index:', index);
                    photoboothTools.console.logDev('Array:', array);
                    api.deleteImage(file, () => {
                        return;
                    });
                });
                setTimeout(function () {
                    photoboothTools.reloadPage(false, { endPrintSession: true });
                }, notificationTimeout);
            });

        const isVideo = photoboothTools.isVideoFile(filename);
        const imageUrl = isVideo
            ? environment.publicFolders.api + '/qrcode.php?filename=' + filename
            : environment.publicFolders.images + '/' + filename + '?filter=' + imgFilter;

        const showLocalCode = () => {
            // Phones cannot open links to localhost.
            if (config.qr.enabled && config.qr.result != 'hidden' && !config.qr.local_only) {
                if (document.getElementById('resultQR')) {
                    document.getElementById('resultQR').remove();
                }
                const qrWrapper = document.createElement('div');
                qrWrapper.id = 'resultQR';
                qrWrapper.setAttribute('class', 'stage-code ' + config.qr.result);

                const qrResultImage = document.createElement('img');
                qrResultImage.addEventListener('load', () => {
                    api.motion.showAfterStrip(qrWrapper);
                    resultPage.find('.stage-result__picture').append(qrWrapper);
                });

                qrResultImage.src = environment.publicFolders.api + '/qrcode.php?filename=' + filename;
                qrResultImage.alt = 'QR-Code';
                qrResultImage.classList.add('stage-code__image');
                qrWrapper.append(qrResultImage);

                const qrShortText = config.qr.short_text;
                if (qrShortText && qrShortText.length > 0) {
                    const qrCaption = document.createElement('p');
                    qrCaption.classList.add('stage-code__caption');
                    qrCaption.textContent = qrShortText;
                    qrWrapper.append(qrCaption);
                }
            }
        };

        const preloadImage = new Image();
        preloadImage.onload = () => {
            preloadImage.onload = null;
            preloadImage.onerror = null;
            startPage.removeClass('stage--active');

            resultPage.css({
                '--stage-background-image': `url(${imageUrl})`,
                '--picture-ratio': preloadImage.naturalWidth / preloadImage.naturalHeight || 1
            });
            resultPage.attr('data-img', filename);
            resultPage.addClass('stage--active');
            api.printLimit.update();

            loader.removeClass('stage--active showBackgroundImage');
            loader.css('background-image', '');

            api.onlineDownload.layout();

            if (!$('.sidenav.sidenav--open').length) {
                rotaryController.focusSet(resultPage);
            }

            if (!isVideo) {
                api.addImage(filename, preloadImage);
            }
        };

        preloadImage.onerror = () => {
            api.errorPic({ error: 'Failed to load result image: ' + filename });
        };
        preloadImage.src = imageUrl;
        api.onlineDownload.start(filename, preloadImage, showLocalCode);

        api.takingPic = false;
        remoteBuzzerClient.inProgress(false);
        photoboothTools.console.logDev('Taking picture in progress: ' + api.takingPic);

        api.resetTimeOut();

        if (config.commands.preview && !config.preview.bsm) {
            photoboothTools.console.logDev('Preview: core: start video from api.renderPic');
            photoboothPreview.startVideo(CameraDisplayMode.INIT);
        }

        if (config.commands.post_photo) {
            api.shellCommand('post-command', filename);
        }

        api.screensaver.resetTimer();
    };

    api.addImage = function (imageName, loadedImage) {
        if (!config.gallery.enabled) {
            return;
        }
        const imageUrl = environment.publicFolders.images + '/' + imageName;
        const useThumb = config.gallery.use_thumb;
        const thumbUrl = useThumb ? environment.publicFolders.thumbs + '/' + imageName : imageUrl;
        const load = Symbol();
        pendingGalleryImages.set(imageName, load);

        loadThumbnail(loadedImage);

        function finishLoad() {
            if (pendingGalleryImages.get(imageName) !== load) {
                return false;
            }
            pendingGalleryImages.delete(imageName);
            return true;
        }

        function loadThumbnail(image) {
            if (!useThumb) {
                appendGalleryImage(image, image);
                return;
            }

            const thumbnail = new Image();
            thumbnail.addEventListener('load', () => appendGalleryImage(image, thumbnail), { once: true });
            thumbnail.addEventListener('error', finishLoad, { once: true });
            thumbnail.src = thumbUrl;
        }

        function appendGalleryImage(image, thumbnail) {
            if (!finishLoad()) {
                return;
            }
            let bigSizeW = image.width;
            let bigSizeH = image.height;
            const bigSize = bigSizeW + 'x' + bigSizeH;
            const maxSizeW = config.gallery.picture_width || 800;
            const maxSizeH = config.gallery.picture_height || 600;

            // Calculate PSWP dimensions to max 800x600 while keeping aspect ratio
            let aspectRatio = bigSizeW / bigSizeH;
            if (aspectRatio >= 1) {
                // Landscape or square
                if (bigSizeW > maxSizeW) {
                    bigSizeW = maxSizeW;
                    bigSizeH = Math.round(bigSizeW / aspectRatio);
                } else if (bigSizeH > maxSizeH) {
                    bigSizeH = maxSizeH;
                    bigSizeW = Math.round(bigSizeH * aspectRatio);
                }
            } else {
                // Portrait
                if (bigSizeH > maxSizeH) {
                    bigSizeH = maxSizeH;
                    bigSizeW = Math.round(bigSizeH * aspectRatio);
                } else if (bigSizeW > maxSizeW) {
                    bigSizeW = maxSizeW;
                    bigSizeH = Math.round(bigSizeW / aspectRatio);
                }
            }

            const linkElement = $('<a>').html(thumbnail);

            linkElement.attr('class', 'gallery-list-item rotaryfocus');
            linkElement.attr('data-size', bigSize);
            linkElement.attr('data-pswp-width', bigSizeW);
            linkElement.attr('data-pswp-height', bigSizeH);
            linkElement.attr('href', imageUrl);
            linkElement.attr('data-med', thumbUrl);
            linkElement.attr('data-med-size', thumbnail.width + 'x' + thumbnail.height);

            const galleryHref = linkElement.prop('href');
            const existingTiles = galimages.children('a').filter((_, tile) => tile.href === galleryHref);
            if (existingTiles.length) {
                existingTiles.first().replaceWith(linkElement);
                existingTiles.slice(1).remove();
            } else if (config.gallery.newest_first) {
                linkElement.prependTo(galimages);
            } else {
                linkElement.appendTo(galimages);
            }

            galimages.children().not('a').remove();
        }
    };

    api.openGallery = function () {
        if (config.gallery.scrollbar) {
            gallery.addClass('scrollbar');
        }

        gallery.addClass('gallery--open');
        photoboothTools.refreshGalleryPrintCount();

        startGalleryAutoClose();

        setTimeout(() => {
            gallery.find('.gallery__inner').show();
            rotaryController.focusSet(gallery);
        }, 300);
    };

    api.closeGallery = function () {
        const wasOpen = gallery.hasClass('gallery--open');
        stopGalleryAutoClose();

        if (wasOpen) {
            photoboothTools.modal.close();
            document.querySelectorAll('dialog.dialog[open]:not(.print-pin-dialog)').forEach((dialog) => {
                dialog.dispatchEvent(new Event('cancel'));
            });
        }

        if (typeof globalGalleryHandle !== 'undefined') {
            if (globalGalleryHandle.pswp) {
                globalGalleryHandle.pswp.close();
            }
        }

        gallery.find('.gallery__inner').hide();
        gallery.removeClass('gallery--open');
        // Guests who only printed from the gallery have no "Done" button.
        if (wasOpen && config.print.from_gallery && startPage.hasClass('stage--active')) {
            photoboothTools.endPrintSession();
        }

        if (resultPage.is(':visible')) {
            rotaryController.focusSet(resultPage);
        } else if (startPage.is(':visible')) {
            rotaryController.focusSet(startPage);
        }
    };

    api.deleteImage = function (imageName, cb, { stayOnPage = false } = {}) {
        const reloadMsg = stayOnPage ? '' : '</br>' + photoboothTools.getTranslation('auto_reload');
        const errorMsg = photoboothTools.getTranslation('error') + reloadMsg;
        $.ajax({
            url: environment.publicFolders.api + '/deletePhoto.php',
            method: 'POST',
            data: {
                file: imageName,
                [csrf.key]: csrf.token
            },
            success: (data) => {
                const deletedImages = data.deletedImages ?? (data.success ? [imageName] : []);
                deletedImages.forEach((filename) => pendingGalleryImages.delete(filename));
                if (data.success) {
                    const msg = data.file + ' ' + photoboothTools.getTranslation('deleted_successfully') + reloadMsg;
                    photoboothTools.console.log('Deleted ' + data.file);
                    api.sendOutbox();
                    photoboothTools.overlay.showSuccess(msg);
                } else {
                    photoboothTools.console.log('Error while deleting ' + data.file);
                    photoboothTools.console.log('Failed: ' + data.failed);
                    photoboothTools.overlay.showError(errorMsg);
                }
                setTimeout(() => photoboothTools.overlay.close(), notificationTimeout);
                cb(data);
            },
            error: (jqXHR, textStatus) => {
                photoboothTools.console.log('Error while deleting image: ', textStatus);
                photoboothTools.overlay.showError(errorMsg);
                if (stayOnPage) {
                    setTimeout(() => photoboothTools.overlay.close(), notificationTimeout);
                    cb({ success: false });
                } else {
                    setTimeout(() => photoboothTools.reloadPage(), notificationTimeout);
                }
            }
        });
    };

    $('.imageFilter').on('click', function (e) {
        e.preventDefault();
        api.navbar.toggle();
    });

    $('.sidenav-list-item[data-filter]').on('click', function () {
        if (isProcessingEffects) {
            photoboothTools.console.logDev('Ignoring filter click: processing in progress.');
            return;
        }
        filternav.find('.sidenav-list-item--active').removeClass('sidenav-list-item--active');
        $(this).addClass('sidenav-list-item--active');

        imgFilter = $(this).data('filter');
        const result = { file: resultPage.attr('data-img') };

        photoboothTools.console.logDev('Applying filter: ' + imgFilter, result);

        api.processPic(result);

        rotaryController.focusSet(filternav);
    });

    $('.takePic, .newpic').on('click', function (e) {
        e.preventDefault();
        api.thrill(PhotoStyle.PHOTO);
        $(this).trigger('blur');
    });

    $('.takeCollage, .newcollage').on('click', function (e) {
        e.preventDefault();
        if (api.stripMenu.isBeforeStrip() && api.stripMenu.update(() => $(this).trigger('click'))) {
            return;
        }
        if (
            config.collage.enabled &&
            config.collage.allow_selection &&
            api.stripDesigns.length === 0 &&
            $('#collageSelectorModal').length
        ) {
            $('#collageSelectorModal').data('pending-start', true);
            $('#collageSelectorModal').removeClass('hidden').attr('aria-hidden', 'false');
            $(this).trigger('blur');
            return;
        }
        api.thrill(PhotoStyle.COLLAGE);
        $(this).trigger('blur');
    });

    $('.takeCustom, .newcustom').on('click', function (e) {
        e.preventDefault();
        api.thrill(PhotoStyle.CUSTOM);
        $(this).trigger('blur');
    });

    $('.takeVideo, .newVideo').on('click', function (e) {
        e.preventDefault();
        api.thrill(PhotoStyle.VIDEO);
        $(this).trigger('blur');
    });

    $('[data-command="sidenav-close"]').on('click', function (e) {
        e.preventDefault();
        api.navbar.close();
        rotaryController.focusSet(resultPage);
    });

    $('.gallery-button, .gallerybtn').on('click', function (e) {
        e.preventDefault();
        api.navbar.close();
        api.openGallery($(this));
    });

    $('[data-command="gallery__refresh"]').on('click', function (e) {
        e.preventDefault();
        photoboothTools.reloadPage();
    });

    $('[data-command="gallery__close"]').on('click', function (e) {
        e.preventDefault();
        api.closeGallery();
    });

    resultPage.on('click', function () {
        if (!filternav.hasClass('sidenav--open')) {
            rotaryController.focusSet(resultPage);
        }
    });

    $('.homebtn').on('click', function (e) {
        e.preventDefault();
        e.stopPropagation();

        // After an automatic print, guests see it when they leave.
        if (api.thanksPage.openAfterPrint(api.filename)) {
            return;
        }
        photoboothTools.reloadPage(false, { endPrintSession: true });
        rotaryController.focusSet(startPage);
    });

    if (screensaverEnabled) {
        $(document).on('click touchstart keydown mousemove', function () {
            api.screensaver.resetTimer();
        });

        screensaverOverlay.on('click touchstart', function (e) {
            e.preventDefault();
            api.screensaver.resetTimer();
        });
    }

    $('.cups-button').on('click', function (ev) {
        ev.preventDefault();

        const url = `http://${location.hostname}:631/jobs/`;
        const features = 'width=1024,height=600,left=0,top=0,screenX=0,screenY=0,resizable=NO,scrollbars=NO';

        window.open(url, 'newwin', features);
    });

    $('.print-unlock-button').on('click', async function (e) {
        e.preventDefault();
        const requiresPin = config.print.unlock_requires_pin;
        const notice = config.print.unlock_notice;
        if (!requiresPin && notice && !(await photoboothTools.confirm(notice))) {
            return;
        }

        const pin = requiresPin ? await photoboothTools.askPrintUnlockPin(notice) : '';
        if (pin === null) {
            return;
        }

        photoboothTools.overlay.showWaiting(photoboothTools.getTranslation('wait_message'));
        try {
            const data = await photoboothTools.ajaxWithCsrf({
                method: 'POST',
                url: environment.publicFolders.api + '/printDB.php',
                data: { action: 'unlockPrint', pin }
            });
            if (data.success) {
                photoboothTools.overlay.showSuccess(photoboothTools.getTranslation('success'));
                $(this).addClass('hidden');
                if (gallery.hasClass('gallery--open')) {
                    photoboothTools.refreshGalleryPrintCount();
                }
            } else {
                photoboothTools.overlay.showError(photoboothTools.getTranslation('error'));
            }
        } catch (xhr) {
            const error = xhr.responseJSON?.error;
            const pinErrors = ['print_unlock_pin_invalid', 'print_unlock_pin_throttled'];
            photoboothTools.overlay.showError(
                photoboothTools.getTranslation(pinErrors.includes(error) ? error : 'error')
            );
        }
        setTimeout(() => photoboothTools.overlay.close(), 2000);
    });

    api.handleButtonPressWhileTakingPic = function () {
        if (api.nextCollageNumber > 0) {
            const btnCollageNext = $('#btnCollageNext');
            const btnCollageProcess = $('#btnCollageProcess');
            if (btnCollageNext.length) {
                photoboothTools.console.logDev('Next collage image triggered by keypress.');
                btnCollageNext.trigger('click');
            } else if (btnCollageProcess.length) {
                photoboothTools.console.logDev('Processing collage triggered by keypress.');
                btnCollageProcess.trigger('click');
            } else {
                photoboothTools.console.logDev('Taking picture already in progress!');
            }
        } else {
            photoboothTools.console.logDev('Taking picture already in progress!');
        }
    };

    $(document).on('keyup', function (ev) {
        // This key opens the notice, so it must not start a photo, too.
        if (ev.key === ' ' && ev.target.id === 'btnPrivacy') {
            return;
        }

        if (api.isTimeOutPending()) {
            if (typeof onStandaloneGalleryView !== 'undefined' || startPage.is(':visible')) {
                clearTimeout(timeOut);
                photoboothTools.console.logDev('Timeout for auto reload cleared.');
            } else {
                api.resetTimeOut();
            }
        }

        if (api.thanksPage.isOpen) {
            api.thanksPage.onKeyUp(ev);

            return;
        }

        if (api.readyPage.isOpen) {
            api.readyPage.onKeyUp(ev);

            return;
        }

        if (config.selfie_mode || api.stripMenu.isOpen) {
            return;
        }

        if (typeof onStandaloneGalleryView === 'undefined') {
            if (
                (config.picture.key && parseInt(config.picture.key, 10) === ev.keyCode) ||
                (config.collage.key && parseInt(config.collage.key, 10) === ev.keyCode) ||
                (config.custom.key && parseInt(config.custom.key, 10) === ev.keyCode)
            ) {
                if (api.takingPic) {
                    api.handleButtonPressWhileTakingPic();

                    return;
                }
                api.closeGallery();
            } else if (config.print.from_result && config.print.key && parseInt(config.print.key, 10) === ev.keyCode) {
                if (photoboothTools.isPrinting) {
                    photoboothTools.console.log('Printing already in progress!');
                } else {
                    buttonPrint.trigger('click');
                }

                return;
            } else {
                return;
            }

            // picture
            if (config.picture.key && parseInt(config.picture.key, 10) === ev.keyCode) {
                if (config.picture.enabled) {
                    api.thrill(PhotoStyle.PHOTO);
                } else {
                    photoboothTools.console.logDev(
                        'Picture key pressed, but taking pictures disabled. Please enable picture in your config.'
                    );
                }
            }

            // collage
            if (config.collage.key && parseInt(config.collage.key, 10) === ev.keyCode) {
                if (config.collage.enabled) {
                    api.thrill(PhotoStyle.COLLAGE);
                } else {
                    photoboothTools.console.logDev(
                        'Collage key pressed, but Collage disabled. Please enable collage in your config.'
                    );
                }
            }

            // custom
            if (config.custom.key && parseInt(config.custom.key, 10) === ev.keyCode) {
                if (config.custom.enabled) {
                    api.thrill(PhotoStyle.CUSTOM);
                } else {
                    photoboothTools.console.logDev(
                        'Custom key pressed, but custom action disabled. Please enable custom action in your config.'
                    );
                }
            }
        }
    });

    $(document).on('click', function () {
        if (api.isTimeOutPending()) {
            if (typeof onStandaloneGalleryView !== 'undefined' || startPage.is(':visible')) {
                clearTimeout(timeOut);
                photoboothTools.console.logDev('Timeout for auto reload cleared.');
            } else {
                api.resetTimeOut();
            }
        }
    });

    // Disable Right-Click
    if (config.dev.loglevel > 0) {
        $(this).on('contextmenu', function (e) {
            e.preventDefault();
        });
    }

    if (typeof onStandaloneGalleryView === 'undefined' && config.collage.enabled && config.collage.allow_selection) {
        const collageModal = $('#collageSelectorModal');
        const closeBtn = $('#collageSelectorClose');
        const optionButtons = $('.collageSelector__option');

        // Move modal to body so it isn't hidden by stage visibility
        if (collageModal.length) {
            $('body').append(collageModal.detach());
        }

        const setSelection = (layout, limit) => {
            api.collageLayout = layout;
            api.collageLimit = parseInt(limit, 10);
        };

        const closeModal = () => {
            collageModal.addClass('hidden');
            collageModal.attr('aria-hidden', 'true');
        };

        closeBtn.on('click', closeModal);

        optionButtons.on('click', function () {
            const button = $(this);
            setSelection(button.attr('data-layout'), button.data('limit'));
            closeModal();
            api.thrill(PhotoStyle.COLLAGE);
        });
    }

    previewVideo.on('loadedmetadata', function (ev) {
        const videoEl = ev.target;
        api.filmstrip.setRatio(videoEl.videoWidth, videoEl.videoHeight);
        let newWidth = videoEl.offsetWidth;
        let newHeight = videoEl.offsetHeight;
        if (config.preview.style === PreviewStyle.SCALE_DOWN.valueOf()) {
            newWidth = videoEl.videoWidth;
            newHeight = videoEl.videoHeight;
        }
        if (newWidth !== 0 && newHeight !== 0) {
            previewFramePicture.css({ width: newWidth, height: newHeight });
            previewFrameCollage.css({ width: newWidth, height: newHeight });
        }
    });

    return api;
})();

$(function () {
    photoBooth.init();
});
