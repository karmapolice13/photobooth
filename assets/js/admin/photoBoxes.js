/* eslint n/no-unsupported-features/node-builtins: "off" */
/*
 * How the Strip Designs page and the Template Editor show the photo boxes while staff edit: a plain color with the
 * number of the photo, or the sample photos. This browser keeps the choice for both. It is never part of a design.
 */
// eslint-disable-next-line no-unused-vars
const photoBoxes = (function () {
    const KEY = 'photobooth-photo-boxes';
    /** The colors of the brand, and some basic ones */
    const COLORS = ['#4c371c', '#3c4806', '#df7b3a', '#d9b36a', '#efe8d3', '#ffffff', '#000000', '#b3202a'];

    const load = () => {
        const boxes = { color: '#ffffff', photos: false };
        try {
            const stored = JSON.parse(localStorage.getItem(KEY));
            if (/^#[\da-f]{6}$/i.test(stored?.color)) {
                boxes.color = stored.color;
            }
            boxes.photos = stored?.photos === true;
        } catch {
            // White boxes
        }

        return boxes;
    };
    const save = (boxes) => {
        try {
            localStorage.setItem(KEY, JSON.stringify(boxes));
        } catch {
            // Only until the page is closed
        }
    };
    /** @param {string} color #rrggbb */
    const getNumberColor = (color) => {
        const [red, green, blue] = [1, 3, 5].map((start) => parseInt(color.slice(start, start + 2), 16));

        return red * 0.299 + green * 0.587 + blue * 0.114 > 140 ? 'rgb(40 34 20 / 55%)' : 'rgb(255 255 255 / 80%)';
    };

    return { KEY, COLORS, load, save, getNumberColor };
})();
