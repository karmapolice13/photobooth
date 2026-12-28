/* Builds the .ico files one folder up from the .svg files in this folder.
   Needs Playwright with Chromium. It is not part of package.json, so use an installed one:
   NODE_PATH="$(npm root -g)" node resources/windows/icons/source/build-icons.cjs */
const fs = require('node:fs');
const path = require('node:path');
const { chromium } = require('playwright');

const sizes = [16, 24, 32, 48, 64, 128, 256];

// Some parts of Windows only read uncompressed small pictures: 32-bit BGRA rows from the bottom up, then a 1-bit mask.
function toBitmap(size, pixels) {
    const header = Buffer.alloc(40);
    header.writeUInt32LE(40, 0);
    header.writeInt32LE(size, 4);
    header.writeInt32LE(size * 2, 8);
    header.writeUInt16LE(1, 12);
    header.writeUInt16LE(32, 14);
    const colors = Buffer.alloc(size * size * 4);
    const maskRow = Math.ceil(size / 32) * 4;
    const mask = Buffer.alloc(maskRow * size);
    for (let y = 0; y < size; y++) {
        for (let x = 0; x < size; x++) {
            const from = ((size - 1 - y) * size + x) * 4;
            const [red, green, blue, alpha] = pixels.slice(from, from + 4);
            colors.set([blue, green, red, alpha], (y * size + x) * 4);
            if (alpha === 0) {
                mask[y * maskRow + (x >> 3)] |= 0x80 >> (x & 7);
            }
        }
    }
    return Buffer.concat([header, colors, mask]);
}

function toIcon(images) {
    const head = Buffer.alloc(6 + images.length * 16);
    head.writeUInt16LE(1, 2);
    head.writeUInt16LE(images.length, 4);
    let offset = head.length;
    images.forEach(({ size, data }, index) => {
        const at = 6 + index * 16;
        // 0 means 256
        head[at] = size % 256;
        head[at + 1] = size % 256;
        head.writeUInt16LE(1, at + 4);
        head.writeUInt16LE(32, at + 6);
        head.writeUInt32LE(data.length, at + 8);
        head.writeUInt32LE(offset, at + 12);
        offset += data.length;
    });
    return Buffer.concat([head, ...images.map(({ data }) => data)]);
}

(async () => {
    const browser = await chromium.launch();
    const page = await browser.newPage();
    for (const name of fs.readdirSync(__dirname).filter((file) => file.endsWith('.svg'))) {
        const svg = fs.readFileSync(path.join(__dirname, name), 'base64');
        const images = [];
        for (const size of sizes) {
            const { pixels, png } = await page.evaluate(
                async ([source, width]) => {
                    const image = new Image(width, width);
                    image.src = `data:image/svg+xml;base64,${source}`;
                    await image.decode();
                    const canvas = document.createElement('canvas');
                    canvas.width = width;
                    canvas.height = width;
                    const context = canvas.getContext('2d');
                    context.drawImage(image, 0, 0, width, width);
                    return {
                        pixels: Array.from(context.getImageData(0, 0, width, width).data),
                        png: canvas.toDataURL('image/png').split(',')[1]
                    };
                },
                [svg, size]
            );
            images.push({ size, data: size < 64 ? toBitmap(size, pixels) : Buffer.from(png, 'base64') });
        }
        const target = path.join(__dirname, '..', name.replace('.svg', '.ico'));
        fs.writeFileSync(target, toIcon(images));
        console.log(`${path.basename(target)}: ${fs.statSync(target).size} bytes`);
    }
    await browser.close();
})();
