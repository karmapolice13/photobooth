/* globals stripsMath */
/*
 * The items of the Template Editor (admin/templates): new items, moving, turning, resizing, layers, and the strip.json
 * that the booth needs. Nothing here touches the page. templateDraw.js draws the items, and templates.js is the page.
 *
 * An item has its place before it is turned: "x", "y", "w", and "h" in pixels of the finished picture. It turns around
 * its center. The first item of the list is at the bottom. docs/workflow.md (Contract: template editor) has all fields.
 */
// eslint-disable-next-line no-unused-vars
const templateItems = (function () {
    const { HALF, HEIGHT, MIN_SIZE, MAX_SHOTS, MAX_SLOTS, DATE_LIMITS } = stripsMath;
    const SHEET = 'two-up-sheet';
    const STRIP = 'single-strip';
    // The whole paper without a cut. The saved design calls both "full-sheet" and tells them apart by their canvas.
    const FULL = 'full-sheet';
    const FULL_WIDE = 'full-sheet-wide';
    const CANVAS = {
        [STRIP]: { width: HALF, height: HEIGHT },
        [SHEET]: { width: HALF * 2, height: HEIGHT },
        [FULL]: { width: HALF * 2, height: HEIGHT },
        [FULL_WIDE]: { width: HEIGHT, height: HALF * 2 }
    };
    const isFull = (sheetMode) => sheetMode === FULL || sheetMode === FULL_WIDE;
    /** @returns {string} The key of CANVAS for a saved design */
    const getMode = ({ sheetMode, canvas }) =>
        sheetMode === FULL && canvas.width > canvas.height ? FULL_WIDE : sheetMode;
    /** Photos and dates stay inside one part: a strip, or the whole paper without a cut. */
    const getPart = (sheetMode) => (sheetMode === SHEET ? HALF : CANVAS[sheetMode].width);
    const MAX_ITEMS = 60;
    const COMMON = { rotation: 0, opacity: 100, locked: false, hidden: false };
    const NO_STROKE = { stroke: '#4c371c', strokeWidth: 0 };
    const TYPES = {
        photo: {
            w: 480,
            h: 360,
            ...NO_STROKE,
            index: 1,
            shape: 'rect',
            radius: 0,
            zoom: 1,
            panX: 0,
            panY: 0,
            flip: 'none',
            filter: null
        },
        picture: { w: 300, h: 300, picture: '', radius: 0, flip: 'none' },
        text: {
            w: 300,
            h: 80,
            ...NO_STROKE,
            text: '',
            font: 'dosis',
            size: 64,
            color: '#4c371c',
            align: 'center',
            bold: false,
            italic: false,
            spacing: 0,
            leading: 120
        },
        rect: { w: 300, h: 200, ...NO_STROKE, fill: '#df7b3a', radius: 0 },
        ellipse: { w: 240, h: 240, ...NO_STROKE, fill: '#d9b36a' },
        qr: { w: 200, h: 200, link: '', color: '#000000', back: '#ffffff' },
        date: { w: 480, h: 48, font: 'dosis', color: '#4c371c', align: 'center', format: 'long' }
    };
    // These are placed by the booth, so they have to stay inside one strip.
    const isPlaced = ({ type }) => type === 'photo' || type === 'date';
    const canTurn = ({ type }) => type !== 'date';
    /** Pictures, texts, and codes keep their shape. */
    const keepsRatio = ({ type }) => ['picture', 'text', 'qr'].includes(type);

    const clamp = (value, min, max) => Math.min(max, Math.max(min, value));
    const round = (value) => Math.round(value * 10) / 10;
    const getCenter = ({ x, y, w, h }) => ({ x: x + w / 2, y: y + h / 2 });
    const turn = (x, y, degrees) => {
        const angle = (degrees * Math.PI) / 180;

        return {
            x: x * Math.cos(angle) - y * Math.sin(angle),
            y: x * Math.sin(angle) + y * Math.cos(angle)
        };
    };

    /** The upright box around an item, also if it is turned */
    const getBounds = (item) => {
        const angle = (item.rotation * Math.PI) / 180;
        const [cos, sin] = [Math.abs(Math.cos(angle)), Math.abs(Math.sin(angle))];
        const w = item.w * cos + item.h * sin;
        const h = item.w * sin + item.h * cos;
        const center = getCenter(item);

        return { x: center.x - w / 2, y: center.y - h / 2, w, h };
    };

    const contains = (item, x, y, margin = 0) => {
        const center = getCenter(item);
        const point = turn(x - center.x, y - center.y, -item.rotation);

        return Math.abs(point.x) <= item.w / 2 + margin && Math.abs(point.y) <= item.h / 2 + margin;
    };

    /** The uppermost item at this point. Dates are always in front, as on the finished strip. */
    const find = (items, x, y, margin = 0) =>
        [...items.filter(({ type }) => type !== 'date'), ...items.filter(({ type }) => type === 'date')].findLast(
            (item) => !item.hidden && !item.locked && contains(item, x, y, margin)
        ) ?? null;

    const createId = (items) => {
        const used = new Set(items.map(({ id }) => id));
        let number = items.length + 1;
        while (used.has('item-' + number)) {
            number += 1;
        }

        return 'item-' + number;
    };

    /** Keeps an item where it can be used. */
    const constrain = (item, sheetMode) => {
        const { width, height } = CANVAS[sheetMode];
        const center = getCenter(item);
        if (!isPlaced(item)) {
            // At least the center stays on the picture, so nobody loses an item.
            return {
                ...item,
                x: round(clamp(center.x, 0, width) - item.w / 2),
                y: round(clamp(center.y, 0, height) - item.h / 2),
                w: round(item.w),
                h: round(item.h)
            };
        }
        const part = getPart(sheetMode);
        const left = sheetMode === SHEET && center.x >= HALF ? HALF : 0;
        if (item.type === 'date') {
            const w = clamp(Math.round(item.w), DATE_LIMITS.minW, part);
            const h = clamp(Math.round(item.h), DATE_LIMITS.minH, DATE_LIMITS.maxH);

            return {
                ...item,
                x: clamp(Math.round(item.x), left, left + part - w),
                y: clamp(Math.round(item.y), 0, height - h),
                w,
                h,
                rotation: 0
            };
        }
        const [w, h] = [Math.max(MIN_SIZE, item.w), Math.max(MIN_SIZE, item.h)];
        const size = getBounds({ ...item, w, h });
        const scale = Math.min(1, part / size.w, height / size.h);
        const whole = item.rotation === 0 ? Math.round : round;
        const next = { ...item, w: whole(w * scale), h: whole(h * scale) };
        const bounds = getBounds(next);

        return {
            ...next,
            x: whole(clamp(center.x, left + bounds.w / 2, left + part - bounds.w / 2) - next.w / 2),
            y: whole(clamp(center.y, bounds.h / 2, height - bounds.h / 2) - next.h / 2)
        };
    };

    // ---------------------------------------------------------------- moving, resizing, turning

    /** Lines that items stick to: the edges and centers of the picture, both strips, and the other items */
    const getTargets = (others, sheetMode) => {
        const { width, height } = CANVAS[sheetMode];
        const boxes = others.filter(({ hidden }) => !hidden).map(getBounds);
        const strips = sheetMode === SHEET ? [HALF / 2, HALF, HALF * 1.5] : [];

        return {
            x: [0, width / 2, width, ...strips, ...boxes.flatMap(({ x, w }) => [x, x + w / 2, x + w])],
            y: [0, height / 2, height, ...boxes.flatMap(({ y, h }) => [y, y + h / 2, y + h])]
        };
    };
    const getSnap = (points, lines, threshold) => {
        let best = { way: 0, distance: threshold + 0.001, line: null };
        points.forEach((point) =>
            lines.forEach((line) => {
                const distance = Math.abs(line - point);
                if (distance < best.distance) {
                    best = { way: line - point, distance, line };
                }
            })
        );

        return best;
    };

    /** @returns {{item: object, lines: {x: number[], y: number[]}}} */
    const move = (item, dx, dy, { sheetMode, others = [], threshold = 0 }) => {
        const free = { ...item, x: item.x + dx, y: item.y + dy };
        if (!threshold) {
            return { item: constrain(free, sheetMode), lines: { x: [], y: [] } };
        }
        const targets = getTargets(others, sheetMode);
        const { x, y, w, h } = getBounds(free);
        const snapX = getSnap([x, x + w / 2, x + w], targets.x, threshold);
        const snapY = getSnap([y, y + h / 2, y + h], targets.y, threshold);
        const lines = ({ line }) => (line === null ? [] : [line]);

        return {
            item: constrain({ ...free, x: free.x + snapX.way, y: free.y + snapY.way }, sheetMode),
            lines: { x: lines(snapX), y: lines(snapY) }
        };
    };

    /**
     * The opposite corner or edge stays where it is, also if the item is turned.
     *
     * @param {string} handle Edges that move, for example "nw" for the upper left corner
     */
    const resize = (item, handle, dx, dy, { sheetMode, keepRatio = keepsRatio(item) }) => {
        const way = turn(dx, dy, -item.rotation);
        const sideX = Number(handle.includes('e')) - Number(handle.includes('w'));
        const sideY = Number(handle.includes('s')) - Number(handle.includes('n'));
        const min = item.type === 'photo' ? MIN_SIZE : 4;
        let w = Math.max(min, item.w + sideX * way.x);
        let h = Math.max(min, item.h + sideY * way.y);
        if (keepRatio) {
            const scales = [...(sideX ? [w / item.w] : []), ...(sideY ? [h / item.h] : [])];
            const scale = Math.max(...scales, min / item.w, min / item.h);
            [w, h] = [item.w * scale, item.h * scale];
        }
        const shift = turn((sideX * (w - item.w)) / 2, (sideY * (h - item.h)) / 2, item.rotation);
        const center = getCenter(item);
        const next = { ...item, x: center.x + shift.x - w / 2, y: center.y + shift.y - h / 2, w, h };
        if (item.type === 'text') {
            next.size = clamp(round((item.size * w) / item.w), 8, 800);
        }

        return constrain(next, sheetMode);
    };

    /** Turns an item so that its upper edge points to this place. It stays straight near each quarter. */
    const rotate = (item, x, y, { sheetMode, snap = true }) => {
        const center = getCenter(item);
        let angle = (Math.atan2(y - center.y, x - center.x) * 180) / Math.PI + 90;
        angle = ((((angle + 180) % 360) + 360) % 360) - 180;
        const quarter = Math.round(angle / 45) * 45;
        if (snap && Math.abs(angle - quarter) < 3) {
            angle = quarter;
        }

        return constrain({ ...item, rotation: Math.round(angle) }, sheetMode);
    };

    // ---------------------------------------------------------------- the list

    const isRight = (item) => getCenter(item).x >= HALF;

    /** Photos are numbered from 1 without gaps, because guests take exactly these photos. */
    const closeGaps = (items) => {
        const used = [...new Set(items.filter(({ type }) => type === 'photo').map(({ index }) => index))].sort(
            (a, b) => a - b
        );

        return items.map((item) => (item.type === 'photo' ? { ...item, index: used.indexOf(item.index) + 1 } : item));
    };

    const countPhotos = (items) =>
        Math.max(0, ...items.filter(({ type }) => type === 'photo').map(({ index }) => index));

    /**
     * True if there is space for one more item of this type. A date is there once for each strip.
     */
    const canAdd = (items, type, sheetMode) => {
        const count = items.filter((item) => item.type === type).length;
        const limits = { photo: MAX_SLOTS, date: sheetMode === SHEET ? 2 : 1 };

        return items.length < MAX_ITEMS && count < (limits[type] ?? Infinity);
    };

    /** A new item in the middle, or in the strip that still needs it. Then in front of all others. */
    const add = (items, type, values, sheetMode) => {
        const { width, height } = CANVAS[sheetMode];
        const item = { type, ...COMMON, ...TYPES[type], ...values, id: createId(items) };
        const same = items.filter((other) => other.type === type);
        const isRightNext = sheetMode === SHEET && same.filter(isRight).length < same.filter((o) => !isRight(o)).length;
        const middle = sheetMode === SHEET && isPlaced(item) ? HALF / 2 + (isRightNext ? HALF : 0) : width / 2;
        item.x = values.x ?? middle - item.w / 2;
        item.y = values.y ?? (type === 'date' ? height - 120 : (height - item.h) / 2);
        // Never exactly on top of another item
        const isTaken = (other) => Math.hypot(other.x - item.x, other.y - item.y) < 10;
        while (!isPlaced(item) && items.some(isTaken) && item.y < height - 100) {
            item.x += 30;
            item.y += 30;
        }
        if (type === 'photo' && !values.index) {
            const half = same.filter((other) => sheetMode !== SHEET || isRight(other) === isRightNext);
            item.index = Math.min(MAX_SHOTS, half.length + 1, countPhotos(items) + 1);
        }

        return [...items, constrain(item, sheetMode)];
    };

    const change = (items, id, changes, sheetMode) =>
        items.map((item) => (item.id === id ? constrain({ ...item, ...changes }, sheetMode) : item));

    const remove = (items, id) => closeGaps(items.filter((item) => item.id !== id));

    const duplicate = (items, id, sheetMode) => {
        const position = items.findIndex((item) => item.id === id);
        const { x, y, ...item } = items[position];
        const copy = constrain({ ...item, x: x + 30, y: y + 30, id: createId(items) }, sheetMode);

        return { items: items.toSpliced(position + 1, 0, copy), id: copy.id };
    };

    /** Puts an item at a position, counted from the back. */
    const moveTo = (items, id, position) => {
        const others = items.filter((item) => item.id !== id);
        others.splice(
            position,
            0,
            items.find((item) => item.id === id)
        );

        return others;
    };

    /** @param {"front"|"forward"|"backward"|"back"} way */
    const reorder = (items, id, way) => {
        const from = items.findIndex((item) => item.id === id);
        const to = { front: items.length - 1, forward: from + 1, backward: from - 1, back: 0 }[way];

        return items.toSpliced(from, 1).toSpliced(clamp(to, 0, items.length - 1), 0, items[from]);
    };

    /** @param {"left"|"center"|"right"|"top"|"middle"|"bottom"} side of the strip where the item is */
    const align = (item, side, sheetMode, margin = 0) => {
        const bounds = getBounds(item);
        const part = getPart(sheetMode);
        const { height } = CANVAS[sheetMode];
        const left = sheetMode === SHEET && getCenter(item).x >= HALF ? HALF : 0;
        const [dx, dy] = {
            left: [left + margin - bounds.x, 0],
            center: [left + (part - bounds.w) / 2 - bounds.x, 0],
            right: [left + part - margin - bounds.w - bounds.x, 0],
            top: [0, margin - bounds.y],
            middle: [0, (height - bounds.h) / 2 - bounds.y],
            bottom: [0, height - margin - bounds.h - bounds.y]
        }[side];

        return constrain({ ...item, x: item.x + dx, y: item.y + dy }, sheetMode);
    };

    /**
     * Makes the right strip like the left one. Items across the cut, such as a background, stay as they are.
     */
    const copyToRight = (items) => {
        const isAcross = (item) => {
            const { x, w } = getBounds(item);

            return !isPlaced(item) && x < HALF - 1 && x + w > HALF + 1;
        };
        let next = items.filter((item) => isAcross(item) || !isRight(item));
        items.forEach((item) => {
            if (!isAcross(item) && !isRight(item) && next.length < MAX_ITEMS) {
                const position = next.findIndex(({ id }) => id === item.id);
                next = next.toSpliced(position + 1, 0, {
                    ...item,
                    x: item.x + HALF,
                    id: createId([...next, ...items])
                });
            }
        });

        return closeGaps(next);
    };

    /** Photo boxes in rows, with space for a name or a logo at the bottom. Three photos get a large one. */
    const createFullPhotos = (count, { width, height }) => {
        const [margin, gap, foot] = [50, 30, 240];
        const [w, h] = [width - 2 * margin, height - margin - foot];
        const isWide = width > height;
        const cut = (size, parts) => Math.floor((size - gap * (parts - 1)) / parts);
        const small = isWide ? [cut(w, 3), cut(h, 2)] : [cut(w, 2), cut(h, 3)];
        const boxes = {
            0: [],
            1: [[0, 0, w, h]],
            2: isWide
                ? [0, 1].map((n) => [n * (cut(w, 2) + gap), 0, cut(w, 2), h])
                : [0, 1].map((n) => [0, n * (cut(h, 2) + gap), w, cut(h, 2)]),
            3: isWide
                ? [
                      [0, 0, 2 * small[0] + gap, h],
                      ...[0, 1].map((n) => [2 * (small[0] + gap), n * (small[1] + gap), small[0], small[1]])
                  ]
                : [
                      [0, 0, w, 2 * small[1] + gap],
                      ...[0, 1].map((n) => [n * (small[0] + gap), 2 * (small[1] + gap), small[0], small[1]])
                  ],
            4: [0, 1, 2, 3].map((n) => [
                (n % 2) * (cut(w, 2) + gap),
                Math.floor(n / 2) * (cut(h, 2) + gap),
                cut(w, 2),
                cut(h, 2)
            ])
        }[count];

        return boxes.map(([x, y, boxWidth, boxHeight], position) => ({
            ...COMMON,
            ...TYPES.photo,
            id: 'item-' + (position + 1),
            type: 'photo',
            index: position + 1,
            x: margin + x,
            y: margin + y,
            w: boxWidth,
            h: boxHeight
        }));
    };

    /** Photo boxes below each other, with space for a name or a logo at the bottom */
    const createPhotos = (count, sheetMode) => {
        if (isFull(sheetMode)) {
            return createFullPhotos(count, CANVAS[sheetMode]);
        }
        const [margin, gap, foot] = [40, 24, 220];
        const h = Math.floor((HEIGHT - margin - foot - gap * (count - 1)) / count);
        const left = Array.from({ length: count }, (none, position) => ({
            ...COMMON,
            ...TYPES.photo,
            id: 'item-' + (position + 1),
            type: 'photo',
            index: position + 1,
            x: margin,
            y: margin + position * (h + gap),
            w: HALF - 2 * margin,
            h
        }));

        return sheetMode === SHEET ? copyToRight(left) : left;
    };

    // ---------------------------------------------------------------- strip.json

    /**
     * What the booth needs to know: which photo goes where, and the date.
     *
     * A turned photo gets the upright box around it. The template covers its corners.
     */
    const toDesign = (items, sheetMode) => {
        const part = getPart(sheetMode);
        const { height } = CANVAS[sheetMode];
        const shown = items.filter(({ hidden }) => !hidden);
        const used = closeGaps(shown.filter(({ type }) => type === 'photo'));
        const slots = used
            .map((item) => {
                const bounds = getBounds(item);
                const left = sheetMode === SHEET && isRight(item) ? HALF : 0;
                const x = clamp(Math.floor(bounds.x + 0.05), left, left + part - MIN_SIZE);
                const y = clamp(Math.floor(bounds.y + 0.05), 0, height - MIN_SIZE);

                return {
                    index: item.index,
                    x,
                    y,
                    w: clamp(Math.ceil(bounds.x + bounds.w - 0.05) - x, MIN_SIZE, left + part - x),
                    h: clamp(Math.ceil(bounds.y + bounds.h - 0.05) - y, MIN_SIZE, height - y),
                    fit: 'cover',
                    zoom: item.zoom,
                    panX: item.panX,
                    panY: item.panY,
                    rotation: item.rotation,
                    flip: item.flip,
                    filter: item.filter
                };
            })
            .sort((a, b) => a.index - b.index);
        const dates = shown
            .filter(({ type }) => type === 'date')
            .map(({ x, y, w, h, font, color, align: side, format }) => ({
                x,
                y,
                w,
                h,
                font,
                color,
                align: side,
                format
            }))
            .sort((a, b) => a.x - b.x);

        return { shotCount: countPhotos(used), slots, dates };
    };

    /** Two dates in the same strip cannot be printed. */
    const hasDateTwice = (items, sheetMode) => {
        const dates = items.filter(({ type, hidden }) => type === 'date' && !hidden);

        return dates.length > 1 && (sheetMode !== SHEET || dates.every(isRight) || !dates.some(isRight));
    };

    /** Photos lie behind each other by their number, not by their layer. */
    const haveSharedSpace = (items) => {
        const boxes = items.filter(({ type, hidden }) => type === 'photo' && !hidden).map(getBounds);

        return boxes.some((a, position) =>
            boxes
                .slice(position + 1)
                .some((b) => a.x < b.x + b.w - 2 && b.x < a.x + a.w - 2 && a.y < b.y + b.h - 2 && b.y < a.y + a.h - 2)
        );
    };

    return {
        SHEET,
        STRIP,
        FULL,
        CANVAS,
        isFull,
        getMode,
        getPart,
        MAX_ITEMS,
        TYPES,
        isPlaced,
        canTurn,
        keepsRatio,
        getBounds,
        getCenter,
        contains,
        find,
        constrain,
        move,
        resize,
        rotate,
        canAdd,
        add,
        change,
        remove,
        duplicate,
        reorder,
        moveTo,
        align,
        copyToRight,
        createPhotos,
        countPhotos,
        toDesign,
        hasDateTwice,
        haveSharedSpace
    };
})();
