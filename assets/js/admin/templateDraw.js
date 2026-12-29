/* globals stripsMath templateItems */
/*
 * Draws the items of the Template Editor on a canvas. The same code draws the view of the editor and the finished
 * template, so both look the same.
 *
 * The template is one picture with see-through places for the photos. The booth puts the photos behind it.
 */
// eslint-disable-next-line no-unused-vars
const templateDraw = (function () {
    const createCanvas = (width, height) => {
        const canvas = document.createElement('canvas');
        [canvas.width, canvas.height] = [width, height];

        return canvas;
    };
    const isMirrored = (flip, side) => flip === side || flip === 'both';

    // ---------------------------------------------------------------- fonts

    let fonts = {};
    const loading = new Map();
    /** @param {Object<string, string[]>} list Addresses for normal and bold by the name in the design */
    const setFonts = (list) => {
        fonts = list;
    };
    const getFamily = (font) => `"Template ${font}"`;
    /** Loads the fonts of these texts. A missing file is no error, because then the browser uses another font. */
    const loadFonts = (items) => {
        const names = new Set(items.filter(({ type }) => type === 'text').map(({ font }) => font));

        return Promise.all(
            [...names].map((name) => {
                if (!loading.has(name)) {
                    const faces = (fonts[name] ?? []).map((url, position, all) => {
                        const isOnly = all.length === 1;
                        const weight = position === 0 ? '400' : '700';
                        const face = new FontFace(`Template ${name}`, `url("${url}")`, isOnly ? {} : { weight });
                        document.fonts.add(face);

                        return face.load();
                    });
                    loading.set(
                        name,
                        Promise.all(faces).catch(() => undefined)
                    );
                }

                return loading.get(name);
            })
        );
    };

    // ---------------------------------------------------------------- texts

    const useFont = (context, { font, size, bold, italic, spacing }) => {
        context.font = `${italic ? 'italic ' : ''}${bold ? 700 : 400} ${size}px ${getFamily(font)}, sans-serif`;
        context.letterSpacing = spacing + 'px';
        context.textBaseline = 'alphabetic';
    };
    const ruler = createCanvas(1, 1).getContext('2d');
    /** Size of a text. Its box follows from the words and the font. */
    const measure = (item) => {
        useFont(ruler, item);
        const lines = item.text.split('\n');
        const widths = lines.map((line) => ruler.measureText(line).width);

        return {
            w: Math.max(10, Math.ceil(Math.max(...widths))),
            h: Math.ceil((lines.length * item.size * item.leading) / 100)
        };
    };
    /** The text with its box. The side that the text is aligned to stays in its place. */
    const fitText = (item) => {
        if (item.type !== 'text') {
            return item;
        }
        const { w, h } = measure(item);
        const angle = (item.rotation * Math.PI) / 180;
        const way = { left: 0.5, center: 0, right: -0.5 }[item.align] * (w - item.w);
        const x = item.x + item.w / 2 + way * Math.cos(angle) - w / 2;
        const y = item.y + item.h / 2 + way * Math.sin(angle) - h / 2;

        return { ...item, x, y, w, h };
    };

    const drawText = (context, item) => {
        useFont(context, item);
        context.textAlign = 'left';
        const height = (item.size * item.leading) / 100;
        const { fontBoundingBoxAscent: ascent, fontBoundingBoxDescent: descent } = context.measureText('A');
        item.text.split('\n').forEach((line, position) => {
            const free = item.w - context.measureText(line).width;
            const x = -item.w / 2 + free * { left: 0, center: 0.5, right: 1 }[item.align];
            const y = -item.h / 2 + position * height + (height - ascent - descent) / 2 + ascent;
            if (item.strokeWidth > 0) {
                context.lineJoin = 'round';
                context.lineWidth = item.strokeWidth * 2;
                context.strokeStyle = item.stroke;
                context.strokeText(line, x, y);
            }
            context.fillStyle = item.color;
            context.fillText(line, x, y);
        });
    };

    // ---------------------------------------------------------------- shapes, pictures, codes

    /** The outline of an item around the point 0, 0. "inset" makes it smaller on each side. */
    const tracePath = (context, { w, h, shape, type, radius = 0 }, inset = 0) => {
        const [width, height] = [Math.max(0, w - 2 * inset), Math.max(0, h - 2 * inset)];
        context.beginPath();
        if (type === 'ellipse' || shape === 'ellipse') {
            context.ellipse(0, 0, width / 2, height / 2, 0, 0, Math.PI * 2);
        } else {
            const corner = Math.max(0, ((radius / 100) * Math.min(w, h)) / 2 - inset);
            context.roundRect(-width / 2, -height / 2, width, height, corner);
        }
    };
    /** Lines are inside the item, so its size stays as it is. */
    const drawStroke = (context, item) => {
        const width = Math.min(item.strokeWidth, item.w / 2, item.h / 2);
        if (width > 0) {
            tracePath(context, item, width / 2);
            context.lineWidth = width;
            context.strokeStyle = item.stroke;
            context.stroke();
        }
    };
    const drawCode = (context, { w, h, color, back }, rows) => {
        context.fillStyle = back;
        context.fillRect(-w / 2, -h / 2, w, h);
        // The quiet zone of the standard has 4 modules.
        const size = Math.min(w, h) / (rows.length + 8);
        context.fillStyle = color;
        rows.forEach((row, y) =>
            [...row].forEach((value, x) => {
                if (value === '1') {
                    const [left, top] = [(x + 4) * size - w / 2, (y + 4) * size - h / 2];
                    // A little wider, so there are no light lines between the modules
                    context.fillRect(left, top, size + 0.3, size + 0.3);
                }
            })
        );
    };

    const drawItem = (context, item, { pictures, codes }) => {
        const { x, y } = templateItems.getCenter(item);
        context.save();
        context.translate(x, y);
        context.rotate((item.rotation * Math.PI) / 180);
        if (item.type === 'photo') {
            context.globalCompositeOperation = 'destination-out';
            tracePath(context, item);
            context.fill();
            context.globalCompositeOperation = 'source-over';
            drawStroke(context, item);
        } else {
            context.globalAlpha = item.opacity / 100;
            if (item.type === 'text') {
                drawText(context, item);
            } else if (item.type === 'picture') {
                const image = pictures.get(item.picture);
                tracePath(context, item);
                context.clip();
                context.scale(isMirrored(item.flip, 'horizontal') ? -1 : 1, isMirrored(item.flip, 'vertical') ? -1 : 1);
                if (image) {
                    context.drawImage(image, -item.w / 2, -item.h / 2, item.w, item.h);
                }
            } else if (item.type === 'qr') {
                const rows = codes.get(item.link);
                if (rows) {
                    drawCode(context, item, rows);
                } else {
                    context.fillStyle = item.back;
                    context.fillRect(-item.w / 2, -item.h / 2, item.w, item.h);
                }
            } else {
                tracePath(context, item);
                context.fillStyle = item.fill;
                context.fill();
                drawStroke(context, item);
            }
        }
        context.restore();
    };

    /**
     * The template with see-through places for the photos. Dates are not on it, because the booth writes them.
     *
     * @param {{background: string, items: object[]}} artwork
     * @param {{width: number, height: number}} size of the finished picture
     * @param {{pictures: Map, codes: Map}} assets Loaded pictures by name, and rows of the codes by link
     */
    const drawTemplate = (artwork, { width, height }, assets, scale = 1) => {
        const canvas = createCanvas(Math.round(width * scale), Math.round(height * scale));
        const context = canvas.getContext('2d');
        context.imageSmoothingQuality = 'high';
        context.scale(scale, scale);
        context.fillStyle = artwork.background;
        context.fillRect(0, 0, width, height);
        artwork.items
            .filter(({ type, hidden }) => type !== 'date' && !hidden)
            .forEach((item) => drawItem(context, item, assets));

        return canvas;
    };

    // ---------------------------------------------------------------- the finished picture, as the booth draws it

    const isLight = (color) => {
        const [red, green, blue] = [1, 3, 5].map((start) => parseInt(color.slice(start, start + 2), 16));

        return red * 0.299 + green * 0.587 + blue * 0.114 > 140;
    };
    /** A plain box with the number of the photo, so nothing distracts from the design. */
    const drawNumber = (context, { x, y, w, h, index }, color) => {
        context.save();
        context.fillStyle = color;
        context.fillRect(x, y, w, h);
        context.font = `600 ${Math.min(w, h) * 0.45}px "Strip Dosis", sans-serif`;
        context.textAlign = 'center';
        context.textBaseline = 'alphabetic';
        const { actualBoundingBoxAscent: top, actualBoundingBoxDescent: bottom } = context.measureText(index);
        context.fillStyle = isLight(color) ? 'rgb(40 34 20 / 55%)' : 'rgb(255 255 255 / 80%)';
        context.fillText(index, x + w / 2, y + h / 2 + (top - bottom) / 2);
        context.restore();
    };
    /** A thin line at the edge, so a box can also be seen on a design with its color. The template hides its outer half. */
    const drawEdge = (context, item) => {
        const { x, y } = templateItems.getCenter(item);
        context.save();
        context.translate(x, y);
        context.rotate((item.rotation * Math.PI) / 180);
        tracePath(context, item);
        context.lineWidth = 6;
        context.strokeStyle = '#c9c4b5';
        context.stroke();
        context.restore();
    };

    const drawPhoto = (context, slot, photo) => {
        context.save();
        context.beginPath();
        context.rect(slot.x, slot.y, slot.w, slot.h);
        context.clip();
        context.translate(slot.x + slot.w / 2, slot.y + slot.h / 2);
        context.fillStyle = '#c9c4b5';
        context.fillRect(-slot.w / 2, -slot.h / 2, slot.w, slot.h);
        const place = stripsMath.placePhoto({ w: photo.naturalWidth, h: photo.naturalHeight }, slot);
        context.rotate((slot.rotation * Math.PI) / 180);
        context.translate(place.x, place.y);
        context.scale(isMirrored(slot.flip, 'horizontal') ? -1 : 1, isMirrored(slot.flip, 'vertical') ? -1 : 1);
        context.filter = stripsMath.FILTERS[slot.filter] ?? 'none';
        context.drawImage(photo, -place.w / 2, -place.h / 2, place.w, place.h);
        context.restore();
    };

    const drawDate = (context, date, { text, letters }) => {
        const family = { dosis: '"Strip Dosis"', script: '"Strip Script"' }[date.font];
        ruler.font = '100px ' + family;
        ruler.letterSpacing = '0px';
        ruler.fontKerning = 'none';
        const words = ruler.measureText(text);
        const height = ruler.measureText(letters);
        const { size, x, y } = stripsMath.placeDate(date, {
            left: -words.actualBoundingBoxLeft,
            right: words.actualBoundingBoxRight,
            top: -height.actualBoundingBoxAscent,
            bottom: height.actualBoundingBoxDescent
        });
        ruler.fontKerning = 'auto';
        context.save();
        context.font = `${size}px ${family}`;
        context.fontKerning = 'none';
        context.textAlign = 'left';
        context.fillStyle = date.color;
        context.fillText(text, date.x + x, date.y + y);
        context.restore();
    };

    /**
     * @param {HTMLCanvasElement} canvas Gets the size of the picture in this scale
     * @param {{samples: HTMLImageElement[], dates: object}} assets Without samples, the boxes have the
     *     color "boxColor" (#rrggbb) and their numbers. Also "pictures" and "codes" as for drawTemplate()
     */
    const drawAll = (canvas, artwork, sheetMode, assets, scale) => {
        const { width, height } = templateItems.CANVAS[sheetMode];
        const { slots, dates } = templateItems.toDesign(artwork.items, sheetMode);
        const template = drawTemplate(artwork, { width, height }, assets, scale);
        if (canvas.width !== template.width || canvas.height !== template.height) {
            [canvas.width, canvas.height] = [template.width, template.height];
        }
        const context = canvas.getContext('2d');
        context.setTransform(scale, 0, 0, scale, 0, 0);
        context.fillStyle = '#fff';
        context.fillRect(0, 0, width, height);
        if (assets.samples.length > 0) {
            slots.forEach((slot) => drawPhoto(context, slot, assets.samples[(slot.index - 1) % assets.samples.length]));
        } else {
            slots.forEach((slot) => drawNumber(context, slot, assets.boxColor));
            artwork.items
                .filter(({ type, hidden }) => type === 'photo' && !hidden)
                .forEach((item) => drawEdge(context, item));
        }
        context.setTransform(1, 0, 0, 1, 0, 0);
        context.drawImage(template, 0, 0);
        context.setTransform(scale, 0, 0, scale, 0, 0);
        dates.forEach((date) => drawDate(context, date, assets.dates[date.format]));
    };

    return { setFonts, loadFonts, getFamily, fitText, drawTemplate, drawAll };
})();
