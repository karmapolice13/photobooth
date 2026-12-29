const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { test } = require('node:test');

const root = path.join(__dirname, '../..');
const folder = path.join(root, 'resources/windows');
const read = (name) => fs.readFileSync(path.join(folder, name), 'latin1');
const scripts = fs.readdirSync(folder).filter((name) => /\.(cmd|ps1)$/.test(name));

test('Windows scripts use ASCII and Windows line endings', () => {
    assert.equal(scripts.length, 10);
    for (const name of scripts) {
        const text = read(name);
        // Windows PowerShell 5.1 and cmd.exe misread other characters.
        assert.match(text, /^[\t\r\n\x20-\x7e]*$/, name);
        assert.doesNotMatch(text, /[^\r]\n/, name);
    }
});

test('Every shortcut has an icon in all sizes', () => {
    const setup = read('setup-sulyaptala.ps1');
    const names = [...new Set(setup.match(/booth-\w+\.ico/g))].sort();
    const folderNames = fs.readdirSync(path.join(folder, 'icons'));
    assert.deepEqual(names, folderNames.filter((name) => name.endsWith('.ico')).sort());
    assert.equal(names.length, 6);
    for (const name of names) {
        assert.ok(fs.existsSync(path.join(folder, 'icons/source', name.replace('.ico', '.svg'))), name);
        const data = fs.readFileSync(path.join(folder, 'icons', name));
        assert.deepEqual([data.readUInt16LE(0), data.readUInt16LE(2)], [0, 1], name);
        const sizes = Array.from({ length: data.readUInt16LE(4) }, (_, index) => {
            const at = 6 + index * 16;
            const size = data[at] || 256;
            const start = data.readUInt32LE(at + 12);
            assert.ok(start + data.readUInt32LE(at + 8) <= data.length, name);
            // A PNG or a bitmap of the same width
            const isPng = data.toString('latin1', start + 1, start + 4) === 'PNG';
            assert.equal(isPng ? data.readUInt32BE(start + 16) : data.readUInt32LE(start + 4), size, name);
            return size;
        });
        assert.deepEqual(sizes, [16, 24, 32, 48, 64, 128, 256], name);
    }
    const pack = fs.readFileSync(path.join(root, 'scripts/pack-build.js'), 'utf8');
    assert.ok(pack.includes("archive.directory('resources')"));
});

test('Every label in the .cmd files exists', () => {
    for (const name of scripts.filter((file) => file.endsWith('.cmd'))) {
        const text = read(name);
        for (const [, label] of text.matchAll(/\bgoto (\w+)/g)) {
            assert.match(text, new RegExp(`^:${label}\\r$`, 'm'), `${name}: ${label}`);
        }
    }
});

test('A backup says that it is complete only at the end', () => {
    const lines = read('backup-booth.cmd').split('\r\n');
    const mark = lines.findIndex((line) => line.includes('%FOLDER%\\booth-version.json'));
    assert.ok(mark > lines.findLastIndex((line) => line.includes('robocopy')));
    assert.equal(lines[mark + 1], 'if errorlevel 1 goto failed');
    assert.ok(read('setup-sulyaptala.ps1').includes('"$Path\\booth-version.json"'));
});

test('Windows reads a launcher completely before an update can replace it', () => {
    for (const [name, task] of [
        ['update-booth.cmd', 'Update'],
        ['previous-booth.cmd', 'Back'],
        ['restore-booth.cmd', 'Restore']
    ]) {
        const lines = read(name).trimEnd().split('\r\n');
        // One block in brackets, with nothing after it
        assert.equal(
            lines.find((line) => !/^(@echo off|rem )/.test(line)),
            '(',
            name
        );
        assert.equal(lines.filter((line) => /^\S/.test(line)).at(-1), ')', name);
        assert.equal(lines.at(-2), '    exit /b 0', name);
        assert.ok(
            lines.some((line) => line.includes(`-Task ${task} %*`)),
            name
        );
    }
});

test('The updater can find everything it needs in a release', () => {
    const setup = read('setup-sulyaptala.ps1');
    const pack = fs.readFileSync(path.join(root, 'scripts/pack-build.js'), 'utf8');
    const release = fs.readFileSync(path.join(root, '.github/workflows/release.yml'), 'utf8');
    assert.match(setup, /repos\/karmapolice13\/photobooth\/releases\/latest/);
    assert.match(setup, /\$name = "photobooth-\$version\.zip"/);
    assert.match(setup, /\$links\["\$name\.sha256"\]/);
    assert.match(pack, /\$\{filePath\}\.sha256/);
    assert.match(pack, /version: gitVersion/);
    assert.match(release, /archives\/photobooth-\*\.zip\.sha256/);
    // An updater starts the script of the next version with this task, so its name must stay.
    assert.match(setup, /'Launchers' \{ Install-Launchers -KeepOwn \}/);
    // Files in the main folder that the booth opens
    for (const name of ['index.php', 'view.php', 'sw.js', 'offline.html', 'package-lock.json']) {
        assert.ok(pack.includes(`archive.file('${name}')`), name);
    }
});

test('The booth knows every time zone of the setup', () => {
    const [, map] = read('setup-sulyaptala.ps1').match(/\$TimeZones = @\{\r\n([\s\S]*?)\r\n\}/);
    const zones = [...map.matchAll(/^ {4}'[\w. ]+' += '([\w/]+)'\r?$/gm)].map(([, zone]) => zone);
    assert.equal(zones.length, map.split('\r\n').length);
    const known = fs.readFileSync(path.join(root, 'src/Enum/TimezoneEnum.php'), 'utf8');
    for (const zone of zones) {
        assert.ok(known.includes(`'${zone}'`), zone);
    }
});

test('The setup writes the same settings as the guide', () => {
    const guide = fs.readFileSync(path.join(root, 'docs/install/windows-kiosk-setup.md'), 'utf8');
    const setup = read('setup-sulyaptala.ps1').replaceAll('\r\n', '\n');
    for (const variable of ['ApacheBlock', 'BoothConfig']) {
        const [, block] = setup.match(new RegExp(`\\$${variable} = @'\\n([\\s\\S]*?)\\n'@`));
        assert.ok(guide.includes(`@'\n${block}\n'@`), variable);
    }
    const [flags] = read('start-booth.cmd').match(/--kiosk http:\/\/localhost --kiosk-printing.*(?=\r)/);
    assert.ok(guide.includes(flags), 'Chrome options');
});
