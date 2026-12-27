/* Loaded after core.js. */
const COUNTDOWN = 3;
const main = document.getElementById('preview--video');
const isShown = () => $(main).is(':visible');
const live = () => opened.filter((stream) => stream.getTracks()[0].readyState === 'live').length;
const check = (condition, message) => {
    if (!condition) {
        throw new Error(message + ' ' + JSON.stringify(photoboothPreview.state));
    }
};
const until = async (condition, message, ms = 4000) => {
    const end = performance.now() + ms;
    while (!condition()) {
        check(performance.now() < end, message);
        await new Promise((resolve) => setTimeout(resolve, 20));
    }
};
const wait = (ms) => new Promise((resolve) => setTimeout(resolve, ms));
const numbers = [];
const waits = [];
new MutationObserver(() => {
    const number = document.querySelector('.countdown-number')?.textContent;
    if (number && number !== numbers.at(-1)) {
        numbers.push(number);
    }
    if (document.querySelector('.cameraMessage')?.textContent === 'camera_waiting' && !waits.length) {
        waits.push(numbers.join());
    }
}).observe(document.body, { childList: true, subtree: true });

// A whole shot up to the upload, with the real countdown and the real preview.
let shots = 0;
photoBooth.callTakePicApi = () => shots++;
const shoot = async (style) => {
    const before = shots;
    numbers.length = 0;
    waits.length = 0;
    photoBooth.takingPic = false;
    photoBooth.thrill(style);
    await until(() => shots > before, 'The shot should be taken', 8000);
};

