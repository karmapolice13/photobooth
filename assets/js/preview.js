/* eslint n/no-unsupported-features/node-builtins: "off" */

/* globals photoBooth photoboothTools */

function getPreviewUrlWithCacheBusting() {
    const url = getBasePreviewUrl();
    const timestamp = new Date().getTime();

    if (url.includes('?')) {
        return `${url}&t=${timestamp}`;
    }

    return `${url}?t=${timestamp}`;
}

function getBasePreviewUrl() {
    if (!config.preview || !config.preview.url) {
        return '';
    }

    const raw = config.preview.url;
    //remove url("") if present
    const match = raw.match(/^url\((['"]?)(.+?)\1\)$/);

    return match ? match[2] : raw;
}

const photoboothPreview = (function () {
    // vars
    const CameraDisplayMode = {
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
        api = {};

    // Camera errors that only a person can solve. Retrying them would just repeat the permission prompt.
    const UNRECOVERABLE = ['insecure', 'denied'];
    const FROZEN_AFTER_MS = 6000;
    const ASLEEP_AFTER_MS = 2000;
    const CAMERA_STORAGE_KEY = 'photobooth.camera';

    let pid, video, loader, url, pictureFrame, collageFrame;

    let wanted = false;
    let displayMode = null;
    let opening = false;
    let requestId = 0;
    let failures = 0;
    let retryTimer = null;
    let watchTimer = null;
    let lastFrameAt = 0;
    let sleepTimer = null;
    let lastChangeAt = null;

    /*
     * status: idle, starting, live or failed
     * error: null, insecure, denied, busy, missing, frozen, asleep or unknown
     */
    api.state = { status: 'idle', error: null };

    const setState = (status, error = null) => {
        if (api.state.status === status && api.state.error === error) {
            return;
        }
        api.state = { status, error };
        photoboothTools.console.log('Preview: Camera is ' + status + (error ? ' (' + error + ')' : ''));
        document.dispatchEvent(new CustomEvent('photobooth:camera', { detail: api.state }));
    };

    const classifyError = (error) => {
        switch (error?.name) {
            case 'NotAllowedError':
            case 'SecurityError':
                return 'denied';
            case 'NotReadableError':
                return 'busy';
            case 'NotFoundError':
            case 'OverconstrainedError':
                return 'missing';
            default:
                return 'unknown';
        }
    };

    const isLive = () => api.stream?.getVideoTracks()[0]?.readyState === 'live';

    const countsFrames = () => typeof video.get(0).requestVideoFrameCallback === 'function';

    // Frames are only reported while the page and the video are displayed.
    const isWatchable = () => countsFrames() && !document.hidden && video.is(':visible');

    const stopTracks = (stream) => stream?.getTracks().forEach((track) => track.stop());

    const releaseStream = () => {
        clearInterval(watchTimer);
        clearInterval(sleepTimer);
        stopTracks(api.stream);
        api.stream = null;
        video.get(0).srcObject = null;
    };

    const scheduleRetry = (delay) => {
        clearTimeout(retryTimer);
        retryTimer = setTimeout(() => {
            if (wanted && !isLive()) {
                api.initializeMedia();
            }
        }, delay);
    };

    const handleFailure = (error) => {
        releaseStream();
        setState('failed', error);
        if (!UNRECOVERABLE.includes(error)) {
            failures += 1;
            scheduleRetry(failures < 5 ? 1000 : 5000);
        }
    };

    /*
     * A sleeping DSLR or an HDMI adapter without a signal keeps sending the same still picture, so
     * the browser sees a working camera. A real picture always has some noise. The stream stays open,
     * because the picture returns by itself once the camera wakes up.
     */
    const watchSleep = (stream) => {
        const element = video.get(0);
        const canvas = document.createElement('canvas');
        canvas.width = 160;
        canvas.height = 90;
        const context = canvas.getContext('2d', { willReadFrequently: true });
        context.imageSmoothingEnabled = false;
        let previous = null;
        let stillSince = performance.now();
        lastChangeAt = null;

        sleepTimer = setInterval(() => {
            if (api.stream !== stream) {
                return;
            }
            const now = performance.now();
            if (!isWatchable() || element.readyState < HTMLMediaElement.HAVE_CURRENT_DATA) {
                stillSince = now;

                return;
            }
            context.drawImage(element, 0, 0, canvas.width, canvas.height);
            const current = new Uint32Array(context.getImageData(0, 0, canvas.width, canvas.height).data.buffer);
            const changed = previous !== null && current.some((pixel, index) => pixel !== previous[index]);
            previous = current;
            if (changed) {
                stillSince = now;
                lastChangeAt = now;
                if (api.state.error === 'asleep') {
                    setState('live');
                }
            } else if (now - stillSince > ASLEEP_AFTER_MS) {
                setState('failed', 'asleep');
            }
        }, 250);
    };

    const watchStream = (stream) => {
        const element = video.get(0);
        lastFrameAt = performance.now();
        stream.getVideoTracks()[0].addEventListener('ended', () => {
            if (api.stream === stream) {
                handleFailure('missing');
            }
        });
        if (countsFrames()) {
            const onFrame = () => {
                if (api.stream === stream) {
                    lastFrameAt = performance.now();
                    failures = 0;
                    element.requestVideoFrameCallback(onFrame);
                }
            };
            element.requestVideoFrameCallback(onFrame);
        }
        if (config.preview.detect_sleep && countsFrames()) {
            watchSleep(stream);
        }
        watchTimer = setInterval(() => {
            if (!isWatchable()) {
                lastFrameAt = performance.now();
            } else if (performance.now() - lastFrameAt > FROZEN_AFTER_MS) {
                handleFailure('frozen');
            }
        }, 1000);
    };

    const getSize = () => {
        let width = config.preview.videoWidth;
        let height = config.preview.videoHeight;

        // Support different preview video sizes for collage mode
        if (typeof photoBooth !== 'undefined' && photoBooth.photoStyle === 'collage') {
            if (config.preview.videoWidth_collage > 0) {
                width = config.preview.videoWidth_collage;
            }
            if (config.preview.videoHeight_collage > 0) {
                height = config.preview.videoHeight_collage;
            }
        }

        return { width, height };
    };

    const saveCamera = (id, label) => {
        try {
            if (id) {
                localStorage.setItem(CAMERA_STORAGE_KEY, JSON.stringify({ id, label }));
            } else {
                localStorage.removeItem(CAMERA_STORAGE_KEY);
            }
        } catch (error) {
            photoboothTools.console.log('ERROR: Preview: Could not save the camera choice: ', String(error));
        }
    };

    // Browsers may give cameras new IDs. Their names can be read once any camera is open.
    const switchToPreferred = async (stream, preferred, size) => {
        if (!preferred.label || stream.getVideoTracks()[0].label === preferred.label) {
            return stream;
        }
        const camera = (await api.listCameras()).find(({ label }) => label === preferred.label);
        if (!camera) {
            return stream;
        }
        stopTracks(stream);
        const chosen = await navigator.mediaDevices.getUserMedia({
            audio: false,
            video: { ...size, deviceId: { exact: camera.deviceId } }
        });
        saveCamera(camera.deviceId, camera.label);

        return chosen;
    };

    // Try the chosen camera first, then the configured direction, then any camera.
    const openCamera = async (isCurrent) => {
        const size = getSize();
        const attempts = [{ ...size, facingMode: config.preview.camera_mode }, true];
        const preferred = api.getPreferredCamera();
        if (preferred.id) {
            attempts.unshift({ ...size, deviceId: { exact: preferred.id } });
        }

        let lastError = null;
        for (const constraints of attempts) {
            if (!isCurrent()) {
                break;
            }
            try {
                const stream = await navigator.mediaDevices.getUserMedia({ audio: false, video: constraints });

                return constraints.deviceId ? stream : await switchToPreferred(stream, preferred, size);
            } catch (error) {
                lastError = error;
                if (error.name !== 'OverconstrainedError' && error.name !== 'NotFoundError') {
                    break;
                }
            }
        }
        throw lastError;
    };

    api.getPreferredCamera = function () {
        try {
            const { id = '', label = '' } = JSON.parse(localStorage.getItem(CAMERA_STORAGE_KEY)) ?? {};

            return { id, label };
        } catch {
            return { id: '', label: '' };
        }
    };

    // Device IDs only mean something to the browser that created them, so they are not part of the configuration.
    api.selectCamera = function (deviceId, label = '') {
        saveCamera(deviceId, label);
        if (wanted) {
            api.retry();
        }
    };

    api.listCameras = async function () {
        const devices = (await navigator.mediaDevices?.enumerateDevices?.()) ?? [];

        return devices.filter((device) => device.kind === 'videoinput' && device.deviceId);
    };

    // True while a photo taken from the video would show what is in front of the camera right now.
    api.hasPicture = function () {
        const element = video.get(0);

        return (
            isLive() &&
            !api.stream.getVideoTracks()[0].muted &&
            element.readyState >= HTMLMediaElement.HAVE_CURRENT_DATA &&
            element.videoWidth > 0 &&
            (!config.preview.detect_sleep ||
                !countsFrames() ||
                (lastChangeAt !== null && performance.now() - lastChangeAt < ASLEEP_AFTER_MS)) &&
            (!isWatchable() || performance.now() - lastFrameAt < 2000)
        );
    };

    api.retry = function () {
        requestId += 1;
        opening = false;
        failures = 0;
        releaseStream();
        api.initializeMedia();
    };

    api.changeVideoMode = function (mode) {
        photoboothTools.console.logDev('Preview: Changing video mode: ' + mode);
        if (mode !== CameraDisplayMode.BACKGROUND) {
            loader.css('--stage-background', 'transparent');
        }
        video.show();
    };

    api.initializeMedia = async function () {
        if (config.preview.mode !== PreviewMode.DEVICE.valueOf()) {
            photoboothTools.console.logDev('Preview: No preview from device cam!');

            return;
        }

        wanted = true;
        if (!navigator.mediaDevices?.getUserMedia) {
            setState('failed', 'insecure');

            return;
        }
        // Overlapping calls share one request, otherwise a second stream would stay open.
        if (opening || isLive()) {
            return;
        }

        photoboothTools.console.logDev('Preview: Trying to initialize media...');
        clearTimeout(retryTimer);
        releaseStream();
        opening = true;
        requestId += 1;
        const id = requestId;
        const isCurrent = () => id === requestId;
        if (!api.state.error) {
            setState('starting');
        }

        try {
            const stream = await openCamera(isCurrent);
            if (!isCurrent()) {
                stopTracks(stream);

                return;
            }
            opening = false;
            api.stream = stream;
            video.get(0).srcObject = stream;
            watchStream(stream);
            if (displayMode) {
                api.changeVideoMode(displayMode);
            }
            setState('live');
        } catch (error) {
            if (!isCurrent()) {
                return;
            }
            opening = false;
            photoboothTools.console.log('ERROR: Preview: Could not get user media: ', String(error));
            handleFailure(classifyError(error));
        }
    };

    api.getAndDisplayMedia = function (mode) {
        displayMode = mode;
        if (isLive()) {
            api.changeVideoMode(mode);
        } else {
            api.initializeMedia();
        }
    };

    api.runCmd = function (mode) {
        const dataVideo = {
            play: mode,
            pid: pid
        };

        photoboothTools
            .ajaxWithCsrf({
                url: 'api/previewCamera.php',
                method: 'POST',
                data: dataVideo
            })
            .done(function (result) {
                photoboothTools.console.log('Preview: ' + dataVideo.play + ' webcam successfully.');
                pid = result.pid;
            })
            // eslint-disable-next-line no-unused-vars
            .fail(function (xhr, status, result) {
                if (photoboothTools.isCsrfErrorResponse(xhr)) {
                    photoboothTools.handleCsrfMismatch('api/previewCamera.php');
                    return;
                }
                photoboothTools.console.log('ERROR: Preview: Failed to ' + dataVideo.play + ' webcam!');
            });
    };

    api.startVideo = function (mode, retry = 0) {
        photoboothTools.console.log('Preview: startVideo mode: ' + mode);
        if (config.preview.mode !== PreviewMode.URL.valueOf()) {
            if (config.preview.mode === PreviewMode.NONE.valueOf()) {
                return;
            }
            if (!navigator.mediaDevices) {
                setState('failed', 'insecure');

                return;
            }
        }

        switch (mode) {
            case CameraDisplayMode.INIT:
                photoboothTools.console.logDev('Preview: Running preview cmd (INIT).');
                api.runCmd('start');
                break;
            case CameraDisplayMode.BACKGROUND:
                if (
                    config.preview.mode === PreviewMode.DEVICE.valueOf() &&
                    config.commands.preview &&
                    !config.preview.bsm
                ) {
                    photoboothTools.console.logDev('Preview: Running preview cmd (BACKGROUND).');
                    api.runCmd('start');
                }
                api.getAndDisplayMedia(CameraDisplayMode.BACKGROUND);
                break;
            case CameraDisplayMode.COUNTDOWN:
                if (config.commands.preview) {
                    if (
                        config.preview.bsm ||
                        (!config.preview.bsm && retry > 0) ||
                        (typeof photoBooth !== 'undefined' && photoBooth.nextCollageNumber > 0)
                    ) {
                        photoboothTools.console.logDev('Preview: Running preview cmd (COUNTDOWN).');
                        api.runCmd('start');
                    }
                }
                if (config.preview.mode === PreviewMode.DEVICE.valueOf()) {
                    photoboothTools.console.logDev('Preview: Preview at countdown from device cam.');
                    api.getAndDisplayMedia(CameraDisplayMode.COUNTDOWN);
                } else if (config.preview.mode === PreviewMode.URL.valueOf()) {
                    photoboothTools.console.logDev('Preview: Preview at countdown from URL.');
                    setTimeout(function () {
                        url.css('background-image', 'url("' + getPreviewUrlWithCacheBusting() + '")');
                        url.show();
                        url.addClass('streaming');
                    }, config.preview.url_delay);
                }
                break;
            case CameraDisplayMode.TEST:
                if (config.preview.mode === PreviewMode.DEVICE.valueOf()) {
                    photoboothTools.console.logDev('Preview: Preview from device cam.');
                    api.getAndDisplayMedia(CameraDisplayMode.TEST);
                } else if (config.preview.mode === PreviewMode.URL.valueOf()) {
                    photoboothTools.console.logDev('Preview: Preview from URL.');
                    setTimeout(function () {
                        url.css('background-image', 'url("' + getPreviewUrlWithCacheBusting() + '")');
                        url.show();
                        url.addClass('streaming');
                    }, config.preview.url_delay);
                }
                break;
            default:
                photoboothTools.console.log('ERROR: Preview: Call for unexpected video mode: ' + mode);
                break;
        }
    };

    api.stopPreview = function () {
        if (config.commands.preview_kill) {
            api.runCmd('stop');
        }
        if (config.preview.mode === PreviewMode.DEVICE.valueOf() || config.preview.mode === PreviewMode.URL.valueOf()) {
            api.stopVideo();
        }
    };

    api.stopVideo = function () {
        loader.css('--stage-background', 'var(--background-countdown-color)');
        // Also discards a camera that is still starting.
        wanted = false;
        displayMode = null;
        opening = false;
        requestId += 1;
        failures = 0;
        clearTimeout(retryTimer);
        releaseStream();
        setState('idle');
        url.removeClass('streaming');
        url.hide();
        url.css('background-image', 'none');
        video.hide();
        pictureFrame.hide();
        collageFrame.hide();
    };

    api.setElements = () => {
        video = $('#preview--video');
        loader = $('.stage[data-stage="loader"]');
        url = $('#preview--ipcam');
        pictureFrame = $('#previewframe--picture');
        collageFrame = $('#previewframe--collage');
    };

    const recoverNow = () => {
        if (wanted && !opening && !isLive() && !UNRECOVERABLE.includes(api.state.error)) {
            scheduleRetry(500);
        }
    };

    api.init = function () {
        api.setElements();

        if (config.preview.mode !== PreviewMode.DEVICE.valueOf()) {
            return;
        }
        navigator.mediaDevices?.addEventListener?.('devicechange', recoverNow);
        document.addEventListener('visibilitychange', () => {
            lastFrameAt = performance.now();
            recoverNow();
        });
        navigator.permissions
            ?.query({ name: 'camera' })
            .then((permission) => {
                permission.addEventListener('change', () => {
                    if (permission.state === 'granted' && wanted && !isLive()) {
                        api.retry();
                    }
                });
            })
            .catch(() => {
                // Not every browser can report the camera permission. The retry button still works.
            });
    };

    return api;
})();

$(function () {
    photoboothPreview.init();
    photoboothTools.console.log('Preview: Preview functions available.');
});
