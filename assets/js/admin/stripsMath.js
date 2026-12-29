/*
 * Positions, photo numbers, and undo of the strip editor in strips.js. Nothing here touches the page.
 *
 * All numbers are pixels of the finished strip (600 x 1800) or sheet (1200 x 1800). The list always has the boxes of
 * both halves. Two boxes can be linked, one in each half: then a change of one counts for both, but each keeps its
 * own distance from the left. The strips of a sheet are not always exactly 600 px apart.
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
    // What linked boxes have in common
    const LINKED_FIELDS = ['index', 'y', 'w', 'h', ...Object.keys(PHOTO_DEFAULTS)];
    // Holes of a template may differ by a few pixels.
    const TOLERANCE = 4;

    // Only for the view with the boxes. The preview shows the real filter.
    const FILTERS = {
        antique: 'sepia(0.4) contrast(1.1)',
        aqua: 'hue-rotate(150deg) saturate(0.8)',
        blue: 'sepia(1) hue-rotate(180deg) saturate(2)',
        blur: 'blur(6px)',
        cool: 'saturate(0.9) hue-rotate(10deg)',
        dreamy: 'blur(2px)',
        everglow: 'sepia(0.3) brightness(1.05)',
        film: 'saturate(0.7) contrast(0.8) brightness(1.1)',
        fresh: 'hue-rotate(10deg) saturate(0.9)',
        glow: 'brightness(1.1) contrast(0.9)',
        golden: 'sepia(0.45) brightness(1.05)',
        grayscale: 'grayscale(1)',
        green: 'sepia(1) hue-rotate(70deg) saturate(2)',
        mono: 'grayscale(1) contrast(1.1)',
        negate: 'invert(1)',
        noir: 'grayscale(1) contrast(1.4)',
        'old-photo': 'sepia(0.4) saturate(0.7) brightness(0.9)',
        pink: 'sepia(1) hue-rotate(280deg) saturate(2)',
        red: 'sepia(1) hue-rotate(310deg) saturate(3)',
        retro: 'grayscale(0.6) sepia(0.3)',
        rosy: 'sepia(0.2) hue-rotate(-30deg)',
        'selective-blur': 'blur(2px)',
        sepia: 'sepia(0.9)',
        'sepia-dark': 'sepia(1) brightness(0.8)',
        'sepia-light': 'sepia(0.8) contrast(0.75) brightness(1.25)',
        smooth: 'blur(1px)',
        'soft-mono': 'grayscale(1) contrast(0.85) brightness(1.05)',
        summer: 'saturate(1.4) sepia(0.2)',
        vintage: 'sepia(0.5) contrast(0.9)',
        vivid: 'saturate(1.2) contrast(1.15)',
        warm: 'sepia(0.25)',
        washed: 'contrast(0.8) brightness(1.15)',
        yellow: 'sepia(1) saturate(2)'
    };

    const clamp = (value, min, max) => Math.min(max, Math.max(min, value));
    const getHalf = ({ x }) => (x >= HALF ? 1 : 0);
    const createSlot = (values) => ({ ...PHOTO_DEFAULTS, ...values });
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

    // ---------------------------------------------------------------- linked boxes

    /** @returns {number} Place of the linked box, or -1 */
    const findPartner = (slots, position) => {
        const link = slots[position]?.linkedSlotId;

        return link ? slots.findIndex(({ id }) => id === link) : -1;
    };

    const createId = (slots, half) => {
        const used = slots.map(({ id }) => id);
        const name = half ? 'right-' : 'left-';
        let number = 1;
        while (used.includes(name + number)) {
            number++;
        }

        return name + number;
    };

    const link = (slots, first, second) => {
        const next = [...slots];
        [first, second].forEach((position) => {
            next[position] = { ...next[position], id: next[position].id ?? createId(next, getHalf(next[position])) };
        });
        next[first] = { ...next[first], linkedSlotId: next[second].id };
        next[second] = { ...next[second], linkedSlotId: next[first].id };

        return next;
    };

    /** How far the right strip is from the left one: as in the other pairs, or half a sheet */
    const getDistance = (slots) => {
        const ways = slots
            .map((slot, position) => [slot, slots[findPartner(slots, position)]])
            .filter(([slot, partner]) => partner && getHalf(slot) === 0)
            .map(([slot, partner]) => partner.x - slot.x)
            .sort((a, b) => a - b);

        return ways[Math.floor(ways.length / 2)] ?? HALF;
    };

    /** The same box in the other half, linked with the given one. It is the last one of the list. */
    const addPartner = (slots, position) => {
        const slot = slots[position];
        const half = 1 - getHalf(slot);
        const partner = { ...slot, x: slot.x + (half ? 1 : -1) * getDistance(slots), id: null };

        return link([...slots, clampBox(partner, half)], position, slots.length);
    };

    /**
     * Changes a box, and the one that is linked with it. The other box keeps its own distance from the left. Only if
     * the left edge is pulled, its left edge moves as far.
     */
    const changeSlot = (slots, position, changes) => {
        const before = slots[position];
        const slot = { ...before, ...changes };
        const other = findPartner(slots, position);
        const next = [...slots];
        next[position] = slot;
        if (other >= 0) {
            const partner = { ...slots[other], x: slots[other].x + (slot.w === before.w ? 0 : slot.x - before.x) };
            LINKED_FIELDS.filter((field) => slot[field] !== before[field]).forEach((field) => {
                partner[field] = slot[field];
            });
            next[other] = clampBox(partner, getHalf(slots[other]));
        }

        return next;
    };

    /**
     * Pairs of boxes that are not linked yet, [left, right]. The same photo comes first, then the nearest box.
     */
    const findPairs = (slots) => {
        const getFree = (half) =>
            slots
                .map((slot, position) => ({ slot, position }))
                .filter(({ slot, position }) => getHalf(slot) === half && findPartner(slots, position) < 0);
        const right = getFree(1);
        const pairs = [];
        let left = getFree(0).sort((a, b) => a.slot.y - b.slot.y);
        [({ slot }, other) => slot.index === other.slot.index, () => true].forEach((isMatch) => {
            left = left.filter((item) => {
                const [best] = right
                    .filter((other) => isMatch(item, other))
                    .sort((a, b) => Math.abs(a.slot.y - item.slot.y) - Math.abs(b.slot.y - item.slot.y));
                if (!best) {
                    return true;
                }
                right.splice(right.indexOf(best), 1);
                pairs.push([item.position, best.position]);

                return false;
            });
        });

        return pairs;
    };
    const isAlike = (a, b, tolerance = 0) =>
        LINKED_FIELDS.every((field) =>
            ['y', 'w', 'h'].includes(field) ? Math.abs(a[field] - b[field]) <= tolerance : a[field] === b[field]
        );

    /** "all" boxes of a sheet are linked, "some", or "none" */
    const getLinkState = (slots) => {
        const count = slots.filter((slot, position) => findPartner(slots, position) >= 0).length;
        if (count === 0) {
            return 'none';
        }

        return count === slots.length ? 'all' : 'some';
    };

    /**
     * Links a box with the one of the other strip, which becomes the same. If there is none, it is added.
     *
     * @returns {{slots: object[], isLossy: boolean}} "isLossy" is true if the other box looked different
     */
    const linkSlot = (slots, position) => {
        const half = getHalf(slots[position]);
        const pair = findPairs(slots).find((places) => places[half] === position);
        if (!pair) {
            return { slots: canAdd(slots) ? addPartner(slots, position) : slots, isLossy: false };
        }
        const other = pair[1 - half];
        const { index } = slots[position];
        const isLossy = !isAlike(slots[position], slots[other], TOLERANCE);
        const numbered = index === slots[other].index ? slots : setNumber(slots, other, index, false);
        const same = Object.fromEntries(LINKED_FIELDS.map((field) => [field, slots[position][field]]));
        const next = [...numbered];
        next[other] = clampBox({ ...next[other], ...same }, 1 - half);

        return { slots: closeGaps(link(next, position, other)), isLossy };
    };

    /** Links all boxes. The left strip counts, and boxes that only one strip has are added to the other one. */
    const linkAll = (slots) => {
        let result = { slots, isLossy: false };
        const linkHalf = (half) => {
            for (;;) {
                const position = result.slots.findIndex(
                    (slot, place) => getHalf(slot) === half && findPartner(result.slots, place) < 0
                );
                if (position < 0) {
                    return;
                }
                const next = linkSlot(result.slots, position);
                if (next.slots === result.slots) {
                    return;
                }
                result = { slots: next.slots, isLossy: result.isLossy || next.isLossy };
            }
        };
        linkHalf(0);
        linkHalf(1);

        return result;
    };

    /** The boxes stay where they are. Without a position, all links are removed. */
    const unlink = (slots, position = null) => {
        const places = position === null ? null : [position, findPartner(slots, position)];

        return slots.map((slot, place) =>
            slot.linkedSlotId && (places === null || places.includes(place)) ? { ...slot, linkedSlotId: null } : slot
        );
    };

    /**
     * Links the boxes of a sheet that was saved before there were links, if both strips are the same. A box with an
     * ID was linked once, so staff have decided.
     */
    const linkTwins = (slots) => {
        const pairs = findPairs(slots);
        if (
            slots.length === 0 ||
            slots.some(({ id }) => id) ||
            pairs.length * 2 !== slots.length ||
            !pairs.every(([left, right]) => isAlike(slots[left], slots[right]))
        ) {
            return slots;
        }

        return pairs.reduce((result, [left, right]) => link(result, left, right), slots);
    };

    const withoutLinks = (slots) => slots.map((slot) => ({ ...slot, id: null, linkedSlotId: null }));

    /** The boxes of a strip for a sheet with this strip twice */
    const toSheet = (slots) =>
        slots.length * 2 > MAX_SLOTS
            ? slots
            : slots.reduce((result, slot, position) => addPartner(result, position), withoutLinks(slots));

    /** The boxes of one half of a sheet for a single strip */
    const toStrip = (slots) => {
        const half = slots.some((slot) => getHalf(slot) === 0) ? 0 : 1;

        return closeGaps(
            withoutLinks(slots.filter((slot) => getHalf(slot) === half).map((slot) => shift(slot, -half * HALF)))
        );
    };

    // ---------------------------------------------------------------- dates, one on each strip

    /** The date of both halves. If they are the same, only the left one is kept. */
    const expandDates = (dates, isTwin) => (isTwin ? [...dates, ...dates.map((date) => shift(date, HALF))] : dates);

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
     * The dates after they became the same in both halves, or not, or after a sheet became a strip
     *
     * @param {{isTwin: boolean}} before
     * @param {{isTwin: boolean, isSheet: boolean}} after
     */
    const convertDates = (dates, before, after) => {
        if (after.isSheet && before.isTwin === after.isTwin) {
            return dates;
        }

        return after.isSheet && before.isTwin ? expandDates(dates, true) : makeTwinDates(dates).dates;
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

    /** Numbers that a box can get without a gap. A linked box always gets the same number. */
    const getChoices = (slots, position) => {
        const count = countPhotos(slots);
        const partner = findPartner(slots, position);
        const isShared = slots.some(
            ({ index }, other) => other !== position && other !== partner && index === slots[position].index
        );

        return Array.from({ length: Math.min(MAX_SHOTS, count + (isShared ? 1 : 0)) }, (item, number) => number + 1);
    };

    /** If another box of the same strip has the number, the two boxes swap. Linked boxes follow. */
    const setNumber = (slots, position, number, isClosed = true) => {
        const { index } = slots[position];
        const changed = new Map();
        const set = (place, value) => {
            [place, findPartner(slots, place)].filter((item) => item >= 0).forEach((item) => changed.set(item, value));
        };
        [position, findPartner(slots, position)]
            .filter((place) => place >= 0)
            .forEach((place) => {
                const half = getHalf(slots[place]);
                const other = slots.findIndex(
                    (slot, item) => item !== place && slot.index === number && getHalf(slot) === half
                );
                if (other >= 0) {
                    set(other, index);
                }
            });
        set(position, number);
        const next = slots.map((slot, place) => (changed.has(place) ? { ...slot, index: changed.get(place) } : slot));

        return isClosed ? closeGaps(next) : next;
    };

    const getFreeNumber = (slots, half) => {
        const used = slots.filter((slot) => getHalf(slot) === half).map(({ index }) => index);
        const free = [1, 2, 3, 4, 5, 6].find((number) => !used.includes(number));

        return Math.min(free ?? 1, countPhotos(slots) + 1);
    };

    /** @param {boolean} isPair For a box in each strip */
    const canAdd = (slots, isPair = false) => slots.length + (isPair ? 2 : 1) <= MAX_SLOTS;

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

    /**
     * @param {boolean} isPair True to add a linked box to the other strip, too
     * @returns {object[]} All boxes, with the new ones at the end. They have the size of the given box.
     */
    const addSlot = (slots, position = slots.length - 1, isPair = false) => {
        const model = slots[position] ?? { x: 60, y: 60, w: 480, h: 360 };
        const { x, y, w, h } = slots.length ? placeCopy(model, slots) : model;
        const next = [...slots, createSlot({ index: getFreeNumber(slots, getHalf({ x })), x, y, w, h })];

        return isPair ? addPartner(next, slots.length) : next;
    };

    /** The copy shows the same photo. A linked box is copied in both strips. */
    const duplicateSlot = (slots, position) => {
        const copy = { ...placeCopy(slots[position], slots), id: null, linkedSlotId: null };
        const partner = slots[findPartner(slots, position)];
        if (!partner) {
            return [...slots, copy];
        }
        const other = clampBox({ ...copy, x: copy.x + partner.x - slots[position].x }, getHalf(partner));

        return link([...slots, copy, other], slots.length, slots.length + 1);
    };

    /** A linked box is removed from both strips. */
    const removeSlot = (slots, position) => {
        const places = [position, findPartner(slots, position)];

        return closeGaps(slots.filter((slot, place) => !places.includes(place)));
    };

    /** Boxes of the same size from top to bottom, in one strip or in both strips of a sheet */
    const createEvenSlots = (count, isSheet = false) => {
        const gap = 40;
        const h = Math.min(360, Math.floor((HEIGHT - 120 - (count - 1) * gap) / count));
        const slots = Array.from({ length: count }, (item, number) =>
            createSlot({ index: number + 1, x: 60, y: 60 + number * (h + gap), w: 480, h })
        );

        return isSheet ? toSheet(slots) : slots;
    };

    // ---------------------------------------------------------------- guides

    /** True if a box is nearer than this to an edge of its strip, or to the cut. That is only a hint. */
    const isNearEdge = (box, distance) => {
        const left = box.x - getHalf(box) * HALF;

        return (
            left < distance || HALF - left - box.w < distance || box.y < distance || HEIGHT - box.y - box.h < distance
        );
    };

    /** The correction of the printer together with that of a design, as in PrintSheetUtility::getCorrection() */
    const addCorrections = (printer, design, { offset, minScale, maxScale }) => ({
        offsetX: clamp(printer.offsetX + design.offsetX, -offset, offset),
        offsetY: clamp(printer.offsetY + design.offsetY, -offset, offset),
        bleedScale: clamp((printer.bleedScale * design.bleedScale) / 100, minScale, maxScale)
    });

    /**
     * Parts of the picture that a correction moves over the edge of the sheet, so they are not printed. A single strip
     * is printed twice, and what one of them loses counts.
     *
     * @param {{width: number}} canvas
     * @returns {{x: number, y: number, w: number, h: number}[]}
     */
    const getLostParts = ({ width }, { offsetX, offsetY, bleedScale }) => {
        const scale = bleedScale / 100;
        const [left, right] = [0, HALF * 2].map((edge) => (edge - offsetX - HALF) / scale + HALF);
        const [top, bottom] = [0, HEIGHT].map((edge) => (edge - offsetY - HEIGHT / 2) / scale + HEIGHT / 2);
        // The right edge of a single strip is the one of its second print.
        const end = right - (HALF * 2 - width);

        return [
            { x: 0, y: 0, w: left, h: HEIGHT },
            { x: end, y: 0, w: width - end, h: HEIGHT },
            { x: 0, y: 0, w: width, h: top },
            { x: 0, y: bottom, w: width, h: HEIGHT - bottom }
        ].filter(({ w, h }) => w >= 1 && h >= 1);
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
        FILTERS,
        DATE_LIMITS,
        clampBox,
        getHalf,
        createSlot,
        moveBox,
        resizeBox,
        findPartner,
        changeSlot,
        getLinkState,
        linkSlot,
        linkAll,
        unlink,
        linkTwins,
        toSheet,
        toStrip,
        expandDates,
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
        isNearEdge,
        addCorrections,
        getLostParts,
        placePhoto,
        panPhoto,
        getScale,
        createHistory
    };
})();
