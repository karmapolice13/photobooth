const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { test } = require('node:test');

const root = path.join(__dirname, '../..');
const folder = path.join(root, 'resources/windows');
const read = (name) => fs.readFileSync(path.join(folder, name), 'latin1');
const scripts = fs.readdirSync(folder).filter((name) => /\.(cmd|ps1)$/.test(name));

test('Windows scripts use ASCII and Windows line endings', () => {
    assert.equal(scripts.length, 7);
    for (const name of scripts) {
        const text = read(name);
        // Windows PowerShell 5.1 and cmd.exe misread other characters.
        assert.match(text, /^[\t\r\n\x20-\x7e]*$/, name);
        assert.doesNotMatch(text, /[^\r]\n/, name);
    }
});

test('Every label in the .cmd files exists', () => {
    for (const name of scripts.filter((file) => file.endsWith('.cmd'))) {
        const text = read(name);
        for (const [, label] of text.matchAll(/\bgoto (\w+)/g)) {
            assert.match(text, new RegExp(`^:${label}\\r$`, 'm'), `${name}: ${label}`);
        }
    }
});

test('Windows reads a launcher completely before an update can replace it', () => {
    for (const [name, task] of [
        ['update-booth.cmd', 'Update'],
        ['previous-booth.cmd', 'Back']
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
