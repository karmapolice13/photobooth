/* eslint n/no-unsupported-features/node-builtins: "off" */
/**
 * Screensaver module for Photobooth.
 * Exposes createScreensaver(deps) which returns the screensaver API.
 */
(function (window, $) {
    window.createScreensaver = function createScreensaver(deps) {
        const {
            config,
            environment,
            startPage,
            overlay,
            videoEl,
            imageEl,
            textTop,
            textCenter,
            textBottom,
            screensaverEnabled,
            screensaverMode,
            screensaverTimeoutMs,
            screensaverSwitchMs,
            urlSafe,
            galleryFallbackSource,
            photoboothTools
        } = deps;

        // The pictures and texts of the shop, for example its opening hours, are wrong at an event. Its photos are not.
        const isEvent = overlay.is('[data-event]');
        const fallbackSource = galleryFallbackSource || (() => (isEvent ? '' : config.screensaver.image_source || ''));

        let screensaverTimeout;
        let screensaverSwitchTimeout;
        let screensaverFlip = false;
        let screensaverLastGallerySource = '';
        let screensaverRun = 0;
        let screensaverPicture = '';
        let isPreview = false;

        const api = {};

        const showProblem = function (key, folder = '') {
            const dialog = document.createElement('dialog');
            dialog.className = 'dialog rotarygroup';
            dialog.style.maxWidth = '44rem';
            const message = document.createElement('div');
            message.className = 'dialog-message';
            message.style.whiteSpace = 'pre-line';
            message.textContent = photoboothTools.getTranslation(key).replace('%s', () => folder);
            const buttons = document.createElement('div');
            buttons.className = 'dialog-buttonbar';
            const button = photoboothTools.button.create('close', 'fa fa-check', 'default', 'dialog-');
            button.addEventListener('click', () => dialog.close());
            buttons.append(button);
            dialog.append(message, buttons);
            dialog.addEventListener('close', () => dialog.remove());
            document.body.append(dialog);
            dialog.showModal();
        };

        // Guests stay on the start page, and the screensaver tries again later. Staff see the reason in the preview.
        const giveUp = function (problem, wasPreview = isPreview) {
            api.hide();
            api.resetTimer();
            if (wasPreview) {
                showProblem(problem, config.screensaver.folder_source || 'private/screensavers');
            }
        };

        const activate = function () {
            startPage.addClass('stage--screensaver');
            overlay.addClass('screensaver-overlay--active');
            overlay.css('display', 'flex');
        };

        /**
         * The start page of the event without its buttons. If its screen has no logo, the start page stays as it is.
         */
        const showEventPicture = function () {
            clearInterval(screensaverSwitchTimeout);
            if (startPage.find('.logo img').css('visibility') !== 'visible') {
                giveUp('', false);
                return;
            }
            videoEl.hide();
            imageEl.hide();
            overlay.css('background-image', 'none').addClass('screensaver-overlay--event');
            startPage.addClass('stage--event-attract');
            activate();
        };

        const showGalleryPicture = function (source) {
            imageEl
                .off('error')
                .one('error', function () {
                    if (isEvent) {
                        showEventPicture();
                        return;
                    }
                    const fallback = fallbackSource();
                    if (!fallback || fallback === source) {
                        giveUp('screensaver:empty_gallery');
                        return;
                    }
                    screensaverLastGallerySource = fallback;
                    imageEl.one('error', () => giveUp('screensaver:empty_gallery')).attr('src', urlSafe(fallback));
                })
                .attr('src', urlSafe(source))
                .show();
        };

        /**
         * Load the picture before it is shown, because every request returns another one.
         *
         * @returns {Promise<boolean>} Whether the picture is shown
         */
        const showFolderPicture = async function (source) {
            const run = screensaverRun;
            const isForStaff = isPreview;
            let picture = null;
            let problem = 'screensaver:preview_failed';
            try {
                const response = await fetch(source, { cache: 'no-store' });
                if (response.ok) {
                    picture = await response.blob();
                } else if (response.status === 404) {
                    problem = 'screensaver:empty_folder';
                }
            } catch (error) {
                photoboothTools.console.logDev('Screensaver: ' + error);
            }
            const isStopped = run !== screensaverRun;
            if (picture === null) {
                // Without a connection the last picture stays. A moved mouse must not hide the reason from staff.
                if (isStopped ? isForStaff : screensaverPicture === '' || problem === 'screensaver:empty_folder') {
                    giveUp(problem, isForStaff);
                }
                return false;
            }
            if (isStopped) {
                return false;
            }
            const previous = screensaverPicture;
            screensaverPicture = URL.createObjectURL(picture);
            overlay.css('background-image', `url("${screensaverPicture}")`);
            URL.revokeObjectURL(previous);
            return true;
        };

        api.resolveSource = function resolveSource() {
            const base = environment.publicFolders.api;
            switch (screensaverMode) {
                case 'video':
                    return config.screensaver.video_source;
                case 'image':
                    return config.screensaver.image_source;
                case 'folder':
                    return (
                        base +
                        '/randomImg.php?dir=' +
                        encodeURIComponent(config.screensaver.folder_source || 'private/screensavers') +
                        '&t=' +
                        Date.now()
                    );
                case 'gallery': {
                    const anchors = $('#galimages a');
                    if (anchors.length) {
                        const randomIndex = Math.floor(Math.random() * anchors.length);
                        return $(anchors[randomIndex]).attr('href');
                    }
                    return base + '/randomImg.php?dir=' + 'data/images' + '&t=' + Date.now();
                }
                default:
                    return '';
            }
        };

        api.hide = function hide() {
            if (!overlay.length) {
                return;
            }
            overlay.removeClass('screensaver-overlay--active');
            overlay.css('display', 'none');
            overlay.removeClass('screensaver-overlay--event');
            startPage.removeClass('stage--screensaver stage--event-attract');
            clearInterval(screensaverSwitchTimeout);
            screensaverRun++;
            isPreview = false;
            if (screensaverPicture !== '') {
                overlay.css('background-image', 'none');
                URL.revokeObjectURL(screensaverPicture);
                screensaverPicture = '';
            }

            if (videoEl.length) {
                const vid = videoEl.get(0);
                vid.pause();
                vid.currentTime = 0;
                videoEl.attr('src', '');
            }
            imageEl.off('error').hide().attr('src', '');
            textTop.text('').hide();
            textCenter.text('').hide();
            textBottom.text('').hide();
        };

        api.toggleGalleryText = function toggleGalleryText() {
            if (isEvent) {
                return;
            }
            const screensaverText = config.screensaver.text;
            const baseColor = config.screensaver.text_backdrop_color || '#202020';
            const alpha = parseFloat(config.screensaver.text_backdrop_opacity);
            const safeAlpha = Number.isFinite(alpha) ? Math.min(Math.max(alpha, 0), 1) : 0.55;
            const hex = baseColor.replace('#', '');
            const fullHex =
                hex.length === 3
                    ? hex
                          .split('')
                          .map((c) => c + c)
                          .join('')
                    : hex;
            const r = parseInt(fullHex.substring(0, 2), 16) || 0;
            const g = parseInt(fullHex.substring(2, 4), 16) || 0;
            const b = parseInt(fullHex.substring(4, 6), 16) || 0;
            const screensaverBackdrop = `rgba(${r}, ${g}, ${b}, ${safeAlpha})`;
            const buildEventText = () => {
                const left = config.event.textLeft || '';
                const right = config.event.textRight || '';
                const symbolClass = config.event.symbol || '';
                const symbol = symbolClass ? `<i class="fa ${symbolClass}" aria-hidden="true"></i>` : '';
                return [left, symbol, right].filter(Boolean).join(' ').trim();
            };

            const eventText = buildEventText();
            const showEvent = screensaverMode === 'gallery';
            const hasScreensaver = !!screensaverText;
            const hasEvent = showEvent && !!eventText;

            const position = config.screensaver.text_position || 'center';
            const showTop = position === 'top-center';
            const showCenter = position === 'center';
            const showBottom = position === 'bottom-center';

            const resetSlots = () => {
                textTop.removeClass('screensaver-overlay__text--center').hide().text('');
                textCenter.hide().text('');
                textBottom.hide().text('');
            };

            const applyContent = ($el, content, isHtml = false) => {
                if (isHtml) {
                    $el.html(content);
                } else {
                    $el.text(content);
                }
            };

            const setSlot = (content, isHtml = false) => {
                resetSlots();
                [textTop, textCenter, textBottom].forEach(($el) => {
                    $el.css('background', screensaverBackdrop);
                });
                if (showCenter) {
                    applyContent(textCenter, content, isHtml);
                    textCenter.show();
                    return;
                }
                if (showTop) {
                    applyContent(textTop, content, isHtml);
                    textTop.show();
                }
                if (showBottom) {
                    applyContent(textBottom, content, isHtml);
                    textBottom.show();
                }
            };

            if (hasScreensaver && hasEvent) {
                if (screensaverFlip) {
                    setSlot(screensaverText);
                    if (showTop && showBottom) {
                        applyContent(textBottom, eventText, true);
                        textBottom.show();
                    } else if (showCenter || showTop) {
                        applyContent(textBottom, eventText, true);
                        textBottom.show();
                    } else {
                        applyContent(textTop, eventText, true);
                        textTop.show();
                    }
                } else {
                    setSlot(eventText, true);
                    if (showTop && showBottom) {
                        applyContent(textBottom, screensaverText);
                        textBottom.show();
                    } else if (showCenter || showTop) {
                        applyContent(textBottom, screensaverText);
                        textBottom.show();
                    } else {
                        applyContent(textTop, screensaverText);
                        textTop.show();
                    }
                }
            } else {
                const singleText = hasScreensaver ? screensaverText : hasEvent ? eventText : '';
                if (singleText) {
                    setSlot(singleText, hasEvent);
                } else {
                    resetSlots();
                }
            }

            screensaverFlip = !screensaverFlip;
        };

        api.stepScreensaver = function stepScreensaver() {
            const mode = overlay.data('mode') || screensaverMode;
            photoboothTools.console.logDev(`Screensaver: step in mode '${mode}'`);

            let nextSource = api.resolveSource();
            if (!nextSource && mode === 'gallery') {
                nextSource = fallbackSource();
            }

            if (mode === 'gallery' || mode === 'folder') {
                let guard = 5;
                while (nextSource === screensaverLastGallerySource && guard > 0) {
                    nextSource = api.resolveSource();
                    guard--;
                }
                screensaverLastGallerySource = nextSource;
            }

            photoboothTools.console.logDev(`Screensaver: next source '${nextSource}'`);
            if (nextSource && mode === 'folder') {
                showFolderPicture(nextSource);
            } else if (nextSource && mode === 'gallery') {
                showGalleryPicture(nextSource);
            }
            if (mode === 'gallery') {
                api.toggleGalleryText();
            }
        };

        api.show = async function show(force = false) {
            if ((!force && !screensaverEnabled) || !overlay.length) {
                return;
            }
            const mode = screensaverMode;
            if (!startPage.hasClass('stage--active')) {
                api.resetTimer();
                return;
            }

            if (isEvent && mode !== 'gallery') {
                showEventPicture();
                return;
            }

            if (mode === 'gallery') {
                overlay.addClass('screensaver-overlay--gallery');
                const width = config.screensaver.gallery_width || 800;
                imageEl.css('width', width + 'px');
            } else {
                overlay.removeClass('screensaver-overlay--gallery');
                imageEl.css('width', '');
            }

            const source = api.resolveSource();
            const finalSource = source || fallbackSource();
            if (!finalSource) {
                api.resetTimer();
                return;
            }
            isPreview = force;
            if (mode === 'gallery') {
                screensaverLastGallerySource = finalSource;
            }
            if (mode === 'folder' && !((await showFolderPicture(finalSource)) && startPage.hasClass('stage--active'))) {
                return;
            }

            if (mode === 'video') {
                overlay.css('background-image', 'none');
                videoEl.attr('src', urlSafe(finalSource));
                videoEl.show();
                const vid = videoEl.get(0);
                vid.play().catch((err) => {
                    photoboothTools.console.logDev('Idle video play failed: ' + err);
                });
                imageEl.hide();
                api.toggleGalleryText();
            } else if (mode === 'gallery') {
                videoEl.hide();
                overlay.css('background-image', 'none');
                showGalleryPicture(finalSource);
                api.toggleGalleryText();
            } else {
                videoEl.hide();
                imageEl.hide();
                api.toggleGalleryText();
                if (mode !== 'folder') {
                    overlay.css('background-image', `url("${urlSafe(finalSource)}")`);
                }
                // Brand artwork must stay fully visible instead of being cropped to fill the screen.
                const isBrandArtwork = mode === 'image' && finalSource.includes('resources/img/brand/');
                overlay.css('background-size', isBrandArtwork ? 'contain' : 'cover');
            }

            activate();

            clearInterval(screensaverSwitchTimeout);
            if ((mode === 'folder' || mode === 'gallery') && screensaverSwitchMs > 0) {
                screensaverSwitchTimeout = setInterval(function nextIdleFrame() {
                    api.stepScreensaver();
                }, screensaverSwitchMs);
            }
        };

        api.resetTimer = function resetTimer() {
            if (!screensaverEnabled) {
                return;
            }
            clearTimeout(screensaverTimeout);
            api.hide();
            screensaverTimeout = setTimeout(api.show, screensaverTimeoutMs);
        };

        return api;
    };
})(window, jQuery);
