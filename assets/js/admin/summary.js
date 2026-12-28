/* eslint n/no-unsupported-features/node-builtins: "off" */
/* globals photoboothTools csrf openToast */
/*
 * The page of the daily summary (admin/summary). api/summary.php counts, exports, and deletes.
 */
$(function () {
    const root = document.getElementById('summary');
    if (!root) {
        return;
    }
    const settings = JSON.parse(root.dataset.settings);
    const API = environment.publicFolders.api + '/summary.php';
    const SHOWN_DESIGNS = 8;

    const byId = (id) => document.getElementById('summary-' + id);
    const text = (key, ...values) =>
        values.reduce(
            (result, value) => result.replace('%s', () => String(value)),
            settings.texts['summary:' + key] ?? key
        );
    /** For example "1 strip" or "12 strips" */
    const amount = (key, number) => text(key + (number === 1 ? '_one' : '_some'), number.toLocaleString());
    const create = (tag, className = '', content = '') => {
        const element = document.createElement(tag);
        element.className = className;
        element.textContent = content;

        return element;
    };
    // Days have no time zone. Noon keeps them on the same day everywhere.
    const toDate = (day) => new Date(day + 'T12:00:00Z');
    const addDays = (day, days) => {
        const date = toDate(day);
        date.setUTCDate(date.getUTCDate() + days);

        return date.toISOString().slice(0, 10);
    };
    const formatDay = (day, options = { weekday: 'short', day: 'numeric', month: 'short', year: 'numeric' }) =>
        toDate(day).toLocaleDateString([], { ...options, timeZone: 'UTC' });
    const formatRange = ({ from, to }) =>
        from === to ? formatDay(from) : text('range', formatDay(from), formatDay(to));

    const dates = byId('dates');
    const dialog = byId('dialog');
    const periods = [...root.querySelectorAll('[data-days]')];
    let summary = null;
    // The number of days up to today, or null for own dates
    let period = 7;
    let latest = 0;

    // ---------------------------------------------------------------- server

    class RequestError extends Error {
        constructor(reason, message = '') {
            super(message);
            this.reason = reason;
        }
    }

    const request = async (query, fields = null, isRepeated = false) => {
        let response;
        try {
            response = await fetch(API + (query ? '?' + new URLSearchParams(query) : ''), {
                method: fields ? 'POST' : 'GET',
                body: fields ? new URLSearchParams({ ...fields, [csrf.key]: csrf.token }) : undefined,
                cache: 'no-store',
                credentials: 'same-origin',
                signal: AbortSignal.timeout(30000)
            });
        } catch (error) {
            throw new RequestError('offline', String(error));
        }
        if (response.ok) {
            return response;
        }
        const answer = await response.json().catch(() => null);
        // The login may have changed the token. Nothing was deleted yet, so it is safe to send it again.
        if (answer?.reason === 'csrf' && !isRepeated && (await photoboothTools.refreshCsrfToken())) {
            return request(query, fields, true);
        }
        throw new RequestError(answer?.reason ?? 'server', answer?.error ?? 'HTTP ' + response.status);
    };

    const ask = (title, content, buttons) =>
        new Promise((resolve) => {
            const heading = create('h2', '', title);
            heading.id = 'summary-dialog-title';
            const bar = create('div', 'qr-dialog__buttons');
            bar.append(
                ...buttons.map(([value, label, look]) => {
                    const button = create('button', 'qr-button qr-button--' + look, label);
                    button.type = 'button';
                    button.addEventListener('click', () => dialog.close(value));

                    return button;
                })
            );
            dialog.replaceChildren(
                heading,
                ...content.map((item) => (typeof item === 'string' ? create('p', '', item) : item)),
                bar
            );
            dialog.returnValue = '';
            dialog.addEventListener('close', () => resolve(dialog.returnValue), { once: true });
            dialog.showModal();
            // The safe answer
            bar.firstElementChild.focus();
        });

    const showError = async (error) => {
        const reason = error instanceof RequestError ? error.reason : 'server';
        photoboothTools.console.log('ERROR: Daily summary: ' + reason, error.message);
        if (reason === 'login' || reason === 'csrf') {
            const link = create('a', 'qr-button', text('login'));
            link.href = settings.loginUrl;
            link.target = '_blank';
            await ask(text('login_title'), [text('login_text'), link], [['', text('close'), 'plain']]);

            return;
        }
        const known = ['offline', 'range'].includes(reason) ? reason : 'server';
        await ask(text('error_title'), [text('error_' + known)], [['', text('close'), 'plain']]);
    };

    // ---------------------------------------------------------------- the result

    const showDesigns = (designs, isAll = false) => {
        const most = designs[0]?.strips ?? 0;
        byId('designs').replaceChildren(
            ...(isAll ? designs : designs.slice(0, SHOWN_DESIGNS)).map(({ name, strips }) => {
                const item = create('li');
                const track = create('div', 'summary__track');
                track.setAttribute('aria-hidden', 'true');
                const bar = create('span');
                bar.style.width = (strips / most) * 100 + '%';
                track.append(bar);
                item.append(
                    create('span', 'summary__name', name),
                    create('span', 'summary__value', amount('design', strips)),
                    track
                );

                return item;
            })
        );
        const more = byId('all-designs');
        more.hidden = isAll || designs.length <= SHOWN_DESIGNS;
        more.textContent = text('all_designs', designs.length);
    };

    const show = () => {
        const { days, totals, damagedMonths, today } = summary;
        const isEmpty = days.length === 0;
        byId('range').textContent = formatRange(summary);
        byId('empty').hidden = !isEmpty;
        byId('result').hidden = isEmpty;
        byId('actions').hidden = isEmpty && damagedMonths.length === 0;
        byId('export').hidden = isEmpty;
        byId('damaged').hidden = damagedMonths.length === 0;
        byId('damaged').querySelector('span').textContent = text(
            'damaged',
            damagedMonths.map((month) => formatDay(month + '-01', { month: 'long', year: 'numeric' })).join(', ')
        );
        periods.forEach((button) =>
            button.setAttribute('aria-pressed', String(Number(button.dataset.days) === period))
        );
        byId('own').setAttribute('aria-pressed', String(period === null));
        ['from', 'to'].forEach((name) => {
            byId(name).max = today;
            byId(name).value = summary[name];
        });
        byId('dates-error').hidden = true;
        if (isEmpty) {
            return;
        }

        ['strips', 'sheets', 'retakes'].forEach((name) => {
            byId(name).textContent = totals[name].toLocaleString();
        });
        showDesigns(totals.designs);
        const without = totals.strips - totals.designs.reduce((sum, { strips }) => sum + strips, 0);
        byId('no-design').hidden = without <= 0;
        byId('no-design').textContent = amount('no_design', without);
        byId('days').replaceChildren(
            // The newest day first
            ...[...days].reverse().map(({ day, strips, sheets, retakes }) => {
                const row = create('tr');
                const head = create('th', '', day === today ? text('today') : formatDay(day));
                head.scope = 'row';
                row.append(
                    head,
                    ...[strips, sheets, retakes].map((number) => create('td', '', number.toLocaleString()))
                );

                return row;
            })
        );
    };

    /** Shows the days from the server. A slow old answer never replaces a newer one. */
    const load = async (getRange) => {
        const current = ++latest;
        root.setAttribute('aria-busy', 'true');
        try {
            let answer;
            let range = getRange(summary?.today);
            for (;;) {
                answer = await (await request(range)).json();
                const correct = getRange(answer.today);
                // Only the booth knows which day it is, also after midnight.
                if (range && range.from === correct.from && range.to === correct.to) {
                    break;
                }
                range = correct;
            }
            if (current === latest) {
                summary = answer;
                show();
            }

            return true;
        } catch (error) {
            if (current === latest) {
                byId('range').textContent = summary ? formatRange(summary) : text('error_title');
                await showError(error);
            }

            return false;
        } finally {
            if (current === latest) {
                root.removeAttribute('aria-busy');
            }
        }
    };

    const loadPeriod = async (days) => {
        const before = period;
        period = days;
        const isDone = await load((today) => (today ? { from: addDays(today, 1 - days), to: today } : null));
        // The buttons keep showing what is on the screen.
        if (!isDone && period === days) {
            period = summary ? before : days;
        }
    };

    // ---------------------------------------------------------------- buttons

    periods.forEach((button) =>
        button.addEventListener('click', () => {
            dates.hidden = true;
            byId('own').setAttribute('aria-expanded', 'false');
            loadPeriod(Number(button.dataset.days));
        })
    );

    byId('own').addEventListener('click', () => {
        dates.hidden = !dates.hidden;
        byId('own').setAttribute('aria-expanded', String(!dates.hidden));
        if (!dates.hidden) {
            byId('from').focus();
        }
    });

    dates.addEventListener('submit', async (event) => {
        event.preventDefault();
        const from = byId('from').value;
        const to = byId('to').value;
        const error = byId('dates-error');
        // An empty value also means a day that does not exist.
        const problem = from === '' || to === '' ? 'dates_missing' : from > to ? 'dates_order' : '';
        error.hidden = problem === '';
        error.textContent = problem === '' ? '' : text(problem);
        if (problem !== '') {
            byId(from === '' || problem === 'dates_order' ? 'from' : 'to').focus();

            return;
        }
        const before = period;
        period = null;
        if (!(await load(() => ({ from, to }))) && period === null) {
            period = before;
        }
    });

    byId('all-designs').addEventListener('click', () => {
        showDesigns(summary.totals.designs, true);
        byId('designs').tabIndex = -1;
        byId('designs').focus();
    });

    byId('export').addEventListener('click', async (event) => {
        const button = event.currentTarget;
        if (button.hasAttribute('aria-busy')) {
            return;
        }
        button.setAttribute('aria-busy', 'true');
        const { from, to } = summary;
        try {
            const file = await (await request({ from, to, format: 'csv' })).blob();
            const link = create('a');
            link.href = URL.createObjectURL(file);
            link.download = 'booth-summary-' + from + '-to-' + to + '.csv';
            link.click();
            setTimeout(() => URL.revokeObjectURL(link.href), 60000);
            openToast(text('exported', link.download), 'isSuccess', 6000);
        } catch (error) {
            await showError(error);
        } finally {
            button.removeAttribute('aria-busy');
        }
    });

    byId('delete').addEventListener('click', async () => {
        const { from, to, days, totals, damagedMonths } = summary;
        const answer = await ask(
            text('delete_title', formatRange(summary)),
            [
                ...(days.length > 0
                    ? [
                          text(
                              'delete_text',
                              amount('delete_days', days.length),
                              amount('delete_strips', totals.strips),
                              amount('delete_sheets', totals.sheets),
                              amount('delete_retakes', totals.retakes)
                          )
                      ]
                    : []),
                ...(damagedMonths.length > 0 ? [text('delete_damaged')] : []),
                text('delete_keeps')
            ],
            [
                ['', text('cancel'), 'plain'],
                ['delete', text('delete'), 'danger']
            ]
        );
        if (answer !== 'delete') {
            return;
        }
        try {
            const { deletedDays } = await (await request(null, { action: 'delete', from, to })).json();
            openToast(amount('deleted', deletedDays), 'isSuccess', 5000);
            if (await load(() => ({ from, to }))) {
                // The button is gone with the counts.
                periods[0].focus();
            }
        } catch (error) {
            await showError(error);
        }
    });

    loadPeriod(period);
});
