/*
 * Positions, photo numbers, and undo of the strip editor in strips.js. Nothing here touches the page.
 *
 * All numbers are pixels of the finished strip (600 x 1800) or sheet (1200 x 1800). While both halves of a
 * sheet are the same ("twin"), only the boxes of the left half are kept, and expand() adds the right ones.
 */
// eslint-disable-next-line no-unused-vars
const stripsMath = (function () {
    const HALF = 600;
    const HEIGHT = 1800;
    const MIN_SIZE = 50;
    const MAX_SHOTS = 6;
    const MAX_SLOTS = 12;
    const PHOTO_DEFAULTS = {
        fit: 'cover',
        zoom: 1,
        panX: 0,
        panY: 0,
        rotation: 0,
        flip: 'none',
        filter: null
    };
    // How small and how large boxes can be
    const PHOTO_LIMITS = { minW: MIN_SIZE, minH: MIN_SIZE, maxH: HEIGHT };
    const DATE_LIMITS = { minW: 100, minH: 24, maxH: 200 };
    const DATE_DEFAULTS = { font: 'dosis', color: '#4c371c', align: 'center', format: 'long' };
    const FIELDS = ['index', 'x', 'y', 'w', 'h', ...Object.keys(PHOTO_DEFAULTS)];

    const clamp = (value, min, max) => Math.min(max, Math.max(min, value));
    const getHalf = ({ x }) => (x >= HALF ? 1 : 0);
    const createSlot = (values) => ({ ...PHOTO_DEFAULTS, ...values });
    const isSameSlot = (a, b) => FIELDS.every((field) => a[field] === b[field]);
    const shift = (slot, x) => ({ ...slot, x: slot.x + x });

    /** Whole pixels inside one half of the sheet, never across the cut */
    const clampBox = (box, half = getHalf(box), { minW, minH, maxH } = PHOTO_LIMITS) => {
        const left = half * HALF;
        const w = clamp(Math.round(box.w), minW, HALF);
        const h = clamp(Math.round(box.h), minH, maxH);

        return {
            ...box,
            x: clamp(Math.round(box.x), left, left + HALF - w),
            y: clamp(Math.round(box.y), 0, HEIGHT - h),
            w,
            h
        };
    };

    /*
     * Lines that boxes stick to: edges and centers of the strip and of the other boxes. The boxes of the
     * other half count too, so both strips can be lined up by hand.
     */
    const getTargets = (others, half) => {
        const left = half * HALF;
        const boxes = others.map((box) => ({ ...box, x: (box.x % HALF) + left }));

        return {
            x: {
                edges: [left, left + HALF, ...boxes.flatMap(({ x, w }) => [x, x + w])],
                centers: [left + HALF / 2, ...boxes.map(({ x, w }) => x + w / 2)]
            },
            y: {
                edges: [0, HEIGHT, ...boxes.flatMap(({ y, h }) => [y, y + h])],
                centers: [HEIGHT / 2, ...boxes.map(({ y, h }) => y + h / 2)]
            }
        };
    };

    // The smallest way to a line, or 0 if none is near
    const getSnap = (points, lines, threshold) => {
        let best = 0;
        let distance = threshold + 0.001;
        points.forEach((point) =>
            lines.forEach((line) => {
                if (Math.abs(line - point) < distance) {
                    distance = Math.abs(line - point);
                    best = line - point;
                }
            })
        );

        return best;
    };

    const getLines = (box, targets) => {
        const find = (axis, start, size) => [
            ...targets[axis].edges.filter((line) => line === start || line === start + size),
            ...targets[axis].centers.filter((line) => Math.abs(line - start - size / 2) <= 0.5)
        ];

        return { x: [...new Set(find('x', box.x, box.w))], y: [...new Set(find('y', box.y, box.h))] };
    };

    /**
     * @param {object} box The box when the drag began
     * @param {number} dx,dy Way of the finger in pixels of the sheet
     * @param {object} options "others" are the other boxes, "threshold" is 0 without snapping, and
     *     "canChangeHalf" lets the box jump over the cut. "limits" are DATE_LIMITS for a date.
     * @returns {{box: object, lines: {x: number[], y: number[]}}}
     */
    const moveBox = (
        box,
        dx,
        dy,
        { others = [], threshold = 0, canChangeHalf = false, limits = PHOTO_LIMITS } = {}
    ) => {
        const moved = { ...box, x: box.x + dx, y: box.y + dy };
        const half = canChangeHalf ? Number(moved.x + box.w / 2 >= HALF) : getHalf(box);
        const free = clampBox(moved, half, limits);
        if (!threshold) {
            return { box: free, lines: { x: [], y: [] } };
        }
        const targets = getTargets(others, half);
        const snap = (axis, start, size) => {
            const toEdge = getSnap([start, start + size], targets[axis].edges, threshold);
            const toCenter = getSnap([start + size / 2], targets[axis].centers, threshold);
            if (!toEdge || !toCenter) {
                return toEdge || toCenter;
            }

            return Math.abs(toCenter) < Math.abs(toEdge) ? toCenter : toEdge;
        };
        const result = clampBox(
            { ...free, x: free.x + snap('x', free.x, free.w), y: free.y + snap('y', free.y, free.h) },
            half,
            limits
        );

        return { box: result, lines: getLines(result, targets) };
    };

    /**
     * @param {string} handle Edges that move, for example "nw" for the upper left corner
     */
    const resizeBox = (box, handle, dx, dy, { others = [], threshold = 0, limits = PHOTO_LIMITS } = {}) => {
        const half = getHalf(box);
        const targets = getTargets(others, half);
        const resize = (axis, start, size, way, isFirst, isLast, min, max, [minSize, maxSize]) => {
            let [from, to] = [start, start + size];
            const move = (value) => {
                const lines = [...targets[axis].edges, ...targets[axis].centers];

                return Math.round(value + (threshold ? getSnap([value], lines, threshold) : 0));
            };
            if (isFirst) {
                from = clamp(move(from + way), Math.max(min, to - maxSize), to - minSize);
            } else if (isLast) {
                to = clamp(move(to + way), from + minSize, Math.min(max, from + maxSize));
            }

            return [from, to - from];
        };
        const [x, w] = resize(
            'x',
            box.x,
            box.w,
            dx,
            handle.includes('w'),
            handle.includes('e'),
            half * HALF,
            (half + 1) * HALF,
            [limits.minW, HALF]
        );
        const [y, h] = resize('y', box.y, box.h, dy, handle.includes('n'), handle.includes('s'), 0, HEIGHT, [
            limits.minH,
            limits.maxH
        ]);
        const result = { ...box, x, y, w, h };

        return { box: result, lines: threshold ? getLines(result, targets) : { x: [], y: [] } };
    };

    /** All boxes of the picture. The right half repeats the left one if both are the same. */
    const expand = (slots, isTwin) => (isTwin ? [...slots, ...slots.map((slot) => shift(slot, HALF))] : slots);

    /**
     * @param {number} tolerance Holes of a template may differ by a few pixels. Then the box covers both.
     * @returns {object[]|null} The boxes of the left half if the right one is the same
     */
    const findTwin = (slots, tolerance = 0) => {
        const left = slots.filter((slot) => getHalf(slot) === 0);
        const right = slots.filter((slot) => getHalf(slot) === 1).map((slot) => shift(slot, -HALF));
        if (left.length === 0 || left.length !== right.length) {
            return null;
        }
        const pairs = left.map((slot) => {
            const position = right.findIndex((other) =>
                FIELDS.every((field) =>
                    ['x', 'y', 'w', 'h'].includes(field)
                        ? Math.abs(slot[field] - other[field]) <= tolerance
                        : slot[field] === other[field]
                )
            );
            if (position < 0) {
                return null;
            }
            const [other] = right.splice(position, 1);
            const [x, y] = [Math.min(slot.x, other.x), Math.min(slot.y, other.y)];

            return {
                ...slot,
                x,
                y,
                w: Math.max(slot.x + slot.w, other.x + other.w) - x,
                h: Math.max(slot.y + slot.h, other.y + other.h) - y
            };
        });

        return pairs.includes(null) ? null : pairs;
    };

    /** The boxes for the left half when both strips become the same, and whether boxes on the right are lost */
    const makeTwin = (slots) => {
        const same = findTwin(slots);
        if (same) {
            return { slots: same, isLossy: false };
        }
        const left = slots.filter((slot) => getHalf(slot) === 0);
        const right = slots.filter((slot) => getHalf(slot) === 1);

        return left.length
            ? { slots: closeGaps(left), isLossy: right.length > 0 }
            : { slots: closeGaps(right.map((slot) => shift(slot, -HALF))), isLossy: false };
    };

    // ---------------------------------------------------------------- dates, one on each strip

    const isSameDate = (a, b) => Object.keys({ ...a, ...b }).every((field) => a[field] === b[field]);

    /** The date of the left half if the right one is the same, also if there is none. Else null. */
    const findTwinDates = (dates) => {
        const left = dates.filter((date) => getHalf(date) === 0);
        const right = dates.filter((date) => getHalf(date) === 1).map((date) => shift(date, -HALF));

        return left.length === right.length && left.every((date, position) => isSameDate(date, right[position]))
            ? left
            : null;
    };

    /** The date for both halves, and whether another one is lost */
    const makeTwinDates = (dates) => {
        const left = dates.filter((date) => getHalf(date) === 0);
        const right = dates.filter((date) => getHalf(date) === 1).map((date) => shift(date, -HALF));
        const kept = [...left, ...right].slice(0, 1);

        return { dates: kept, isLossy: [...left, ...right].some((date) => !isSameDate(date, kept[0])) };
    };

    /**
     * The dates after the boxes became the same in both halves, or not, or after a sheet became a strip
     *
     * @param {{isTwin: boolean}} before
     * @param {{isTwin: boolean, isSheet: boolean}} after
     */
    const convertDates = (dates, before, after) => {
        if (after.isSheet && before.isTwin === after.isTwin) {
            return dates;
        }

        return after.isSheet && before.isTwin ? expand(dates, true) : makeTwinDates(dates).dates;
    };

    /**
     * A date beside the photos, where the template is calm, or else over the lower edge. It is dark or light.
     *
     * @param {(box: object) => {detail: number, light: number}} look What the template shows there: how much it
     *     changes, and its brightness from 0 to 1
     */
    const createDate = (half, slots, look = () => ({ detail: 0, light: 1 })) => {
        const box = { x: half * HALF + 60, y: 1700, w: HALF - 120, h: 48 };
        const isFree = ({ y }) =>
            slots.every((slot) => getHalf(slot) !== half || slot.y >= y + box.h + 10 || slot.y + slot.h + 10 <= y);
        const [best] = Array.from({ length: 84 }, (item, step) => ({ ...box, y: 1700 - step * 20 }))
            .filter(isFree)
            .map((place) => ({ place, detail: look(place).detail }))
            // Places that are equally calm keep their order, from bottom to top.
            .sort((a, b) => a.detail - b.detail);
        const place = best?.place ?? box;

        return { ...place, ...DATE_DEFAULTS, ...(look(place).light < 0.5 ? { color: '#efe8d3' } : {}) };
    };

    /**
     * Where the text lies in its box, as in Collage::drawDates() of the server
     *
     * @param {object} date
     * @param {{left: number, right: number, top: number, bottom: number}} size Edges of the text at 100 px, from
     *     the start of its base line. "top" and "bottom" are those of all letters.
     */
    const placeDate = ({ w, h, align }, { left, right, top, bottom }) => {
        const margin = 2 + Math.floor(w / 200);
        const scale = Math.min((w - 2 * margin) / (right - left), (h - 2) / (bottom - top));
        const free = w - 2 * margin - (right - left) * scale;

        return {
            size: 100 * scale,
            x: margin - left * scale + free * { left: 0, center: 0.5, right: 1 }[align],
            y: 1 - top * scale + (h - 2 - (bottom - top) * scale) / 2
        };
    };

    // ---------------------------------------------------------------- photo numbers

    const countPhotos = (slots) => new Set(slots.map(({ index }) => index)).size;

    /** Guests take the photos 1, 2, 3 and so on, so no number may be missing. */
    const closeGaps = (slots) => {
        const used = [...new Set(slots.map(({ index }) => index))].sort((a, b) => a - b);

        return slots.map((slot) => ({ ...slot, index: used.indexOf(slot.index) + 1 }));
    };

    /** Numbers that a box can get without a gap */
    const getChoices = (slots, position) => {
        const count = countPhotos(slots);
        const isShared = slots.some(({ index }, other) => other !== position && index === slots[position].index);

        return Array.from({ length: Math.min(MAX_SHOTS, count + (isShared ? 1 : 0)) }, (item, number) => number + 1);
    };

    /** If another box of the same strip has the number, the two boxes swap. */
    const setNumber = (slots, position, number) => {
        const { index } = slots[position];
        const half = getHalf(slots[position]);
        const other = slots.findIndex(
            (slot, place) => place !== position && slot.index === number && getHalf(slot) === half
        );

        return closeGaps(
            slots.map((slot, place) => {
                if (place === position) {
                    return { ...slot, index: number };
                }

                return place === other ? { ...slot, index } : slot;
            })
        );
    };

    const getFreeNumber = (slots, half) => {
        const used = slots.filter((slot) => getHalf(slot) === half).map(({ index }) => index);
        const free = [1, 2, 3, 4, 5, 6].find((number) => !used.includes(number));

        return Math.min(free ?? 1, countPhotos(slots) + 1);
    };

    const canAdd = (slots, isTwin) => slots.length < (isTwin ? MAX_SLOTS / 2 : MAX_SLOTS);

    // Below the box if there is space, else a bit lower and to the right
    const placeCopy = (box, slots) => {
        const half = getHalf(box);
        const isFree = ({ x, y, w, h }) =>
            slots.every(
                (other) => x + w <= other.x || other.x + other.w <= x || y + h <= other.y || other.y + other.h <= y
            );
        for (let y = box.y + box.h + 30; y + box.h <= HEIGHT; y += 10) {
            if (isFree({ ...box, y })) {
                return { ...box, y };
            }
        }
        for (let y = 60; y + box.h <= HEIGHT; y += 10) {
            if (isFree({ ...box, y })) {
                return { ...box, y };
            }
        }

        return clampBox({ ...box, x: box.x + 40, y: box.y + 40 }, half);
    };

    /** @returns {object[]} All boxes, with the new one at the end. It has the size of the given box. */
    const addSlot = (slots, position = slots.length - 1) => {
        const model = slots[position] ?? { x: 60, y: 60, w: 480, h: 360 };
        const { x, y, w, h } = slots.length ? placeCopy(model, slots) : model;

        return [...slots, createSlot({ index: getFreeNumber(slots, getHalf({ x })), x, y, w, h })];
    };

    /** The copy shows the same photo. */
    const duplicateSlot = (slots, position) => [...slots, placeCopy(slots[position], slots)];

    const removeSlot = (slots, position) => closeGaps(slots.filter((slot, place) => place !== position));

    /** Boxes of the same size from top to bottom, in one strip */
    const createEvenSlots = (count) => {
        const gap = 40;
        const h = Math.min(360, Math.floor((HEIGHT - 120 - (count - 1) * gap) / count));

        return Array.from({ length: count }, (item, number) =>
            createSlot({ index: number + 1, x: 60, y: 60 + number * (h + gap), w: 480, h })
        );
    };

    /**
     * Where a photo lies in its box, as in Image::renderSlot() of the server. "x" and "y" move it from the
     * center of the box, and "freeX" and "freeY" are the parts that are cut off, before it is turned.
     */
    const placePhoto = (photo, slot) => {
        const angle = (slot.rotation * Math.PI) / 180;
        const [cos, sin] = [Math.abs(Math.cos(angle)), Math.abs(Math.sin(angle))];
        const margin = slot.rotation % 90 === 0 ? 0 : 6;
        const width = slot.w * cos + slot.h * sin + margin;
        const height = slot.w * sin + slot.h * cos + margin;
        const scale =
            slot.zoom *
            (slot.fit === 'contain'
                ? Math.min(slot.w / (photo.w * cos + photo.h * sin), slot.h / (photo.w * sin + photo.h * cos))
                : Math.max(width / photo.w, height / photo.h));
        const free = (size) => (size < 0.01 ? 0 : size);
        const freeX = free(photo.w * scale - width);
        const freeY = free(photo.h * scale - height);

        return {
            w: photo.w * scale,
            h: photo.h * scale,
            x: freeX ? (-slot.panX / 100) * (freeX / 2) : 0,
            y: freeY ? (-slot.panY / 100) * (freeY / 2) : 0,
            freeX,
            freeY
        };
    };

    /** The photo follows the finger, also if it is turned. */
    const panPhoto = (photo, slot, dx, dy) => {
        const { freeX, freeY } = placePhoto(photo, slot);
        const angle = (-slot.rotation * Math.PI) / 180;
        const x = dx * Math.cos(angle) - dy * Math.sin(angle);
        const y = dx * Math.sin(angle) + dy * Math.cos(angle);
        const pan = (value, way, free) => (free ? clamp(Math.round(value - (200 * way) / free), -100, 100) : value);

        return { ...slot, panX: pan(slot.panX, x, freeX), panY: pan(slot.panY, y, freeY) };
    };

    /** Screen pixels per pixel of the picture */
    const getScale = (width, height, canvas, zoom = 1) =>
        Math.max(0.05, Math.min(width / canvas.width, height / canvas.height) * zoom);

    /** Steps for undo and redo. Changes with the same key right after each other are one step. */
    const createHistory = (first, limit = 100) => {
        let steps = [JSON.stringify(first)];
        let position = 0;
        let lastKey = null;
        let lastTime = 0;

        return {
            push(state, key = null, now = Date.now()) {
                const step = JSON.stringify(state);
                if (step === steps[position]) {
                    return false;
                }
                const isSameStep = key !== null && key === lastKey && now - lastTime < 1000 && position > 0;
                steps = [...steps.slice(0, isSameStep ? position : position + 1), step].slice(-limit);
                position = steps.length - 1;
                [lastKey, lastTime] = [key, now];

                return true;
            },
            undo() {
                lastKey = null;
                position = Math.max(0, position - 1);

                return JSON.parse(steps[position]);
            },
            redo() {
                lastKey = null;
                position = Math.min(steps.length - 1, position + 1);

                return JSON.parse(steps[position]);
            },
            canUndo: () => position > 0,
            canRedo: () => position < steps.length - 1
        };
    };

    return {
        HALF,
        HEIGHT,
        MIN_SIZE,
        MAX_SHOTS,
        MAX_SLOTS,
        PHOTO_DEFAULTS,
        DATE_LIMITS,
        clampBox,
        getHalf,
        createSlot,
        isSameSlot,
        moveBox,
        resizeBox,
        expand,
        findTwin,
        makeTwin,
        findTwinDates,
        makeTwinDates,
        convertDates,
        createDate,
        placeDate,
        countPhotos,
        closeGaps,
        getChoices,
        setNumber,
        canAdd,
        addSlot,
        duplicateSlot,
        removeSlot,
        createEvenSlots,
        placePhoto,
        panPhoto,
        getScale,
        createHistory
    };
})();
