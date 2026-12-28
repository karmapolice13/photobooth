/* A drawn camera with the real preview.js and core.js, shared by the camera-*.html pages. */
const config = {
    preview: {
        mode: 'device_cam',
        camTakesPic: true,
        detect_sleep: true,
        stop_time: 2,
        videoWidth: 160,
        videoHeight: 120,
        camera_mode: 'user'
    },
    commands: {},
    picture: { time_to_live: 0, retry_on_error: 0, retry_timeout: 0, cntdwn_time: 1, cheese_time: 100 },
    collage: { cntdwn_time: 2 },
    video: {},
    custom: {},
    ui: {},
    screensaver: {},
    filters: { defaults: 'plain' },
    get_request: {},
    icons: {},
    print: {},
    qr: {},
    gallery: {},
    sound: {},
    dev: {}
};
const environment = { publicFolders: { api: 'api' } };
const commands = [];
const photoboothTools = {
    console: { log() {}, logDev() {} },
    getTranslation: (key) => key,
    button: { create: () => document.createElement('button') },
    overlay: { close() {} },
    modal: { close() {} },
    ajaxWithCsrf: ({ url, data }) => {
        if (url.endsWith('previewCamera.php')) {
            commands.push(data.play);
        }
        return $.Deferred().promise();
    }
};
let panelOpen = false;
const staffPanel = { isOpen: () => panelOpen };
const rotaryController = { focusSet() {} };
const remoteBuzzerClient = { inProgress() {} };
function initRemoteBuzzerFromDOM() {}
function initPhotoSwipeFromDOM() {}

// The time limit is run by hand. Everything else keeps its real time, also the rest of the animations, which has
// the same length.
const KEEP_OPEN_MS = 180000;
const limits = new Map();
const setRealTimeout = window.setTimeout.bind(window);
const clearRealTimeout = window.clearTimeout.bind(window);
window.setTimeout = (callback, ms) => {
    const id = setRealTimeout(callback, ms);
    if (ms === KEEP_OPEN_MS && !String(callback).includes('dataset.motion')) {
        limits.set(id, callback);
    }
    return id;
};
window.clearTimeout = (id) => {
    limits.delete(id);
    clearRealTimeout(id);
};
const runLimit = () => {
    const [[id, callback]] = limits;
    window.clearTimeout(id);
    callback();
};

const opened = [];
const requests = [];
let openingTime = 30;
const createStream = () => {
    const canvas = document.createElement('canvas');
    canvas.width = 160;
    canvas.height = 120;
    const context = canvas.getContext('2d');
    const stream = canvas.captureStream(20);
    const send = (color) => () => {
        context.fillStyle = color();
        context.fillRect(0, 0, 160, 120);
    };
    const run = (draw, ms = 50) => {
        clearInterval(stream.timer);
        stream.timer = setInterval(draw, ms);
    };
    stream.wake = () => run(send(() => 'hsl(' + (Date.now() % 360) + ' 80% 50%)'));
    stream.sleep = () => run(send(() => '#123456'));
    stream.freeze = () => clearInterval(stream.timer);
    stream.wake();
    opened.push(stream);
    return stream;
};
const devices = new EventTarget();
devices.getUserMedia = async ({ video }) => {
    requests.push(video);
    await new Promise((resolve) => setTimeout(resolve, openingTime));
    return createStream();
};
devices.enumerateDevices = async () => [];
Object.defineProperty(navigator, 'mediaDevices', { value: devices, configurable: true });
