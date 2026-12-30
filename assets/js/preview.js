/* eslint n/no-unsupported-features/node-builtins: "off" */

/* globals photoBooth photoboothTools staffPanel */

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
    // Longer than the review and result screens, so the next strip finds an open camera.
    const KEEP_OPEN_MS = 3 * 60 * 1000;
    const CAMERA_STORAGE_KEY = 'photobooth.camera';

    let pid, video, loader, url, pictureFrame, collageFrame;

    let wanted = false;
    let displayMode = null;
    let opening = false;
    let requestId = 0;
    let failures = 0;
    let retryTimer = null;
    let watchTimer = null;
    let keepTimer = null;
    let openedSize = null;
    let isChosenCameraBack = false;

    // What the checks have seen since the camera picture was last shown.
    let watched = null;
    let frameRequest = 0;
    let watchedSince = 0;
    let lastFrameAt = null;
    let previousSample = null;
    let stillSince = 0;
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
    const isWatchable = (element) => countsFrames() && !document.hidden && $(element).is(':visible');

    // The staff panel shows the camera in its own video while the main one is hidden.
    const findShownVideo = () =>
        [video.get(0), ...document.querySelectorAll('video')].find(
            (element) => element.srcObject === api.stream && isWatchable(element)
        ) ?? null;

    /*
     * Forgets everything seen before, because the camera may have changed while nobody looked.
     * An old sample always differs from the picture of a camera that fell asleep in the meantime.
     */
    const restartChecks = () => {
        watched?.cancelVideoFrameCallback(frameRequest);
        watched = api.stream ? findShownVideo() : null;
        watchedSince = performance.now();
        stillSince = watchedSince;
        lastFrameAt = null;
        lastChangeAt = null;
        previousSample = null;

        const element = watched;
        const onFrame = () => {
            if (watched === element) {
                lastFrameAt = performance.now();
                failures = 0;
                frameRequest = element.requestVideoFrameCallback(onFrame);
            }
        };
        frameRequest = element?.requestVideoFrameCallback(onFrame);
    };

    const stopTracks = (stream) => stream?.getTracks().forEach((track) => track.stop());

    const releaseStream = () => {
        clearInterval(watchTimer);
        stopTracks(api.stream);
        api.stream = null;
        video.get(0).srcObject = null;
        restartChecks();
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
    const createSleepCheck = () => {
        const canvas = document.createElement('canvas');
        canvas.width = 160;
        canvas.height = 90;
        const context = canvas.getContext('2d', { willReadFrequently: true });
        context.imageSmoothingEnabled = false;

        return () => {
            const now = performance.now();
            if (lastFrameAt === null || watched.readyState < HTMLMediaElement.HAVE_CURRENT_DATA) {
                stillSince = now;

                return;
            }
            context.drawImage(watched, 0, 0, canvas.width, canvas.height);
            const current = new Uint32Array(context.getImageData(0, 0, canvas.width, canvas.height).data.buffer);
            const changed = previousSample !== null && current.some((pixel, index) => pixel !== previousSample[index]);
            previousSample = current;
            if (changed) {
                stillSince = now;
                lastChangeAt = now;
                if (api.state.error === 'asleep') {
                    setState('live');
                }
            } else if (now - stillSince > ASLEEP_AFTER_MS) {
                setState('failed', 'asleep');
            }
        };
    };

    const watchStream = (stream) => {
        stream.getVideoTracks()[0].addEventListener('ended', () => {
            if (api.stream === stream) {
                handleFailure('missing');
            }
        });
        const checkSleep = config.preview.detect_sleep && countsFrames() ? createSleepCheck() : null;
        restartChecks();
        watchTimer = setInterval(() => {
            if (findShownVideo() !== watched) {
                restartChecks();
            }
            if (!watched) {
                return;
            }
            if (performance.now() - (lastFrameAt ?? watchedSince) > FROZEN_AFTER_MS) {
                handleFailure('frozen');
            } else {
                checkSleep?.();
            }
        }, 250);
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
            (!isWatchable(element) || (lastFrameAt !== null && performance.now() - lastFrameAt < 2000))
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
        restartChecks();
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
        openedSize = getSize();
        isChosenCameraBack = false;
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

    const stopKeeping = () => {
        clearTimeout(keepTimer);
        keepTimer = null;
    };

    const keepOpen = () => {
        clearTimeout(keepTimer);
        keepTimer = setTimeout(() => {
            if (typeof staffPanel !== 'undefined' && staffPanel.isOpen()) {
                keepOpen();
            } else {
                api.stopVideo();
            }
        }, KEEP_OPEN_MS);
    };

    const hidePreview = () => {
        loader.css('--stage-background', 'var(--background-countdown-color)');
        displayMode = null;
        url.removeClass('streaming');
        url.hide();
        url.css('background-image', 'none');
        video.hide();
        pictureFrame.hide();
        collageFrame.hide();
    };

    // A camera that was kept open is needed again.
    const useKeptCamera = () => {
        if (keepTimer === null) {
            return;
        }
        stopKeeping();
        const { width, height } = getSize();
        if (openedSize.width !== width || openedSize.height !== height || isChosenCameraBack) {
            // Also discards a reconnecting camera that would get the old size.
            requestId += 1;
            opening = false;
            releaseStream();
        }
    };

    /*
     * Opens a plain webcam without showing it here. The stream goes on into the next countdown, so call
     * stopVideo() if none follows. With a command, another program may have to start first. Returns true if a
     * picture can be expected.
     */
    api.prepare = function () {
        if (config.preview.mode !== PreviewMode.DEVICE.valueOf() || (config.commands.preview && !isLive())) {
            return false;
        }
        useKeptCamera();
        api.initializeMedia();

        return true;
    };

    api.getAndDisplayMedia = function (mode) {
        displayMode = mode;
        useKeptCamera();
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

    /*
     * Hides the picture after a shot and keeps a plain webcam open for the next one. Opening a DSLR
     * takes seconds. It is closed after a while, because an open camera uses power and gets warm.
     * With commands another program may need the camera, so it is stopped as before.
     */
    api.pausePreview = function () {
        if (
            config.preview.mode !== PreviewMode.DEVICE.valueOf() ||
            !config.preview.camTakesPic ||
            config.commands.preview ||
            config.commands.preview_kill ||
            !isLive()
        ) {
            api.stopPreview();

            return;
        }
        hidePreview();
        restartChecks();
        keepOpen();
    };

    api.stopVideo = function () {
        // Also discards a camera that is still starting.
        wanted = false;
        opening = false;
        requestId += 1;
        failures = 0;
        clearTimeout(retryTimer);
        stopKeeping();
        releaseStream();
        setState('idle');
        hidePreview();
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

    // Another camera took over while the chosen one was unplugged. The next shot opens the chosen one again.
    const findChosenCamera = async () => {
        const { stream } = api;
        const { id, label } = api.getPreferredCamera();
        if (!id || !isLive()) {
            return;
        }
        const cameras = await api.listCameras();
        const chosen =
            cameras.find(({ deviceId }) => deviceId === id) ??
            cameras.find((camera) => label && camera.label === label);
        if (api.stream === stream && isLive()) {
            isChosenCameraBack =
                chosen !== undefined && chosen.deviceId !== stream.getVideoTracks()[0].getSettings().deviceId;
        }
    };

    api.init = function () {
        api.setElements();

        if (config.preview.mode !== PreviewMode.DEVICE.valueOf()) {
            return;
        }
        navigator.mediaDevices?.addEventListener?.('devicechange', () => {
            recoverNow();
            findChosenCamera();
        });
        document.addEventListener('visibilitychange', () => {
            restartChecks();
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
