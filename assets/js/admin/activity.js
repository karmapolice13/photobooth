/* eslint n/no-unsupported-features/node-builtins: "off" */
/* globals photoboothTools openToast */
/*
 * The page of the activity log (admin/activity). api/activity.php only reads it. Nothing can be changed here.
 */
$(function () {
    const root = document.getElementById('activity');
    if (!root) {
        return;
    }
    const settings = JSON.parse(root.dataset.settings);
    const API = environment.publicFolders.api + '/activity.php';
    const ENTRIES_AT_ONCE = 200;

    const byId = (id) => document.getElementById('activity-' + id);
    const text = (key, ...values) =>
        values.reduce(
            (result, value) => result.replace('%s', () => String(value)),
            settings.texts['activity:' + key] ?? key
        );
    /** For example "1 entry" or "12 entries" */
    const amount = (key, number) => text(key + (number === 1 ? '_one' : '_some'), number.toLocaleString());
    const create = (tag, className = '', content = '') => {
        const element = document.createElement(tag);
        element.className = className;
        element.textContent = content;

        return element;
    };
    // The day of the booth, whatever time zone the browser has. Noon keeps it on the same day everywhere.
    const formatDay = (day, options) =>
        new Date(day + 'T12:00:00Z').toLocaleDateString([], { ...options, timeZone: 'UTC' });
    const formatMonth = (month) => formatDay(month + '-01', { month: 'long', year: 'numeric' });

    let log = null;
    let shown = ENTRIES_AT_ONCE;
    let latest = 0;

    const showProblem = (message, isLogin = false) => {
        const problem = byId('problem');
        problem.querySelector('span').textContent = message;
        problem.querySelector('a').hidden = !isLogin;
        problem.hidden = message === '';
    };

    const request = async (query) => {
        let response;
        try {
            response = await fetch(API + '?' + new URLSearchParams(query), {
                cache: 'no-store',
                credentials: 'same-origin',
                signal: AbortSignal.timeout(30000)
            });
        } catch (error) {
            throw new Error('offline', { cause: error });
        }
        if (!response.ok) {
            const answer = await response.json().catch(() => null);
            throw new Error(answer?.reason === 'login' ? 'login' : 'server', { cause: answer?.error });
        }

        return response;
    };

    const showError = (error) => {
        const reason = ['offline', 'login'].includes(error.message) ? error.message : 'server';
        photoboothTools.console.log('ERROR: Activity log: ' + reason, error.cause ?? error);
        showProblem(text('error_' + reason), reason === 'login');
    };

    const show = () => {
        const kind = byId('kind').value;
        const entries = log.entries.filter((entry) => kind === '' || entry.kind === kind);
        const days = new Map();
        entries.slice(0, shown).forEach((entry) => {
            const day = entry.at.slice(0, 10);
            days.set(day, [...(days.get(day) ?? []), entry]);
        });

        byId('status').textContent = amount('entries', entries.length);
        byId('empty').hidden = entries.length > 0;
        byId('export').hidden = log.entries.length === 0;
        byId('more').hidden = entries.length <= shown;
        byId('days').replaceChildren(
            ...[...days].map(([day, list]) => {
                const card = create('section', 'qr-card');
                const lines = create('ol', 'activity__list');
                lines.append(
                    ...list.map(({ at, by, text: content }) => {
                        const line = create('li');
                        line.append(
                            create('span', 'activity__time', at.slice(11, 16)),
                            create('span', 'activity__text', content),
                            create('span', 'activity__by', text('by_' + by))
                        );

                        return line;
                    })
                );
                card.append(
                    create(
                        'h2',
                        '',
                        formatDay(day, { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' })
                    ),
                    lines
                );

                return card;
            })
        );
    };

    /** A slow old answer never replaces a newer one. */
    const load = async (month) => {
        const current = ++latest;
        root.setAttribute('aria-busy', 'true');
        try {
            const answer = await (await request(month ? { month } : {})).json();
            if (current !== latest) {
                return;
            }
            log = answer;
            shown = ENTRIES_AT_ONCE;
            byId('month').replaceChildren(
                ...log.months.map((value) => {
                    const option = create('option', '', formatMonth(value));
                    option.value = value;

                    return option;
                })
            );
            byId('month').disabled = false;
            showProblem(log.broken > 0 ? amount('broken', log.broken) : '');
            show();
        } catch (error) {
            if (current === latest) {
                byId('status').textContent = '';
                showError(error);
            }
        } finally {
            if (current === latest) {
                // What is on the screen
                byId('month').value = log?.month ?? '';
                root.removeAttribute('aria-busy');
            }
        }
    };

    byId('month').addEventListener('change', (event) => load(event.target.value));

    byId('kind').addEventListener('change', () => {
        shown = ENTRIES_AT_ONCE;
        if (log) {
            show();
        }
    });

    byId('more').addEventListener('click', () => {
        shown += ENTRIES_AT_ONCE;
        show();
        // The button moves away or is gone.
        byId('days').tabIndex = -1;
        byId('days').focus({ preventScroll: true });
    });

    byId('export').addEventListener('click', async (event) => {
        const button = event.currentTarget;
        if (button.hasAttribute('aria-busy')) {
            return;
        }
        button.setAttribute('aria-busy', 'true');
        try {
            const { month } = log;
            const file = await (await request({ month, format: 'csv' })).blob();
            const link = create('a');
            link.href = URL.createObjectURL(file);
            link.download = 'booth-activity-' + month + '.csv';
            link.click();
            setTimeout(() => URL.revokeObjectURL(link.href), 60000);
            openToast(text('exported', link.download), 'isSuccess', 6000);
        } catch (error) {
            showError(error);
        } finally {
            button.removeAttribute('aria-busy');
        }
    });

    load();
});
