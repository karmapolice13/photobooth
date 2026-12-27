const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { test } = require('node:test');

const root = path.join(__dirname, '../..');
const folder = path.join(root, 'resources/windows');
const read = (name) => fs.readFileSync(path.join(folder, name), 'latin1');
const scripts = fs.readdirSync(folder).filter((name) => /\.(cmd|ps1)$/.test(name));

test('Windows scripts use ASCII and Windows line endings', () => {
    assert.equal(scripts.length, 6);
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
