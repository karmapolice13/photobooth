/* Runs the real updater for Windows on Linux, with replacements for Windows itself (tests/windows/updater-world.ps1).
   Needs PowerShell 7 as "pwsh", or its path in PWSH. Without it, these tests are skipped.
   UPDATER_ALL=1 interrupts at every step (some minutes) instead of every fifth one. */
const assert = require('node:assert/strict');
const { execFile, spawnSync } = require('node:child_process');
const fs = require('node:fs');
const http = require('node:http');
const os = require('node:os');
const path = require('node:path');
const { after, before, describe, test } = require('node:test');

const pwsh = process.env.PWSH || 'pwsh';
const world = path.join(__dirname, '../windows/updater-world.ps1');
const hasPwsh = process.platform !== 'win32' && spawnSync(pwsh, ['-NoProfile', '-Command', '1']).status === 0;
const base = fs.mkdtempSync(path.join(os.tmpdir(), 'booth-updater-'));
const releases = path.join(base, 'releases');
const text = (file) => fs.readFileSync(file, 'utf8');

function run(root, action, options = {}) {
    const args = ['-NoProfile', '-File', world, '-Root', root, '-Action', action];
    for (const [name, value] of Object.entries(options)) {
        args.push(`-${name}`);
        if (value !== true) {
            args.push(String(value));
        }
    }
    const env = { ...process.env, NO_COLOR: '1', POWERSHELL_TELEMETRY_OPTOUT: '1', NO_PROXY: '*', no_proxy: '*' };
    return new Promise((resolve, reject) => {
        execFile(pwsh, args, { env, maxBuffer: 1e7 }, (error, stdout, stderr) => {
            const output = stdout + stderr;
            const isBug = /ParserError|UNEXPECTED/.test(output) && !output.includes('Injected error');
            if (isBug) {
                reject(new Error(output));
                return;
            }
            resolve({ code: error ? error.code : 0, output });
        });
    });
}
const show = async (root) => JSON.parse((await run(root, 'show')).output);

async function booth(version = '1.0.0') {
    const root = fs.mkdtempSync(path.join(base, 'pc-'));
    await run(root, 'create', { Version: version });
    return root;
}
function download(root, version, folder = releases) {
    const file = path.join(root, 'Downloads', `photobooth-${version}.zip`);
    fs.copyFileSync(path.join(folder, `photobooth-${version}.zip`), file);
    return file;
}

const inFolder = 'Sulyap Tal\u00e2 Booth';
const icon = (name) => `icons/booth-${name}.ico,0`;
const allLinks = [
    `startup/Photo Booth.lnk > start-booth.cmd > ${icon('kiosk')}`,
    `${inFolder}/Backup Booth.lnk > backup-booth.cmd > ${icon('backup')}`,
    `${inFolder}/Booth Setup.lnk > setup-booth.cmd > ${icon('setup')}`,
    `${inFolder}/Photo Booth.lnk > start-booth.cmd > ${icon('kiosk')}`,
    `${inFolder}/Restore Booth.lnk > restore-booth.cmd > ${icon('restore')}`,
    `${inFolder}/Switch Printer Paper.lnk > switch-paper.cmd > ${icon('paper')}`,
    `${inFolder}/Update Booth.lnk > update-booth.cmd > ${icon('update')}`
];
function addLink(root, name, target, picture = ',0') {
    const file = path.join(root, 'windows', name);
    fs.mkdirSync(path.dirname(file), { recursive: true });
    const link = {
        TargetPath: target.startsWith('/') ? target : `${root}/photobooth/${target}`,
        WorkingDirectory: `${root}/photobooth`,
        IconLocation: picture
    };
    fs.writeFileSync(file, JSON.stringify(link));
}
// The shortcuts of the versions before the folder
function addOldLinks(root, { list = true } = {}) {
    addLink(root, 'Photo Booth.lnk', 'start-booth.cmd');
    addLink(root, 'Booth Setup.lnk', 'setup-booth.cmd');
    addLink(root, 'Update booth.lnk', 'update-booth.cmd');
    addLink(root, 'startup/Photo Booth.lnk', 'start-booth.cmd');
    if (list) {
        const names = ['desktop: Photo Booth', 'desktop: Booth Setup', 'desktop: Update booth', 'startup: Photo Booth'];
        fs.mkdirSync(path.join(root, 'photobooth/update'), { recursive: true });
        fs.writeFileSync(
            path.join(root, 'photobooth/update/shipped.json'),
            JSON.stringify(Object.fromEntries(names.map((name) => [name, 'created'])))
        );
    }
}
async function kit(root, version, folder = releases) {
    const target = path.join(root, 'kit');
    fs.rmSync(target, { recursive: true, force: true });
    const zip = path.join(folder, `photobooth-${version}.zip`);
    assert.equal(spawnSync('unzip', ['-q', zip, '-d', target]).status, 0);
    return run(root, 'install');
}

// True after every update, failed or not
function assertWorks(state, context) {
    const files = {
        photo: 'guest photo',
        activity: 'activity list',
        mail: 'unsent mail',
        config: 'my settings',
        logo: 'my logo',
        frame: 'own frame'
    };
    for (const [name, value] of Object.entries(files)) {
        assert.equal(state[name], value, `${name} ${context}`);
    }
    assert.equal(state.page, `page ${state.version}`, context);
    assert.equal(state.ini, `; settings ${state.version}`, context);
    assert.equal(state.apache, 'running', context);
    assert.equal(state.start, 'Automatic', context);
    assert.equal(state.task, false, context);
    assert.equal(state.state, '', context);
    assert.equal(state.isOld, false, context);
}

async function parallel(items, work) {
    const queue = [...items];
    await Promise.all(
        Array.from({ length: Math.max(2, os.cpus().length) }, async () => {
            while (queue.length) {
                await work(queue.shift());
            }
        })
    );
}

describe('Windows updater', { skip: hasPwsh ? false : 'PowerShell 7 is not installed' }, () => {
    let server;
    let latest;
    const online = () => ({
        Api: `http://127.0.0.1:${server.address().port}/latest`,
        Files: `http://127.0.0.1:${server.address().port}/files/`
    });
    const release = (version, names = [`photobooth-${version}.zip`, `photobooth-${version}.zip.sha256`]) => ({
        tag_name: `v${version}`,
        published_at: '2026-12-27T10:00:00Z',
        assets: names.map((name) => ({ name, browser_download_url: `${online().Files}${name}` }))
    });

    before(async () => {
        await parallel(
            [
                { Version: '0.9.0' },
                { Version: '1.0.0' },
                { Version: '1.1.0' },
                { Version: '1.2.0' },
                { Version: '4.99.0' },
                { Version: '1.1.0', NoIcons: true, Target: path.join(base, 'no-icons') },
                { Version: '1.1.0', Broken: 'shows-an-error', Target: path.join(base, 'page') },
                { Version: '1.1.0', Broken: 'cannot-read-settings', Target: path.join(base, 'settings') }
            ],
            (options) => run(base, 'release', { Target: releases, ...options })
        );
        // Damaged on the way
        fs.mkdirSync(path.join(base, 'damaged'));
        const zip = fs.readFileSync(path.join(releases, 'photobooth-1.1.0.zip'));
        zip[500] ^= 1;
        fs.writeFileSync(path.join(base, 'damaged/photobooth-1.1.0.zip'), zip);

        server = http.createServer((request, response) => {
            const name = path.basename(request.url);
            if (request.url === '/latest') {
                response.writeHead(latest ? 200 : 404, { 'Content-Type': 'application/json' });
                response.end(typeof latest === 'string' ? latest : JSON.stringify(latest ?? { message: 'Not Found' }));
                return;
            }
            const folder = latest.folder && name.endsWith('.zip') ? latest.folder : releases;
            const data = fs.readFileSync(path.join(folder, name));
            response.writeHead(200, { 'Content-Type': 'application/octet-stream', 'Content-Length': data.length });
            if (latest.stops && name.endsWith('.zip')) {
                response.write(data.subarray(0, 1000), () => response.destroy());
                return;
            }
            response.end(data);
        });
        await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
    });
    after(() => {
        server?.close();
        fs.rmSync(base, { recursive: true, force: true });
    });

    test('the scripts have no syntax that Windows PowerShell 5.1 does not know', () => {
        const command = `$found = foreach ($file in Get-ChildItem '${path.join(__dirname, '../../resources/windows')}/*.ps1') {
            $tokens = $errors = $null
            $tree = [Management.Automation.Language.Parser]::ParseFile($file.FullName, [ref]$tokens, [ref]$errors)
            $errors | ForEach-Object { "$($file.Name): $_" }
            $tokens | Where-Object { "$($_.Kind)" -in 'AndAnd', 'OrOr', 'QuestionMark', 'QuestionDot', 'QuestionLBracket', 'QuestionQuestion', 'QuestionQuestionEquals', 'Clean' } |
                ForEach-Object { "$($file.Name): $($_.Extent.StartLineNumber) $($_.Text)" }
            'checked'
        }
        $found`;
        const { status, stdout } = spawnSync(pwsh, ['-NoProfile', '-Command', command], { encoding: 'utf8' });
        assert.equal(status, 0);
        assert.deepEqual(stdout.trim().split(/\r?\n/), ['checked', 'checked']);
    });

    test('compares versions', async () => {
        const pairs = {
            '1.1.0=1.0.9': '1',
            '1.10.0=1.9.0': '1',
            '1.0.0=1.0.0': '0',
            '1.0.0=2.0.0': '-1',
            '1.0.0=1.0.0-dev-SNAPSHOT.20261227151725337': '1',
            '1.0.1-dev-SNAPSHOT.20261227151725337=1.0.0': '1',
            '1.0.1-dev-SNAPSHOT.20261228=1.0.1-main-SNAPSHOT.20261227': '1',
            '1.0.0=': '1',
            '=1.0.0': ''
        };
        const { output } = await run(await booth(), 'compare', { Answers: Object.keys(pairs).join(',') });
        assert.deepEqual(output.replaceAll('\r', '').split('\n').slice(0, -1), Object.values(pairs));
    });

    describe('restore', () => {
        // Like Backup Booth writes it
        function addBackup(root, name, { version = '1.0.0', photos = true } = {}) {
            const files = {
                'config/my.config.inc.php': `settings of ${name}`,
                'private/logo.png': `logo of ${name}`,
                ...(photos
                    ? {
                          'data/images/photo.jpg': `photo of ${name}`,
                          'data/activity/2026-12.log': `activity of ${name}`
                      }
                    : {}),
                ...(version ? { 'booth-version.json': JSON.stringify({ version }, null, 2) } : {})
            };
            for (const [file, content] of Object.entries(files)) {
                const target = path.join(root, 'usb', name, file);
                fs.mkdirSync(path.dirname(target), { recursive: true });
                fs.writeFileSync(target, content);
            }
        }
        const mine = { config: 'my settings', logo: 'my logo', photo: 'guest photo' };
        const of = (name) => ({ config: `settings of ${name}`, logo: `logo of ${name}`, photo: `photo of ${name}` });
        const parts = ({ config, logo, photo }) => ({ config, logo, photo });
        function assertRuns(state, context) {
            assert.equal(state.apache, 'running', context);
            assert.equal(state.start, 'Automatic', context);
            assert.equal(state.task, false, context);
            assert.equal(state.state, '', context);
            assert.equal(state.mail, 'unsent mail', context);
            assert.equal(state.version, '1.0.0', context);
        }
        const newest = 'booth-backup-2026-12-29_180000';

        test('brings back everything from the chosen backup, and keeps the old files', async () => {
            const root = await booth();
            addBackup(root, 'booth-backup-2026-12-01_180000');
            addBackup(root, `Backups/${newest}`);
            fs.mkdirSync(path.join(root, 'usb/booth-backup-empty'));
            const result = await run(root, 'restore', { Answers: '1,1,y' });
            assert.equal(result.code, 0, result.output);
            assert.match(result.output, /1 {2}\S*Backups\S+2026-12-29[^]*2 {2}\S+2026-12-01/);
            assert.doesNotMatch(result.output, /booth-backup-empty|does not say/);
            assert.match(result.output, /not uploaded yet/);
            const state = await show(root);
            assert.deepEqual(parts(state), of(`Backups/${newest}`));
            assert.equal(state.activity, `activity of Backups/${newest}`);
            assertRuns(state, 'after the restore');
            assert.equal(state.isCopy, false);
            for (const [file, value] of [
                ['my.config.inc.php', mine.config],
                ['logo.png', mine.logo],
                ['photo.jpg', mine.photo],
                ['2026-12.log', 'activity list']
            ]) {
                assert.ok(state.backups.includes(`${file}=${value}`), file);
            }
            // The rule that closes the folder config stays, although this backup has none.
            assert.equal(text(path.join(root, 'Apache24/htdocs/config/.htaccess')), 'deny');
            // The backup itself never changes.
            assert.equal(
                text(path.join(root, 'usb/Backups', newest, 'data/images/photo.jpg')),
                `photo of Backups/${newest}`
            );
        });

        test('brings back only the settings for a second booth', async () => {
            const root = await booth();
            addBackup(root, newest);
            const result = await run(root, 'restore', { Answers: '1,2,y' });
            assert.equal(result.code, 0, result.output);
            const state = await show(root);
            assert.deepEqual(parts(state), { ...of(newest), photo: mine.photo });
            assertRuns(state, 'after the settings');
        });

        test('changes nothing without a good backup and a yes', async () => {
            const cases = [
                [{}, '1,1,n', 0, /Nothing was changed/],
                [{}, '1,n', 0, /Nothing was changed/],
                [{}, '7,n', 0, /Nothing was changed/],
                [{ photos: false }, '1,n', 0, /without photos/],
                [{ version: '1.1.0' }, '1', 1, /is from version 1\.1\.0, but this booth has 1\.0\.0/],
                [{ version: '' }, '1,1,n', 0, /does not say if it is complete/],
                [null, 'n', 0, /No backup was found/],
                [{}, '1,1,y', 1, /too little space/, { Free: 1e9 }]
            ];
            await parallel(cases, async ([backup, answers, code, message, options]) => {
                const root = await booth();
                if (backup) {
                    addBackup(root, newest, backup);
                }
                const result = await run(root, 'restore', { Answers: answers, ...options });
                assert.equal(result.code, code, result.output);
                assert.match(result.output, message);
                const state = await show(root);
                assert.deepEqual(parts(state), mine);
                assertRuns(state, answers);
            });
        });

        test('takes a folder that the owner types', async () => {
            const root = await booth();
            addBackup(root, 'other/deep/my-copy');
            const folder = path.join(root, 'usb/other/deep/my-copy');
            const result = await run(root, 'restore', { Answers: `/nowhere,${folder},1,y` });
            assert.equal(result.code, 0, result.output);
            assert.match(result.output, /not a backup of the booth/);
            assert.deepEqual(parts(await show(root)), of('other/deep/my-copy'));
        });

        test('goes back if the booth does not work with the backup', async () => {
            const root = await booth();
            addBackup(root, newest);
            // The test page needs this photo.
            fs.rmSync(path.join(root, 'usb', newest, 'data/images/photo.jpg'));
            const result = await run(root, 'restore', { Answers: '1,1,y' });
            assert.equal(result.code, 1, result.output);
            assert.match(result.output, /as they were before, and the booth works/);
            const state = await show(root);
            assert.deepEqual(parts(state), mine);
            assertRuns(state, 'after going back');
        });

        test('never leaves a mix after a power cut or an error', async () => {
            const start = async () => {
                const root = await booth();
                addBackup(root, newest);
                return root;
            };
            const { output } = await run(await start(), 'restore', { Answers: '1,1,y' });
            const count = Number(output.match(/POINTS (\d+)/)[1]);
            assert.ok(count > 15, output);
            const steps = Array.from({ length: count }, (_, index) => index + 1);
            const seen = new Set();
            await parallel(
                steps.flatMap((at) => [{ KillAt: at }, { FailAt: at }]),
                async (options) => {
                    const context = JSON.stringify(options);
                    const root = await start();
                    await run(root, 'restore', { Answers: '1,1,y', ...options });
                    let repair = await run(root, 'repair', options.KillAt ? { KillAt: (options.KillAt % 7) + 1 } : {});
                    repair = await run(root, 'repair');
                    assert.equal(repair.code, 0, repair.output);
                    const state = await show(root);
                    const isNew = state.config !== mine.config;
                    seen.add(isNew);
                    assert.deepEqual(parts(state), isNew ? of(newest) : mine, context);
                    assertRuns(state, context);
                    // It can start again.
                    const again = await run(root, 'restore', { Answers: '1,1,y' });
                    assert.equal(again.code, 0, context + again.output);
                    assert.deepEqual(parts(await show(root)), of(newest), context);
                }
            );
            assert.equal(seen.size, 2);
        });
    });

    test('only one updater runs at a time', async () => {
        assert.match((await run(await booth(), 'lock')).output, /True False\s+True/);
    });

    test('a new booth gets the time zone of Windows, and an existing one keeps its settings', async () => {
        const zones = {
            'Singapore Standard Time': 'Asia/Manila',
            'Tokyo Standard Time': 'Asia/Tokyo',
            'Tonga Standard Time': 'Asia/Manila'
        };
        await parallel(Object.entries(zones), async ([windows, expected]) => {
            const root = fs.mkdtempSync(path.join(base, 'pc-'));
            const config = path.join(root, 'Apache24/htdocs/config/my.config.inc.php');
            const first = await run(root, 'settings', { Zone: windows });
            assert.equal(first.code, 0, first.output);
            assert.ok(text(config).includes(`'ui' => ['skip_welcome' => true, 'local_timezone' => '${expected}'],`));
            assert.equal(/is not known here/.test(first.output), windows === 'Tonga Standard Time', first.output);

            const saved = text(config);
            const second = await run(root, 'settings', { Zone: 'GMT Standard Time' });
            assert.match(second.output, /Your booth settings/);
            assert.equal(text(config), saved);
        });
    });

    test('downloads, checks, and installs a release, and renews its own files', async () => {
        const root = await booth();
        latest = release('1.1.0');
        const result = await run(root, 'update', { ...online(), Answers: 'y' });
        assert.equal(result.code, 0, result.output);
        assert.match(result.output, /Installed: 1\.0\.0[^]*On GitHub: 1\.1\.0 \(2026-12-27\)/);
        assert.match(result.output, /checksum is correct/);
        let state = await show(root);
        assertWorks(state, 'after the update');
        assert.equal(state.version, '1.1.0');
        assert.equal(state.previous, '1.0.0');
        assert.equal(state.launcher, 'rem start-booth.cmd 1.1.0');
        assert.equal(state.updater, '# build 1.1.0');
        assert.deepEqual(state.links, allLinks);
        assert.deepEqual(state.icons, [
            'backup 1.1.0',
            'kiosk 1.1.0',
            'paper 1.1.0',
            'restore 1.1.0',
            'setup 1.1.0',
            'update 1.1.0'
        ]);
        assert.equal(state.shell, 'refreshed');
        assert.deepEqual(state.files, ['php.ini.previous', 'shipped.json']);
        assert.ok(state.backups.includes('my.config.inc.php=my settings'));

        // Already installed: no question
        const again = await run(root, 'update', online());
        assert.equal(again.code, 0, again.output);
        assert.match(again.output, /newest version is already installed/);
        download(root, '1.0.0');
        const older = await run(root, 'update', online());
        assert.equal(older.code, 0, older.output);
        assert.match(
            older.output,
            /newest version is already installed[^]*ZIP in your files is not newer: 1\.0\.0[^]*photobooth-1\.0\.0\.zip/
        );

        // The next one replaces the previous version and drops files that left the program.
        latest = release('1.2.0');
        assert.equal((await run(root, 'update', { ...online(), Answers: 'y' })).code, 0);
        state = await show(root);
        assertWorks(state, 'after the second update');
        assert.equal(state.version, '1.2.0');
        assert.equal(state.previous, '1.1.0');
        assert.ok(!state.leftover.includes('only-1.1.0.txt'));
    });

    test('changes nothing without a good answer or download', async () => {
        const cases = [
            [null, '', /no release of this booth yet[^]*also no photobooth ZIP/],
            ['<html>Wi-Fi login</html>', '', /no useful answer/],
            [{ tag_name: 'v9.0.0-rc1', assets: [] }, '', /no useful answer/],
            [release('1.1.0'), 'n', /Nothing was changed/],
            [release('0.9.0'), '', /newest version is already installed[^]*save its ZIP in this folder[^]*Downloads/],
            [release('1.1.0', ['photobooth-1.1.0.zip']), 'y', /no checksum file/],
            [{ ...release('1.1.0'), folder: path.join(base, 'damaged') }, 'y', /checksum is wrong/],
            [{ ...release('1.1.0'), stops: true }, 'y', /download stopped/],
            [
                {
                    ...release('1.1.0'),
                    assets: release('1.1.0').assets.map((asset) => ({
                        ...asset,
                        browser_download_url: `http://127.0.0.2/${asset.name}`
                    }))
                },
                'y',
                /unexpected download address/
            ]
        ];
        for (const [answer, answers, message] of cases) {
            const root = await booth();
            latest = answer;
            const { output } = await run(root, 'update', { ...online(), Answers: answers });
            assert.match(output, message);
            const state = await show(root);
            assertWorks(state, output);
            assert.equal(state.version, '1.0.0');
            assert.ok(!state.files.some((name) => name.startsWith('photobooth-')), state.files.join());
        }
    });

    test('uses a ZIP from Downloads without internet, but asks', async () => {
        for (const [version, question] of [
            ['0.9.0', /OLDER/],
            ['1.0.0', /already installed/],
            ['4.99.0', /not known whether/],
            ['1.1.0', /no checksum to compare[^]*Install this file/]
        ]) {
            const root = await booth();
            download(root, version);
            const result = await run(
                root,
                'update',
                version === '1.0.0' ? { Answers: 'n', Force: true } : { Answers: 'n' }
            );
            assert.match(result.output, /GitHub cannot be reached/);
            assert.match(result.output, question);
            assert.equal((await show(root)).version, '1.0.0');
        }
        const root = await booth();
        download(root, '1.1.0');
        assert.equal((await run(root, 'update', { Answers: 'y' })).code, 0);
        assert.equal((await show(root)).version, '1.1.0');
    });

    test('takes the newest version from Downloads, not the newest file', async () => {
        const root = await booth();
        latest = release('1.0.0');
        fs.utimesSync(download(root, '1.1.0'), 1e9, 1e9);
        download(root, '1.0.0');
        const broken = path.join(root, 'Downloads/photobooth-broken.zip');
        fs.writeFileSync(broken, 'half a file');
        fs.utimesSync(broken, 9e8, 9e8);
        const result = await run(root, 'update', { ...online(), Answers: 'y' });
        assert.match(result.output, /In your files: 1\.1\.0[^]*Install this file/);
        assert.equal(result.code, 0, result.output);
        assert.equal((await show(root)).version, '1.1.0');
    });

    test('installs a newer version that still has the list of commits of the installed one', async () => {
        const root = await booth();
        latest = release('1.0.0');
        download(root, '1.1.0');
        fs.writeFileSync(path.join(root, 'Apache24/htdocs/HEAD'), 'commit of 1.1.0');
        const result = await run(root, 'update', { ...online(), Answers: 'y' });
        assert.match(result.output, /Install this file/);
        assert.equal((await show(root)).version, '1.1.0');
    });

    test('puts the old version back when the new one shows an error', async () => {
        for (const [folder, message] of [
            ['page', /The page shows an error[^]*old version is back and works/],
            ['settings', /cannot load your settings[^]*was not changed/]
        ]) {
            const root = await booth();
            download(root, '1.1.0', path.join(base, folder));
            const result = await run(root, 'update', { Answers: 'y' });
            assert.equal(result.code, 1);
            assert.match(result.output, message);
            const state = await show(root);
            assertWorks(state, folder);
            assert.equal(state.version, '1.0.0');
            assert.equal(state.launcher, 'rem start-booth.cmd 1.0.0');
        }
    });

    test('stops when Windows blocks a folder', async () => {
        for (const locked of ['htdocs', 'htdocs-new', 'htdocs-old/data', 'htdocs-old/var']) {
            const root = await booth();
            download(root, '1.1.0');
            const result = await run(root, 'update', { Answers: 'y', Locked: locked });
            assert.equal(result.code, 1, result.output);
            assertWorks(await show(root), locked);
        }
    });

    test('goes back and forward again', async () => {
        const root = await booth();
        assert.match((await run(root, 'back')).output, /There is no previous version/);
        download(root, '1.1.0');
        await run(root, 'update', { Answers: 'y' });
        fs.writeFileSync(path.join(root, 'Apache24/htdocs/config/my.config.inc.php'), 'newer settings');
        for (const [version, previous] of [
            ['1.0.0', '1.1.0'],
            ['1.1.0', '1.0.0']
        ]) {
            const result = await run(root, 'back', { Answers: 'y' });
            assert.equal(result.code, 0, result.output);
            const state = await show(root);
            assert.equal(state.config, 'newer settings');
            assertWorks({ ...state, config: 'my settings' }, version);
            assert.equal(state.version, version);
            assert.equal(state.previous, previous);
            assert.equal(state.updater, '# build 1.1.0');
        }
        // The old version cannot read the newer settings: its own come back.
        fs.writeFileSync(path.join(root, 'Apache24/htdocs-previous/shows-an-error'), 'x');
        const failed = await run(root, 'back', { Answers: 'y' });
        assert.equal(failed.code, 1);
        const state = await show(root);
        assert.equal(state.version, '1.1.0');
        assert.equal(state.previous, '1.0.0');
        assert.equal(state.photo, 'guest photo');
    });

    test('keeps changes of the owner', async () => {
        const root = await booth();
        download(root, '1.1.0');
        await run(root, 'update', { Answers: 'y' });
        const launcher = path.join(root, 'photobooth/start-booth.cmd');
        fs.writeFileSync(launcher, 'rem start-booth.cmd with Edge');
        fs.writeFileSync(path.join(root, 'php/php.ini'), '; my own php.ini');
        fs.rmSync(path.join(root, 'windows', inFolder, 'Booth Setup.lnk'));
        download(root, '1.2.0');
        const result = await run(root, 'update', { Answers: 'y' });
        assert.equal(result.code, 0, result.output);
        const state = await show(root);
        // The booth changed these files too, so the own ones are in the backup.
        assert.equal(state.ini, '; settings 1.2.0');
        assert.ok(state.backups.includes('php.ini=; my own php.ini'));
        assert.ok(state.backups.includes('start-booth.cmd=rem start-booth.cmd with Edge'));
        assert.match(result.output, /php\.ini was different\. Your old one is in/);
        assert.deepEqual(
            state.links,
            allLinks.filter((link) => !link.includes('Booth Setup'))
        );
        assert.deepEqual(state.icons, [
            'backup 1.2.0',
            'kiosk 1.2.0',
            'paper 1.2.0',
            'restore 1.2.0',
            'setup 1.2.0',
            'update 1.2.0'
        ]);

        // The booth did not change them this time, so the own ones stay.
        fs.writeFileSync(launcher, 'rem my launcher');
        fs.writeFileSync(path.join(root, 'php/php.ini'), '; mine again');
        const forced = await run(root, 'update', { Answers: 'y', Force: true });
        assert.equal(forced.code, 0, forced.output);
        assert.equal(text(launcher), 'rem my launcher');
        assert.equal(text(path.join(root, 'php/php.ini')), '; mine again');
    });

    test('the setup puts all shortcuts into one folder, also when it runs again', async () => {
        const root = await booth();
        download(root, '1.1.0');
        for (const time of ['first', 'second']) {
            const result = await kit(root, '1.1.0');
            assert.equal(result.code, 0, result.output);
            const state = await show(root);
            assert.deepEqual(state.links, allLinks, time);
            assert.deepEqual(
                state.backups.filter((name) => name.startsWith('booth-')),
                [],
                time
            );
        }
        // The setup repairs what is missing.
        for (const folder of [`windows/${inFolder}`, 'photobooth/icons', 'kit']) {
            fs.rmSync(path.join(root, folder), { recursive: true });
        }
        const result = await run(root, 'install');
        assert.equal(result.code, 0, result.output);
        const state = await show(root);
        assert.deepEqual(state.links, allLinks);
        assert.equal(state.icons.length, 6);
    });

    test('the setup and the updater move the old shortcuts once', async () => {
        const own = 'own.lnk > /own/program.exe > ,0';
        await parallel(['setup', 'setup without a list', 'update'], async (way) => {
            const root = await booth();
            addOldLinks(root, { list: way !== 'setup without a list' });
            addLink(root, 'own.lnk', '/own/program.exe');
            download(root, '1.1.0');
            const first = way === 'update' ? await run(root, 'update', { Answers: 'y' }) : await kit(root, '1.1.0');
            assert.equal(first.code, 0, way + first.output);
            assert.deepEqual((await show(root)).links, [own, ...allLinks], way);

            // Later the owner copies one back to the desktop. It is not removed again.
            addLink(root, 'Photo Booth.lnk', 'start-booth.cmd');
            download(root, '1.2.0');
            const second = await run(root, 'update', { Answers: 'y' });
            assert.equal(second.code, 0, way + second.output);
            const { links } = await show(root);
            assert.deepEqual(links, [own, 'Photo Booth.lnk > start-booth.cmd > ,0', ...allLinks], way);
        });
    });

    test('shortcuts of the owner stay', async () => {
        const root = await booth();
        addOldLinks(root);
        // Same name, other program
        addLink(root, 'Photo Booth.lnk', '/own/edge.exe');
        // The owner deleted this one before the folder existed.
        fs.rmSync(path.join(root, 'windows/Booth Setup.lnk'));
        addLink(root, `${inFolder}/Backup Booth.lnk`, '/own/backup.exe');
        addLink(root, 'startup/Photo Booth.lnk', 'start-booth.cmd', '/own/picture.ico,0');
        const expected = [
            'Photo Booth.lnk > /own/edge.exe > ,0',
            'startup/Photo Booth.lnk > start-booth.cmd > /own/picture.ico,0',
            `${inFolder}/Backup Booth.lnk > /own/backup.exe > ,0`,
            allLinks[3],
            allLinks[4],
            allLinks[5],
            allLinks[6]
        ];
        for (const version of ['1.1.0', '1.2.0']) {
            download(root, version);
            const result = await run(root, 'update', { Answers: 'y' });
            assert.equal(result.code, 0, result.output);
            assert.deepEqual((await show(root)).links, expected, version);
        }
    });

    test('works without icons, and adds them later', async () => {
        const root = await booth();
        addOldLinks(root);
        download(root, '1.1.0', path.join(base, 'no-icons'));
        const result = await run(root, 'update', { Answers: 'y' });
        assert.equal(result.code, 0, result.output);
        assert.match(result.output, /NOTE {2}The icon booth-kiosk\.ico is missing/);
        let state = await show(root);
        assertWorks(state, 'without icons');
        assert.deepEqual(
            state.links,
            allLinks.map((link) => link.replace(/icons.*$/, ',0'))
        );
        download(root, '1.2.0');
        assert.equal((await run(root, 'update', { Answers: 'y' })).code, 0);
        state = await show(root);
        assert.deepEqual(state.links, allLinks);
    });

    test('an interrupted move never loses a shortcut', async () => {
        const prepare = async () => {
            const root = await booth('1.1.0');
            addOldLinks(root);
            for (const name of ['kiosk', 'setup', 'update', 'backup', 'restore', 'paper']) {
                const file = path.join(root, `Apache24/htdocs/resources/windows/icons/booth-${name}.ico`);
                fs.mkdirSync(path.dirname(file), { recursive: true });
                fs.writeFileSync(file, name);
            }
            return root;
        };
        const [, points] = (await run(await prepare(), 'launchers')).output.match(/POINTS (\d+)\s*$/);
        const step = process.env.UPDATER_ALL ? 1 : 4;
        const chosen = Array.from({ length: Math.floor(points / step) }, (_, index) => (index + 1) * step);
        await parallel(chosen, async (point) => {
            const root = await prepare();
            const option = point % (2 * step) ? 'KillAt' : 'FailAt';
            const stopped = await run(root, 'launchers', { [option]: point });
            const { links } = await show(root);
            for (const file of ['start-booth.cmd', 'setup-booth.cmd', 'update-booth.cmd']) {
                const isThere = links.some((link) => !link.startsWith('startup') && link.includes(`.lnk > ${file}`));
                assert.ok(isThere, `${option} ${point} ${file}\n${stopped.output}`);
            }
            const again = await run(root, 'launchers');
            assert.equal(again.code, 0, again.output);
            assert.deepEqual((await show(root)).links, allLinks, `${option} ${point}\n${stopped.output}`);
            fs.rmSync(root, { recursive: true, force: true });
        });
    });

    test('deletes only its own folders', async () => {
        const root = await booth();
        download(root, '1.1.0');
        const own = path.join(root, 'Apache24/htdocs-new/own.txt');
        fs.mkdirSync(path.dirname(own));
        fs.writeFileSync(own, 'mine');
        assert.match((await run(root, 'update', { Answers: 'y' })).output, /was not made by this updater/);
        assert.equal(text(own), 'mine');
        fs.rmSync(path.dirname(own), { recursive: true });

        assert.match((await run(root, 'update', { Answers: 'y', Free: 1e9 })).output, /too little space/);
        assertWorks(await show(root), 'without space');
        await run(root, 'update', { Answers: 'y' });

        const photo = path.join(root, 'Apache24/htdocs-previous/data/photo.jpg');
        fs.mkdirSync(path.dirname(photo));
        fs.writeFileSync(photo, 'photo');
        download(root, '1.2.0');
        assert.match((await run(root, 'update', { Answers: 'y' })).output, /still holds files/);
        assert.equal(text(photo), 'photo');
        assert.equal((await show(root)).version, '1.1.0');
    });

    test('the last manual step brings the updater to an old installation', async () => {
        const root = await booth('4.99.0');
        fs.rmSync(path.join(root, 'photobooth/previous-booth.cmd'));
        fs.writeFileSync(path.join(root, 'photobooth/setup-sulyaptala.ps1'), '# old');
        const kit = path.join(root, 'kit');
        fs.mkdirSync(kit);
        assert.equal(spawnSync('unzip', ['-q', download(root, '1.1.0'), '-d', kit]).status, 0);
        const result = await run(root, 'install');
        assert.equal(result.code, 0, result.output);
        const state = await show(root);
        assertWorks(state, 'after the setup');
        assert.equal(state.version, '1.1.0');
        assert.equal(state.updater, '# build 1.1.0');
        assert.deepEqual(state.links, allLinks);
        // From now on the icon is enough.
        latest = release('1.2.0');
        assert.equal((await run(root, 'update', { ...online(), Answers: 'y' })).code, 0);
        assert.equal((await show(root)).updater, '# build 1.2.0');
    });

    test('the setup uses the ZIP that comes with it, not a newer download', async () => {
        const root = await booth('1.0.0');
        const kit = path.join(root, 'kit');
        fs.mkdirSync(kit);
        assert.equal(spawnSync('unzip', ['-q', download(root, '1.1.0'), '-d', kit]).status, 0);
        const bundle = path.join(kit, 'resources/windows/bundle');
        fs.mkdirSync(bundle, { recursive: true });
        fs.renameSync(path.join(root, 'Downloads/photobooth-1.1.0.zip'), path.join(bundle, 'photobooth.zip'));
        fs.utimesSync(path.join(bundle, 'photobooth.zip'), 1e9, 1e9);
        release('1.2.0');
        download(root, '1.2.0');
        const result = await run(root, 'install');
        assert.equal(result.code, 0, result.output);
        assert.equal((await show(root)).version, '1.1.0');
    });

    for (const [name, option] of [
        ['a power cut or closed window', 'KillAt'],
        ['an error', 'FailAt']
    ]) {
        for (const action of ['update', 'back']) {
            test(`${name} at any step of "${action}" leaves a working booth`, async () => {
                const prepare = async () => {
                    const root = await booth();
                    download(root, '1.1.0');
                    if (action === 'back') {
                        await run(root, 'update', { Answers: 'y' });
                    }
                    return root;
                };
                const [, points] = (await run(await prepare(), action, { Answers: 'y' })).output.match(
                    /POINTS (\d+)\s*$/
                );
                const step = process.env.UPDATER_ALL ? 1 : 5;
                const chosen = Array.from({ length: Number(points) }, (_, index) => index + 1).filter(
                    (point) => point % step === 0
                );
                await parallel(chosen, async (point) => {
                    const root = await prepare();
                    const context = `${option} ${point}`;
                    const stopped = await run(root, action, { Answers: 'y', [option]: point });
                    assert.equal(stopped.code === 99, option === 'KillAt', context + stopped.output);
                    // The scheduled task. Every second time it is interrupted once itself.
                    if (point % 2) {
                        await run(root, 'repair', { KillAt: (point % 9) + 1 });
                    }
                    const repair = await run(root, 'repair');
                    assert.equal(repair.code, 0, context + repair.output);
                    const state = await show(root);
                    assertWorks(state, context + stopped.output);
                    assert.ok(['1.0.0', '1.1.0'].includes(state.version), context);

                    // Afterwards the updater works as usual.
                    const next = await run(root, 'update', { Answers: 'y', Force: true });
                    assert.equal(next.code, 0, context + next.output);
                    const end = await show(root);
                    assertWorks(
                        end,
                        `${context} and a new update\n${stopped.output}\n--- ${repair.output}\n--- ${next.output}`
                    );
                    assert.equal(end.version, '1.1.0');
                    assert.equal(
                        end.launcher,
                        'rem start-booth.cmd 1.1.0',
                        `${context}\n${stopped.output}\n--- ${repair.output}\n--- ${next.output}`
                    );
                    fs.rmSync(root, { recursive: true, force: true });
                });
            });
        }
    }
});
