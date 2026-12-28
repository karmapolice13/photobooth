/* eslint n/no-unsupported-features/node-builtins: "off" */
/* globals initPhotoSwipeFromDOM initRemoteBuzzerFromDOM processChromaImage remoteBuzzerClient rotaryController globalGalleryHandle photoboothTools photoboothPreview virtualKeyboard csrf */

/* global createScreensaver staffPanel */
const photoBooth = (function () {
    const PhotoStyle = {
            PHOTO: 'photo',
            COLLAGE: 'collage',
            CHROMA: 'chroma',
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
        chromaFile = '',
        currentCollageFile = '',
        imgFilter = config.filters.defaults,
        isProcessingEffects = false,
        // The finished picture is printed by itself only once, also after a filter, an AI style, or a deletion.
        autoPrint = { done: false, deleted: null },
        command,
        startTime,
        endTime,
        totalTime;

    api.takingPic = false;
    api.nextCollageNumber = 0;
    api.chromaimage = '';
    api.filename = '';
    api.photoStyle = '';
    api.collageLayout = config.collage.layout;
    api.collageLimit = config.collage.limit;
    // Strip designs from the server. The ID goes with every photo, and the server decides what it means.
    api.stripDesigns = config.strip_designs ?? [];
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
                currentCollageFile = '';
                api.nextCollageNumber = 0;
                loaderButtonBar.empty();
                api.processPic(result);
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

            this.restart = () => {
                clearInterval(this.timer);
                const end = performance.now() + config.collage.review_time * 1000;
                const update = () => {
                    const remaining = Math.ceil((end - performance.now()) / 1000);
                    if (remaining <= 0) {
                        done();
                    } else {
                        timer.text(photoboothTools.getTranslation('collage_review_timer') + ' ' + remaining);
                    }
                };
                this.timer = setInterval(update, 250);
                update();
            };
            this.restart();
            loaderButtonBar.before(this.element);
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

    $(document).on('pointerdown touchstart keydown', () => api.collageReview.restart?.());

    // The photos of the running collage. A retake replaces only its own place.
    api.filmstrip = {
        element: null,
        show: function (current) {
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
                    slot.addClass('filmstrip__slot--done').prepend(
                        $('<img alt="">')
                            .addClass(config.picture.flip)
                            .on('load', ({ target }) => this.setRatio(target.naturalWidth, target.naturalHeight))
                            .attr('src', collagePhotoUrl(file))
                    );
                }
            }
            loaderButtonBar.after(this.element);
        },
        // The places have the shape of the camera picture.
        setRatio: function (width, height) {
            if (width > 0 && height > 0) {
                this.element?.css('--filmstrip-ratio', width + ' / ' + height);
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

    const createSvg = (name, attributes) => {
        const element = document.createElementNS('http://www.w3.org/2000/svg', name);
        Object.entries(attributes).forEach(([key, value]) => element.setAttribute(key, value));

        return element;
    };

    /*
     * The menu of the strip designs, shown before the first photo when there is more than one.
     * Designs of the same group share a card, which then asks for the number of photos.
     */
    api.stripMenu = {
        isOpen: false,
        // Goes back to the cards while guests choose the number of photos
        back: null,
        shownAt: 0,
        sizeObserver: null,
        title: designsPage.find('.strip-menu__title'),
        view: designsPage.find('.strip-menu__view'),
        message: designsPage.find('.strip-menu__message'),
        // The pictures stay in memory, so the menu opens complete.
        pictures: [],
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
        intercept: function (photoStyle) {
            if (!this.isOpen) {
                const isNewStrip =
                    photoStyle === PhotoStyle.COLLAGE && !currentCollageFile && !api.nextCollageNumber && !chromaFile;
                if (!isNewStrip || api.isStripDesignChosen || api.stripDesigns.length < 2 || designsPage.length === 0) {
                    return false;
                }
                this.open();
            }
            // The remote buzzer server waits for the end of what it has started.
            remoteBuzzerClient.inProgress(false);

            return true;
        },
        open: function () {
            api.navbar.close();
            api.reset();
            api.closeGallery();
            api.clearLoaderImage();
            // The last result must not end the next strip.
            clearTimeout(timeOut);
            timeOut = undefined;
            api.selectStripDesign();
            this.isOpen = true;
            startPage.removeClass('stage--active');
            designsPage.addClass('stage--active');
            api.screensaver.hide();
            this.showDesigns();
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
        // One entry per card: a list of designs with different numbers of photos
        getCards: () => {
            const groups = new Map();
            api.stripDesigns.forEach((design) => {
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
        showDesigns: function () {
            const cards = this.getCards();
            this.back = null;
            if (cards.length === 1) {
                // Only the number of photos is open.
                this.showCounts(cards[0], false);

                return;
            }
            this.show(
                'strip_design_title',
                cards.map((designs) =>
                    this.createCard(designs[0], designs[0].name, this.getCountText(designs), () => {
                        if (designs.length === 1) {
                            this.choose(designs[0].id);
                        } else if (!this.isTooEarly()) {
                            this.showCounts(designs);
                        }
                    })
                )
            );
        },
        showCounts: function (designs, hasBack = true) {
            const hasOneName = designs.every(({ name }) => name === designs[0].name);
            this.show(
                'strip_design_count_title',
                designs.map((design) =>
                    this.createCard(design, hasOneName ? '' : design.name, this.getCountText([design]), () =>
                        this.choose(design.id)
                    ).addClass('strip-card--count')
                )
            );
            if (!hasBack) {
                return;
            }
            this.back = () => this.showDesigns();
            const backButton = photoboothTools.button.create('back', 'fa fa-arrow-left');
            backButton.className = 'button button--secondary strip-menu__back rotaryfocus';
            backButton.addEventListener('click', () => this.back?.());
            this.view.append(backButton);
        },
        show: function (title, cards) {
            const scroller = $('<div class="strip-menu__cards">').append(cards);
            const buttons = [-1, 1].map((direction) =>
                // Keys and the rotary encoder move from card to card instead.
                $('<button type="button" class="strip-menu__scroll" tabindex="-1" aria-hidden="true">')
                    .addClass(direction < 0 ? 'strip-menu__scroll--back' : 'strip-menu__scroll--next')
                    .append($('<i class="fa">').addClass(direction < 0 ? 'fa-chevron-left' : 'fa-chevron-right'))
                    .on('click', () =>
                        scroller.get(0).scrollBy({
                            left: direction * scroller.get(0).clientWidth * 0.8,
                            behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth'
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
            this.view.empty().append($('<div class="strip-menu__row">').append(scroller, buttons));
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
            const text = $('<span class="strip-card__text">');
            if (name) {
                text.append($('<span class="strip-card__name">').text(name), ' ');
            }
            text.append($('<span class="strip-card__count">').text(count));

            return $('<button type="button" class="strip-card rotaryfocus">')
                .attr('data-design', design.id)
                .css('--strip-card-units', this.getUnits(design))
                .append(this.createPreview(design), text)
                .on('focus', ({ currentTarget }) => {
                    // Keys and the rotary encoder show the whole card. It must not move under a finger.
                    if (currentTarget.matches(':focus-visible, .focused')) {
                        currentTarget.scrollIntoView({ block: 'nearest', inline: 'nearest' });
                    }
                })
                .on('click', onClick);
        },
        /*
         * Sample areas in the places of the photos, and the unchanged artwork above or below them.
         * A sheet shows its halves with a gap, because guests get two strips.
         */
        createPreview: function (design) {
            const { width, height } = this.getPreviewSize(design);
            const strips = this.getStrips(design);
            const svg = createSvg('svg', {
                class: 'strip-card__preview',
                viewBox: `0 0 ${width} ${height}`,
                preserveAspectRatio: 'xMidYMin',
                'aria-hidden': 'true'
            });
            for (let index = 0; index < strips; index++) {
                const stripWidth = design.canvas.width / strips;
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
        getPreviewSize: function (design) {
            const { width, height } = design.canvas;

            return { width: width + (this.getStrips(design) - 1) * SHEET_GAP, height };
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
            !document.querySelector('dialog[open], .modal:not(.hidden, .is-hidden)')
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
    let pendingMailRequests = 0;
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
            pendingMailRequests > 0 ||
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
        resultPage.removeAttr('style data-img data-style');
        resultPage.removeClass('stage--active');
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

    // The server sends uploads and e-mails while this request runs, so guests never wait for it.
    api.sendOutbox = function () {
        clearTimeout(outboxTimer);

        return photoboothTools
            .ajaxWithCsrf({ method: 'POST', url: environment.publicFolders.api + '/outbox.php', dataType: 'json' })
            .always((data) => {
                clearTimeout(outboxTimer);
                outboxTimer = setTimeout(api.sendOutbox, data?.pending === 0 ? 5 * 60 * 1000 : 30 * 1000);
            });
    };

    api.init = function () {
        api.reset();
        api.sendOutbox();
        startPage.addClass('stage--active');
        api.stripMenu.preload();
        if (usesBackgroundPreview) {
            photoboothPreview.startVideo(CameraDisplayMode.BACKGROUND);
            photoboothTools.console.logDev('Preview: core: start video (BACKGROUND) from api.init.');
        } else if (config.commands.preview && !config.preview.bsm) {
            photoboothTools.console.logDev('Preview: core: start video (INIT) from api.init.');
            photoboothPreview.startVideo(CameraDisplayMode.INIT);
        }

        initRemoteBuzzerFromDOM();
        rotaryController.focusSet(startPage);

        initPhotoSwipeFromDOM('#galimages');

        api.screensaver.resetTimer();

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
                element.innerHTML =
                    '<div class="countdown-dial"><svg viewBox="0 0 100 100" aria-hidden="true">' +
                    '<circle class="countdown-track" cx="50" cy="50" r="45" />' +
                    '<circle class="countdown-ring" cx="50" cy="50" r="45" pathLength="1" />' +
                    '</svg><div class="countdown-number"></div></div>';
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
        // Ends a running countdown, which then resolves with false.
        cancel: null,
        // Resolves with false if the camera is not ready soon. Then only the first number was shown.
        start: (seconds, isCameraReady = () => true) => {
            photoboothTools.console.log('Countdown started. Set to ' + seconds + ' seconds.');
            api.countdown.create();
            const numberElement = api.countdown.element.querySelector('.countdown-number');
            const ring = api.countdown.element.querySelector('.countdown-ring');
            const isRingMoving = !window.matchMedia('(prefers-reduced-motion: reduce)').matches;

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
                    if (isRingMoving) {
                        // Full at the start of each second, empty at its end
                        ring.style.strokeDashoffset = remainingSeconds - (targetTime - now) / 1000;
                    }

                    // Only update when we moved to the next integer second
                    if (remainingSeconds !== lastSecondShown) {
                        lastSecondShown = remainingSeconds;
                        photoboothTools.console.logDev('Preview: core: countdown seconds ' + remainingSeconds);
                        // dont show the 0 as countdown number
                        api.countdown.element.hidden = remainingSeconds <= 0;
                        if (remainingSeconds > 0) {
                            numberElement.textContent = Number(remainingSeconds).toString();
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
                    labelElement.append(photoboothTools.getTranslation('cheese'), countElement);
                    element.appendChild(labelElement);
                } else {
                    const labelElement = document.createElement('div');
                    labelElement.classList.add('cheese-label');
                    labelElement.textContent = photoboothTools.getTranslation('cheese');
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

    api.shutter = {
        element: null,
        create: () => {
            if (api.shutter.element === null) {
                const flash = document.createElement('div');
                flash.classList.add('shutter-flash');
                const aperture = document.createElement('div');
                aperture.classList.add('shutter-aperture');
                const element = document.createElement('div');
                element.classList.add('shutter');
                element.appendChild(flash);
                element.appendChild(aperture);
                document.body.append(element);
                api.shutter.element = element;
            }
        },
        destroy: () => {
            if (api.shutter.element !== null) {
                api.shutter.element.remove();
                api.shutter.element = null;
            }
        },
        start: () => {
            api.shutter.create();

            return new Promise((resolve) => {
                photoboothTools.console.log('Shutter: Start');
                const flash = api.shutter.element.querySelector('.shutter-flash');
                flash.style.transition = 'opacity 0.5s';
                const flashAnimation = flash.animate([{}, { opacity: 1 }], {
                    duration: 500,
                    fill: 'forwards'
                });
                flashAnimation.onfinish = () => {
                    resolve();
                };
            });
        },
        stop: () => {
            api.shutter.create();

            return new Promise((resolve) => {
                photoboothTools.console.log('Shutter: Stop');
                const aperture = api.shutter.element.querySelector('.shutter-aperture');
                api.shutter.element.classList.add('shutter--closing');
                const apertureAnimation = aperture.animate([{}, { transform: 'translate(-50%, -50%) scale(0)' }], {
                    duration: 500,
                    fill: 'forwards'
                });
                apertureAnimation.onfinish = () => {
                    api.shutter.destroy();
                    resolve();
                };
            });
        }
    };

    api.shutter.play = async () => {
        if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
            return;
        }
        await api.shutter.start();
        await api.shutter.stop();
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

        if (api.stripMenu.intercept(photoStyle)) {
            return;
        }

        api.collageIdle.stop();
        api.shot.number += 1;
        const shotNumber = api.shot.number;
        autoPrint = { done: false, deleted: null };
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

            if (chromaFile) {
                photoStyle = PhotoStyle.CHROMA;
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
            loader.addClass('stage--active');
            if (api.photoStyle === PhotoStyle.COLLAGE) {
                if (!currentCollageFile) {
                    collagePhotos = [];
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
            }

            if (api.photoStyle === PhotoStyle.CHROMA) {
                data.file = chromaFile;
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
                    const needsReview =
                        config.collage.review &&
                        result.success === PhotoStyle.COLLAGE &&
                        (api.collageReview.retaking || result.current + 1 >= api.collageLimit);
                    const isLastContinuousShot =
                        config.collage.continuous && !needsReview && result.current + 1 >= api.collageLimit;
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
                        api.nextCollageNumber = result.current + 1;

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

                        api.filmstrip.show(api.nextCollageNumber);

                        if (result.current + 1 < api.collageLimit) {
                            photoboothTools.console.logDev('core: initialize Media.');
                            photoboothPreview.initializeMedia();
                            api.takingPic = false;
                        }

                        if (isLastContinuousShot) {
                            currentCollageFile = '';
                            api.nextCollageNumber = 0;
                            api.processPic(result, shutter);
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
                            if (result.current + 1 < api.collageLimit) {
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
                                    currentCollageFile = '';
                                    api.nextCollageNumber = 0;
                                    api.processPic(result);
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
                    } else if (result.success === PhotoStyle.CHROMA) {
                        chromaFile = result.file;
                        api.processPic(result, shutter);
                    } else {
                        currentCollageFile = '';
                        api.nextCollageNumber = 0;

                        api.processPic(result, shutter);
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
                loaderMessage.append($('<p>').text(photoboothTools.getTranslation('error')));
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
        startTime = new Date().getTime();
        loader.addClass('stage--active');
        startPage.removeClass('stage--active');
        resultPage.removeClass('stage--active');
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
                    } else if (api.photoStyle === PhotoStyle.CHROMA) {
                        api.renderChroma(data.file);
                    } else {
                        api.renderPic(data.file, data.images, { collageLayout });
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

    api.renderChroma = function (filename) {
        api.filename = filename;

        if (config.keying.show_all) {
            api.addImage(filename);
        }

        startPage.removeClass('stage--active');
        loader.removeClass('stage--active');
        resultPage.addClass('stage--active');

        const chromaimage = environment.publicFolders.keying + '/' + filename;
        processChromaImage(chromaimage, true, filename);
        rotaryController.focusSet(resultPage);

        api.takingPic = false;
        remoteBuzzerClient.inProgress(false);
        photoboothTools.console.logDev('Taking picture in progress: ' + api.takingPic);

        api.resetTimeOut();
    };

    api.showMailForm = function (image) {
        photoboothTools.modal.open('mail');
        const body = photoboothTools.modal.element.querySelector('.modal-body');
        const buttonbar = photoboothTools.modal.element.querySelector('.modal-buttonbar');

        // Text
        const text = document.createElement('p');
        text.textContent = config.mail.send_all_later
            ? photoboothTools.getTranslation('insertMailToDB')
            : photoboothTools.getTranslation('insertMail');
        body.appendChild(text);

        // Form
        const form = document.createElement('form');
        form.id = 'send-mail-form';
        form.classList.add('form');
        form.addEventListener('submit', (event) => {
            event.preventDefault();
            const existingMessage = form.querySelector('#send-mail-message');
            if (existingMessage) {
                existingMessage.remove();
            }
            const message = document.createElement('div');
            message.id = 'send-mail-message';
            message.classList.add('form-message');
            form.appendChild(message);
            if (submitButton && submitButton.isConnected) {
                submitButton.disabled = true;
            }
            const fd = new FormData(form);
            if (typeof csrf !== 'undefined') {
                fd.append(csrf.key, csrf.token);
            }
            pendingMailRequests++;
            fetch(environment.publicFolders.api + '/sendPic.php', {
                method: 'post',
                body: fd
            })
                .then((response) => response.json())
                .then((data) => {
                    if (data.success) {
                        if (data.queued) {
                            api.sendOutbox();
                        }
                        if (recipientInput && recipientInput.isConnected) {
                            recipientInput.value = '';
                        }
                        if (message && message.isConnected) {
                            message.classList.add('text-success');
                            if (data.saved) {
                                message.textContent = photoboothTools.getTranslation('mailSaved');
                            } else if (data.queued) {
                                message.textContent = photoboothTools.getTranslation('mailQueued');
                            } else {
                                message.textContent = photoboothTools.getTranslation('mailSent');
                            }
                        }
                    } else if (message && message.isConnected) {
                        message.classList.add('text-danger');
                        message.textContent = data.error;
                    }
                })
                .catch(() => {
                    if (message && message.isConnected) {
                        message.classList.add('text-danger');
                        message.textContent = photoboothTools.getTranslation('mailError');
                    }
                })
                .finally(() => {
                    pendingMailRequests = Math.max(0, pendingMailRequests - 1);
                    if (submitButton && submitButton.isConnected) {
                        submitButton.disabled = false;
                    }
                });
        });
        body.appendChild(form);

        // Image
        const imageInput = document.createElement('input');
        imageInput.type = 'hidden';
        imageInput.name = 'image';
        imageInput.value = image;
        form.appendChild(imageInput);

        // Recipient
        const recipientInput = document.createElement('input');
        recipientInput.classList.add('form-input');
        recipientInput.id = 'send-mail-recipient';
        recipientInput.type = 'text';
        recipientInput.name = 'recipient';
        recipientInput.addEventListener('focusin', (event) => {
            // workaround for photoswipe blocking input
            event.stopImmediatePropagation();
        });
        form.appendChild(recipientInput);

        if (config.mail.virtualKeyboard) {
            virtualKeyboard.initialize(config.mail.keyboardLayout, '#send-mail-recipient', '#send-mail-form');
        }

        // Submit
        const submitLabel = config.mail.send_all_later
            ? photoboothTools.getTranslation('add')
            : photoboothTools.getTranslation('send');
        const submitButton = photoboothTools.button.create(submitLabel, 'fa fa-check', 'primary', 'modal-');
        submitButton.id = 'send-mail-submit';
        submitButton.addEventListener('click', (event) => {
            event.preventDefault();
            event.stopPropagation();

            if (typeof form.requestSubmit === 'function') {
                form.requestSubmit();
            } else {
                const tmpSubmit = document.createElement('button');
                tmpSubmit.type = 'submit';
                tmpSubmit.style.display = 'none';
                form.appendChild(tmpSubmit);
                tmpSubmit.click();
                form.removeChild(tmpSubmit);
            }
        });
        buttonbar.insertBefore(submitButton, buttonbar.firstChild);
    };

    api.showQrCode = function (filename) {
        if (!config.qr.enabled) {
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

    // Turns the print button off and says why once the guest has made all prints.
    api.printLimit = {
        show: ({ remaining, reason }) => {
            const isReached = reason === 'session_limit' && remaining === 0;
            buttonPrint.prop('disabled', isReached);
            resultPage.find('.print-limit').prop('hidden', !isReached);
        },
        update: async function () {
            if (config.print.session_limit > 0) {
                const usage = await photoboothTools.getPrintUsage();
                if (usage) {
                    this.show(usage);
                }
            }
        }
    };

    document.addEventListener('photobooth:print', ({ detail }) => api.printLimit.show(detail));

    api.renderPic = function (filename, files, options = {}) {
        api.filename = filename;

        const aiBar = document.querySelector('[data-ai-theme-bar]');
        const aiAutoForStyle =
            aiBar !== null &&
            aiBar.getAttribute('data-auto-apply') === '1' &&
            ((api.photoStyle === 'collage' && aiBar.getAttribute('data-enable-collage') === '1') ||
                ((api.photoStyle === '' || api.photoStyle === 'photo') &&
                    aiBar.getAttribute('data-enable-picture') !== '0'));
        const deferAutoPrintForAi = !options.fromAi && aiAutoForStyle && !photoboothTools.isVideoFile(filename);

        const shouldAutoPrint = config.print.auto && !options.skipAutoPrint && !photoboothTools.isVideoFile(filename);
        const currentAutoPrint = autoPrint;
        const printResult = (printFile = filename) => {
            if (currentAutoPrint.done) {
                return;
            }
            currentAutoPrint.done = true;
            // Leaving the page waits for this job.
            photoboothTools.printJob = new Promise((resolve) => {
                setTimeout(() => {
                    if (currentAutoPrint.deleted === printFile) {
                        resolve();

                        return;
                    }
                    const isLeft = api.filename !== filename && api.filename !== printFile;
                    resolve(
                        photoboothTools.printImage(printFile, 1, () => remoteBuzzerClient.inProgress(false), {
                            // Guests may already be posing for the next strip.
                            quiet: api.takingPic || isLeft
                        })
                    );
                }, config.print.auto_delay);
            });
        };
        if (shouldAutoPrint && !deferAutoPrintForAi) {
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
                if (deletePending || api.resultDeletePending) {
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
                if (options.onDeleted) {
                    api.resultDeletePending = true;
                    api.resetTimeOut();
                    api.deleteImage(
                        filename,
                        (data) => {
                            deletePending = false;
                            api.resultDeletePending = false;
                            if (data.success || data.deletedImages?.includes(filename)) {
                                const href = new URL(
                                    environment.publicFolders.images + '/' + filename,
                                    document.baseURI
                                ).href;
                                galimages
                                    .children('a')
                                    .filter((_, tile) => tile.href === href)
                                    .remove();
                                options.onDeleted();
                            }
                        },
                        { stayOnPage: true }
                    );
                } else {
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
                }
            });

        const isVideo = photoboothTools.isVideoFile(filename);
        const cacheQuery = options.cacheKey ? '&v=' + encodeURIComponent(options.cacheKey) : '';
        const imageUrl = isVideo
            ? environment.publicFolders.api + '/qrcode.php?filename=' + filename
            : environment.publicFolders.images + '/' + filename + '?filter=' + imgFilter + cacheQuery;

        const preloadImage = new Image();
        preloadImage.onload = () => {
            preloadImage.onload = null;
            preloadImage.onerror = null;
            startPage.removeClass('stage--active');

            resultPage.css({
                '--stage-background-image': `url(${imageUrl})`
            });
            api.resultFiles = files;
            api.resultCollageLayout = options.collageLayout;
            api.resultAiAutoPrint = shouldAutoPrint && deferAutoPrintForAi ? printResult : null;
            resultPage.attr('data-img', filename);
            resultPage.attr('data-style', api.photoStyle || '');
            resultPage.addClass('stage--active');
            api.printLimit.update();

            loader.removeClass('stage--active showBackgroundImage');
            loader.css('background-image', '');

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

            if (!$('.sidenav.sidenav--open').length && !$('#aiThemeModal:not(.is-hidden)').length) {
                rotaryController.focusSet(resultPage);
            }

            if (!isVideo) {
                api.addImage(filename, preloadImage, options.cacheKey);
            }
        };

        preloadImage.onerror = () => {
            api.errorPic({ error: 'Failed to load result image: ' + filename });
        };
        preloadImage.src = imageUrl;

        api.takingPic = false;
        remoteBuzzerClient.inProgress(false);
        photoboothTools.console.logDev('Taking picture in progress: ' + api.takingPic);

        api.resetTimeOut();

        if (config.commands.preview && !config.preview.bsm) {
            photoboothTools.console.logDev('Preview: core: start video from api.renderPic');
            photoboothPreview.startVideo(CameraDisplayMode.INIT);
        }

        if (config.commands.post_photo && !options.skipPostCommand) {
            api.shellCommand('post-command', filename);
        }

        api.screensaver.resetTimer();
    };

    api.addImage = function (imageName, loadedImage, cacheKey, onComplete) {
        if (!config.gallery.enabled) {
            onComplete?.(null);
            return;
        }
        const imageUrl = environment.publicFolders.images + '/' + imageName;
        const useThumb = config.gallery.use_thumb;
        const version = cacheKey ? '?v=' + encodeURIComponent(cacheKey) : '';
        const imageLoadUrl = imageUrl + version;
        const thumbUrl = useThumb ? environment.publicFolders.thumbs + '/' + imageName + version : imageLoadUrl;
        const load = Symbol();
        pendingGalleryImages.set(imageName, load);

        if (loadedImage) {
            loadThumbnail(loadedImage);
        } else {
            const image = new Image();
            image.addEventListener('load', () => loadThumbnail(image), { once: true });
            image.addEventListener('error', handleLoadError, { once: true });
            image.src = imageLoadUrl;
        }

        function finishLoad() {
            if (pendingGalleryImages.get(imageName) !== load) {
                return false;
            }
            pendingGalleryImages.delete(imageName);
            return true;
        }

        function handleLoadError() {
            finishLoad();
            onComplete?.(null);
        }

        function loadThumbnail(image) {
            if (!useThumb) {
                appendGalleryImage(image, image);
                return;
            }

            const thumbnail = new Image();
            thumbnail.addEventListener('load', () => appendGalleryImage(image, thumbnail), { once: true });
            thumbnail.addEventListener('error', handleLoadError, { once: true });
            thumbnail.src = thumbUrl;
        }

        function appendGalleryImage(image, thumbnail) {
            if (!finishLoad()) {
                onComplete?.(null);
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
            if (version) {
                linkElement.attr('data-pswp-src', imageUrl + version);
            }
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
            onComplete?.(linkElement[0]);
        }
    };

    api.openGallery = function () {
        if (config.gallery.scrollbar) {
            gallery.addClass('scrollbar');
        }

        gallery.addClass('gallery--open');
        photoboothTools.refreshGalleryPrintCount();
        photoboothTools.refreshGalleryAiCount();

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

    $('.mailbtn').on('click touchstart', function (e) {
        e.preventDefault();
        e.stopPropagation();
        const img = resultPage.attr('data-img');
        api.showMailForm(img);
    });

    resultPage.on('click', function () {
        if (!filternav.hasClass('sidenav--open')) {
            rotaryController.focusSet(resultPage);
        }
    });

    $('.homebtn').on('click', function (e) {
        e.preventDefault();
        e.stopPropagation();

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
                    photoboothTools.refreshGalleryAiCount();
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
        if (api.isTimeOutPending()) {
            if (typeof onStandaloneGalleryView !== 'undefined' || startPage.is(':visible')) {
                clearTimeout(timeOut);
                photoboothTools.console.logDev('Timeout for auto reload cleared.');
            } else {
                api.resetTimeOut();
            }
        }

        if (config.selfie_mode || api.stripMenu.isOpen) {
            return;
        }

        if (typeof onStandaloneGalleryView === 'undefined' && typeof onCaptureChromaView === 'undefined') {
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

    if (
        typeof onStandaloneGalleryView === 'undefined' &&
        typeof onCaptureChromaView === 'undefined' &&
        config.collage.enabled &&
        config.collage.allow_selection
    ) {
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
