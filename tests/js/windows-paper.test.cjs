/* Runs switch-paper.ps1 on Linux (tests/windows/paper-world.ps1). Needs PowerShell 7 as "pwsh", or its path in PWSH. */
const assert = require('node:assert/strict');
const { execFile, spawnSync } = require('node:child_process');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const { after, describe, test } = require('node:test');

const pwsh = process.env.PWSH || 'pwsh';
const world = path.join(__dirname, '../windows/paper-world.ps1');
const hasPwsh = process.platform !== 'win32' && spawnSync(pwsh, ['-NoProfile', '-Command', '1']).status === 0;
const base = fs.mkdtempSync(path.join(os.tmpdir(), 'booth-paper-'));

const remembered = JSON.stringify({ version: 2, mediaSize: { vendor_id: '4x6 split "cut"' } });
const settings = {
    account: 'Sulyap Tal\u00e2',
    printing: { print_preview_sticky_settings: { appState: remembered }, other: 1 },
    profile: { camera: 'EOS Webcam Utility' }
};

function pc(paper) {
    const root = fs.mkdtempSync(path.join(base, 'pc-'));
    fs.mkdirSync(path.join(root, 'htdocs/var'), { recursive: true });
    fs.mkdirSync(path.join(root, 'photobooth/chrome/Default'), { recursive: true });
    fs.writeFileSync(path.join(root, 'htdocs/index.php'), '');
    fs.writeFileSync(path.join(root, 'photobooth/chrome/Default/Preferences'), JSON.stringify(settings));
    if (paper) {
        fs.writeFileSync(path.join(root, 'htdocs/var/paper.json'), JSON.stringify({ paper }));
    }

    return root;
}
function run(root, options) {
    const args = ['-NoProfile', '-File', world, '-Root', root];
    for (const [name, value] of Object.entries(options)) {
        args.push('-' + name, ...(value === true ? [] : [String(value)]));
    }
    const env = { ...process.env, NO_COLOR: '1', POWERSHELL_TELEMETRY_OPTOUT: '1' };

    return new Promise((resolve, reject) => {
        execFile(pwsh, args, { env }, (error, stdout, stderr) => {
            if (error) {
                reject(new Error(stdout + stderr));
                return;
            }
            const file = path.join(root, 'htdocs/var/paper.json');
            const state = JSON.parse(stdout.trim().split('\n').at(-1));
            const chrome = fs.readFileSync(path.join(root, 'photobooth/chrome/Default/Preferences'), 'utf8');
            resolve({
                ...state,
                output: stdout,
                paper: fs.existsSync(file) ? JSON.parse(fs.readFileSync(file, 'utf8')).paper : null,
                chrome: JSON.parse(chrome)
            });
        });
    });
}

describe('Switching the paper', { skip: !hasPwsh && 'PowerShell 7 is missing', concurrency: 4 }, () => {
    after(() => fs.rmSync(base, { recursive: true, force: true }));

    test('changes the printer, tells the booth, and clears only the remembered paper', async () => {
        const state = await run(pc(), { Answers: '2' });
        assert.equal(state.error, undefined);
        assert.deepEqual([state.isChanged, state.default, state.paper], [true, 'HiTi Full 4x6', 'full']);
        assert.ok(state.policy && state.isOwnChoice);
        assert.deepEqual(state.chrome, {
            ...settings,
            printing: { print_preview_sticky_settings: {}, other: 1 }
        });
    });

    test('goes back to strips and says what was set', async () => {
        const state = await run(pc('full'), { Answers: '1', Default: 'HiTi Full 4x6' });
        assert.deepEqual([state.default, state.paper], ['HiTi Strips', 'strips']);
        assert.match(state.output, /Now: Whole 4x6 prints/);
    });

    test('changes nothing without an answer', async () => {
        const state = await run(pc('strips'), { Answers: 'x,3,' });
        assert.deepEqual([state.isChanged, state.default, state.paper, state.policy], [false, 'PDF', 'strips', false]);
        assert.equal(state.asked.length, 3);
    });

    test('waits until the booth is closed', async () => {
        const state = await run(pc(), { Answers: '2,,', OpenFor: 2 });
        assert.equal(state.asked.filter((question) => question.includes('Alt+F4')).length, 2);
        assert.equal(state.paper, 'full');
    });

    test('names the printers that are missing', async () => {
        const state = await run(pc('strips'), { Answers: '2', Printers: 'PDF,HiTi Strips' });
        assert.match(state.error, /no printer with the name "HiTi Full 4x6"/);
        assert.deepEqual([state.default, state.paper], ['PDF', 'strips']);
    });

    test('the printer and the booth never disagree after a problem', async () => {
        const refused = await run(pc('strips'), { Answers: '2', NoAdmin: true, Default: 'HiTi Strips' });
        assert.match(refused.error, /permission/);
        assert.deepEqual([refused.default, refused.paper], ['HiTi Strips', 'strips']);

        const stuck = await run(pc('strips'), { Answers: '2', NoPrinterChange: true, Default: 'HiTi Strips' });
        assert.match(stuck.error, /still uses another printer/);
        assert.deepEqual([stuck.default, stuck.paper], ['HiTi Strips', 'strips']);

        const root = pc('strips');
        fs.mkdirSync(path.join(root, 'htdocs/var/paper.json.new'));
        const full = await run(root, { Answers: '2', Default: 'HiTi Strips' });
        assert.ok(full.error);
        assert.deepEqual([full.default, full.paper], ['HiTi Strips', 'strips']);
    });
});
